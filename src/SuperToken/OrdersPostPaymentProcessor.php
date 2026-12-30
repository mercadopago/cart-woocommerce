<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

use MercadoPago\Woocommerce\Api\Core\CoreApiClient;
use MercadoPago\Woocommerce\Api\Core\CoreRequestContext;
use MercadoPago\Woocommerce\Api\Core\Exceptions\ApiException;
use MercadoPago\Woocommerce\Api\Core\NotificationsClient;
use MercadoPago\Woocommerce\Api\Core\OrdersClient;
use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Exceptions\PaymentEvidenceUnavailableException;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Helpers\MetricContext;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use MercadoPago\Woocommerce\Order\FreshOrderReader;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\RefundReconciliationLock;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Order\TransactionEffectOwnership;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\Order\TransactionResolver;
use MercadoPago\Woocommerce\WoocommerceMercadoPago;
use Throwable;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

/** Shared Fast Payments receiver/sync path. No creation, retry-POST or provider fallback. */
final class OrdersPostPaymentProcessor
{
    public const RECONCILIATION_HOOK = 'mp_reconcile_fast_payments_order';
    public const SYNC_COMPLETED = 'completed';
    public const SYNC_PENDING = 'pending';
    public const SYNC_FAILED = 'failed';

    public const CHARGES_SETTLED = 'settled';
    public const CHARGES_PAID = 'paid';
    public const CHARGES_UNSETTLED = 'unsettled';
    public const CHARGES_CLOSED_ORDER = 'closed_order';

    private WoocommerceMercadoPago $plugin;
    private HttpClientInterface $http;
    private NotificationsClient $notifications;
    private TransactionAttemptRepository $attempts;
    private RefundReconciliationLock $lock;
    private TransactionPostPaymentContext $context;
    private TransactionStateApplicator $applicator;
    private TransactionRefundContext $refundContext;
    private Datadog $metrics;
    private OrdersTransactionReader $reader;
    private array $display = [];

    public function __construct(WoocommerceMercadoPago $plugin, HttpClientInterface $http,
        ?TransactionAttemptRepository $attempts = null, ?RefundReconciliationLock $lock = null, ?callable $ownership = null, ?Datadog $metrics = null)
    {
        $this->plugin = $plugin;
        $this->http = $http;
        $this->notifications = new NotificationsClient(new CoreApiClient($http));
        $this->attempts = $attempts ?? new TransactionAttemptRepository();
        $this->lock = $lock ?? new RefundReconciliationLock();
        $this->context = new TransactionPostPaymentContext($plugin, $this->attempts);
        $this->reader = new OrdersTransactionReader($http, $this->context);
        $this->refundContext = new TransactionRefundContext();
        $this->metrics = $metrics ?? Datadog::getInstance();
        $ownership = $ownership ?? static function (string $scope): TransactionEffectOwnership {
            global $wpdb;
            return new TransactionEffectOwnership($wpdb, null, '_mp_fast_payments_effect_' . hash('sha256', $scope) . '_');
        };
        $this->applicator = new TransactionStateApplicator($plugin, $this->attempts, $ownership);
    }

    public function refundContext(): TransactionRefundContext
    {
        return $this->refundContext;
    }

    public function handles(WC_Order $order): bool
    {
        return $this->plugin->orderMetadata->getPaymentContract($order) !== OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1
            && \MercadoPago\Woocommerce\Order\TransactionResolver::hasOrdersContext($order);
    }

    /** The received body only supplies the identifier; all data below comes from Core. */
    public function notification(string $reference, CoreRequestContext $request): array
    {
        $order = null;
        try {
            if (!TransactionReferences::isOrderId($reference)) {
                return ['status' => 400, 'message' => 'Invalid notification id.'];
            }
            $notification = $this->notifications->find($reference, $request)->toArray();
            if (($notification['notification_id'] ?? null) !== $reference) {
                throw new TransactionException('invalid_notification');
            }
            $order = $this->context->candidate($notification);
            $this->synchronizeReference($order, $reference, $notification);
            return ['status' => 200, 'message' => 'Notification processed.'];
        } catch (Throwable $failure) {
            $this->observe($order, 'notification_failed', $failure);
            if ($order !== null) {
                $this->scheduleReconciliation($order->get_id(), $reference);
            }
            return ['status' => 500, 'message' => 'Notification processing failed.'];
        }
    }

    /** @param (callable(bool): void)|null $beforeApproval Receives proof of a fully settled approval. */
    public function synchronize(WC_Order $order, ?callable $beforeApproval = null): bool
    {
        return $this->synchronizeWithStatus($order, $beforeApproval) === self::SYNC_COMPLETED;
    }

