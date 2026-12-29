<?php

namespace MercadoPago\Woocommerce\Order;

use DateTimeImmutable;
use Exception;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Helpers\Country;
use MercadoPago\Woocommerce\Helpers\Numbers;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use SplObjectStorage;
use Throwable;
use WC_Abstract_Order;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

/** Observes cancellation and payment evidence without affecting order processing. */
class OrderCancellationTelemetry
{
    public const CLEANUP_HOOK = 'mercadopago_cancellation_observation_cleanup';

    private const EVALUATION = 'mp_order_cancellation_evaluation';
    private const APPLIED = 'mp_order_cancellation_applied';
    private const VERIFICATION = 'mp_order_cancellation_verification';
    private const ORIGINS = ['cron', 'webhook', 'ipn', 'core', 'other'];
    private const STATUSES = ['pending', 'on-hold', 'processing', 'completed', 'failed', 'cancelled', 'refunded', 'checkout-draft'];
    private const METHODS = [
        'basic' => 'checkout_pro', 'pix' => 'pix', 'ticket' => 'boleto', 'pse' => 'pse',
        'custom' => 'custom', 'credits' => 'credits', 'yape' => 'yape',
    ];

    private Store $store;
    private Seller $seller;
    private OrderMetadata $metadata;
    private CancellationObservationStore $observations;
    private FreshOrderReader $freshOrders;

    /** @var SplObjectStorage<WC_Order, array<int, array{before: string, after: string, started_at: float}>> */
    private SplObjectStorage $pendingSaves;

    /** @var array<int, CancellationEvaluation> */
    private array $active = [];

    /** @var array<int, CancellationEvaluation> Allowed orders awaiting the native cron write. */
    private array $cronCandidates = [];

    public function __construct(
        Store $store,
        Seller $seller,
        OrderMetadata $metadata,
        CancellationObservationStore $observations,
        ?FreshOrderReader $freshOrders = null
    ) {
        $this->store = $store;
        $this->seller = $seller;
        $this->metadata = $metadata;
        $this->observations = $observations;
        $this->freshOrders = $freshOrders ?? new FreshOrderReader();
        $this->pendingSaves = new SplObjectStorage();
    }

    public function begin(WC_Order $order, string $origin): ?CancellationEvaluation
    {
        try {
            $id = $order->get_id();
            if ($id <= 0) {
                return null;
            }
            $evaluation = new CancellationEvaluation($order, $origin, $this->active[$id] ?? null);
            $this->active[$id] = $evaluation;
            return $evaluation;
        } catch (Throwable $exception) {
            return null;
        }
    }

    public function markNotificationDecision(WC_Order $order, bool $allowed): void
    {
        try {
            $evaluation = $this->active[$order->get_id()] ?? null;
            if ($evaluation !== null && $evaluation->origin !== 'cron') {
                $evaluation->before = $order->get_status('edit');
                $evaluation->notificationAllowed = $allowed;
                $evaluation->reason = $allowed ? 'notification_cancelled' : 'order_already_paid';
            }
        } catch (Throwable $exception) {
            // A failed observation must leave the notification status flow intact.
        }
    }

    public function markFullApproval(CancellationEvaluation $evaluation, array $payment): void
    {
        try {
            $evaluation->applyingFullApproval = $this->settlementIssue(
                $payment,
                $evaluation->order->get_currency('edit'),
                (string) $evaluation->order->get_total('edit')
            ) === null;
        } catch (Throwable $exception) {
            // Without complete evidence the evaluation cannot count a recovery.
        }
    }

    public function finish(CancellationEvaluation $evaluation, bool $allowed): void
    {
        $id = $evaluation->orderId;
        if ($evaluation->previous === null) {
            unset($this->active[$id]);
        } else {
            $this->active[$id] = $evaluation->previous;
        }

        try {
            $order = $evaluation->order;
            if ($allowed && $evaluation->origin === 'cron' && doing_action('woocommerce_cancel_unpaid_orders')) {
                $this->cronCandidates[spl_object_id($order)] = $evaluation;
            }
            $value = $allowed ? 'allowed' : 'preserved';
            $reason = $evaluation->reason;
            if ($evaluation->paidTransition && $this->observations->claimRecovery($id)) {
                $value = 'paid_recovered';
                $reason = 'full_payment_applied';
            }
            $this->send(self::EVALUATION, $value, $reason, [
                'method' => $this->paymentMethod($order) ?? 'other',
                'origin' => $evaluation->origin,
                'before' => $evaluation->before,
                'after'  => $evaluation->after ?? $evaluation->before,
            ]);
        } catch (Throwable $exception) {
            // Telemetry is best effort, including the local recovery claim.
        }
    }

