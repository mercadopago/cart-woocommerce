<?php

namespace MercadoPago\Woocommerce\Order;

use Exception;
use MercadoPago\Woocommerce\Api\Http\HttpGetInterface;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Exceptions\OrderStatusLockException;
use MercadoPago\Woocommerce\Exceptions\PixCompletionException;
use MercadoPago\Woocommerce\Exceptions\TransactionLockBusyException;
use MercadoPago\Woocommerce\Gateways\BasicGateway;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Gateways\PixGateway;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Helpers\Numbers;
use MercadoPago\Woocommerce\Helpers\PaymentMetadata;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use MercadoPago\Woocommerce\SuperToken\TransactionException;
use MercadoPago\Woocommerce\SuperToken\TransactionStateApplicator;
use WC_Order;
use WC_Order_Refund;

if (!defined('ABSPATH')) {
    exit;
}

class OrderStatus
{
    public const TRANSACTION_LOCK_CONTEXT = 'transaction_postpayment';

    private ?RefundReconciliationLock $transactionLock = null;

    public function setTransactionLock(RefundReconciliationLock $lock): void
    {
        $this->transactionLock = $lock;
    }

    public function canCompleteTransactionApproval(WC_Order $order): bool
    {
        return !$order->is_paid() && in_array($order->get_status(), ['pending', 'on-hold', 'failed'], true);
    }

    public function reconcileTransactionRefundStatus(WC_Order $order, WC_Order_Refund $refund): void
    {
        if ($order->has_status('refunded')) {
            return;
        }
        $refundId = $refund->get_id();
        // At this point the monetary balance is zero. Match WooCommerce's item-based partial rule, which reads
        // the requested line items (recorded at creation) rather than the rows it saved.
        $requestedLines = $refund->get_meta(\MercadoPago\Woocommerce\SuperToken\TransactionRefundContext::LINE_ITEMS_REQUESTED_META) === 'yes'
            || $refund->get_items(['line_item', 'fee', 'shipping']) !== [];
        $partiallyRefunded = $requestedLines
            && $order->has_free_item()
            && $order->get_remaining_refund_items() > 0;
        if (apply_filters('woocommerce_order_is_partially_refunded', $partiallyRefunded, $order->get_id(), $refundId)) {
            return;
        }
        $target = apply_filters('woocommerce_order_fully_refunded_status', 'refunded', $order->get_id(), $refundId);
        if ($target && !$order->has_status($target)) {
            $order->update_status($target);
        }
    }

    /** Applies validated domain facts; parsing and effect ownership remain with the caller. */
    public function applyTransactionState(WC_Order $order, string $state, bool $restoreApproval = false): void
    {
        if ($this->isOwnedBySmartPixOrders($order)) {
            throw new Exception('Incompatible transaction product.');
        }
        if ($state === 'confirmed') {
            if ($restoreApproval && !$order->is_paid()) {
                $target = apply_filters(
                    'woocommerce_payment_complete_order_status',
                    $order->needs_processing() ? 'processing' : 'completed',
                    $order->get_id(),
                    $order
                );
                $order->update_status($target);
                // WooCommerce can report success even when the status write did not persist.
                $this->freshOrderReader->refresh($order);
                if ($order->get_status() === 'on-hold') {
                    throw new TransactionException('effect_unresolved');
                }
            } elseif ($this->canCompleteTransactionApproval($order)) {
                $order->add_order_note('Mercado Pago: ' . $this->translations['payment_approved']);
                $order->add_order_note('Mercado Pago: ' . $this->translations['payment_approved'], 1);
                $order->payment_complete();
            }
            return;
        }
        $targets = ['declined' => ['rejected', 'rejected'], 'canceled' => ['cancelled', 'cancelled'],
            'expired' => ['cancelled', 'cancelled'], 'under_review' => ['inprocess', 'in_process'],
            'disputed' => ['inmediation', 'in_mediation'], 'charged_back' => ['chargedback', 'charged_back']];
        if (!isset($targets[$state])) {
            return;
        }
        if ($order->is_paid() && !in_array($state, ['disputed', 'charged_back'], true)) {
            return;
        }
        [$status, $message] = $targets[$state];
        $target = self::mapMpStatusToWoocommerceStatus($status);
        if ($order->get_status() !== $target) {
            $order->update_status($target, 'Mercado Pago: ' . $this->translations[$message]);
        }
    }

    private array $translations;

    private array $commonMessages;

    private OrderMetadata $orderMetadata;

    private ApprovedPaymentsTracker $approvedPayments;

    private Seller $seller;

    private HttpGetInterface $requester;

    private Logs $logs;

    private PixOrderStatusLock $pixLock;

    private FreshOrderReader $freshOrderReader;

    private ?OrderCancellationTelemetry $cancellationTelemetry;

    private const PIX_APPROVED_META = 'pix_payment_approved';
    /** Set when a Pix order entered in_mediation, so a later approval only releases holds that came from it. */
    public const PIX_MEDIATION_META = '_mp_pix_in_mediation';

    /** Orders being processed by this PHP process (re-entrancy guard, independent of the database lock). */
    private static array $statusInFlight = [];

    private const PAYMENTS_ENDPOINT = '/v1/payments/';
    private const NOTIFICATION_ENDPOINT = '/v1/asgard/notification/';
    private const REFUND_METRIC_ERROR_MP = 'mp_refund_error';

    /**
     * Order constructor
     */
    public function __construct(
        StoreTranslations $storeTranslations,
        OrderMetadata $orderMetadata,
        Seller $seller,
        Requester $requester,
        Logs $logs,
        ?PixOrderStatusLock $pixLock = null,
        ?FreshOrderReader $freshOrderReader = null,
        ?ApprovedPaymentsTracker $approvedPayments = null,
        ?OrderCancellationTelemetry $cancellationTelemetry = null
    ) {
        $this->pixLock          = $pixLock ?? new PixOrderStatusLock();
        $this->freshOrderReader = $freshOrderReader ?? new FreshOrderReader();
        $this->translations   = $storeTranslations->orderStatus;
        $this->commonMessages = $storeTranslations->commonMessages;
        $this->orderMetadata  = $orderMetadata;
        $this->approvedPayments = $approvedPayments ?? new ApprovedPaymentsTracker($orderMetadata);
        $this->cancellationTelemetry = $cancellationTelemetry;
        $this->seller         = $seller;
        $this->requester      = $requester;
        $this->logs           = $logs;
    }

    /** Share provider GETs across notification, fallback and metadata checks for one sync. */
    public function forOrderSync(): self
    {
        $reader = clone $this;
        $reader->requester = new OrderSyncReads($this->requester);
        return $reader;
    }

    /**
     * Set order status from/to
     *
     * @param WC_Order $order
     * @param string $fromStatus
     * @param string $toStatus
     *
     * @return void
     */
    public function setOrderStatus(WC_Order $order, string $fromStatus, string $toStatus): void
    {
        if ($order->get_status() === $fromStatus) {
            $order->set_status($toStatus);
            $order->save();
        }
    }

    /**
     * Get order status message
     *
     * @param string $statusDetail
     *
     * @return string
     */
    public function getOrderStatusMessage(string $statusDetail): string
    {
        if (isset($this->commonMessages['cho_' . $statusDetail])) {
            return $this->commonMessages['cho_' . $statusDetail];
        }
        return $this->commonMessages['cho_default'];
    }

    /**
     * Smart Pix Orders effects are owned by the Smart Pix state applicator and its
     * ownership protocol; legacy status and notification flows must never apply them.
     *
     * @param WC_Order $order
     *
     * @return bool
     */
    public function isOwnedBySmartPixOrders(WC_Order $order): bool
    {
        return $this->orderMetadata->getPaymentContract($order) === OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1;
    }

    /**
     * Lists a Payments payment approved on an order owned by Smart Pix for the multiple approved payments
     * metric, whatever the Smart Pix state: it is counted once the Smart Pix approval is confirmed too
     * (see recordConfirmedSmartPixApproval()). The order is never changed: the legacy flow stays skipped.
     *
     * @param mixed $data Payment, merchant order or Core notification payload already fetched.
     */
    public function recordApprovedPaymentsOnSmartPixOrder(WC_Order $order, $data): void
    {
        $this->approvedPayments->record($order, $data);
        if (is_array($data)) {
            $this->observeCancellationPayment($order, $data);
        }
    }

