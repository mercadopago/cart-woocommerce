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
use MercadoPago\Woocommerce\Helpers\MetricContext;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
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
            TransactionReferences::recoveryOrderIds($order)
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
                TransactionReferences::forgetRecovery($fresh, $reference);
                $fresh->save_meta_data();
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