    public function clearCronCandidates(): void
    {
        $this->cronCandidates = [];
    }

    public function beforeOrderSave(WC_Order $order): void
    {
        try {
            $depth = null;
            if (isset($this->pendingSaves[$order])) {
                $depth = $this->orderSaveDepth($order);
                $this->takeSave($order, $depth);
            }
            $orderId = $order->get_id();
            $to = $order->get_changes()['status'] ?? null;
            if ($orderId <= 0 || !is_string($to) || ($to !== 'cancelled' && !isset($this->active[$orderId]))) {
                return;
            }
            if ($to === 'cancelled' && !isset($this->active[$orderId]) && $this->paymentMethod($order) === null) {
                return;
            }
            // Start before reading the row so concurrent attempts share overlapping
            // windows even if a competing write lands during this read.
            $startedAt = microtime(true);
            $from = $this->freshOrders->readCopy($order)->get_status('edit');
            if ($from !== $to) {
                $depth = $depth ?? $this->orderSaveDepth($order);
                $saves = $this->pendingSaves[$order] ?? [];
                $saves[$depth] = ['before' => $from, 'after' => $to, 'started_at' => $startedAt];
                $this->pendingSaves[$order] = $saves;
            }
        } catch (Throwable $exception) {
            // Failure to observe the prior state must leave the WooCommerce save alone.
        }
    }

    public function afterOrderSave(WC_Order $order): void
    {
        try {
            if (!isset($this->pendingSaves[$order])) {
                return;
            }
            $save = $this->takeSave($order, $this->orderSaveDepth($order));
            if ($save === null) {
                return;
            }
            $orderId = $order->get_id();
            $persisted = $this->freshOrders->readCopy($order);
            $to = $save['after'];
            if ($persisted->get_status('edit') !== $to) {
                return;
            }
            $confirmedAt = microtime(true);
            $from = $save['before'];
            $evaluation = $this->active[$orderId] ?? null;
            if ($evaluation !== null) {
                $evaluation->after = $to;
                if ($evaluation->applyingFullApproval) {
                    $paid = wc_get_is_paid_statuses();
                    $evaluation->paidTransition = !in_array($from, $paid, true) && in_array($to, $paid, true);
                }
            }
            if ($to !== 'cancelled') {
                return;
            }
            $method = $this->paymentMethod($persisted);
            if ($method === null && $evaluation === null) {
                return;
            }

            // The filter only permits the change. Use its context only during the
            // native cron, and only for the exact order object WooCommerce evaluated.
            if ($evaluation === null && doing_action('woocommerce_cancel_unpaid_orders')) {
                $key = spl_object_id($order);
                $evaluation = $this->cronCandidates[$key] ?? null;
                unset($this->cronCandidates[$key]);
            }
            $transition = [
                'id'       => wp_generate_uuid4(),
                'method'   => $method ?? 'other',
                'origin'   => $evaluation->origin ?? 'other',
                'before'   => $from,
                'after'    => $to,
                'started_at'   => $save['started_at'],
                'confirmed_at' => $confirmedAt,
                'currency'     => $persisted->get_currency('edit'),
                'total'        => (string) $persisted->get_total('edit'),
            ];
            if ($this->observations->recordCancellation($orderId, $transition)) {
                $reason = $evaluation->reason ?? 'awaiting_evidence';
                if (
                    !in_array($reason, [
                    'all_known_payments_terminal',
                    'remote_cancellation_confirmed',
                    'smart_pix_reconciliation_allowed',
                    ], true)
                ) {
                    $reason = 'awaiting_evidence';
                }
                $this->send(self::APPLIED, 'cancelled', $reason, $transition);
            }
        } catch (Throwable $exception) {
            // Telemetry must leave the save and subsequent WooCommerce hooks running.
        }
    }