    /**
     * SmartPixStateApplicator callback for a validated approved attempt, applied now or already applied (for
     * example when the merchant had marked the order as paid). Lists the Smart Pix approval for the multiple
     * approved payments metric; never a local status alone, and never changes the order.
     */
    public function recordConfirmedSmartPixApproval(int $orderId): void
    {
        $order = $orderId > 0 && function_exists('wc_get_order') ? wc_get_order($orderId) : null;
        if (!$order instanceof WC_Order || !$this->isOwnedBySmartPixOrders($order)) {
            return;
        }

        $this->approvedPayments->recordSmartPixApproval($order);
    }

    /** Record authenticated Payments approvals for observability without applying native order effects. */
    public function recordPaymentsApprovals(WC_Order $order, array $data): void
    {
        $this->approvedPayments->record($order, $data);
    }

    /** Authenticated Orders facts only; recording does not claim native financial effects. */
    public function recordTransactionApproval(WC_Order $order, \MercadoPago\Woocommerce\SuperToken\TransactionResult $transaction): void
    {
        $this->approvedPayments->recordTransactionApproval($order, $transaction);
    }

    /**
     * Process order status
     *
     * @param string $processedStatus
     * @param array $data
     * @param WC_Order $order
     * @param string $usedGateway
     *
     * @return bool true when the status was applied; false when it was not applied
     * @throws Exception
     */
    public function processStatus(
        string $processedStatus,
        array $data,
        WC_Order $order,
        string $usedGateway,
        ?string $notificationOrigin = null
    ): bool {
        // A Fast Payments gateway can be paid through Orders after this order was loaded: every status that
        // completes, unpays, holds or charges back the order re-reads it under the shared lock first.
        if (
            $this->transactionLock === null || (
            !TransactionResolver::hasOrdersContext($order)
            && !(in_array($processedStatus, ['approved', 'cancelled', 'rejected', 'in_process', 'pending', 'in_mediation', 'charged_back'], true)
                && in_array($order->get_payment_method(), [CustomGateway::ID, BasicGateway::ID], true))
            )
        ) {
            return $this->processLegacyStatus($processedStatus, $data, $order, $usedGateway, $notificationOrigin);
        }
        $lease = $this->transactionLock->acquire($order->get_id(), self::TRANSACTION_LOCK_CONTEXT);
        if ($lease === null) {
            throw new TransactionLockBusyException();
        }
        try {
            $fresh = wc_get_order($order->get_id());
            if (!$fresh instanceof WC_Order || $fresh === $order) {
                throw new Exception('Transaction effects require a fresh order.');
            }
            $fresh->read_meta_data(true);
            if ($fresh->get_meta(\MercadoPago\Woocommerce\SuperToken\TransactionStateApplicator::PAID_REFERENCE) !== '') {
                $this->recordPaymentsApprovals($fresh, $data);
                if ($notificationOrigin !== null) {
                    $this->observeCancellationPayment($fresh, $data);
                }
                return false; // This legacy observation cannot apply effects to an Orders-owned payment.
            }
            // Another payment that failed cannot close an order that waits for an accepted charge.
            $preserveActiveOrder = ($processedStatus === 'cancelled' && TransactionReferences::pendingReads($fresh) !== [])
                || ($processedStatus === 'rejected' && TransactionReferences::acceptedCharges($fresh) !== []);
            if ($processedStatus === 'cancelled') {
                foreach ((new TransactionAttemptRepository())->all($fresh) as $attempt) {
                    if (
                        $attempt['order_reference'] !== null
                        && in_array($attempt['state'], ['processing', 'under_review', 'requires_action', 'unknown', 'confirmed'], true)
                    ) {
                        $preserveActiveOrder = true;
                        break;
                    }
                }
            }
            return $this->processLegacyStatus($processedStatus, $data, $fresh, $usedGateway, $notificationOrigin, $preserveActiveOrder);
        } finally {
            $this->transactionLock->release($lease);
        }
    }

    private function processLegacyStatus(
        string $processedStatus,
        array $data,
        WC_Order $order,
        string $usedGateway,
        ?string $notificationOrigin,
        bool $preserveActiveOrder = false
    ): bool {
        if ($this->isOwnedBySmartPixOrders($order)) {
            $this->logs->file->info('Legacy status flow skipped for a Smart Pix Orders contract', __CLASS__);
            return false;
        }

        $telemetry = $this->cancellationTelemetry;
        $evaluation = $telemetry !== null && $notificationOrigin !== null && $processedStatus === 'cancelled'
            ? $telemetry->begin($order, $notificationOrigin)
            : null;
        try {
            if ($preserveActiveOrder) {
                if ($telemetry !== null) {
                    $telemetry->markNotificationDecision($order, false);
                }
                $applied = false;
            } else {
                $applied = $this->isPixOrder($order)
                    ? $this->processPixStatus($processedStatus, $data, $order, $usedGateway)
                    : $this->processConventionalStatus($processedStatus, $data, $order, $usedGateway);
            }

            // A merchant order below its total can remain pending with an approved payment.
            $this->approvedPayments->record($order, $data);
            return $applied;
        } finally {
            if ($telemetry !== null && $evaluation !== null) {
                $telemetry->finish($evaluation, $evaluation->notificationAllowed);
            }
            if ($notificationOrigin !== null) {
                $this->observeCancellationPayment($order, $data);
            }
        }
    }

    /** A synchronous WooCommerce hook can re-enter the status flow before the outer write finishes. */
    public function isProcessingStatusInCurrentRequest(int $orderId): bool
    {
        return isset(self::$statusInFlight[$orderId]) || $this->pixLock->isHeld($orderId);
    }

    private function processConventionalStatus(string $status, array $data, WC_Order $order, string $gateway): bool
    {
        if ($status !== 'approved') {
            return $this->dispatchStatus($status, $data, $order, $gateway, false);
        }
        $orderId = (int) $order->get_id();
        if ($this->isProcessingStatusInCurrentRequest($orderId)) {
            return false;
        }
        self::$statusInFlight[$orderId] = true;
        $lock = null;
        try {
            if ($this->isStatusLockEnabled()) {
                $lock = $this->pixLock->acquire($orderId);
            }
            $this->freshOrderReader->refresh($order);
            if ($lock !== null) {
                $this->pixLock->assertOwned($lock);
            }
            if ($this->isOwnedBySmartPixOrders($order)) {
                return false;
            }
            return $this->dispatchStatus($status, $data, $order, $gateway, false);
        } finally {
            unset(self::$statusInFlight[$orderId]);
            if ($lock !== null) {
                $this->pixLock->release($lock);
            }
        }
    }

    /** @param array<string, mixed> $payment Already observed by the notification. */
    public function observeCancellationPayment(WC_Order $order, array $payment): void
    {
        if ($this->cancellationTelemetry !== null) {
            $this->cancellationTelemetry->observePayments($order, $payment);
        }
    }

    /**
     * Pix orders can be updated concurrently by the polling AJAX, webhooks, IPN, admin sync and the
     * pre-cancel reconciliation. Serialize them per order and decide on the persisted state, never on
     * a copy loaded before the lock (or before the Mercado Pago HTTP call).
     *
     * @throws OrderStatusLockException when the lock is busy, unavailable or lost.
     * @throws PixCompletionException when the completion could not be confirmed as persisted.
     */
    private function processPixStatus(string $processedStatus, array $data, WC_Order $order, string $usedGateway): bool
    {
        $orderId = (int) $order->get_id();
        $startedAt = microtime(true);

        // Same process, same order: a hook fired by the flow that owns the order (e.g. a third-party
        // callback of woocommerce_pre_payment_complete / payment_complete()) called back into processStatus().
        // The outer call is already handling it; throwing would abort that call from the inside and queue a
        // retry, and recursing would run the completion again before anything is saved. The in-memory map
        // does not depend on the database lock, so it also protects the mode where the lock is disabled.
        if ($this->isProcessingStatusInCurrentRequest($orderId)) {
            // Reported as not applied: this call changed nothing.
            $this->logs->file->warning(
                'pix_status_reentrant_call_skipped',
                __CLASS__,
                ['order_id' => $orderId, 'status' => $processedStatus]
            );

            return false;
        }

        self::$statusInFlight[$orderId] = true;

        try {
            return $this->processPixStatusGuarded($processedStatus, $data, $order, $usedGateway, $orderId, $startedAt);
        } finally {
            unset(self::$statusInFlight[$orderId]);
        }
    }