    /** @param (callable(bool): void)|null $beforeApproval Receives proof of a fully settled approval. */
    public function synchronizeWithStatus(WC_Order $order, ?callable $beforeApproval = null): string
    {
        $references = array_merge(
            $this->plugin->orderMetadata->getTransactionOrderIds($order),
            TransactionReferences::pendingReads($order)
        );
        foreach ($this->attempts->all($order) as $record) {
            if ($record['order_reference'] !== null) {
                $references[] = $record['order_reference'];
            }
        }
        if ($references === []) {
            return self::SYNC_FAILED;
        }
        $status = self::SYNC_COMPLETED;
        foreach (array_unique($references) as $reference) {
            try {
                $this->synchronizeReference($order, $reference, null, 0, $beforeApproval);
            } catch (Throwable $failure) {
                $this->observe($order, 'synchronization_failed', $failure);
                if (!$this->scheduleReconciliation($order->get_id(), $reference)) {
                    $status = self::SYNC_FAILED;
                } elseif ($status !== self::SYNC_FAILED) {
                    $status = self::SYNC_PENDING;
                }
            }
        }
        return $status;
    }

    /**
     * Reads the charges that checkout accepted without a verifiable result, before the order takes another payment.
     * Only closed unsuccessful charges on an order that still needs payment allow it.
     */
    public function settleAcceptedCharges(WC_Order $order): string
    {
        if (TransactionReferences::acceptedCharges($order) === []) {
            return self::CHARGES_SETTLED;
        }
        try {
            $charges = $this->openCharges($order);
            // Order Pay has already saved the method chosen now, but an unlinked charge is only read for its own.
            $chosen = [$order->get_payment_method(), $order->get_payment_method_title()];
            if ($charges !== []) {
                $titles = array_filter($charges);
                $this->savePaymentMethod($order, CustomGateway::ID, $titles === [] ? $this->customGatewayTitle() : end($titles));
            }
            foreach (array_keys($charges) as $reference) {
                try {
                    $this->synchronizeReference($order, $reference);
                } catch (Throwable $failure) {
                    $this->observe($order, 'synchronization_failed', $failure);
                    $this->scheduleReconciliation($order->get_id(), $reference);
                }
            }
            // The reads write through their own instances, and another checkout may have added a charge meanwhile.
            (new FreshOrderReader())->refresh($order);
            if ($order->is_paid()) {
                return self::CHARGES_PAID;
            }
            $open = $this->openCharges($order);
            foreach (array_keys(array_diff_key(TransactionReferences::unsettledCharges($order), $open)) as $reference) {
                TransactionReferences::forgetUnsettledCharge($order, $reference);
            }
            $order->save_meta_data();
            if ($open !== []) {
                return self::CHARGES_UNSETTLED;
            }
            // A canceled or expired charge cancels the order: an approval could no longer complete it.
            if (!$order->needs_payment()) {
                return self::CHARGES_CLOSED_ORDER;
            }
            $this->savePaymentMethod($order, ...$chosen);
            return self::CHARGES_SETTLED;
        } catch (Throwable $failure) {
            $this->observe($order, 'charge_settlement_failed', $failure);
            return self::CHARGES_UNSETTLED;
        }
    }

    /** @return array<string, string> Accepted charges that the buyer may still pay, by reference. */
    private function openCharges(WC_Order $order): array
    {
        $uncharged = array_filter($this->attempts->all($order), static function (array $attempt): bool {
            return in_array($attempt['state'], TransactionAttemptRepository::UNCHARGED_STATES, true);
        });
        return array_diff_key(TransactionReferences::acceptedCharges($order), array_flip(array_filter(array_column($uncharged, 'order_reference'))));
    }

    private function customGatewayTitle(): string
    {
        $gateway = $this->plugin->woocommerce->payment_gateways()->payment_gateways()[CustomGateway::ID] ?? null;
        return $gateway instanceof CustomGateway ? (string) $gateway->get_title() : '';
    }

    /** Removes a consumed recovery reference. A charge without a final result keeps holding the order through its mark. */
    private function consumeRecovery(WC_Order $order, string $reference, string $state): void
    {
        if (!in_array($state, TransactionAttemptRepository::UNCHARGED_STATES, true) && !isset(TransactionReferences::unsettledCharges($order)[$reference])) {
            $title = $order->get_payment_method() === CustomGateway::ID ? (string) $order->get_payment_method_title() : '';
            TransactionReferences::markUnsettledCharge($order, $reference, $title, false);
            $order->save_meta_data();
            $order->read_meta_data(true);
            if (!isset(TransactionReferences::unsettledCharges($order)[$reference])) {
                return;
            }
        }
        TransactionReferences::forgetRecovery($order, $reference);
        $order->save_meta_data();
    }

