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
    private const MERCHANT_ORDERS_SEARCH_ENDPOINT = '/merchant_orders/search?preference_id=';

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
            $localPaymentIds = $this->orderMetadata->getPaymentIds($order);
            $preferenceIds = $this->orderMetadata->getPreferenceIds($order);

            if (empty($localPaymentIds) && empty($preferenceIds)) {
                $reason = 'missing_identifier';
                return false;
            }

            $reason = 'payment_credentials_unavailable';
            $headers = ['Authorization: Bearer ' . $this->orderStatus->getAccessTokenForOrder($order)];
            $paymentIds = $localPaymentIds;

            foreach ($preferenceIds as $preferenceId) {
                $preferencePaymentIds = $this->findPaymentIdsByPreference(
                    $preferenceId,
                    $expectedExternalReference,
                    $headers,
                    $reason
                );
                $paymentIds = array_merge($paymentIds, $preferencePaymentIds);
            }

            $paymentIds = array_values(array_unique($paymentIds));
            if (empty($paymentIds)) {
                // At least one persisted preference was searched completely and no payment exists yet.
                $reason = 'preference_without_payment';
                return true;
            }

            $payments = [];
            foreach ($paymentIds as $paymentId) {
                $payments[] = $this->getCorrelatedPayment(
                    $paymentId,
                    $expectedExternalReference,
                    $headers,
                    $reason
                );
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
                    $expectedExternalReference,
                    $headers,
                    $reason
                );
                $cancelledRemotely = true;

                if ($this->processApprovedPaymentIfPresent($order, $payments, $usedGateway, $reason, $evaluation)) {
                    return false;
                }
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

    /**
     * @return string[]
     */
    private function findPaymentIdsByPreference(
        string $preferenceId,
        string $expectedExternalReference,
        array $headers,
        string &$reason
    ): array {
        $reason = 'preference_lookup_failed';
        $response = $this->requester->get(
            self::MERCHANT_ORDERS_SEARCH_ENDPOINT . rawurlencode($preferenceId),
            $headers
        );

        if ($response->getStatus() !== 200) {
            throw new \RuntimeException('Merchant order search failed');
        }

        $reason = 'preference_lookup_incomplete';
        $data = (array) $response->getData();
        if (
            !array_key_exists('elements', $data)
            || !array_key_exists('total', $data)
        ) {
            throw new \RuntimeException('Invalid merchant order search response');
        }

        $total = $data['total'];
        if (
            (!is_int($total) && (!is_string($total) || !ctype_digit($total)))
            || filter_var($total, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false
        ) {
            throw new \RuntimeException('Invalid merchant order search response');
        }

        $total = (int) $total;
        if ($data['elements'] === null && $total === 0) {
            $data['elements'] = [];
        }

        if (!is_array($data['elements'])) {
            throw new \RuntimeException('Invalid merchant order search response');
        }

        if ($total !== count($data['elements'])) {
            throw new \RuntimeException('Incomplete merchant order search response');
        }

        $paymentIds = [];
        foreach ($data['elements'] as $merchantOrder) {
            if (!is_array($merchantOrder) && !is_object($merchantOrder)) {
                throw new \RuntimeException('Invalid merchant order');
            }

            $merchantOrder = (array) $merchantOrder;
            if (
                (string) ($merchantOrder['preference_id'] ?? '') !== $preferenceId
                || (string) ($merchantOrder['external_reference'] ?? '') !== $expectedExternalReference
            ) {
                $reason = 'payment_link_mismatch';
                throw new \RuntimeException('Merchant order correlation failed');
            }

            if (!isset($merchantOrder['payments']) || !is_array($merchantOrder['payments'])) {
                throw new \RuntimeException('Invalid merchant order payments');
            }

            foreach ($merchantOrder['payments'] as $payment) {
                if (!is_array($payment) && !is_object($payment)) {
                    throw new \RuntimeException('Invalid merchant order payment');
                }

                $paymentId = (string) (((array) $payment)['id'] ?? '');
                if (!ctype_digit($paymentId)) {
                    throw new \RuntimeException('Invalid merchant order payment identifier');
                }

                $paymentIds[$paymentId] = $paymentId;
            }
        }

        return array_values($paymentIds);
    }

    private function getCorrelatedPayment(
        string $paymentId,
        string $expectedExternalReference,
        array $headers,
        string &$reason
    ): array {
        $reason = 'payment_lookup_failed';
        if (!ctype_digit($paymentId)) {
            throw new \RuntimeException('Invalid payment identifier');
        }

        $response = $this->requester->get(self::PAYMENTS_ENDPOINT . $paymentId, $headers);
        if ($response->getStatus() !== 200) {
            throw new \RuntimeException('Payment lookup failed');
        }

        return $this->validateCorrelatedPayment(
            (array) $response->getData(),
            $paymentId,
            $expectedExternalReference,
            $reason
        );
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
        $this->orderStatus->processStatus('approved', $approvedPayment, $order, $usedGateway);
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