    private function orderSaveDepth(WC_Order $order): int
    {
        // Pair hooks by native save frames, even if a failed inner call skips
        // its after-save hook.
        $depth = 0;
        // phpcs:ignore QITStandard.PHP.DebugCode.DebugFunctionFound -- counts nested WC_Abstract_Order::save() frames; no stack data is output or stored.
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (
                ($frame['object'] ?? null) === $order && ($frame['class'] ?? null) === WC_Abstract_Order::class
                && $frame['function'] === 'save'
            ) {
                $depth++;
            }
        }
        return $depth;
    }

    /** @return array{before: string, after: string, started_at: float}|null */
    private function takeSave(WC_Order $order, int $depth): ?array
    {
        $saves = $this->pendingSaves[$order];
        $save = $saves[$depth] ?? null;
        // Failed saves can skip the completion hook. Discard abandoned frames
        // at this depth or deeper while keeping any still-running outer save.
        $ancestors = array_filter($saves, static fn (int $level): bool => $level < $depth, ARRAY_FILTER_USE_KEY);
        if ($ancestors === []) {
            unset($this->pendingSaves[$order]);
        } else {
            $this->pendingSaves[$order] = $ancestors;
        }
        return $save;
    }

    public function deleteOrder(int $orderId): void
    {
        try {
            $this->observations->deleteOrder($orderId);
        } catch (Throwable $exception) {
            // The merchant can delete the order regardless of telemetry availability.
        }
    }

    public function cleanupExpiredObservations(): void
    {
        try {
            if ($this->observations->pruneExpiredObservations() && !wp_next_scheduled(self::CLEANUP_HOOK)) {
                wp_schedule_single_event(time() + 60, self::CLEANUP_HOOK);
            }
        } catch (Throwable $exception) {
            // The next daily run can retry telemetry maintenance.
        }
    }

    /** @param array<string, mixed> $data Already fetched by WooCommerce's payment integration. */
    public function observePayments(WC_Order $order, array $data): void
    {
        try {
            $payments = $data['payments_details'] ?? [$data];
            if (!is_array($payments)) {
                return;
            }
            $approvals = array_filter($payments, static function ($payment): bool {
                return is_array($payment) && ($payment['status'] ?? null) === 'approved';
            });
            if ($approvals === []) {
                return;
            }
            $orderId = $order->get_id();
            $reference = $this->store->getStoreId() . $orderId;
            foreach ($this->observations->readCancellations($orderId) as $transition) {
                foreach ($approvals as $payment) {
                    $payment['external_reference'] = $payment['external_reference'] ?? $data['external_reference'] ?? null;
                    $this->verifyPayment($orderId, $transition, $payment, $reference);
                }
            }
        } catch (Throwable $exception) {
            // Do not change the notification acknowledgement or the reconciliation decision.
        }
    }

    /** @param array<string, mixed> $transition */
    private function verifyPayment(int $orderId, array $transition, array $payment, string $reference): void
    {
        $gap = 'unknown';
        $value = 'inconclusive';
        $id = $payment['id'] ?? null;
        if ((!is_string($id) && !is_int($id)) || !ctype_digit((string) $id) || $payment['external_reference'] !== $reference) {
            $reason = 'payment_link_mismatch';
        } else {
            $reason = $this->settlementIssue($payment, $transition['currency'], $transition['total']);
            if ($reason === null) {
                $approved = $this->approvalTime($payment['date_approved'] ?? null);
                $started = $transition['started_at'] ?? null;
                $confirmed = $transition['confirmed_at'] ?? null;
                if ($approved === null) {
                    $reason = 'approval_date_missing';
                } elseif (
                    $started === null || $confirmed === null || $confirmed < $started
                    || (floor($approved) >= floor($started) && floor($approved) <= floor($confirmed))
                ) {
                    $reason = 'approval_time_ambiguous';
                } else {
                    $beforeCancellation = $approved < $started;
                    $value = $beforeCancellation ? 'wrongful_confirmed' : 'approval_after_cancellation';
                    $reason = $beforeCancellation ? 'full_payment_before_cancellation' : 'full_payment_after_cancellation';
                    $firstBucket = $this->gapBucket(abs($approved - $started));
                    if ($firstBucket === $this->gapBucket(abs($approved - $confirmed))) {
                        $gap = $firstBucket;
                    }
                }
            }
        }
        if ($this->observations->claimResult($orderId, $transition, $value)) {
            $this->send(self::VERIFICATION, $value, $reason, $transition, $gap);
        }
    }

    private function gapBucket(float $seconds): string
    {
        return $seconds <= 60 ? 'lte_1m' : ($seconds <= 300 ? 'gt_1m_lte_5m' : 'gt_5m');
    }

    private function settlementIssue(array $payment, string $currency, string $total): ?string
    {
        if ($currency === '' || ($payment['currency_id'] ?? null) !== $currency) {
            return 'payment_currency_unverified';
        }
        $amount = $payment['transaction_amount'] ?? null;
        $refunded = $payment['transaction_amount_refunded'] ?? null;
        if (
            !is_numeric($total) || !is_numeric($amount) || !is_numeric($refunded)
            || !is_finite((float) $total) || !is_finite((float) $amount) || !is_finite((float) $refunded)
        ) {
            return 'payment_amount_unverified';
        }
        if ((float) $refunded !== 0.0 || ($payment['status_detail'] ?? null) === 'partially_refunded') {
            return 'payment_refunded';
        }
        if (Numbers::formatByCurrency($currency, (float) $amount) !== Numbers::formatByCurrency($currency, (float) $total)) {
            return (float) $amount < (float) $total ? 'partial_payment' : 'payment_amount_unverified';
        }
        return null;
    }

    /** @param mixed $value */
    private function approvalTime($value): ?float
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:?\d{2})$/D', $value)) {
            return null;
        }
        try {
            $date = new DateTimeImmutable($value);
        } catch (Exception $exception) {
            return null;
        }
        $errors = DateTimeImmutable::getLastErrors();
        return $errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)
            ? null : (float) $date->format('U.u');
    }

    private function paymentMethod(WC_Order $order): ?string
    {
        $method = $order->get_payment_method('edit');
        $prefix = 'woo-mercado-pago-';
        if (strpos($method, $prefix) === 0) {
            $method = self::METHODS[substr($method, strlen($prefix))] ?? 'other';
            if ($method === 'pix' && $this->metadata->getPaymentContract($order) === OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1) {
                return 'smart_pix';
            }
            return $method;
        }
        $legacy = $this->metadata->getUsedGatewayData($order);
        if (is_string($legacy) && preg_match('/^(?:WC_WooMercadoPago_|MercadoPago\\\\Woocommerce\\\\Gateways\\\\)([a-z]+)_?Gateway$/iD', $legacy, $matches)) {
            return self::METHODS[strtolower($matches[1])] ?? 'other';
        }
        return null;
    }

    /** @param array<string, mixed> $context */
    private function send(string $metric, string $value, string $reason, array $context, ?string $gap = null): void
    {
        $details = [
            'decision_origin'  => in_array($context['origin'], self::ORIGINS, true) ? $context['origin'] : 'other',
            'wc_status_before' => in_array($context['before'], self::STATUSES, true) ? $context['before'] : 'other',
            'wc_status_after'  => in_array($context['after'], self::STATUSES, true) ? $context['after'] : 'other',
            'environment'      => $this->store->isTestMode() ? 'homol' : 'prod',
        ];
        $custId = $this->seller->getCustIdFromAT();
        if ($custId !== null) {
            $details['cust_id'] = $custId;
        }
        $siteId = $this->seller->getConfiguredSiteId();
        if (Country::isValidSiteId($siteId)) {
            $details['site_id'] = $siteId;
        }
        if ($gap !== null) {
            $details['approval_gap_bucket'] = $gap;
        }
        $method = $context['method'];
        if (!in_array($method, self::METHODS, true) && $method !== 'smart_pix') {
            $method = 'other';
        }
        Datadog::getInstance()->sendEvent($metric, $value, $reason, $method, $details);
    }
}