    /** Applies the stored state of a marked charge to the hold of its order. The caller owns the order lock. */
    private function updateHold(int $orderId, string $reference, string $state, string $paymentReference): void
    {
        $order = wc_get_order($orderId);
        if (!$order instanceof WC_Order || !isset(TransactionReferences::unsettledCharges($order)[$reference])) {
            return;
        }
        $statuses = $this->plugin->orderStatus;
        if (!$order->is_paid() && in_array($state, ['processing', 'under_review'], true)) {
            // Checkout could not reopen the order, or another payment failed it while this charge is open.
            if ($order->get_status() === 'failed') {
                TransactionReferences::markUnsettledCharge($order, $reference, TransactionReferences::unsettledCharges($order)[$reference], true);
                $statuses->setOrderStatus($order, 'failed', 'pending');
            }
        } elseif (in_array($state, TransactionAttemptRepository::UNCHARGED_STATES, true)
            // An order paid by another charge can be reopened: this one must still be read then.
            || ($order->is_paid() && $order->get_meta(TransactionStateApplicator::PAID_REFERENCE) === $paymentReference)) {
            $reopened = TransactionReferences::reopenedOrder($order, $reference);
            TransactionReferences::forgetUnsettledCharge($order, $reference);
            $order->save_meta_data();
            if ($reopened && $this->openCharges($order) === []) {
                // Only this charge had taken the order out of failed.
                $statuses->setOrderStatus($order, 'pending', 'failed');
            }
        }
    }

    private function savePaymentMethod(WC_Order $order, string $method, string $title): void
    {
        if ($order->get_payment_method() !== $method) {
            $order->set_payment_method($method);
            $order->set_payment_method_title($title);
            $order->save();
        }
    }

    /** @param (callable(bool): void)|null $beforeApproval Receives proof of a fully settled approval. */
    public function canCancel(WC_Order $order, ?callable $beforeApproval = null): bool
    {
        if (!$this->synchronize($order, $beforeApproval)) {
            return false;
        }
        $records = $this->attempts->all($order);
        foreach ($records as $record) {
            if ($record['order_reference'] === null || !in_array($record['state'], ['declined', 'canceled', 'expired'], true)) {
                return false;
            }
        }
        return $records !== [];
    }

    public function refund(WC_Order $order, float $amount, array $target): array
    {
        try {
            return (new OrdersRefundProcessor($this->plugin, $this->http, $this->attempts, $this->lock,
                $this->context, $this->refundContext, $this->reader, $this->applicator, $this->metrics))->process($order, $amount, $target);
        } catch (Throwable $failure) {
            if (isset($target['order_reference']) && TransactionReferences::isOrderId($target['order_reference'])) {
                $this->scheduleReconciliation($order->get_id(), $target['order_reference']);
            }
            throw $failure;
        }
    }

    /** Validated resource facts only; the provider body and credentials do not leave this boundary. */
    public function snapshot(WC_Order $order, string $reference, ?array $notification = null): array
    {
        return $this->reader->read($order, $reference, $notification);
    }