    /**
     * @throws OrderStatusLockException
     * @throws PixCompletionException
     */
    private function processPixStatusGuarded(
        string $processedStatus,
        array $data,
        WC_Order $order,
        string $usedGateway,
        int $orderId,
        float $startedAt
    ): bool {
        if (!$this->isStatusLockEnabled()) {
            return $this->processPixStatusWithoutLock($processedStatus, $data, $order, $usedGateway, $startedAt);
        }

        try {
            $lock = $this->pixLock->acquire($orderId);
        } catch (OrderStatusLockException $exception) {
            // busy is the normal contention signal; unavailable/lost mean the database cannot provide the
            // lock at all (monitor them: every Pix channel fails closed while that lasts).
            $level = $exception->getReason() === OrderStatusLockException::REASON_BUSY ? 'warning' : 'error';
            $this->logs->file->$level(
                'pix_status_lock_' . $exception->getReason(),
                __CLASS__,
                ['order_id' => $orderId, 'status' => $processedStatus]
            );
            throw $exception;
        }

        try {
            $this->pixLock->assertOwned($lock);
            $this->freshOrderReader->refresh($order);

            // The re-read runs queries that can make wpdb reconnect, and a reconnection drops the
            // GET_LOCK of the previous connection: prove ownership again before any effect runs.
            $this->pixLock->assertOwned($lock);

            $result = $this->dispatchStatus($processedStatus, $data, $order, $usedGateway, true);

            $this->pixLock->assertOwned($lock);

            return $result;
        } catch (OrderStatusLockException $exception) {
            $this->logs->file->error(
                'pix_status_lock_' . $exception->getReason(),
                __CLASS__,
                ['order_id' => $orderId, 'status' => $processedStatus]
            );
            throw $exception;
        } finally {
            if (!$this->pixLock->release($lock)) {
                $this->logs->file->error('pix_status_lock_release_failed', __CLASS__, ['order_id' => $orderId]);
            }
            $this->logs->file->info(
                'Pix order status processed',
                __CLASS__,
                ['order_id' => $orderId, 'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000)]
            );
        }
    }

    /**
     * Escape hatch for databases where named locks do not work (read-replica drop-ins, engines without
     * GET_LOCK): `add_filter('woocommerce_mercadopago_pix_status_lock_enabled', '__return_false')`.
     * The order is still re-read and the persisted checkpoint still decides, but concurrent requests are
     * no longer serialized, so duplicate completion is possible again under heavy concurrency.
     */
    private function isStatusLockEnabled(): bool
    {
        return (bool) apply_filters('woocommerce_mercadopago_pix_status_lock_enabled', true);
    }

    private function processPixStatusWithoutLock(
        string $processedStatus,
        array $data,
        WC_Order $order,
        string $usedGateway,
        float $startedAt
    ): bool {
        $orderId = (int) $order->get_id();
        $this->logs->file->warning('pix_status_lock_disabled', __CLASS__, ['order_id' => $orderId]);

        try {
            $this->freshOrderReader->refresh($order);

            return $this->dispatchStatus($processedStatus, $data, $order, $usedGateway, true);
        } finally {
            $this->logs->file->info(
                'Pix order status processed',
                __CLASS__,
                ['order_id' => $orderId, 'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000)]
            );
        }
    }

    private function isPixOrder(WC_Order $order): bool
    {
        return $order->get_payment_method() === PixGateway::ID;
    }

    private function dispatchStatus(
        string $processedStatus,
        array $data,
        WC_Order $order,
        string $usedGateway,
        bool $isPix
    ): bool {
        switch ($processedStatus) {
            case 'approved':
                $this->approvedFlow($data, $order, $isPix);
                break;
            case 'pending':
                $this->pendingFlow($data, $order, $usedGateway);
                break;
            case 'in_process':
                $this->inProcessFlow($data, $order);
                break;
            case 'rejected':
                $this->rejectedFlow($data, $order);
                break;
            case 'refunded':
                // Propagate whether the refund was actually applied. A wc_create_refund failure
                // returns false so the caller (CoreNotification) does not emit mp_refund_success
                // for a refund that never happened.
                return $this->refundedFlow($data, $order);
            case 'cancelled':
                $this->cancelledFlow($data, $order);
                break;
            case 'in_mediation':
                $this->inMediationFlow($order, $isPix);
                break;
            case 'charged_back':
                $this->chargedBackFlow($order);
                break;
            default:
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The notification handler records the unexpected status as diagnostic text.
                throw new Exception('Process Status - Invalid Status: ' . $processedStatus);
        }

        return true;
    }

    /**
     * Notes only. Called once by the Smart Pix applicator after a verified owned transition.
     */
    public function addSmartPixStatusNotes(WC_Order $order, string $status): void
    {
        $keys = ['approved' => 'payment_approved', 'failed' => 'rejected', 'cancelled' => 'cancelled'];
        if (!$this->isOwnedBySmartPixOrders($order) || !isset($keys[$status])) {
            throw new \InvalidArgumentException('Invalid Smart Pix note context.');
        }
        $message = 'Mercado Pago: ' . $this->translations[$keys[$status]];
        $order->add_order_note($message);
        if ($status === 'approved') {
            $order->add_order_note($message, 1);
        }
    }

    /** Creation-only buyer guidance; linked attempts cannot create another payment or note. */
    public function addSmartPixPendingNote(WC_Order $order): void
    {
        if (
            !$this->isOwnedBySmartPixOrders($order) || $order->get_status('edit') !== 'pending'
            || $order->get_meta('_mp_smart_pix_pending_note', true) !== ''
        ) {
            return;
        }
        $id = $order->add_order_note(
            __('Pix via Open Finance: awaiting payment confirmation. Follow the payment status on the order page.', 'woocommerce-mercadopago'),
            1
        );
        if ($id > 0) {
            $order->update_meta_data('_mp_smart_pix_pending_note', (string) $id);
            $order->save_meta_data();
        }
    }

    /** @param array $data */
    private function approvedFlow(array $data, WC_Order $order, bool $isPix = false): void
    {
        if (isset($data['status_detail']) && $data['status_detail'] === 'partially_refunded') {
            return;
        }

        if ($isPix && $this->pixCompletionAlreadyApplied($order)) {
            return;
        }

        $status = $order->get_status();

        if ($status === 'pending' || $status === 'on-hold' || $status === 'failed') {
            $order->add_order_note('Mercado Pago: ' . $this->translations['payment_approved']);
            $order->add_order_note('Mercado Pago: ' . $this->translations['payment_approved'], 1);

            $payment_completed_status = apply_filters(
                'woocommerce_payment_complete_order_status',
                $order->needs_processing() ? 'processing' : 'completed',
                $order->get_id(),
                $order
            );

            if ($order->get_status() !== 'completed') {
                $order->payment_complete();
                if ($payment_completed_status !== 'completed') {
                    $order->update_status(self::mapMpStatusToWoocommerceStatus('approved'));
                }
            }

            if ($isPix) {
                $this->confirmPixCompletion($order);
            }
        }
    }

    /**
     * Paid status is proof; a payment date alone is not, because a merchant can mark an order paid and
     * revert it by hand (pending/failed with a leftover date). Other statuses (on-hold from a mediation,
     * refunded, cancelled) keep the payment date as the evidence of an earlier completion.
     */
    private function isPixOrderPaid(WC_Order $order): bool
    {
        $status = $order->get_status();

        if (in_array($status, ['processing', 'completed'], true)) {
            return true;
        }
        if (in_array($status, ['pending', 'failed'], true)) {
            if ($order->get_date_paid('edit') !== null) {
                $this->logs->file->warning(
                    'pix_payment_date_without_paid_status',
                    __CLASS__,
                    ['order_id' => $order->get_id(), 'status' => $status]
                );
            }

            return false;
        }

        return $order->get_date_paid('edit') !== null;
    }

    /**
     * Hooked to woocommerce_order_status_changed: a Pix order that leaves on-hold, by any path, is no longer
     * held by a mediation, so the in_mediation marker must not outlive that hold (a later manual hold would
     * otherwise be released by an approval).
     *
     * @param int|string $orderId
     * @param string $from
     * @param string $to
     * @param WC_Order|null $order
     */
    public function clearPixMediationMarker($orderId, $from, $to, $order = null): void
    {
        if ($from !== 'on-hold' || $to === 'on-hold' || !$order instanceof WC_Order) {
            return;
        }

        if ((string) $order->get_meta(self::PIX_MEDIATION_META) !== '1') {
            return;
        }

        $this->clearPersistedMediationMarker($order, self::PIX_MEDIATION_META, 'pix_mediation_marker_kept');
    }

    public function clearFastPaymentsMediationMarker($orderId, $from, $to, $order = null): void
    {
        if ($from !== 'on-hold' || $to === 'on-hold' || !$order instanceof WC_Order
            || $order->get_meta(TransactionStateApplicator::MEDIATION_REFERENCE) === '') {
            return;
        }

        $this->clearPersistedMediationMarker($order, TransactionStateApplicator::MEDIATION_REFERENCE, 'fast_payments_mediation_marker_kept');
    }

    private function clearPersistedMediationMarker(WC_Order $order, string $marker, string $failure): void
    {
        // WooCommerce emits this hook even when the status write failed (wp_update_post() returning 0), so
        // confirm what is actually persisted before dropping the marker. The check is "no longer on-hold", not
        // "equal to $to": another callback may already have moved the order on (processing -> completed) before
        // this hook finished, and the persisted status then differs from $to although the hold really ended.
        $persisted = $this->loadPersistedOrder((int) $order->get_id());
        if ($persisted === null || $persisted->get_status() === 'on-hold') {
            $this->logs->file->warning($failure, __CLASS__, ['order_id' => $order->get_id()]);
            return;
        }

        $order->delete_meta_data($marker);
        $order->save_meta_data();
    }

    /**
     * A separate copy of the order read from the database, so the caller's object is left untouched.
     */
    protected function loadPersistedOrder(int $orderId): ?WC_Order
    {
        if ($orderId <= 0) {
            return null;
        }

        // wc_get_order() builds a new object each time; refresh() drops the caches and re-reads it.
        $copy = wc_get_order($orderId);
        if (!$copy instanceof WC_Order) {
            return null;
        }

        $this->freshOrderReader->refresh($copy);

        return $copy;
    }

    /**
     * Persisted evidence that the Pix payment was already completed: checkpoint flag,
     * a paid status or a payment date. Must run under the Pix lock, after a fresh read.
     * A paid order without the flag only gets the flag repaired, without re-firing hooks.
     */
    private function pixCompletionAlreadyApplied(WC_Order $order): bool
    {
        $flag = (bool) $order->get_meta(self::PIX_APPROVED_META);
        $paid = $this->isPixOrderPaid($order);

        if (!$flag && !$paid) {
            return false;
        }

        if ($flag && !$paid) {
            // Orders written by versions that stored the flag even when the completion failed: the flag
            // alone is not proof of payment. Nothing persisted says the order was paid, so complete it
            // now (confirmPixCompletion() verifies it and rewrites the flag) instead of answering success.
            $this->logs->file->warning(
                'pix_completion_checkpoint_without_payment',
                __CLASS__,
                ['order_id' => $order->get_id(), 'status' => $order->get_status()]
            );

            return false;
        }

        if (!$flag) {
            $order->update_meta_data(self::PIX_APPROVED_META, '1');
            $order->save();
        }

        // A paid order held by a mediation (in_mediation -> on-hold) keeps its payment date. A later
        // approval resolves that hold: restore the paid status, but never run payment_complete() again.
        // Only holds that came from in_mediation (marker set by inMediationFlow) are released: an order
        // the merchant put on hold by hand also has a payment date and must stay as the merchant left it.
        if ($order->get_status() === 'on-hold' && $paid && (string) $order->get_meta(self::PIX_MEDIATION_META) === '1') {
            // The marker is cleared by clearPixMediationMarker() once WooCommerce reports the transition out
            // of on-hold, i.e. after the new status was persisted: if the write fails the marker survives
            // and the next approval can retry the release.
            // Same paid status the approval flow would use, so a store that remaps it with the
            // woocommerce_payment_complete_order_status filter gets its configured status here too.
            $releasedStatus = apply_filters(
                'woocommerce_payment_complete_order_status',
                $order->needs_processing() ? 'processing' : 'completed',
                $order->get_id(),
                $order
            );
            $order->update_status(
                $releasedStatus,
                'Mercado Pago: ' . $this->translations['payment_approved']
            );

            $this->freshOrderReader->refresh($order);
            if ($order->get_status() === 'on-hold') {
                $this->logs->file->error('pix_mediation_release_failed', __CLASS__, ['order_id' => $order->get_id()]);
                throw new PixCompletionException('Pix mediation hold release failed');
            }

            $this->logs->file->info('pix_completion_hold_released', __CLASS__, ['order_id' => $order->get_id()]);

            return true;
        }

        $this->logs->file->info('pix_completion_already_applied', __CLASS__, ['order_id' => $order->get_id()]);

        return true;
    }

    /**
     * payment_complete() returns a bool and may swallow exceptions: only trust the persisted state.
     *
     * @throws PixCompletionException when the order is still unpaid after the completion attempt.
     */
    private function confirmPixCompletion(WC_Order $order): void
    {
        $this->freshOrderReader->refresh($order);

        $paid = $this->isPixOrderPaid($order);

        if (!$paid) {
            $this->logs->file->error('pix_completion_failed', __CLASS__, ['order_id' => $order->get_id()]);
            throw new PixCompletionException('Pix payment completion failed');
        }

        try {
            $order->update_meta_data(self::PIX_APPROVED_META, '1');
            $order->save();
        } catch (\Throwable $exception) {
            // Paid but checkpoint not stored: a retry sees the paid state and only repairs the flag.
            $this->logs->file->error('pix_completion_partial_failure', __CLASS__, ['order_id' => $order->get_id()]);
            throw new PixCompletionException('Pix payment completion checkpoint failed');
        }
    }

    /**
     * Rule of pending
     *
     * @param array $data
     * @param WC_Order $order
     * @param string $usedGateway
     *
     * @return void
     */
    private function pendingFlow(array $data, WC_Order $order, string $usedGateway): void
    {
        if ($this->canUpdateOrderStatus($order)) {
            $order->update_status(self::mapMpStatusToWoocommerceStatus('pending'));

            switch ($usedGateway) {
                case 'MercadoPago\Woocommerce\Gateways\PixGateway':
                    $notes = $order->get_customer_order_notes();

                    if (count($notes) > 1) {
                        break;
                    }

                    $order->add_order_note('Mercado Pago: ' . $this->translations['pending_pix']);
                    $order->add_order_note('Mercado Pago: ' . $this->translations['pending_pix'], 1);
                    break;

                case 'MercadoPago\Woocommerce\Gateways\TicketGateway':
                    $notes = $order->get_customer_order_notes();

                    if (count($notes) > 1) {
                        break;
                    }

                    $order->add_order_note('Mercado Pago: ' . $this->translations['pending_ticket']);
                    $order->add_order_note('Mercado Pago: ' . $this->translations['pending_ticket'], 1);
                    break;

                default:
                    $order->add_order_note('Mercado Pago: ' . $this->translations['pending']);
                    break;
            }
        } else {
            $this->validateOrderNoteType($data, $order, 'pending');
        }
    }

    /**
     * Rule of In Process
     *
     * @param array $data
     * @param WC_Order $order
     *
     * @return void
     */
    private function inProcessFlow(array $data, WC_Order $order): void
    {
        if ($this->canUpdateOrderStatus($order)) {
            $order->update_status(
                self::mapMpStatusToWoocommerceStatus('inprocess'),
                'Mercado Pago: ' . $this->translations['in_process']
            );
        } else {
            $this->validateOrderNoteType($data, $order, 'in_process');
        }
    }

    /**
     * Rule of Rejected
     *
     * @param array $data
     * @param WC_Order $order
     *
     * @return void
     */
    private function rejectedFlow(array $data, WC_Order $order): void
    {
        if ($this->canUpdateOrderStatus($order)) {
            $order->update_status(
                self::mapMpStatusToWoocommerceStatus('rejected'),
                'Mercado Pago: ' . $this->translations['rejected']
            );
        } else {
            $this->validateOrderNoteType($data, $order, 'rejected');
        }
    }

    /**
     * Rule of Refunded
     *
     * @param array $data
     * @param WC_Order $order
     *
     * @return bool
     * @throws Exception
     */
    private function refundedFlow(array $data, WC_Order $order): bool
    {
        if (!$this->isNotification($data)) {
            return true;
        }

        try {
            $paymentsData = $this->verifiedPayments($order, false, [], true, true);
            if (!$paymentsData) {
                throw new \DomainException('Missing payment evidence for refund');
            }
            $refundStatus = $this->getRefundedStatusDetail($paymentsData);

            if ($refundStatus['description'] === 'partially_refunded') {
                // Value-based dedup barrier (primary path for Super Token):
                // compares totalRefundedMP vs totalRefundedWC. If MP total <= WC total the
                // refund was already registered locally (e.g. via the panel), so the
                // notification is skipped without creating a duplicate WC refund object.
                // For non-Super-Token orders the refund_id barrier in CoreNotification normally
                // catches duplicates first; this barrier serves as the safety net and the sole
                // dedup mechanism for Super Token (where the endpoint returns no refund_id).
                //
                // Metadata is handled separately from the WC refund object:
                // Webhook writes its absolute snapshot, while Core handles its
                // payment details and queues a guarded repair when appropriate.
                if ($this->refundAlreadyProcessed($order, $paymentsData)) {
                    $this->logs->file->info('Mercado Pago: Refund already processed, skipping...', __CLASS__);
                    return true;
                }

                $refundAmount = 0;
                $refundRatio = (float) ($order->get_meta(OrderMetadata::CURRENCY_RATIO) ?: 1);

                if (isset($data['current_refund']['id'])) {
                    $refundId = $data['current_refund']['id'];

                    // Refund-id dedup: if this refund_id was already applied (e.g. it
                    // originated from the panel and was persisted at refund time), skip it —
                    // do not create a duplicate refund nor an order note.
                    // Webhook already wrote its payment snapshot before this path.
                    // Core handles an applied ID earlier and queues a guarded
                    // metadata repair without reaching this branch.
                    if ($this->isRefundIdApplied($order, (string) $refundId)) {
                        $this->logs->file->info('Mercado Pago: Refund already applied, skipping...', __CLASS__);
                        return true;
                    }

                    $refund = array_filter($data['refunds_notifying'], function ($item) use ($refundId) {
                        return isset($item['id']) && $item['id'] == $refundId;
                    });
                    $refund = reset($refund);
                    if ($refund === false) {
                        throw new Exception('Refund not found for the given refund ID: ' . $refundId);
                    }
                    foreach ($paymentsData as $payment) {
                        foreach ((array) ($payment['refunds'] ?? []) as $paymentRefund) {
                            if ((string) (((array) $paymentRefund)['id'] ?? '') === (string) $refundId) {
                                $refundRatio = (float) ($payment['_mp_attempt_ratio'] ?? $refundRatio);
                                break 2;
                            }
                        }
                    }
                    $refundAmount = floatval($refund['amount'] / $refundRatio);
                } else {
                    $refundAmount = $this->getUnprocessedRefundAmount($order, $paymentsData);
                    if ($refundAmount <= 0) {
                        $this->logs->file->info('Mercado Pago: No unprocessed refund amount found, skipping...', __CLASS__);
                        return true;
                    }
                }

                $wcRefund = wc_create_refund(array(
                    'amount'   => $refundAmount,
                    'reason'   => $this->translations['refunded'],
                    'order_id' => $order->get_id(),
                ));

                // If wc_create_refund returns a WP_Error, do NOT add an order note claiming the
                // refund happened, and do NOT persist the id — the next notification must be able
                // to retry the refund creation. Emit observability and signal the failure to the
                // caller so a refund that was never created is not reported as mp_refund_success;
                // the value-based barrier reconciles the retry.
                if (is_wp_error($wcRefund)) {
                    $this->logs->file->error(
                        'Mercado Pago: wc_create_refund failed: ' . $wcRefund->get_error_message(),
                        __CLASS__,
                        ['order_id' => $order->get_id()]
                    );
                    Datadog::getInstance()->sendEvent(
                        self::REFUND_METRIC_ERROR_MP,
                        'wc_create_refund_failed',
                        $wcRefund->get_error_message(),
                        $this->orderMetadata->getCheckoutType($order)
                    );
                    return false;
                }

                // addAppliedRefundId never throws (it logs and swallows persistence errors), so a
                // failure to store the marker cannot be swallowed by the outer catch and leave the
                // flow half-done; the value-based barrier above still dedups the retry.
                $order->add_order_note('Mercado Pago: ' . $this->translations['partial_refunded'] . Numbers::format($refundAmount));

                if (isset($data['current_refund']['id'])) {
                    $this->orderMetadata->addAppliedRefundId($order, (string) $data['current_refund']['id']);
                }

                return true;
            }
        } catch (Exception $e) {
            $this->logs->file->error('Mercado Pago: Error processing refund validation: ' . $e->getMessage(), __CLASS__);
            return false;
        }

        $order->update_status(
            self::mapMpStatusToWoocommerceStatus('refunded'),
            'Mercado Pago: ' . $this->translations['refunded']
        );

        return true;
    }

    /**
     * Rule of Cancelled
     *
     * @param array $data
     * @param WC_Order $order
     *
     * @return void
     */
    private function cancelledFlow(array $data, WC_Order $order): void
    {
        $allowed = $this->canUpdateOrderStatus($order);
        if ($this->cancellationTelemetry !== null) {
            $this->cancellationTelemetry->markNotificationDecision($order, $allowed);
        }
        if ($allowed) {
            $order->update_status(
                self::mapMpStatusToWoocommerceStatus('cancelled'),
                'Mercado Pago: ' . $this->translations['cancelled']
            );
        } else {
            $this->validateOrderNoteType($data, $order, 'cancelled');
        }
    }

    /**
     * Rule of In mediation
     *
     * @param WC_Order $order
     *
     * @return void
     */
    private function inMediationFlow(WC_Order $order, bool $isPix = false): void
    {
        if ($isPix) {
            // update_status() below saves the order together with this marker.
            $order->update_meta_data(self::PIX_MEDIATION_META, '1');
        }

        $order->update_status(self::mapMpStatusToWoocommerceStatus('inmediation'));
        $order->add_order_note('Mercado Pago: ' . $this->translations['in_mediation']);
    }

    /**
     * Rule of Charged back
     *
     * @param WC_Order $order
     *
     * @return void
     */
    private function chargedBackFlow(WC_Order $order): void
    {
        $order->update_status(self::mapMpStatusToWoocommerceStatus('chargedback'));
        $order->add_order_note('Mercado Pago: ' . $this->translations['charged_back']);
    }

    /**
     * Mercado Pago status
     *
     * @param string $mpStatus
     *
     * @return string
     */
    public static function mapMpStatusToWoocommerceStatus(string $mpStatus): string
    {
        $statusMap = array(
            'pending'     => 'pending',
            'approved'    => 'processing',
            'inprocess'   => 'on_hold',
            'inmediation' => 'on_hold',
            'rejected'    => 'failed',
            'cancelled'   => 'cancelled',
            'refunded'    => 'refunded',
            'chargedback' => 'refunded',
        );

        $status = $statusMap[$mpStatus];

        return str_replace('_', '-', $status);
    }

    /**
     * Can update order status?
     *
     * @param WC_Order $order
     *
     * @return bool
     */
    protected function canUpdateOrderStatus(WC_Order $order): bool
    {
        return $order->get_status() !== 'completed' &&
            $order->get_status() !== 'processing';
    }

    /**
     * Validate Order Note by Type
     *
     * @param array $data
     * @param WC_Order $order
     * @param string $status
     *
     * @return void
     */
    protected function validateOrderNoteType(array $data, WC_Order $order, string $status): void
    {
        $paymentId = $data['id'];

        if (isset($data['ipn_type']) && $data['ipn_type'] === 'merchant_order') {
            $payments = array();

            foreach ($data['payments'] as $payment) {
                $payments[] = $payment['id'];
            }

            $paymentId = implode(',', $payments);
        }

        $order->add_order_note("Mercado Pago: {$this->translations['validate_order_1']} $paymentId {$this->translations['validate_order_2']} $status");
    }

    /**
     * Check if the data is a notification
     *
     * @param array $data
     *
     * @return bool
     */
    private function isNotification(array $data): bool
    {
        return isset($data['notification_id']);
    }

    /**
     * Get the status detail of the refunded payments for consolidated status
     *
     * @param array $paymentsData
     *
     * @return array
     */
    public function getRefundedStatusDetail(array $paymentsData, bool $includeDisplayedRefundHistory = false): array
    {
        foreach ($paymentsData as $payment) {
            if (
                in_array('approved', [$payment['status'], $payment['status_detail']], true)
                || ($includeDisplayedRefundHistory && $payment['status_detail'] === 'partially_refunded')
            ) {
                return [
                    'title' => 'approved',
                    'description' => 'partially_refunded',
                ];
            }
        }

        return [
            'title' => 'refunded',
            'description' => 'refunded',
        ];
    }

    /**
     * Whether the given refund_id was already applied to this order (persisted in
     * _mp_applied_refund_ids at refund time or by a prior notification).
     *
     * @param WC_Order $order
     * @param string $refundId
     *
     * @return bool
     */
    public function isRefundIdApplied(WC_Order $order, string $refundId): bool
    {
        return in_array($refundId, $this->orderMetadata->getAppliedRefundIds($order), true);
    }

    /**
     * Check if refund was already processed in WooCommerce
     *
     * @param WC_Order $order
     * @param array $paymentsData - Array of payment data from getAllPaymentsData()
     *
     * @return bool
     */
    private function refundAlreadyProcessed(WC_Order $order, array $paymentsData): bool
    {
        $totalRefundedWC = (float) $order->get_total_refunded();
        $totalRefundedMP = $this->calculateTotalRefunded($paymentsData, $order);

        return $totalRefundedMP <= $totalRefundedWC;
    }

    /**
     * Get amount of unprocessed refunds
     *
     * @param WC_Order $order
     * @param array $paymentsData - Array of payment data from getAllPaymentsData()
     *
     * @return float with currency ratio applied
     */
    private function getUnprocessedRefundAmount(WC_Order $order, array $paymentsData): float
    {
        $totalRefundedMP = $this->calculateTotalRefunded($paymentsData, $order);
        $totalRefundedWC = (float) $order->get_total_refunded();
        $convertedTotalRefundedMP = $order->get_meta(OrderMetadata::CURRENCY_RATIO)
            ? "(" . Numbers::format($totalRefundedMP * $order->get_meta(OrderMetadata::CURRENCY_RATIO)) . ")"
            : "";

        $unprocessedAmount = $totalRefundedMP - $totalRefundedWC;

        $this->logs->file->info(
            sprintf(
                'Mercado Pago: Refund comparison - MP: %s%s, WC: %s, Unprocessed: %s',
                Numbers::format($totalRefundedMP),
                $convertedTotalRefundedMP,
                Numbers::format($totalRefundedWC),
                Numbers::format($unprocessedAmount)
            ),
            __CLASS__
        );

        return max(0, $unprocessedAmount);
    }

    /**
     * Get all payments data from order
     *
     * @param WC_Order $order
     *
     * @return array
     */
    public function getAllPaymentsData(WC_Order $order, bool $requireComplete = false): array
    {
        return $this->verifiedPayments($order, false, [], false, $requireComplete, true);
    }

    public function verifiedPayments(WC_Order $order, bool $pixOnly = false, array $extraIds = [], bool $forRefund = false, bool $requireComplete = false, bool $includeRefundHistory = false): array
    {
        $evidence = new PaymentEvidence($this->orderMetadata, $this->requester, [$this, 'getAccessTokenForMode']);
        return $evidence->payments(
            $order,
            ['Authorization: Bearer ' . $this->getAccessTokenForOrder($order)],
            $pixOnly,
            $extraIds,
            $forRefund,
            $requireComplete,
            $includeRefundHistory
        );
    }

    /** A short pending-only window coalesces guest polls that would rescan several attempts. */
    public function pollPixStatusPayment(WC_Order $order): array
    {
        $paymentIds = $this->orderMetadata->getPaymentIds($order);
        $preferences = $this->orderMetadata->getPreferenceIds($order);
        if (
            (count($paymentIds) <= 1 && !$preferences) || $order->is_paid()
            || $order->get_payment_method() !== PixGateway::ID || $this->isOwnedBySmartPixOrders($order)
        ) {
            return $this->pixStatusPayment($order);
        }

        $key = '_mp_pix_pending_poll_' . $order->get_id();
        $attempts = hash('sha256', serialize([$paymentIds, $preferences]));
        if (get_transient($key) === $attempts) {
            return ['status' => 'pending'];
        }
        $payment = $this->pixStatusPayment($order);
        if ($payment['status'] === 'pending') {
            set_transient($key, $attempts, 15);
        }
        return $payment;
    }

    public function pixStatusPayment(WC_Order $order): array
    {
        $payments = $this->verifiedPayments($order, true, [], false, true);
        foreach ($payments as $payment) {
            if ($payment['status'] === 'approved') {
                return $payment;
            }
        }
        if (!$payments) {
            throw new \DomainException('No verified Pix payment');
        }
        return reset($payments);
    }

    public static function isRefundEvidence(array $notification): bool
    {
        if (in_array($notification['status'] ?? '', ['charged_back', 'in_mediation'], true)) {
            return false;
        }
        if (self::hasExplicitRefund($notification)) {
            return true;
        }
        $hasRefund = false;
        foreach (self::notificationEntries($notification) as $entry) {
            if (self::isRefundedEntry($entry)) {
                $hasRefund = true;
            } elseif (($notification['status'] ?? '') === 'approved' && ($entry['status'] ?? '') === 'approved') {
                // The current approval is verified against the provider before applying it.
                return false;
            }
        }
        return $hasRefund;
    }

    private static function hasExplicitRefund(array $notification): bool
    {
        return ($notification['status'] ?? '') === 'refunded' || ($notification['status_detail'] ?? '') === 'partially_refunded'
            || !empty($notification['refunds_notifying']);
    }

    private static function notificationEntries(array $notification): array
    {
        return array_map(
            static fn ($entry): array => (array) $entry,
            (array) ($notification['payments_details'] ?? $notification['payments'] ?? [$notification])
        );
    }

    private static function isRefundedEntry(array $entry): bool
    {
        return ($entry['status'] ?? '') === 'refunded' || ($entry['status_detail'] ?? '') === 'partially_refunded'
            || (is_numeric($entry['amount_refunded'] ?? null) && $entry['amount_refunded'] > 0)
            || (is_numeric($entry['transaction_amount_refunded'] ?? null) && $entry['transaction_amount_refunded'] > 0)
            || !empty($entry['refunds']);
    }

    /**
     * A merchant order carries no payment status of its own. When its refund signal comes only from
     * an earlier attempt and another member is a clean approval, the event may be that new approval.
     */
    private static function mayCarryCurrentApproval(array $notification): bool
    {
        if (
            self::hasExplicitRefund($notification)
            || in_array($notification['status'] ?? '', ['charged_back', 'in_mediation'], true)
            || (!isset($notification['payments']) && !isset($notification['payments_details']))
        ) {
            return false;
        }
        foreach (self::notificationEntries($notification) as $entry) {
            if (($entry['status'] ?? '') === 'approved' && !self::isRefundedEntry($entry)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool true when the verified notification must be applied as a refund
     */
    public function verifyNotification(WC_Order $order, array $notification, bool $smartPixTrace = false): bool
    {
        $entries = $notification['payments_details'] ?? $notification['payments'] ?? [$notification];
        if ((!is_array($entries) && !is_object($entries)) || !(array) $entries) {
            throw new \DomainException('Missing payment evidence');
        }
        if (count((array) $entries) > PaymentAttempt::MAX_NOTIFICATION_PAYMENTS) {
            throw new \DomainException('Too many notification payments');
        }
        $entries = array_map(static fn ($entry): array => (array) $entry, array_values((array) $entries));
        $ids = array_map(static fn (array $entry): string => self::notificationId($entry['id'] ?? null), $entries);
        if (count($ids) !== count(array_unique($ids))) {
            throw new \DomainException('Ambiguous notification payment identifiers');
        }
        $refund = self::isRefundEvidence($notification);
        if ($refund && self::mayCarryCurrentApproval($notification)) {
            try {
                // Approval mode keeps an approved member only when its own attempt settles the order.
                $this->verifyNotificationMembers($order, $notification, $entries, $ids, false, $smartPixTrace);
                return false;
            } catch (\DomainException $unsettled) {
                // No member settles the order: the refund of an earlier attempt is the event.
            }
        }
        $this->verifyNotificationMembers($order, $notification, $entries, $ids, $refund, $smartPixTrace);
        return $refund;
    }

    private function verifyNotificationMembers(
        WC_Order $order,
        array $notification,
        array $entries,
        array $ids,
        bool $refund,
        bool $smartPixTrace
    ): void {
        if ($smartPixTrace) {
            $reader = new PaymentEvidence($this->orderMetadata, $this->requester, [$this, 'getAccessTokenForMode']);
            $payments = $reader->observeLegacyNotificationOnSmartPix()->payments(
                $order,
                ['Authorization: Bearer ' . $this->getAccessTokenForOrder($order)],
                false,
                $ids,
                $refund,
                true
            );
        } else {
            $payments = $this->verifiedPayments($order, false, $ids, $refund, true);
        }
        $verified = array_column($payments, null, 'id');
        $members = [];
        foreach ($entries as $index => $entry) {
            $payment = $verified[$ids[$index]] ?? [];
            if (
                !$payment || $payment['external_reference'] !== ($notification['external_reference'] ?? '')
                || (isset($entry['status']) && $entry['status'] !== $payment['status'])
            ) {
                throw new \DomainException('Notification payment evidence mismatch');
            }
            $members[] = $payment;
        }
        if ($refund) {
            $this->verifyRefundNotification($notification, $members);
            return;
        }
        $hasApproval = in_array('approved', array_column($members, 'status'), true);
        if (
            !$hasApproval && in_array($notification['status'] ?? '', ['pending', 'in_process', 'rejected', 'cancelled'], true)
            && in_array('approved', array_column($verified, 'status'), true)
        ) {
            throw new \DomainException('Another payment settled the order');
        }
        $status = $notification['status'] ?? '';
        if (
            in_array($status, ['cancelled', 'rejected', 'charged_back', 'in_mediation'], true)
            && !in_array($status, array_column($members, 'status'), true)
        ) {
            throw new \DomainException('Notification transition is not confirmed by the provider');
        }
        if (($notification['status'] ?? '') === 'approved' && !$hasApproval) {
            throw new \DomainException('Notification settlement evidence mismatch');
        }
    }

    private static function notificationId($value): string
    {
        if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value)) {
            throw new \DomainException('Invalid notification identifier');
        }
        return (string) $value;
    }

    private function verifyRefundNotification(array $notification, array $payments): void
    {
        $refunded = false;
        $refunds = [];
        foreach ($payments as $payment) {
            $refunded = $refunded || (is_numeric($payment['transaction_amount_refunded'] ?? null)
                && $payment['transaction_amount_refunded'] > 0);
            foreach ((array) ($payment['refunds'] ?? []) as $item) {
                $item = (array) $item;
                if (
                    self::notificationId($item['payment_id'] ?? $payment['id']) === (string) $payment['id']
                    && ($item['status'] ?? '') === 'approved' && isset($item['id'], $item['amount'])
                ) {
                    $refunds[self::notificationId($item['id'])] = ['amount' => $item['amount'], 'currency' => $payment['currency_id'] ?? ''];
                }
            }
        }
        if (!$refunded) {
            throw new \DomainException('Missing provider refund balance');
        }
        foreach ((array) ($notification['refunds_notifying'] ?? []) as $item) {
            $item = (array) $item;
            $refund = $refunds[self::notificationId($item['id'] ?? null)] ?? null;
            if (
                !$refund || !is_string($refund['currency']) || !preg_match('/^[A-Z]{3}$/D', $refund['currency'])
                || !is_numeric($refund['amount']) || !is_numeric($item['amount'] ?? null)
                || !is_finite((float) $refund['amount']) || !is_finite((float) $item['amount'])
                || $refund['amount'] <= 0 || $item['amount'] <= 0
                || Numbers::formatByCurrency($refund['currency'], (float) $refund['amount'])
                    !== Numbers::formatByCurrency($refund['currency'], (float) $item['amount'])
            ) {
                throw new \DomainException('Notification refund evidence mismatch');
            }
        }
    }

    /**
     * Repair a per-payment total only when the provider's complete refund list
     * proves that every refund included in it has already been applied locally.
     */
    public function reconcilePaymentRefund(
        WC_Order $order,
        string $paymentId,
        string $requiredRefundId,
        int $attempt = 0
    ): bool {
        if (!ctype_digit($paymentId) || !ctype_digit($requiredRefundId)) {
            $this->logs->file->error('Invalid refund reconciliation identifier', __CLASS__);
            return false;
        }

        try {
            $order->read_meta_data(true);
            $orderPaymentIds = array_filter(array_map(
                'trim',
                explode(',', (string) $this->orderMetadata->getPaymentsIdMeta($order))
            ));
            if (
                ($orderPaymentIds && !in_array($paymentId, $orderPaymentIds, true))
                || (!$orderPaymentIds && !$order->get_meta(PaymentMetadata::getPaymentMetaKey($paymentId)))
            ) {
                throw new Exception('Payment does not belong to order');
            }

            $headers = ['Authorization: Bearer ' . $this->getAccessTokenForOrder($order)];
            $evidence = new PaymentEvidence($this->orderMetadata, $this->requester, [$this, 'getAccessTokenForMode']);
            $verified = array_column($evidence->payments($order, $headers, false, [$paymentId], true), null, 'id');
            $payment = $verified[$paymentId] ?? [];
            if (
                !$payment
                || !is_numeric($payment['transaction_amount'] ?? null)
                || !is_numeric($payment['transaction_amount_refunded'] ?? null)
            ) {
                throw new Exception('Invalid payment snapshot');
            }

            $paid = (float) $payment['transaction_amount'];
            $total = (float) $payment['transaction_amount_refunded'];
            if (!is_finite($paid) || !is_finite($total) || $total < 0 || $total > $paid) {
                throw new Exception('Invalid payment totals');
            }

            if (isset($payment['_mp_verified_test_mode'])) {
                $headers = ['Authorization: Bearer ' . $this->getAccessTokenForMode($payment['_mp_verified_test_mode'], !empty($payment['_mp_subscription']))];
            }
            $refundsResponse = $this->requester->get(self::PAYMENTS_ENDPOINT . $paymentId . '/refunds', $headers);
            $refunds = $refundsResponse->getData();
            if ($refundsResponse->getStatus() !== 200) {
                throw new Exception('Refund list unavailable');
            }
            $refunds = (array) $refunds;
            if (isset($refunds['results'])) {
                $refunds = (array) $refunds['results'];
            } elseif (isset($refunds['id'])) {
                $refunds = [$refunds];
            }

            $seen = [];
            $sumCents = 0;
            foreach ($refunds as $refund) {
                $refund = (array) $refund;
                $id = (string) ($refund['id'] ?? '');
                $amount = $refund['amount'] ?? null;
                if (
                    !ctype_digit($id) || isset($seen[$id])
                    || (string) ($refund['payment_id'] ?? '') !== $paymentId
                    || ($refund['status'] ?? '') !== 'approved'
                    || !is_numeric($amount) || !is_finite((float) $amount) || (float) $amount < 0
                ) {
                    throw new Exception('Invalid refund list entry');
                }
                $seen[$id] = true;
                $sumCents += (int) round((float) $amount * 100);
            }

            if (!isset($seen[$requiredRefundId]) || $sumCents !== (int) round($total * 100)) {
                throw new Exception('Incomplete refund list');
            }

            $details = (array) ($payment['transaction_details'] ?? []);
            $paymentMetadata = [
                'date' => $payment['date_created'] ?? '',
                'total_amount' => $payment['transaction_amount'],
                'payment_type_id' => $payment['payment_type_id'] ?? '',
                'payment_method_id' => $payment['payment_method_id'] ?? '',
                'paid_amount' => $details['total_paid_amount'] ?? $payment['transaction_amount'],
                'coupon_amount' => $payment['coupon_amount'] ?? 0,
            ];
            $order->read_meta_data(true);
            $appliedIds = $this->orderMetadata->getAppliedRefundIds($order);
            foreach (array_keys($seen) as $refundId) {
                if (!in_array((string) $refundId, $appliedIds, true)) {
                    throw new Exception('Refund list includes a pending ID');
                }
            }
            if ($this->orderMetadata->replaceRefundedAmountForPayment($order, $paymentId, $total, $paymentMetadata)) {
                return true;
            }
            throw new Exception('Refund total was not persisted');
        } catch (\Throwable $e) {
            // Exception messages and provider payloads can contain credentials or PII.
            $this->logs->file->error('Refund reconciliation deferred: ' . get_class($e), __CLASS__);
            $this->schedulePaymentRefundReconciliation($order->get_id(), $paymentId, $requiredRefundId, $attempt + 1);
            return false;
        }
    }

    public function queuePaymentRefundReconciliation(WC_Order $order, string $paymentId, string $refundId): void
    {
        if (ctype_digit($paymentId) && ctype_digit($refundId)) {
            $this->schedulePaymentRefundReconciliation($order->get_id(), $paymentId, $refundId, 1);
        }
    }

    private function schedulePaymentRefundReconciliation(
        int $orderId,
        string $paymentId,
        string $refundId,
        int $attempt
    ): void {
        if ($attempt > 10 || !function_exists('wp_schedule_single_event')) {
            $this->logs->file->error('Refund reconciliation retries exhausted', __CLASS__);
            return;
        }
        $args = [$orderId, $paymentId, $refundId, $attempt];
        if (wp_next_scheduled('mp_reconcile_payment_refund', $args)) {
            return;
        }
        $delay = min(3600, 60 * (2 ** min($attempt - 1, 6)));
        if (wp_schedule_single_event(time() + $delay, 'mp_reconcile_payment_refund', $args) !== true) {
            $this->logs->file->error('Could not schedule refund reconciliation', __CLASS__);
        }
    }

    public function retryPaymentRefundReconciliation(
        int $orderId,
        string $paymentId,
        string $refundId,
        int $attempt
    ): void {
        $order = wc_get_order($orderId);
        if ($order instanceof WC_Order) {
            $this->reconcilePaymentRefund($order, $paymentId, $refundId, $attempt);
        }
    }

    /**
     * Calculate total refunded from payments data array
     *
     * @param array $paymentsData - Array of payment data from getAllPaymentsData()
     *
     * @return float with currency ratio applied
     */
    private function calculateTotalRefunded(array $paymentsData, WC_Order $order): float
    {
        $legacyRatio = $order->get_meta(OrderMetadata::CURRENCY_RATIO);
        $totals = [];
        foreach ($paymentsData as $payment) {
            $ratio = $payment['_mp_attempt_ratio'] ?? $legacyRatio;
            $key = is_numeric($ratio) && is_finite((float) $ratio) && $ratio > 0 ? (string) $ratio : '1';
            $totals[$key] = ($totals[$key] ?? 0.0) + (float) ($payment['transaction_amount_refunded'] ?? 0);
        }
        $amount = 0.0;
        foreach ($totals as $ratio => $total) {
            $amount += $total / (float) $ratio;
        }
        return $amount;
    }

    /**
     * Get the last merchant's payment notification data or last payment's notification data
     *
     * @param WC_Order $order
     * @return array
     * @throws Exception
     */
    public function getLastNotification(WC_Order $order): array
    {
        $ordersContext = TransactionResolver::hasOrdersContext($order);
        $result = [];

        $paymentsIds = $ordersContext ? TransactionReferences::legacyPaymentIds($this->orderMetadata->getPaymentIds($order)) : array_filter(array_map(
            'trim',
            explode(',', $this->orderMetadata->getPaymentsIdMeta($order))
        ));

        if (empty($paymentsIds)) {
            return [];
        }

        $headers = ['Authorization: Bearer ' . $this->getAccessTokenForOrder($order)];

        try {
            $targets = $ordersContext ? $paymentsIds : [end($paymentsIds)];
            foreach ($targets as $paymentId) {
                $notificationId = $this->getNotificationId($paymentId, $headers, $ordersContext ? $order : null);
                $response = $this->requester->get(self::NOTIFICATION_ENDPOINT . $notificationId['id'], $headers);
                if ($response->getStatus() != 200 && $response->getStatus() != 201) {
                    throw new Exception('Provider notification evidence unavailable');
                }
                $result[] = $response->getData();
            }

            return $result;
        } catch (Exception $e) {
            $this->logs->file->error('Mercado Pago: Error getting last notification: ' . $e->getMessage(), __CLASS__);
            return [];
        }
    }

    /**
     * Get notification id from payment or merchant order ID
     *
     * @param string $paymentId
     * @param array $headers
     *
     * @return array
     */
    public function getNotificationId(string $paymentId, array $headers, ?WC_Order $order = null): array
    {
        if (!ctype_digit($paymentId)) {
            throw new \InvalidArgumentException('A numeric paymentId is required');
        }

        $response = $this->requester->get(self::PAYMENTS_ENDPOINT . $paymentId, $headers);

        if ($response->getStatus() != 200 && $response->getStatus() != 201) {
            throw new Exception('Provider notification evidence unavailable');
        }

        $paymentData = $response->getData();
        if ($order !== null) {
            $terms = PaymentAttempt::terms($order, 'payment', $paymentId);
            $reference = $terms['reference'] ?? (get_option('_mp_store_identificator', 'WC-') . $order->get_id());
            if (
                !is_array($paymentData) || (string) ($paymentData['id'] ?? '') !== $paymentId
                || ($paymentData['external_reference'] ?? null) !== $reference
            ) {
                throw new Exception('Payment does not belong to order.');
            }
        }

        if (!isset($paymentData["notification_url"]) || empty($paymentData["notification_url"])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The payment ID identifies the failed lookup in the notification diagnostic.
            throw new Exception("Notification URL not found for payment ID: $paymentId");
        }

        if (strpos($paymentData["notification_url"], "merchant-order-notification") !== false) {
            $orderId = $paymentData["order"]["id"];
            if (!ctype_digit((string) $orderId)) {
                throw new \DomainException('Invalid merchant order identifier');
            }
            return ["id" => "M-$orderId", "type" => "merchant_order"];
        }

        return ["id" => "P-$paymentId", "type" => "payment"];
    }

    public function getAccessTokenForMode(bool $testMode, bool $subscription = false): string
    {
        if ($subscription) {
            return \MercadoPago\Woocommerce\Helpers\SubscriptionsHelper::accessTokenForMode($testMode);
        }
        return $testMode ? $this->seller->getCredentialsAccessTokenTest() : $this->seller->getCredentialsAccessTokenProd();
    }

    /**
     * Get access token based on order creation mode
     *
     * @param WC_Order $order
     *
     * @return string
     */
    public function getAccessTokenForOrder(WC_Order $order): string
    {
        $isProductionMode = $this->orderMetadata->getIsProductionModeData($order);
        if ($isProductionMode !== null && $isProductionMode !== '') {
            if (in_array($isProductionMode, ['yes', '1', 1, true], true)) {
                return $this->seller->getCredentialsAccessTokenProd();
            }

            if (in_array($isProductionMode, ['no', '0', 0, false], true)) {
                return $this->seller->getCredentialsAccessTokenTest();
            }
        }

        return $this->seller->getCredentialsAccessToken();
    }
}
