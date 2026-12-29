<?php

namespace MercadoPago\Woocommerce\Order;

use MercadoPago\Woocommerce\Exceptions\OrderStatusLockException;
use MercadoPago\Woocommerce\Exceptions\PixCompletionException;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use Throwable;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class PaymentReconciliation
{
    private const PAYMENTS_ENDPOINT = '/v1/payments/';

    private const KNOWN_PAYMENT_STATUSES = [
        'approved',
        'authorized',
        'cancelled',
        'charged_back',
        'in_mediation',
        'in_process',
        'pending',
        'refunded',
        'rejected',
    ];

    private const TERMINAL_NON_APPROVED_STATUSES = [
        'cancelled',
        'charged_back',
        'refunded',
        'rejected',
    ];

    private const CANCELABLE_PAYMENT_STATUSES = [
        'authorized',
        'in_process',
        'pending',
    ];

    private OrderMetadata $orderMetadata;

    private OrderStatus $orderStatus;

    private Requester $requester;

    private Logs $logs;

    private ?\MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderOperations $smartPixOperations;
    private ?\MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor $fastPayments = null;

    public function setFastPaymentsPostPayment(\MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor $processor): void
    {
        $this->fastPayments = $processor;
    }

    private ?OrderCancellationTelemetry $cancellationTelemetry;

    public function __construct(
        OrderMetadata $orderMetadata,
        OrderStatus $orderStatus,
        Requester $requester,
        Logs $logs,
        ?\MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderOperations $smartPixOperations = null,
        ?OrderCancellationTelemetry $cancellationTelemetry = null
    ) {
        $this->orderMetadata = $orderMetadata;
        $this->orderStatus = $orderStatus;
        $this->requester = $requester;
        $this->logs = $logs;
        $this->smartPixOperations = $smartPixOperations;
        $this->cancellationTelemetry = $cancellationTelemetry;
    }

    /**
     * Reconcile all known payment attempts before WooCommerce cancels an unpaid order.
     *
     * @param WC_Order $order
     * @param string $expectedExternalReference
     * @param string $usedGateway
     *
     * @return bool True when complete preference searches find no payment, or every correlated payment is terminal and not approved.
     */
    public function canCancelOrder(
        WC_Order $order,
        string $expectedExternalReference,
        string $usedGateway
    ): bool {
        $telemetry = $this->cancellationTelemetry;
        $evaluation = $telemetry !== null ? $telemetry->begin($order, 'cron') : null;
        $reason = 'order_metadata_read_failed';
        $allowed = false;
        try {
            $allowed = $this->evaluateCancellation($order, $expectedExternalReference, $usedGateway, $reason, $evaluation);
        } finally {
            if ($telemetry !== null && $evaluation !== null) {
                $evaluation->reason = $reason;
                $telemetry->finish($evaluation, $allowed);
            }
        }
        return $allowed;
    }

    private function evaluateCancellation(
        WC_Order $order,
        string $expectedExternalReference,
        string $usedGateway,
        string &$reason,
        ?CancellationEvaluation $evaluation
    ): bool {
        try {
            $order->read_meta_data(true);
            if ($this->orderMetadata->getPaymentContract($order) === OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1) {
                $reason = 'smart_pix_reconciliation_unresolved';
                if ($this->smartPixOperations === null) {
                    return false;
                }
                $ppOrderId = $this->orderMetadata->getPpOrderId($order);
                if (!is_string($ppOrderId) || $ppOrderId === '') {
                    // An unlinked attempt cannot be cancelled remotely; preserve even an uncertain creation.
                    $reason = 'missing_identifier';
                    return false;
                }
                if ($evaluation !== null) {
                    // Smart Pix applies approval only after validating the Orders settlement snapshot.
                    $evaluation->applyingFullApproval = true;
                }
                $reason = 'smart_pix_reconciliation_allowed';
                $allowed = $this->smartPixOperations->canCancel(
                    $order,
                    true,
                    static function (string $paymentState) use (&$reason, $evaluation): void {
                        $reason = $paymentState === 'cancelled' ? 'remote_cancellation_confirmed' : 'smart_pix_payment_rejected';
                        if ($evaluation !== null) {
                            // Smart Pix can persist the terminal status before canCancel() returns.
                            $evaluation->reason = $reason;
                        }
                    }
                );
                if (!$allowed) {
                    $reason = 'smart_pix_reconciliation_unresolved';
                }
                return $allowed;
            }
            $ordersContext = TransactionResolver::hasOrdersContext($order);
            $canCancelOrders = true;
            if ($ordersContext) {
                $reason = 'orders_reconciliation_unresolved';
                if ($this->fastPayments === null) {
                    return false;
                }
                $foundApproval = false;
                $beforeApproval = $evaluation === null ? null : static function (bool $settledInFull) use ($evaluation, &$foundApproval): void {
                    $foundApproval = true;
                    $evaluation->applyingFullApproval = $settledInFull;
                };
                $canCancelOrders = $this->fastPayments->canCancel($order, $beforeApproval);
                $fresh = wc_get_order($order->get_id());
                if (!$fresh instanceof WC_Order) {
                    return false;
                }
                if ($fresh->is_paid()) {
                    $reason = $foundApproval ? 'approved_payment_found' : 'order_already_paid';
                    return false;
                }
                $order = $fresh;
            }
            $localPaymentIds = $this->orderMetadata->getPaymentIds($order);
            if ($ordersContext) {
                $localPaymentIds = TransactionReferences::legacyPaymentIds($localPaymentIds);
            }
            $preferenceIds = $this->orderMetadata->getPreferenceIds($order);

            if (empty($localPaymentIds) && empty($preferenceIds)) {
                if (!$ordersContext) {
                    $reason = 'missing_identifier';
                    return false;
                }
                $reason = $canCancelOrders ? 'all_known_payments_terminal' : 'orders_reconciliation_unresolved';
                return $canCancelOrders;
            }

            $reason = 'payment_credentials_unavailable';
            $headers = ['Authorization: Bearer ' . $this->orderStatus->getAccessTokenForOrder($order)];
            $reason = 'payment_lookup_failed';
            try {
                $payments = $this->orderStatus->verifiedPayments($order, false, [], false, true);
            } catch (\DomainException $mismatch) {
                $reason = 'payment_link_mismatch';
                throw $mismatch;
            }
            $paymentIds = array_map('strval', array_column($payments, 'id'));
            if (!$payments) {
                $reason = $canCancelOrders ? 'preference_without_payment' : 'orders_reconciliation_unresolved';
                return !$localPaymentIds && $canCancelOrders;
            }

            if ($this->processApprovedPaymentIfPresent($order, $payments, $usedGateway, $reason, $evaluation)) {
                return false;
            }

            $reason = 'payment_metadata_update_failed';
            $discoveredPaymentIds = array_diff($paymentIds, $localPaymentIds);
            if (!empty($discoveredPaymentIds) && !$this->orderMetadata->replacePaymentIds($order, $paymentIds)) {
                throw new \RuntimeException('Unable to persist discovered payment identifiers');
            }

            $cancelledRemotely = false;
            foreach ($payments as $index => $payment) {
                if (!in_array($payment['status'], self::CANCELABLE_PAYMENT_STATUSES, true)) {
                    continue;
                }

                $payments[$index] = $this->cancelCorrelatedPayment(
                    (string) $payment['id'],
                    (string) $payment['external_reference'],
                    isset($payment['_mp_verified_test_mode'])
                        ? ['Authorization: Bearer ' . $this->orderStatus->getAccessTokenForMode($payment['_mp_verified_test_mode'], !empty($payment['_mp_subscription']))]
                        : $headers,
                    $reason
                );
                $cancelledRemotely = true;
                if ($payments[$index]['status'] === 'approved') {
                    $payments = $this->orderStatus->verifiedPayments($order, false, [], false, true);
                }

                if ($this->processApprovedPaymentIfPresent($order, $payments, $usedGateway, $reason, $evaluation)) {
                    return false;
                }
            }

            if (!$canCancelOrders) {
                $reason = 'orders_reconciliation_unresolved';
                return false;
            }
            if (!$this->allPaymentsAreTerminalAndNotApproved($payments)) {
                $reason = 'payment_still_open';
                return false;
            }
            $reason = $cancelledRemotely ? 'remote_cancellation_confirmed' : 'all_known_payments_terminal';
            return true;
        } catch (Throwable $exception) {
            $this->logs->file->error(
                'Mercado Pago: Payment reconciliation before cancellation was inconclusive: '
                . get_class($exception),
                __CLASS__
            );

            if ($exception instanceof OrderStatusLockException || $exception instanceof PixCompletionException) {
                // Pix update contended: keep the order (fail-closed, `false`) and persist the resumption.
                $reason = $exception instanceof OrderStatusLockException ? 'status_lock_unavailable' : 'approval_application_failed';
                $this->queuePixRetry($order);
            }

            return false;
        }
    }

    private function queuePixRetry(WC_Order $order): void
    {
        global $mercadopago;

        if (isset($mercadopago->pixStatusRetry)) {
            $mercadopago->pixStatusRetry->enqueue((int) $order->get_id(), 'reconciliation', (string) $order->get_id());
        }
    }

    private function cancelCorrelatedPayment(
        string $paymentId,
        string $expectedExternalReference,
        array $headers,
        string &$reason
    ): array {
        $reason = 'remote_cancellation_failed';
        if (!ctype_digit($paymentId)) {
            throw new \RuntimeException('Invalid payment identifier');
        }

        $response = $this->requester->put(
            self::PAYMENTS_ENDPOINT . $paymentId,
            $headers,
            ['status' => 'cancelled']
        );
        if (!in_array($response->getStatus(), [200, 201], true)) {
            throw new \RuntimeException('Payment cancellation failed');
        }

        return $this->validateCorrelatedPayment(
            (array) $response->getData(),
            $paymentId,
            $expectedExternalReference,
            $reason
        );
    }

    private function validateCorrelatedPayment(
        array $payment,
        string $paymentId,
        string $expectedExternalReference,
        string &$reason
    ): array {
        $status = (string) ($payment['status'] ?? '');
        if (
            (string) ($payment['id'] ?? '') !== $paymentId
            || (string) ($payment['external_reference'] ?? '') !== $expectedExternalReference
        ) {
            $reason = 'payment_link_mismatch';
            throw new \RuntimeException('Payment correlation failed');
        }
        if (!in_array($status, self::KNOWN_PAYMENT_STATUSES, true)) {
            $reason = 'payment_status_unknown';
            throw new \RuntimeException('Payment correlation failed');
        }

        if ($status === 'approved' && !$this->hasApprovedPaymentAccountingData($payment)) {
            $reason = 'payment_response_incomplete';
            throw new \RuntimeException('Approved payment response is incomplete');
        }

        return $payment;
    }

    private function processApprovedPaymentIfPresent(
        WC_Order $order,
        array $payments,
        string $usedGateway,
        string &$reason,
        ?CancellationEvaluation $evaluation
    ): bool {
        $approvedPayment = $this->findApprovedPayment($payments);
        if ($approvedPayment === null) {
            return false;
        }

        $telemetry = $this->cancellationTelemetry;
        if ($telemetry !== null) {
            $telemetry->observePayments($order, ['payments_details' => $payments]);
        }
        $reason = 'payment_metadata_update_failed';
        if (!$this->orderMetadata->updateOrderCustomFieldsAfterReconciliation($order, $payments)) {
            throw new \RuntimeException('Unable to persist reconciled payment metadata');
        }

        if ($telemetry !== null && $evaluation !== null) {
            $telemetry->markFullApproval($evaluation, $approvedPayment);
        }
        $reason = 'approval_application_failed';
        if (!$this->orderStatus->processStatus('approved', $approvedPayment, $order, $usedGateway)) {
            throw new \RuntimeException('Confirmed payment status was not applied');
        }
        $reason = 'approved_payment_found';
        return true;
    }

    private function hasApprovedPaymentAccountingData(array $payment): bool
    {
        $transactionDetails = $payment['transaction_details'] ?? null;
        if (is_object($transactionDetails)) {
            $transactionDetails = (array) $transactionDetails;
        }

        return is_numeric($payment['transaction_amount'] ?? null)
            && is_array($transactionDetails)
            && is_numeric($transactionDetails['total_paid_amount'] ?? null)
            && is_string($payment['payment_type_id'] ?? null)
            && is_string($payment['payment_method_id'] ?? null)
            && is_numeric($payment['transaction_amount_refunded'] ?? null);
    }

    private function findApprovedPayment(array $payments): ?array
    {
        foreach ($payments as $payment) {
            if (($payment['status'] ?? '') === 'approved') {
                return $payment;
            }
        }

        return null;
    }

    private function allPaymentsAreTerminalAndNotApproved(array $payments): bool
    {
        foreach ($payments as $payment) {
            if (!in_array($payment['status'], self::TERMINAL_NON_APPROVED_STATUSES, true)) {
                return false;
            }
        }

        return true;
    }
}