    /** Select by authenticated financial facts, never by the position of an identifier. */
    public function refundTarget(WC_Order $order): array
    {
        $eligible = [];
        $resolver = new TransactionResolver($this->plugin->orderMetadata, $this->plugin->logs->file, $this->attempts);
        $linked = array_filter(array_column($this->attempts->all($order), 'order_reference'));
        $pending = array_diff(TransactionReferences::recoveryOrderIds($order), $linked);
        foreach ($pending as $reference) {
            if (TransactionReferences::recoveryContext($order, $reference) === null) {
                throw new TransactionException('unresolved_transaction');
            }
        }
        foreach (array_merge($linked, $pending) as $reference) {
            $snapshot = $this->snapshot($order, $reference);
            $transaction = $snapshot['update']->transaction();
            if ($transaction->state() !== 'confirmed') {
                if (!in_array($transaction->state(), ['declined', 'canceled', 'expired', 'refunded', 'charged_back'], true)) {
                    throw new TransactionException('unresolved_transaction');
                }
                continue;
            }
            $context = $snapshot['context'];
            $total = TransactionAmount::normalize('0', $context['currency']);
            foreach ($snapshot['update']->refunds() as $refund) {
                $data = $refund->toArray();
                if ($data['state'] === 'confirmed') $total = TransactionAmount::add($total, $data['amount'], $context['currency']);
            }
            if (TransactionAmount::compare($total, $context['amount']) < 0) {
                $eligible[] = $reference;
            }
        }
        $legacy = [];
        $metadata = $this->plugin->orderMetadata;
        $payments = [];
        if ($metadata->getPaymentIds($order) || $metadata->getPreferenceIds($order)) {
            try {
                $payments = $this->plugin->orderStatus->verifiedPayments($order, false, [], true, true);
            } catch (PaymentEvidenceUnavailableException $unavailable) {
                throw new TransactionException('payment_evidence_unavailable');
            } catch (\DomainException $mismatch) {
                throw new TransactionException('invalid_linkage');
            }
        }
        foreach ($payments as $data) {
            $reference = (string) $data['id'];
            if (($data['status'] ?? null) === 'approved') {
                $amount = $data['transaction_amount'] ?? null;
                $refunded = $data['transaction_amount_refunded'] ?? null;
                if (!is_numeric($amount) || !is_numeric($refunded) || !is_finite((float) $amount) || !is_finite((float) $refunded)
                    || (float) $refunded < 0 || (float) $amount <= 0 || (float) $refunded > (float) $amount) {
                    throw new TransactionException('invalid_amount');
                }
                if ((float) $refunded < (float) $amount) $legacy[] = $reference;
            } elseif (!in_array($data['status'] ?? null, ['rejected', 'cancelled', 'refunded', 'charged_back'], true)) {
                throw new TransactionException('unresolved_transaction');
            }
        }
        if ($eligible === [] && $legacy !== []) {
            return ['origin' => 'payments', 'references' => $legacy, 'payments' => $payments];
        }
        if (count($eligible) === 1 && $legacy === []) {
            // An authenticated but unlinked approval can block a wrong refund target. Only a linked attempt can be refunded.
            $target = $resolver->resolve($order, $eligible[0]);
            if ($target['origin'] !== 'orders' || $target['product'] !== 'fast_payments') {
                throw new TransactionException('unresolved_transaction');
            }
            return $target;
        }
        throw new TransactionException('ambiguous_transaction');
    }

    /** Admin-only view model. These rows must never be fed to the legacy financial parser. */
    public function paymentData(WC_Order $order): array
    {
        $rows = [];
        foreach ($this->attempts->all($order) as $record) {
            if ($record['order_reference'] === null) continue;
            $reference = $record['order_reference'];
            if (!isset($this->display[$order->get_id()][$reference])) {
                $snapshot = $this->snapshot($order, $reference);
                $this->display[$order->get_id()][$reference] = $snapshot['update']->transaction()->toArray();
            }
            $data = $this->display[$order->get_id()][$reference];
            $states = ['confirmed' => 'approved', 'declined' => 'rejected', 'processing' => 'pending', 'under_review' => 'in_process',
                'canceled' => 'cancelled', 'expired' => 'cancelled', 'refunded' => 'refunded', 'disputed' => 'in_mediation', 'charged_back' => 'charged_back'];
            $rows[] = ['id' => $data['transaction_reference'], 'payment_type_id' => $data['payment_type_id'],
                'status' => $states[$data['state']] ?? 'pending', 'status_detail' => $data['source_status_detail'] ?? ''];
        }
        if (TransactionReferences::legacyPaymentIds($this->plugin->orderMetadata->getPaymentIds($order)) !== []) {
            $rows = array_merge($rows, $this->plugin->orderStatus->getAllPaymentsData($order));
        }
        return $rows;
    }

    private function synchronizeReference(
        WC_Order $order,
        string $reference,
        ?array $notification = null,
        int $attempt = 0,
        ?callable $beforeApproval = null
    ): void {
        $started = microtime(true);
        $lease = $this->lock->acquire($order->get_id(), OrderStatus::TRANSACTION_LOCK_CONTEXT);
        if ($lease === null) {
            throw new TransactionException('busy');
        }
        try {
            $fresh = wc_get_order($order->get_id());
            if (!$fresh instanceof WC_Order || $fresh === $order) {
                throw new TransactionException('persistence');
            }
            $fresh->read_meta_data(true);
            $request = $this->context->request($fresh);
            if ($notification === null) {
                try {
                    $notification = $this->notifications->find($reference, $request)->toArray();
                } catch (ApiException $failure) {
                    if ($failure->getHttpStatus() !== 404) {
                        throw $failure;
                    }
                    // An authoritative Order can exist before its notification snapshot.
                }
            }
            $snapshot = $this->snapshot($fresh, $reference, $notification);
            $context = $snapshot['context'];
            $update = $snapshot['update'];
            $this->display[$order->get_id()][$reference] = $update->transaction()->toArray();
            $stored = $this->context->associate($fresh, $update->transaction(), $context);
            $this->plugin->orderStatus->recordTransactionApproval($fresh, $update->transaction());
            $fresh = wc_get_order($order->get_id());
            if (!$fresh instanceof WC_Order) {
                throw new TransactionException('persistence');
            }
            if (in_array($reference, TransactionReferences::recoveryOrderIds($fresh), true)) {
                $this->consumeRecovery($fresh, $reference, $stored['state']);
            }
            // Do not replace receipt facts belonging to an already paid, different resource.
            $paidReference = $fresh->get_meta(TransactionStateApplicator::PAID_REFERENCE);
            if (!$fresh->is_paid() && $stored['state'] === 'confirmed' && $update->transaction()->state() === 'confirmed'
                && ($paidReference === '' || $paidReference === $update->transaction()->transactionReference())) {
                TransactionPostPaymentContext::requireCurrentFinancialContext($fresh, $context);
                $transaction = $update->transaction()->toArray();
                $this->plugin->orderMetadata->setFastPaymentsTransactionData($fresh, $transaction, $context['ratio']);
                // The adapter validates full settlement for accredited payments. The save hooks
                // still require a persisted unpaid-to-paid transition before counting recovery.
                if ($beforeApproval !== null) {
                    $beforeApproval($transaction['source_status_detail'] === 'accredited' && $update->refunds() === []);
                }
            }
            $this->applicator->apply($fresh, $update, $context, $stored);
            $this->updateHold($order->get_id(), $reference, $stored['state'], $update->transaction()->transactionReference());
            $stored = $this->attempts->all($fresh)[$stored['attempt_id']];
            $this->observe($fresh, $stored['state'], null, microtime(true) - $started, $snapshot['request_id']);
            $pendingRefunds = array_filter($stored['operations'], static function (array $operation): bool {
                return in_array($operation['state'], ['processing', 'unknown'], true);
            });
            if (in_array($stored['state'], ['processing', 'under_review'], true) || $pendingRefunds !== []) {
                $this->scheduleReconciliation($order->get_id(), $reference, $attempt + 1);
            }
        } finally {
            $this->lock->release($lease);
        }
    }

    public function scheduleReconciliation(int $orderId, string $reference, int $attempt = 1): bool
    {
        if ($attempt > 10 || !TransactionReferences::isOrderId($reference)) {
            return false;
        }
        $args = [$orderId, $reference, $attempt];
        if (wp_next_scheduled(self::RECONCILIATION_HOOK, $args)) {
            return true;
        }
        return wp_schedule_single_event(time() + min(3600, 60 * (2 ** min($attempt - 1, 6))), self::RECONCILIATION_HOOK, $args) === true;
    }

    public function reconcile(int $orderId, string $reference, int $attempt): void
    {
        $order = wc_get_order($orderId);
        if (!$order instanceof WC_Order || $attempt < 1 || $attempt > 10 || !TransactionReferences::isOrderId($reference)) {
            return;
        }
        try {
            $this->synchronizeReference($order, $reference, null, $attempt);
        } catch (Throwable $failure) {
            $this->observe($order, 'reconciliation_failed', $failure);
            $this->scheduleReconciliation($orderId, $reference, $attempt + 1);
        }
    }

    private function observe(?WC_Order $order, string $outcome, ?Throwable $failure = null, ?float $duration = null, ?string $requestId = null): void
    {
        try {
            $details = MetricContext::buildBaseMetricDetails('/plugins-platforms/v1/orders/{id}', $this->plugin);
            $details['reason'] = $outcome;
            if ($order !== null) $details['order_id'] = $order->get_id();
            if ($requestId !== null) $details['request_id'] = $requestId;
            if ($failure !== null) $details['failure_type'] = get_class($failure);
            if ($failure instanceof TransactionException) $details['failure_reason'] = $failure->category();
            $this->plugin->logs->file->info('Fast Payments postpayment observation.', 'FastPayments', $details);
            $this->metrics->sendEvent('fast_payments_orders_update_result', $outcome, null, 'super_token', $details);
            if ($duration !== null) {
                $this->metrics->sendEvent('fast_payments_orders_update_time', $duration, null, 'super_token', $details);
            }
        } catch (Throwable $telemetryFailure) {
            // Diagnostics cannot acknowledge, repeat or roll back a financial effect.
        }
    }
}
