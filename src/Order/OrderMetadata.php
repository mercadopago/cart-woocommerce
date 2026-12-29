<?php

namespace MercadoPago\Woocommerce\Order;

use MercadoPago\Woocommerce\Gateways\PixGateway;
use MercadoPago\Woocommerce\Helpers\Date;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Helpers\PaymentMetadata;
use MercadoPago\Woocommerce\SmartPix\Adapters\Persistence\SmartPixCreationStore;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class OrderMetadata
{
    private const IS_PRODUCTION_MODE = 'is_production_mode';

    private const USED_GATEWAY = '_used_gateway';

    private const DISCOUNT = 'Mercado Pago: discount';

    private const COMMISSION = 'Mercado Pago: commission';

    private const MP_INSTALLMENTS = 'mp_installments';

    private const MP_TRANSACTION_DETAILS = 'mp_transaction_details';

    private const MP_TRANSACTION_AMOUNT = 'mp_transaction_amount';

    private const MP_TOTAL_PAID_AMOUNT = 'mp_total_paid_amount';

    private const PAYMENTS_IDS = '_Mercado_Pago_Payment_IDs';

    public const PREFERENCE_IDS = '_Mercado_Pago_Preference_IDs';

    private const MERCADOPAGO_PAYMENT = 'Mercado Pago - Payment';

    private const PAYMENT_DETAILS = 'PAYMENT_ID: DATE';

    private const TICKET_TRANSACTION_DETAILS = '_transaction_details_ticket';

    private const MP_PIX_QR_BASE_64 = 'mp_pix_qr_base64';

    private const MP_PIX_QR_CODE = 'mp_pix_qr_code';

    private const PIX_EXPIRATION_DATE = 'checkout_pix_date_expiration';

    private const PIX_ON = 'pix_on';

    private const BLOCKS_PAYMENT = 'blocks_payment';

    private const SYNC_CRON_ERROR = 'mp_sync_order_error_count';
    private const SYNC_RETRY_COOLDOWN_SECONDS = 86400;
    private const SYNC_RETRY_AFTER = '_mp_sync_retry_after';

    private const CHECKOUT_TYPE = 'checkout_type';
    private const CHECKOUT = 'checkout';

    private const PAYMENT_CONTRACT = '_mp_payment_contract';

    private const PP_ORDER_ID = '_mp_pp_order_id';

    private const PP_PAYMENT_ID = '_mp_pp_payment_id';

    private const MP_ORDER_ID = '_mp_order_id';

    public const SMART_PIX_ORDER_ID_CUSTOM_FIELD = 'Mercado Pago - Order ID';

    private const TRANSACTION_INTENT_ID = '_mp_transaction_intent_id';

    private const SMART_PIX_ATTEMPT_REFERENCE = '_mp_smart_pix_attempt_reference';

    private const SMART_PIX_SUPERSEDED_KEY = '_mp_smart_pix_superseded_key';

    private const SMART_PIX_SUPERSEDED_REFERENCE = '_mp_smart_pix_superseded_reference';

    private const SMART_PIX_SUPERSEDED_SETTLED = '_mp_smart_pix_superseded_settled';

    private const IDEMPOTENCY_KEY = '_mp_idempotency_key';

    private const PP_ORDER_STATUS = '_mp_pp_order_status';

    private const PP_ORDER_STATUS_DETAIL = '_mp_pp_order_status_detail';

    private const PP_PAYMENT_STATUS = '_mp_pp_payment_status';

    private const PP_PAYMENT_STATUS_DETAIL = '_mp_pp_payment_status_detail';

    private const PP_ORDER_TOTAL_FAILED = '_mp_pp_order_total_failed';

    private const PP_ORDER_EVENT_FINGERPRINT = '_mp_pp_order_event_fingerprint';

    private const PP_ORDER_RECONCILE_STATE = '_mp_pp_order_reconcile_state';

    private const PP_ORDER_PENDING_SINCE = '_mp_pp_order_pending_since';

    private const PP_ORDER_TERMINAL_REPORTED = '_mp_pp_order_terminal_reported';

    private const PP_ORDER_THANKYOU_RESULT_REPORTED = '_mp_pp_order_thankyou_result_reported';

    public const PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1 = 'orders_smart_pix_v1';

    private const SMART_PIX_ATTEMPT_KEYS = [
        self::PAYMENT_CONTRACT,
        self::IDEMPOTENCY_KEY,
        self::SMART_PIX_ATTEMPT_REFERENCE,
        self::PP_ORDER_ID,
        self::PP_PAYMENT_ID,
        self::MP_ORDER_ID,
        self::SMART_PIX_ORDER_ID_CUSTOM_FIELD,
        self::TRANSACTION_INTENT_ID,
        self::PP_ORDER_STATUS,
        self::PP_ORDER_STATUS_DETAIL,
        self::PP_PAYMENT_STATUS,
        self::PP_PAYMENT_STATUS_DETAIL,
        self::PP_ORDER_TOTAL_FAILED,
        self::PP_ORDER_EVENT_FINGERPRINT,
        self::PP_ORDER_RECONCILE_STATE,
        self::PP_ORDER_PENDING_SINCE,
        self::PP_ORDER_TERMINAL_REPORTED,
        self::PP_ORDER_THANKYOU_RESULT_REPORTED,
    ];

    public const PP_ORDER_RECONCILE_STATE_SCHEDULED = 'scheduled';

    public const PP_ORDER_RECONCILE_STATE_WAITING = 'waiting';

    public const PP_ORDER_RECONCILE_STATE_TERMINAL = 'terminal';

    public const PP_ORDER_RECONCILE_STATE_MANUAL_REVIEW = 'manual_review';

    public const CURRENCY_RATIO = '_currency_ratio';

    public const APPLIED_REFUND_IDS = '_mp_applied_refund_ids';

    /** One row per approved payment ({id, type}); rows are only added, never rewritten. */
    public const APPROVED_PAYMENT = '_mp_approved_payment';

    private OrderMeta $orderMeta;

    private Logs $logs;

    private RefundReconciliationLock $refundReconciliationLock;

    /**
     * Metadata constructor
     *
     * @param OrderMeta $orderMeta
     * @param Logs $logs
     */
    public function __construct(OrderMeta $orderMeta, Logs $logs, ?RefundReconciliationLock $refundReconciliationLock = null)
    {
        $this->orderMeta = $orderMeta;
        $this->logs = $logs;
        $this->refundReconciliationLock = $refundReconciliationLock ?? new RefundReconciliationLock();
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getUsedGatewayData(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::USED_GATEWAY);
    }

    /**
     * Get the checkout_type stored on the order so refund metrics can be segmented by
     * product bucket (super_token, credit_card, pix…) in Datadog. Returns null for legacy
     * orders that predate the checkout_type metadata.
     *
     * @param WC_Order|null $order
     *
     * @return string|null
     */
    public function getCheckoutType(?WC_Order $order): ?string
    {
        if (!$order) {
            return null;
        }

        $checkoutType = $this->orderMeta->get($order, self::CHECKOUT_TYPE);

        return !empty($checkoutType) ? (string) $checkoutType : null;
    }

    /**
     * Concurrent Smart Pix attempts can leave more than one row behind for
     * this key (see {@see \MercadoPago\Woocommerce\SmartPix\Adapters\Persistence\SmartPixAttemptRepository}),
     * so this must resolve to the earliest-persisted row rather than
     * whichever one the data store's read query happens to return first.
     *
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPaymentContract(WC_Order $order)
    {
        return $this->orderMeta->getEarliest($order, self::PAYMENT_CONTRACT);
    }

    /**
     * @param WC_Order $order
     * @param string $paymentContract
     *
     * @return void
     */
    public function setPaymentContract(WC_Order $order, string $paymentContract): void
    {
        $this->orderMeta->update($order, self::PAYMENT_CONTRACT, $paymentContract);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPpOrderId(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_ORDER_ID);
    }

    /**
     * @param WC_Order $order
     * @param string $ppOrderId
     *
     * @return void
     */
    public function setPpOrderId(WC_Order $order, string $ppOrderId): void
    {
        $this->orderMeta->update($order, self::PP_ORDER_ID, $ppOrderId);
    }

    /** @return mixed */
    public function getPpPaymentId(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_PAYMENT_ID);
    }

    /** @return mixed The provider Order id from payments[0].references.order_id. */
    public function getMpOrderId(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::MP_ORDER_ID);
    }

    /** Stages a display-only copy for the current WooCommerce save, without starting another save. */
    public function prepareSmartPixOrderIdCustomField(WC_Order $order): void
    {
        if (
            $order->get_payment_method('edit') !== PixGateway::ID
            || $this->getPaymentContract($order) !== self::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1
        ) {
            return;
        }

        $reference = $this->getMpOrderId($order);
        if (!is_string($reference) || trim($reference) === '') {
            return;
        }

        if ($order->get_meta(self::SMART_PIX_ORDER_ID_CUSTOM_FIELD, true, 'edit') !== $reference) {
            $order->update_meta_data(self::SMART_PIX_ORDER_ID_CUSTOM_FIELD, $reference);
        }
    }

    /** @return mixed */
    public function getTransactionIntentId(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::TRANSACTION_INTENT_ID);
    }

    /**
     * Links the pending Orders creation and records when this attempt started waiting, so the
     * pending-status duration never counts an older order's life (Order Pay) as payment time.
     * @param array<string, mixed> $references
     */
    public function linkSmartPixOrder(WC_Order $order, string $ppOrderId, int $pendingSince, array $references = []): void
    {
        $this->orderMeta->updateMany(
            $order,
            [
                self::PP_ORDER_ID            => $ppOrderId,
                self::PP_ORDER_PENDING_SINCE => (string) $pendingSince,
            ] + ($references === [] ? [] : $this->smartPixReferenceFields($ppOrderId, $references))
        );
    }

    /**
     * Records references from an authenticated, correlated provider read for an already-linked
     * attempt. Does not change payment state, reset the waiting clock or overwrite another id.
     * @param array<string, mixed> $references
     */
    public function persistSmartPixReferences(WC_Order $order, array $references): void
    {
        $linked = $this->getPpOrderId($order);
        if ($this->getPaymentContract($order) !== self::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1 || !is_string($linked) || $linked === '') {
            throw new \InvalidArgumentException('Invalid Smart Pix reference context.');
        }
        $fields = $this->smartPixReferenceFields($linked, $references);
        foreach ($fields as $key => $value) {
            $stored = $this->orderMeta->get($order, $key);
            if ($stored !== '' && $stored !== null && $stored !== $value) {
                throw new \InvalidArgumentException('Conflicting Smart Pix reference.');
            }
        }
        $this->orderMeta->updateMany($order, $fields);
    }

    /**
     * @param array<string, mixed> $references
     * @return array<string, string>
     */
    private function smartPixReferenceFields(string $ppOrderId, array $references): array
    {
        $keys = [
            'order_reference' => self::PP_ORDER_ID,
            'payment_reference' => self::PP_PAYMENT_ID,
            'provider_order_reference' => self::MP_ORDER_ID,
            'transaction_intent_reference' => self::TRANSACTION_INTENT_ID,
        ];
        if (($references['order_reference'] ?? null) !== $ppOrderId || !isset($references['payment_reference'])) {
            throw new \InvalidArgumentException('Invalid Smart Pix references.');
        }
        $fields = [];
        foreach ($references as $key => $value) {
            if (!isset($keys[$key]) || !is_string($value) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{2,127}$/D', $value) !== 1) {
                throw new \InvalidArgumentException('Invalid Smart Pix references.');
            }
            $fields[$keys[$key]] = $value;
        }
        return $fields;
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed Unix timestamp string written by {@see linkSmartPixOrder()}, or '' when absent.
     */
    public function getPpOrderPendingSince(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_ORDER_PENDING_SINCE);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed The public terminal state already reported for this attempt, or '' when none was.
     */
    public function getPpOrderTerminalReported(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_ORDER_TERMINAL_REPORTED);
    }

    public function setPpOrderTerminalReported(WC_Order $order, string $publicState): void
    {
        $this->orderMeta->update($order, self::PP_ORDER_TERMINAL_REPORTED, $publicState);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed The public result whose thank-you duration was already reported for this attempt, or '' when none was.
     */
    public function getPpOrderThankyouResultReported(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_ORDER_THANKYOU_RESULT_REPORTED);
    }

    public function setPpOrderThankyouResultReported(WC_Order $order, string $publicState): void
    {
        $this->orderMeta->update($order, self::PP_ORDER_THANKYOU_RESULT_REPORTED, $publicState);
    }

    /**
     * Concurrent Smart Pix attempts can leave more than one row behind for
     * this key (see {@see \MercadoPago\Woocommerce\SmartPix\Adapters\Persistence\SmartPixAttemptRepository}),
     * so this must resolve to the earliest-persisted row rather than
     * whichever one the data store's read query happens to return first.
     *
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getIdempotencyKey(WC_Order $order)
    {
        return $this->orderMeta->getEarliest($order, self::IDEMPOTENCY_KEY);
    }

    /**
     * @param WC_Order $order
     * @param string $idempotencyKey
     *
     * @return void
     */
    public function setIdempotencyKey(WC_Order $order, string $idempotencyKey): void
    {
        $this->orderMeta->update($order, self::IDEMPOTENCY_KEY, $idempotencyKey);
    }

    /** Trusted persisted creation correlation, with compatibility for earlier native attempts. */
    public function getSmartPixAttemptReference(WC_Order $order): string
    {
        $reference = $this->orderMeta->get($order, self::SMART_PIX_ATTEMPT_REFERENCE);
        return $reference === '' ? $this->smartPixExternalReference($order) : (is_string($reference) ? $reference : '');
    }

    public function persistSmartPixAttempt(WC_Order $order, string $idempotencyKey): void
    {
        $this->orderMeta->updateMany(
            $order,
            [
                self::PAYMENT_CONTRACT => self::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1,
                self::IDEMPOTENCY_KEY   => $idempotencyKey,
                self::SMART_PIX_ATTEMPT_REFERENCE => $this->smartPixExternalReference($order),
            ]
        );
    }

    /**
     * The Orders external_reference sent on creation: the store identificator prefix plus the
     * native order ID, so refunds and cancellations correlate with the created Order.
     */
    private function smartPixExternalReference(WC_Order $order): string
    {
        return get_option('_mp_store_identificator', 'WC-') . $order->get_id();
    }

    /**
     * A conventional Pix payment on the same order supersedes any earlier Smart Pix attempt, so its
     * contract and Orders linkage must no longer decide the thank-you page or the status endpoint.
     */
    public function endSmartPixAttempt(WC_Order $order): void
    {
        $unresolved = $this->unresolvedSmartPixAttempt($order);
        if ($unresolved !== null) {
            // The admitted create got no answer: its Order may still settle and must stay traceable.
            $this->orderMeta->updateMany($order, [
                self::SMART_PIX_SUPERSEDED_KEY => $unresolved['attempt_key'],
                self::SMART_PIX_SUPERSEDED_REFERENCE => $unresolved['attempt_reference'],
            ]);
        }

        $storedKeys = array_values(array_filter(
            self::SMART_PIX_ATTEMPT_KEYS,
            static fn(string $metaKey): bool => $order->meta_exists($metaKey)
        ));

        if ($storedKeys !== []) {
            $this->orderMeta->deleteMany($order, $storedKeys);
        }
    }

    /**
     * A Smart Pix create that was admitted but never linked nor answered with a known failure, on
     * an order now paid by another method: preserved by endSmartPixAttempt(), or still the active
     * attempt when the buyer switched to another gateway. A late Order for it is reviewed, never
     * applied.
     *
     * @return array{attempt_key: string, attempt_reference: string}|null
     */
    public function getSupersededSmartPixAttempt(WC_Order $order): ?array
    {
        $key = $this->orderMeta->get($order, self::SMART_PIX_SUPERSEDED_KEY);
        $reference = $this->orderMeta->get($order, self::SMART_PIX_SUPERSEDED_REFERENCE);
        if (is_string($key) && $key !== '' && is_string($reference) && $reference !== '') {
            return ['attempt_key' => $key, 'attempt_reference' => $reference];
        }

        return $order->get_payment_method('edit') !== PixGateway::ID
            ? $this->unresolvedSmartPixAttempt($order)
            : null;
    }

    /** True when the late Order of a superseded attempt was already recorded for the merchant. */
    public function isSupersededSmartPixSettled(WC_Order $order, string $orderReference): bool
    {
        return $this->orderMeta->get($order, self::SMART_PIX_SUPERSEDED_SETTLED) === $orderReference;
    }

    /**
     * Records the reviewed late Order and its manual review in one save. The caller adds the
     * merchant note first, so an interruption before this save replays the note instead of losing it.
     */
    public function settleSupersededSmartPixReview(WC_Order $order, string $orderReference): void
    {
        $this->orderMeta->updateMany($order, [
            self::SMART_PIX_SUPERSEDED_SETTLED => $orderReference,
            self::PP_ORDER_RECONCILE_STATE => self::PP_ORDER_RECONCILE_STATE_MANUAL_REVIEW,
        ]);
    }

    /** @return array{attempt_key: string, attempt_reference: string}|null */
    private function unresolvedSmartPixAttempt(WC_Order $order): ?array
    {
        $key = $this->getIdempotencyKey($order);
        $linked = $this->getPpOrderId($order);
        if (
            $this->getPaymentContract($order) !== self::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1
            || !is_string($key) || $key === ''
            || (is_string($linked) && $linked !== '')
            || !SmartPixCreationStore::hasStarted($order)
            || SmartPixCreationStore::failureCategory($order) !== null
        ) {
            return null;
        }
        $reference = $this->getSmartPixAttemptReference($order);

        return $reference === '' ? null : ['attempt_key' => $key, 'attempt_reference' => $reference];
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPpOrderStatus(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_ORDER_STATUS);
    }

    /**
     * @param WC_Order $order
     * @param string $ppOrderStatus
     *
     * @return void
     */
    public function setPpOrderStatus(WC_Order $order, string $ppOrderStatus): void
    {
        $this->orderMeta->update($order, self::PP_ORDER_STATUS, $ppOrderStatus);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPpOrderStatusDetail(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_ORDER_STATUS_DETAIL);
    }

    /**
     * @param WC_Order $order
     * @param string $ppOrderStatusDetail
     *
     * @return void
     */
    public function setPpOrderStatusDetail(WC_Order $order, string $ppOrderStatusDetail): void
    {
        $this->orderMeta->update($order, self::PP_ORDER_STATUS_DETAIL, $ppOrderStatusDetail);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPpPaymentStatus(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_PAYMENT_STATUS);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPpPaymentStatusDetail(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_PAYMENT_STATUS_DETAIL);
    }

    /**
     * An empty value means the provider did not report a failed total.
     *
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPpOrderTotalFailed(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_ORDER_TOTAL_FAILED);
    }

    /**
     * Records one authoritative Orders observation in hidden meta with a single CRUD save.
     * These values never drive native payment effects.
     *
     * @param WC_Order $order
     * @param array{order_status: string, order_status_detail: string, payment_status: string,
     *     payment_status_detail: string, total_failed: string|null, payment_id?: string,
     *     payment_reference?: string|null} $observed
     *
     * @return void
     */
    public function persistSmartPixObservation(WC_Order $order, array $observed): void
    {
        $this->orderMeta->updateMany(
            $order,
            [
                self::PP_ORDER_STATUS          => $observed['order_status'],
                self::PP_ORDER_STATUS_DETAIL   => $observed['order_status_detail'],
                self::PP_PAYMENT_STATUS        => $observed['payment_status'],
                self::PP_PAYMENT_STATUS_DETAIL => $observed['payment_status_detail'],
                // Clear a stale failed total when the latest observation omits it.
                self::PP_ORDER_TOTAL_FAILED    => $observed['total_failed'] ?? '',
            ]
        );
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPpOrderEventFingerprint(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_ORDER_EVENT_FINGERPRINT);
    }

    /**
     * @param WC_Order $order
     * @param string $ppOrderEventFingerprint
     *
     * @return void
     */
    public function setPpOrderEventFingerprint(WC_Order $order, string $ppOrderEventFingerprint): void
    {
        $this->orderMeta->update($order, self::PP_ORDER_EVENT_FINGERPRINT, $ppOrderEventFingerprint);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPpOrderReconcileState(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PP_ORDER_RECONCILE_STATE);
    }

    /**
     * @param WC_Order $order
     * @param string $ppOrderReconcileState
     *
     * @return void
     */
    public function setPpOrderReconcileState(WC_Order $order, string $ppOrderReconcileState): void
    {
        $this->orderMeta->update($order, self::PP_ORDER_RECONCILE_STATE, $ppOrderReconcileState);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setUsedGatewayData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::USED_GATEWAY, $value);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getIsProductionModeData(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::IS_PRODUCTION_MODE);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setIsProductionModeData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::IS_PRODUCTION_MODE, $value);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getDiscountData(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::DISCOUNT);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setDiscountData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::DISCOUNT, $value);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getCommissionData(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::COMMISSION);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setCommissionData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::COMMISSION, $value);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getInstallmentsMeta(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::MP_INSTALLMENTS);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setInstallmentsData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::MP_INSTALLMENTS, $value);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getTransactionDetailsMeta(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::MP_TRANSACTION_DETAILS);
    }

    /**
     * @param WC_Order $order
     * @param string $value
     *
     * @return void
     */
    public function setTransactionDetailsData(WC_Order $order, string $value): void
    {
        $this->orderMeta->update($order, self::MP_TRANSACTION_DETAILS, $value);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getTransactionAmountMeta(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::MP_TRANSACTION_AMOUNT);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setTransactionAmountData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::MP_TRANSACTION_AMOUNT, $value);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getTotalPaidAmountMeta(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::MP_TOTAL_PAID_AMOUNT);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setTotalPaidAmountData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::MP_TOTAL_PAID_AMOUNT, $value);
    }

    /**
     * @param WC_Order $order
     * @param bool $single
     *
     * @return mixed
     */
    public function getPaymentsIdMeta(WC_Order $order, bool $single = true)
    {
        return $this->orderMeta->get($order, self::PAYMENTS_IDS, $single);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setPaymentsIdData(WC_Order $order, $value): void
    {
        $value = PaymentMetadata::preserveOrderPaymentIds($this->orderMeta->get($order, self::PAYMENTS_IDS, false), $value);
        $this->orderMeta->add($order, self::PAYMENTS_IDS, $value);
    }

    /** Payment references from both APIs; use TransactionResolver before provider operations. */
    public function getTransactionPaymentIds(WC_Order $order): array
    {
        return array_values(array_unique(array_merge(
            TransactionReferences::paymentIds($this->orderMeta->get($order, self::PAYMENTS_IDS, false)),
            $this->getHistoricalPaymentIds($order)
        )));
    }

    public function getTransactionOrderIds(WC_Order $order): array
    {
        return TransactionReferences::orderIds($this->orderMeta->get($order, TransactionReferences::ORDER_IDS_META_KEY, false));
    }

    /**
     * Get all valid Mercado Pago payment IDs associated with the order.
     *
     * @param WC_Order $order
     *
     * @return string[]
     */
    public function getPaymentIds(WC_Order $order): array
    {
        $currentPaymentIds = $this->normalizePaymentIds(
            $this->orderMeta->get($order, self::PAYMENTS_IDS, false)
        );
        $historicalPaymentIds = $this->getHistoricalPaymentIds($order);

        return array_values(array_unique(array_merge($currentPaymentIds, $historicalPaymentIds)));
    }

    public function recordCreatedAttempt(WC_Order $order, string $kind, array $response, callable $getTerms): void
    {
        if (empty($response['id'])) {
            return;
        }
        try {
            $terms = $getTerms();
        } catch (\Throwable $exception) {
            // The provider already accepted the charge. Returning its ID prevents a second debit.
            $this->logs->file->error('Payment attempt terms unavailable after creation', __CLASS__);
            return;
        }
        PaymentAttempt::record($order, $kind, (string) $response['id'], $terms);
    }

    public function hasCreatedPayment(WC_Order $order, string $id, string $created): bool
    {
        if (!ctype_digit($id) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $created)) {
            return false;
        }
        $history = $this->orderMeta->get($order, self::PAYMENT_DETAILS);
        if (!is_string($history)) {
            return false;
        }

        $expected = $id . ': ' . $created;
        $entries = explode(",\n", $history);
        if (in_array($expected, $entries, true)) {
            return true;
        }

        // GET /payments can return .000 although the creation response included milliseconds.
        // Match the same ID, second and offset, allowing only those three digits to vary.
        if (!preg_match('/^(.*)\.000(Z|[+-]\d{2}:\d{2})$/D', $expected, $parts)) {
            return false;
        }
        $pattern = '/^' . preg_quote($parts[1], '/') . '\.\d{3}' . preg_quote($parts[2], '/') . '$/D';
        return (bool) preg_grep($pattern, $entries);
    }

    /**
     * Recover payment IDs from the append-only attempt history.
     *
     * `_Mercado_Pago_Payment_IDs` may contain only the latest attempt, while
     * `PAYMENT_ID: DATE` keeps the previous direct payment attempts required by
     * reconciliation.
     *
     * @param WC_Order $order
     *
     * @return string[]
     */
    private function getHistoricalPaymentIds(WC_Order $order): array
    {
        $storedPaymentDetails = $this->orderMeta->get($order, self::PAYMENT_DETAILS);
        if (!is_string($storedPaymentDetails) || $storedPaymentDetails === '') {
            return [];
        }

        $paymentIds = [];
        foreach (explode(",\n", $storedPaymentDetails) as $paymentDetail) {
            $parts = explode(': ', trim($paymentDetail), 2);
            $paymentId = trim($parts[0]);

            if (count($parts) === 2 && ctype_digit($paymentId)) {
                $paymentIds[$paymentId] = $paymentId;
            }
        }

        return array_values($paymentIds);
    }

    /**
     * Replace the stored payment ID list with a normalized, deduplicated snapshot.
     *
     * @param WC_Order $order
     * @param array $paymentIds
     *
     * @return bool
     */
    public function replacePaymentIds(WC_Order $order, array $paymentIds): bool
    {
        $paymentIds = $this->normalizePaymentIds($paymentIds);
        if (empty($paymentIds)) {
            return false;
        }

        $value = PaymentMetadata::preserveOrderPaymentIds(
            $this->orderMeta->get($order, self::PAYMENTS_IDS, false),
            PaymentMetadata::joinPaymentIds($paymentIds)
        );
        $this->orderMeta->update($order, self::PAYMENTS_IDS, $value);

        return true;
    }

    private function normalizePaymentIds($storedPaymentIds): array
    {
        if (!is_array($storedPaymentIds)) {
            $storedPaymentIds = [$storedPaymentIds];
        }

        $paymentIds = [];
        foreach ($storedPaymentIds as $storedPaymentId) {
            if ($storedPaymentId instanceof \WC_Meta_Data) {
                $storedPaymentId = $storedPaymentId->get_data()['value'] ?? null;
            }

            if (is_array($storedPaymentId)) {
                $candidates = $storedPaymentId;
            } elseif (is_string($storedPaymentId) || is_int($storedPaymentId)) {
                $candidates = explode(',', (string) $storedPaymentId);
            } else {
                continue;
            }

            foreach ($candidates as $paymentId) {
                if (!is_string($paymentId) && !is_int($paymentId)) {
                    continue;
                }

                $paymentId = trim((string) $paymentId);
                if (ctype_digit($paymentId)) {
                    $paymentIds[$paymentId] = $paymentId;
                }
            }
        }

        return array_values($paymentIds);
    }

    /**
     * Get the Checkout Pro preference IDs associated with the order.
     *
     * @param WC_Order $order
     *
     * @return string[]
     */
    public function getPreferenceIds(WC_Order $order): array
    {
        $preferenceIds = [];
        $this->collectPreferenceIds(
            $this->orderMeta->get($order, self::PREFERENCE_IDS, false),
            $preferenceIds
        );

        return array_values($preferenceIds);
    }

    private function collectPreferenceIds($storedPreferenceIds, array &$preferenceIds): void
    {
        if ($storedPreferenceIds instanceof \WC_Meta_Data) {
            $storedPreferenceIds = $storedPreferenceIds->get_data()['value'] ?? null;
        }

        if (is_array($storedPreferenceIds)) {
            foreach ($storedPreferenceIds as $storedPreferenceId) {
                $this->collectPreferenceIds($storedPreferenceId, $preferenceIds);
            }

            return;
        }

        if (!is_string($storedPreferenceIds)) {
            return;
        }

        foreach (explode(',', $storedPreferenceIds) as $preferenceId) {
            $preferenceId = trim($preferenceId);
            if ($this->isValidPreferenceId($preferenceId)) {
                $preferenceIds[$preferenceId] = $preferenceId;
            }
        }
    }

    /**
     * Persist a Checkout Pro preference ID without replacing previous attempts.
     *
     * @param WC_Order $order
     * @param mixed $preferenceId
     *
     * @return bool True when a new ID was persisted.
     */
    public function addPreferenceId(WC_Order $order, $preferenceId): bool
    {
        $preferenceId = (string) $preferenceId;
        if (!$this->isValidPreferenceId($preferenceId)) {
            return false;
        }

        $preferenceIds = $this->getPreferenceIds($order);
        if (in_array($preferenceId, $preferenceIds, true)) {
            return false;
        }

        $this->orderMeta->add($order, self::PREFERENCE_IDS, $preferenceId);
        $order->save();

        return true;
    }

    private function isValidPreferenceId(string $preferenceId): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $preferenceId) === 1;
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getTicketTransactionDetailsMeta(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::TICKET_TRANSACTION_DETAILS);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setTicketTransactionDetailsData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::TICKET_TRANSACTION_DETAILS, $value);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPixQrBase64Meta(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::MP_PIX_QR_BASE_64);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPixOnMeta(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PIX_ON);
    }

    /**
     * A conventional Pix QR was issued for this order through Payments. Its expiration is stored
     * only as the relative gateway setting, so this conservatively stays true after the QR expires.
     */
    public function hasConventionalPixPayment(WC_Order $order): bool
    {
        return (string) $this->getPixOnMeta($order) === '1' && $this->getPaymentIds($order) !== [];
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setPixQrBase64Data(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::MP_PIX_QR_BASE_64, $value);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPixQrCodeMeta(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::MP_PIX_QR_CODE);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setPixQrCodeData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::MP_PIX_QR_CODE, $value);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     */
    public function setPixExpirationDateData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::PIX_EXPIRATION_DATE, $value);
    }

    /**
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPixExpirationDateData(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::PIX_EXPIRATION_DATE);
    }

    /**
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setPixOnData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::PIX_ON, $value);
    }

    /**
     * Set custom metadata in the order
     *
     * @param WC_Order $order
     * @param mixed $data
     *
     * @return void
     */
    public function setCustomMetadata(WC_Order $order, $data): void
    {
        $installments = isset($data['installments']) ? (float) $data['installments'] : 0.0;
        $installmentAmount = isset($data['transaction_details']['installment_amount']) ? (float) $data['transaction_details']['installment_amount'] : 0.0;
        $totalPaidAmount = isset($data['transaction_details']['total_paid_amount']) ? (float) $data['transaction_details']['total_paid_amount'] : 0.0;
        $transactionAmount = isset($data['transaction_amount']) ? (float) $data['transaction_amount'] : 0.0;

        $this->setInstallmentsData($order, $installments);
        $this->setTransactionDetailsData($order, (string) $installmentAmount);
        $this->setTransactionAmountData($order, $transactionAmount);
        $this->setTotalPaidAmountData($order, $totalPaidAmount);
        $this->updatePaymentsOrderMetadata($order, $data);

        $order->save();
    }

    /**
     * Set currency ratio data in the order
     *
     * @param WC_Order $order
     * @param mixed $value
     *
     * @return void
     */
    public function setCurrencyRatioData(WC_Order $order, $value): void
    {
        $this->orderMeta->update($order, self::CURRENCY_RATIO, $value);
        $order->save();
    }

    /**
     * Get the list of refund IDs already applied to the order (refund deduplication barrier).
     *
     * The metadata is stored as a JSON-encoded array of strings. Legacy orders (meta
     * absent) and empty values resolve to an empty array. The return is always a
     * normalized array of strings.
     *
     * @param WC_Order $order
     *
     * @return array
     */
    public function getAppliedRefundIds(WC_Order $order): array
    {
        $raw = $this->orderMeta->get($order, self::APPLIED_REFUND_IDS, true);

        if (empty($raw)) {
            return [];
        }

        if (is_array($raw)) {
            $decoded = $raw;
        } else {
            $decoded = json_decode((string) $raw, true);
            if (!is_array($decoded)) {
                // Meta exists but is not a decodable JSON array (corrupted write or DB
                // truncation). Returning [] here means "no refund applied yet", which is
                // false and would let a later notification re-create every already-applied
                // refund. Log at error level so it surfaces in monitoring; still fall back
                // to [] because the value-based barrier (OrderStatus::refundedFlow) remains
                // as the dedup safety net.
                $this->logs->file->error(
                    'Corrupted applied-refund-ids meta on order ' . $order->get_id()
                    . '; expected JSON array, got: ' . (string) $raw,
                    __CLASS__
                );
                return [];
            }
        }

        return array_values(array_map('strval', $decoded));
    }

    /**
     * Approved payments recorded for the order, in insertion order (the database row id).
     *
     * One meta row per payment. When concurrent deliveries stored the same id twice, the first row wins. Rows
     * that are not a valid {id, type} pair are ignored.
     *
     * @param WC_Order $order
     *
     * @return array<int, array{id: string, type: string}>
     */
    public function getApprovedPayments(WC_Order $order): array
    {
        $payments = [];
        foreach ($this->orderMeta->getAllByInsertion($order, self::APPROVED_PAYMENT) as $value) {
            if (
                !is_array($value)
                || !isset($value['id'], $value['type'])
                || !is_string($value['id'])
                || !is_string($value['type'])
                || isset($payments[$value['id']])
            ) {
                continue;
            }
            $payments[$value['id']] = ['id' => $value['id'], 'type' => $value['type']];
        }

        return array_values($payments);
    }

    /**
     * Record an approved payment as its own meta row and return every approved payment of the order.
     *
     * Rows are only added, never rewritten, so two notifications that arrive together can never replace each
     * other's payment, with or without a lock. The list is read from the database after the insert: of two
     * concurrent writers, the later one always sees both rows. Nothing is added when the id is already listed.
     *
     * Returns null when nothing could be recorded: the write failed (logged) or the store cannot add the row
     * without a full order save (HPOS before WooCommerce 8.8). Never throws.
     *
     * @param WC_Order $order
     * @param string $paymentId
     * @param string $paymentType payment_type_id from Mercado Pago, or 'unknown'
     *
     * @return array<int, array{id: string, type: string}>|null
     */
    public function recordApprovedPayment(WC_Order $order, string $paymentId, string $paymentType): ?array
    {
        try {
            $order->read_meta_data(true);
            foreach ($this->getApprovedPayments($order) as $entry) {
                if ($entry['id'] === $paymentId) {
                    return $this->getApprovedPayments($order);
                }
            }

            // Internal bookkeeping: only the new row, never a full order save (no woocommerce_update_order).
            if (!$this->orderMeta->addWithoutOrderSave($order, self::APPROVED_PAYMENT, ['id' => $paymentId, 'type' => $paymentType])) {
                return null;
            }

            $order->read_meta_data(true);

            return $this->getApprovedPayments($order);
        } catch (\Throwable $e) {
            $this->logs->file->error(
                'Failed to persist approved payment ' . $paymentId . ' for order ' . $order->get_id()
                . ': ' . $e->getMessage(),
                __CLASS__
            );
            return null;
        }
    }

    /**
     * Append a refund ID to the applied-refunds list, guarding against duplicates.
     *
     * Reloads the order meta from the store (HPOS-safe) before evaluating the current
     * list, so concurrent notification/panel writes are observed. If the refund ID is
     * already present (strict string comparison), nothing is written. Otherwise the ID
     * is appended and the list is persisted as JSON before the caller completes the flow.
     *
     * HPOS approach: uses WC_Order CRUD methods exclusively (read_meta_data, update_meta_data,
     * save). Under HPOS these operate on wc_orders_meta; under legacy storage they use
     * wp_postmeta. No direct $wpdb query is needed because WC_Order::read_meta_data(true)
     * bypasses the in-memory cache and fetches fresh rows from whichever backend is active.
     *
     * Failure handling: this method never throws. The refund itself has already been
     * committed (MP + WooCommerce) by the time it runs, so a persistence failure here must
     * not abort the caller (e.g. a multi-payment loop) nor be swallowed by an outer catch.
     * Both failure modes are logged at error level and the value-based barrier in
     * OrderStatus::refundedFlow (totalRefundedMP <= totalRefundedWC) remains as the dedup
     * safety net for the next notification.
     *
     * @param WC_Order $order
     * @param string $refundId
     *
     * @return void
     */
    public function addAppliedRefundId(WC_Order $order, string $refundId): void
    {
        // Force a fresh read from the data store (HPOS-safe) before appending, so
        // concurrent notification/panel writes are observed.
        $order->read_meta_data(true);

        $appliedRefundIds = $this->getAppliedRefundIds($order);

        if (in_array($refundId, $appliedRefundIds, true)) {
            return;
        }

        $appliedRefundIds[] = $refundId;

        $encoded = wp_json_encode($appliedRefundIds);
        if ($encoded === false) {
            // Never persist a literal "false": a later json_decode would yield null and
            // getAppliedRefundIds would silently return [], wiping the whole dedup history.
            // Bail out keeping the previous (valid) meta value untouched.
            $this->logs->file->error(
                'Failed to JSON-encode applied refund ids for order ' . $order->get_id()
                . ' (refund_id=' . $refundId . '); keeping previous value',
                __CLASS__
            );
            return;
        }

        try {
            $this->orderMeta->update($order, self::APPLIED_REFUND_IDS, $encoded);
            $order->save();
        } catch (\Throwable $e) {
            $this->logs->file->error(
                'Failed to persist applied refund id ' . $refundId . ' for order '
                . $order->get_id() . ': ' . $e->getMessage(),
                __CLASS__
            );
        }
    }

    /**
     * Add a refunded amount to a payment's per-payment "[Refund X]" metadata.
     *
     * Source-of-truth write (PSW-4412): called by RefundHandler at panel-refund time, when the
     * exact payment and amount are known. Recording the amount here — instead of reconstructing it
     * later from an async notification — removes the need to tell a new order from a legacy one:
     * the notification only has to recognise the already-applied refund and skip it.
     *
     * Increments the existing "[Refund X]" segment in place, preserving every other stored field,
     * and reloads meta first (HPOS-safe) so a concurrent notification write is observed. Never
     * throws — a persistence failure is logged and swallowed so a transient DB error cannot abort
     * the refund flow; the WooCommerce order-level refunded total (get_total_refunded) remains the
     * authoritative record.
     *
     * @param WC_Order $order
     * @param string $paymentId
     * @param float $amount amount refunded from this payment, in the MP account currency
     *
     * @return void
     */
    public function addRefundedAmountToPayment(WC_Order $order, string $paymentId, float $amount): void
    {
        if ($amount <= 0) {
            return;
        }

        // Force a fresh read (HPOS-safe) before updating so a concurrent notification write is observed.
        $order->read_meta_data(true);

        $metaKey = PaymentMetadata::getPaymentMetaKey($paymentId);
        $stored  = (string) $order->get_meta($metaKey);

        if ($stored === '' || strpos($stored, '[Refund') === false) {
            // No per-payment metadata (or no [Refund] segment) to increment yet: the payment-details
            // sync has not run for this payment. The order-level refunded total still records the
            // refund, so bail out without corrupting the stored string.
            $this->logs->file->info(
                'No payment metadata to update refunded amount for payment ' . $paymentId
                . ' on order ' . $order->get_id(),
                __CLASS__
            );
            return;
        }

        $paymentData     = PaymentMetadata::extractPaymentDataFromMeta($stored);
        $previousRefund  = (float) ($paymentData->refund ?? 0);
        $newRefunded     = $previousRefund + $amount;

        // Replace only the [Refund X] segment, preserving every other stored field. The pattern is
        // static and $stored is guaranteed to contain a [Refund ...] segment (checked above), so
        // preg_replace always returns the updated string; the `?? $stored` is a defensive no-op that
        // keeps the value untouched in the impossible event of a PCRE failure.
        $updated = preg_replace(
            '/\[Refund [^\]]*\]/',
            sprintf('[Refund %s]', $newRefunded),
            $stored,
            1
        ) ?? $stored;

        try {
            $this->orderMeta->update($order, $metaKey, $updated);
            $this->logs->file->info(
                sprintf(
                    'Recorded refund amount %s on payment %s at refund time; [Refund] %s -> %s (order %s)',
                    $amount,
                    preg_replace('/[\r\n\t]/', '', $paymentId),
                    $previousRefund,
                    $newRefunded,
                    $order->get_id()
                ),
                __CLASS__
            );
        } catch (\Throwable $e) {
            // Log only the exception class, never getMessage(): a wpdb/PDO exception can embed the
            // failing SQL in the message and leak it into centralized logs.
            $this->logs->file->error(
                'Failed to persist refunded amount for payment ' . $paymentId
                . ' on order ' . $order->get_id() . '; exception type: ' . get_class($e),
                __CLASS__
            );
        }
    }

    /**
     * Raise only the per-payment refund segment after a validated remote snapshot.
     * Use the observed local value as a floor and verify the saved value.
     * Serialize repair writes for the same order/payment. Other refund writers
     * retain their existing paths (PSW-4413).
     */
    public function replaceRefundedAmountForPayment(
        WC_Order $order,
        string $paymentId,
        float $remoteTotal,
        array $payment
    ): bool {
        if (!is_finite($remoteTotal) || $remoteTotal < 0) {
            return false;
        }

        $lock = null;
        try {
            $lock = $this->refundReconciliationLock->acquire($order->get_id(), $paymentId);
            if ($lock === null) {
                return false;
            }

            $order->read_meta_data(true);
            $key = PaymentMetadata::getPaymentMetaKey($paymentId);
            $stored = (string) $order->get_meta($key);
            $localTotal = $stored === '' ? 0 : (float) (PaymentMetadata::extractPaymentDataFromMeta($stored)->refund ?? 0);
            $total = max($localTotal, $remoteTotal);

            if ($stored === '') {
                $updated = PaymentMetadata::formatPaymentMetadata($payment, $total);
            } elseif (preg_match('/\[Refund [^\]]*\]/', $stored)) {
                $updated = preg_replace('/\[Refund [^\]]*\]/', '[Refund ' . $total . ']', $stored, 1);
            } else {
                $updated = $stored . '/[Refund ' . $total . ']';
            }
            // A fixed, linear pattern should not fail in normal operation. Keep the
            // guard for PCRE resource errors that cannot be reliably unit-tested.
            // @codeCoverageIgnoreStart
            if ($updated === null) {
                return false;
            }
            // @codeCoverageIgnoreEnd
            if ($updated === $stored) {
                return true;
            }

            $this->orderMeta->update($order, $key, $updated);
            $order->read_meta_data(true);
            return (string) $order->get_meta($key) === $updated;
        } catch (\Throwable $e) {
            $this->logs->file->error('Refund reconciliation write failed: ' . get_class($e), __CLASS__);
            return false;
        } finally {
            if ($lock !== null && !$this->refundReconciliationLock->release($lock)) {
                $this->logs->file->error('Refund reconciliation lock release failed', __CLASS__);
            }
        }
    }

    /**
     * Update an order's payments metadata
     *
     * @param WC_Order $order
     * @param array $paymentData
     *
     * @return void
     */
    public function updatePaymentsOrderMetadata(WC_Order $order, array $paymentData): void
    {
        $this->initializePaymentMetadata($order, $paymentData);
        $this->updatePaymentDetails($order, $paymentData);
        $this->updateLatestPaymentId($order);
        $this->addFeeDetails($order, $paymentData);
        // Use extractPaymentId for null-safety — consistent with initializePaymentMetadata.
        $paymentId = $this->extractPaymentId($paymentData);
        if ($paymentId !== null) {
            $this->setMercadoPagoPaymentId($order, [$paymentId]);
        }
    }

    /**
     * Set payment id in the order
     *
     * @param WC_Order $order
     * @param array $paymentsId [1234567890]
     *
     * @example Mercado Pago - Payment 1234567890
     *
     * @return void
     */
    public function setMercadoPagoPaymentId(WC_Order $order, array $paymentsId)
    {
        $paymentsIdMetadata = $this->getPaymentsIdMeta($order);

        if (empty($paymentsIdMetadata)) {
            $this->setPaymentsIdData($order, implode(', ', $paymentsId));
        }

        foreach ($paymentsId as $paymentId) {
            $date                  = Date::getNowDate('Y-m-d H:i:s');
            $paymentDetailKey      = self::MERCADOPAGO_PAYMENT . " $paymentId";
            $paymentDetailMetadata = $this->orderMeta->get($order, $paymentDetailKey);

            if (empty($paymentDetailMetadata)) {
                $this->orderMeta->update($order, $paymentDetailKey, "[Date $date]");
            }
        }
    }

    /**
     * Initialize payment metadata if not exists
     *
     * @param WC_Order $order
     * @param array $paymentData
     *
     * @return void
     */
    private function initializePaymentMetadata(WC_Order $order, array $paymentData): void
    {
        $paymentsIdMetadata = $this->getPaymentsIdMeta($order);

        if (empty($paymentsIdMetadata)) {
            $paymentId = $this->extractPaymentId($paymentData);
            if (!empty($paymentId)) {
                $this->setPaymentsIdData($order, $paymentId);
            }
        }
    }

    /**
     * Extract payment ID from payment data array safely
     *
     * Handles both associative arrays ['id' => '123'] and indexed arrays ['123']
     *
     * @param array $paymentData
     *
     * @return string|null
     */
    private function extractPaymentId(array $paymentData): ?string
    {
        if (isset($paymentData['id']) && !empty($paymentData['id'])) {
            return (string) $paymentData['id'];
        }

        if (isset($paymentData[0]) && !empty($paymentData[0]) && is_numeric($paymentData[0])) {
            return (string) $paymentData[0];
        }

        $this->logs->file->error('Invalid payment data format in extractPaymentId', 'OrderMetadata', $paymentData);

        return null;
    }

    /**
     * Update payment details with new payment information
     *
     * @param WC_Order $order
     * @param array $paymentData
     *
     * @return void
     */
    private function updatePaymentDetails(WC_Order $order, array $paymentData): void
    {
        $paymentDetailKey = self::PAYMENT_DETAILS;
        $paymentDetailValue = $this->formatPaymentDetail($paymentData);
        $existingMetadata = $this->orderMeta->get($order, $paymentDetailKey);

        if (!empty($existingMetadata)) {
            $paymentDetailValue = $existingMetadata . ",\n" . $paymentDetailValue;
        }

        if (!empty($paymentDetailValue)) {
            $this->orderMeta->update($order, $paymentDetailKey, $paymentDetailValue);
        }
    }

    /**
     * Format payment detail string
     *
     * @param array $paymentData
     *
     * @return string
     */
    private function formatPaymentDetail(array $paymentData): string
    {
        $paymentId = $paymentData['id'] ?? null;
        $dateCreated = $paymentData['date_created'] ?? null;

        if (empty($paymentId) || empty($dateCreated)) {
            return '';
        }

        return "{$paymentId}: {$dateCreated}";
    }

    /**
     * Update the latest payment ID in metadata
     *
     * @param WC_Order $order
     *
     * @return void
     */
    private function updateLatestPaymentId(WC_Order $order): void
    {
        $paymentDetails = $this->getPaymentDetails($order);

        if (count($paymentDetails) <= 1) {
            return;
        }

        $latestPayment = $this->findLatestPayment($paymentDetails);

        if ($latestPayment !== null) {
            $latestPayment = PaymentMetadata::preserveOrderPaymentIds(
                $this->orderMeta->get($order, self::PAYMENTS_IDS, false),
                $latestPayment
            );
            $this->orderMeta->update($order, self::PAYMENTS_IDS, $latestPayment);
        }
    }

    /**
     * Add fee details to the order metadata
     *
     * @param WC_Order $order
     * @param array $paymentData
     *
     * @example mercadopago_fee: 3.3
     *
     * @return void
     */
    private function addFeeDetails(WC_Order $order, array $paymentData): void
    {
        $feeDetails = $paymentData['fee_details'] ?? [];

        if (empty($feeDetails)) {
            return;
        }

        foreach ($feeDetails as $feeDetail) {
            if (is_array($feeDetail) && isset($feeDetail['type'], $feeDetail['amount'])) {
                $this->orderMeta->update($order, $feeDetail['type'], $feeDetail['amount']);
            } else {
                $this->logs->file->error('Invalid fee detail format', 'OrderMetadata', $feeDetail);
            }
        }
    }

    /**
     * Get payment details from metadata
     *
     * @param WC_Order $order
     *
     * @return array
     */
    private function getPaymentDetails(WC_Order $order): array
    {
        $paymentDetailKey = self::PAYMENT_DETAILS;
        $paymentDetailValue = $this->orderMeta->get($order, $paymentDetailKey);

        return explode(",\n", $paymentDetailValue);
    }

    /**
     * Find the latest payment based on date
     *
     * @param array $paymentDetails
     *
     * @return string|null
     */
    private function findLatestPayment(array $paymentDetails): ?string
    {
        if (empty($paymentDetails)) {
            return '';
        }

        $latestPayment = '';
        $latestDate = '';
        foreach ($paymentDetails as $payment) {
            $parts = explode(': ', $payment);
            if (count($parts) !== 2) {
                $this->logs->file->error('Failed to get previous payments. Invalid format', 'OrderMetadata', ['payment' => $payment]);
                return null;
            }

            [$id, $date] = $parts;

            if (empty($latestDate) || strtotime($date) > strtotime($latestDate)) {
                $latestDate = $date;
                $latestPayment = $id;
            }
        }

        return $latestPayment;
    }

    /** Writes validated domain facts without manufacturing a Payments response. */
    public function setFastPaymentsTransactionData(WC_Order $order, array $transaction, float $ratio): void
    {
        $order->update_meta_data(self::CHECKOUT, 'custom');
        $order->update_meta_data(self::CHECKOUT_TYPE, 'super_token');
        $order->update_meta_data(self::MP_TRANSACTION_AMOUNT, $transaction['amount']);
        if ($transaction['charged_amount'] !== null) {
            $order->update_meta_data(self::MP_TOTAL_PAID_AMOUNT, $transaction['charged_amount']);
        } else {
            $order->delete_meta_data(self::MP_TOTAL_PAID_AMOUNT);
        }
        if ($transaction['installments'] !== null) {
            $order->update_meta_data(self::MP_INSTALLMENTS, $transaction['installments']);
        } else {
            $order->delete_meta_data(self::MP_INSTALLMENTS);
        }
        // Orders does not supply an authoritative per-installment amount.
        $order->delete_meta_data(self::MP_TRANSACTION_DETAILS);
        $order->update_meta_data(self::CURRENCY_RATIO, (string) $ratio);
        $prefix = 'Mercado Pago - ' . $transaction['transaction_reference'] . ' - ';
        foreach (['payment_method_id', 'payment_type_id', 'installments', 'last_four_digits'] as $field) {
            if ($transaction[$field] !== null) {
                $order->update_meta_data($prefix . ($field === 'last_four_digits' ? 'card_last_four_digits' : $field), $transaction[$field]);
            }
        }
        $order->save();
    }

    /**
     * Set supertoken metadata in the order
     *
     * @param WC_Order $order
     * @param mixed $data
     * @param mixed $transactionMetadata
     *
     * @return void
     */
    public function setSupertokenMetadata(WC_Order $order, $data, $transactionMetadata): void
    {
        if (isset($data['installments']) && isset($data['transaction_details']['installment_amount']) && $data['transaction_details']['installment_amount'] > 0) {
            $installments      = (float) $data['installments'];
            $installmentAmount = (float) $data['transaction_details']['installment_amount'];

            $this->setInstallmentsData($order, $installments);
            $this->setTransactionDetailsData($order, (string) $installmentAmount);
        }

        $totalPaidAmount   = (float) $data['transaction_details']['total_paid_amount'];
        $transactionAmount = (float) $data['transaction_amount'];

        $this->setTransactionAmountData($order, $transactionAmount);
        $this->setTotalPaidAmountData($order, $totalPaidAmount);
        $this->updatePaymentsOrderMetadata($order, ['id' => $data['id']]);
        $this->setCheckoutDetails($order, $transactionMetadata);
        $order->save();
    }

    /**
     * Set checkout details in the order
     *
     * @param WC_Order $order
     * @param mixed $transactionMetadata
     *
     * @return void
     */
    private function setCheckoutDetails(WC_Order $order, $transactionMetadata): void
    {
        $this->orderMeta->update($order, self::CHECKOUT, $transactionMetadata->checkout);
        $this->orderMeta->update($order, self::CHECKOUT_TYPE, $transactionMetadata->checkout_type);
    }

    /**
     * Update an order's payments metadata
     *
     * @param WC_Order $order
     * @param string $value
     *
     * @return void
     */
    public function markPaymentAsBlocks(WC_Order $order, string $value)
    {
        $this->orderMeta->update($order, self::BLOCKS_PAYMENT, $value);
    }

    /**
     * Update an order's payments metadata
     *
     * @param WC_Order $order
     *
     * @return mixed
     */
    public function getPaymentBlocks(WC_Order $order)
    {
        return $this->orderMeta->get($order, self::BLOCKS_PAYMENT);
    }

    public function syncRetryDelayed(WC_Order $order): bool
    {
        return (int) $order->get_meta(self::SYNC_RETRY_AFTER) > time();
    }

    public function clearSyncCronErrors(WC_Order $order): void
    {
        $order->delete_meta_data(self::SYNC_CRON_ERROR);
        $order->delete_meta_data(self::SYNC_RETRY_AFTER);
        $order->save_meta_data();
    }

    private function getSyncCronErrorCountValue(WC_Order $order): int
    {
        $errorCount = $this->orderMeta->get($order, self::SYNC_CRON_ERROR);
        if ($errorCount === null || empty($errorCount)) {
            return 0;
        }
        return $errorCount;
    }

    public function incrementSyncCronErrorCount(WC_Order $order): void
    {
        $errorCount = $this->getSyncCronErrorCountValue($order);
        if ($errorCount === 0) {
            $this->orderMeta->add($order, self::SYNC_CRON_ERROR, 1);
        } else {
            $this->orderMeta->update($order, self::SYNC_CRON_ERROR, (int) $errorCount + 1);
        }
        if ($errorCount >= 2) {
            $order->update_meta_data(self::SYNC_RETRY_AFTER, time() + self::SYNC_RETRY_COOLDOWN_SECONDS);
        }
        $order->save();
    }

    public function getSyncCronErrorCount(WC_Order $order): int
    {
        return $this->getSyncCronErrorCountValue($order);
    }

    public function updateOrderCustomFieldsAfterSync(WC_Order $order, array $paymentsData): void
    {
        $paymentIds = array_column($paymentsData, 'id');
        $this->setPaymentsIdData($order, PaymentMetadata::joinPaymentIds($paymentIds));

        $this->updatePaymentCustomFields($order, $paymentsData);
    }

    public function updateOrderCustomFieldsAfterReconciliation(WC_Order $order, array $paymentsData): bool
    {
        if (!$this->replacePaymentIds($order, array_column($paymentsData, 'id'))) {
            return false;
        }

        $this->updatePaymentCustomFields($order, $paymentsData);

        return true;
    }

    private function updatePaymentCustomFields(WC_Order $order, array $paymentsData): void
    {

        foreach ($paymentsData as $payment) {
            $metaPrefix = 'Mercado Pago - ' . $payment['id'];

            $mappedPayment = [
                'total_amount' => $payment['transaction_amount'] ?? 0,
                'payment_type_id' => $payment['payment_type_id'] ?? '',
                'payment_method_id' => $payment['payment_method_id'] ?? '',
                'paid_amount' => $payment['transaction_details']['total_paid_amount'] ?? 0,
                'coupon_amount' => $payment['coupon_amount'] ?? 0,
                'refunded_amount' => $payment['transaction_amount_refunded'] ?? 0,
            ];

            if (strpos($mappedPayment['payment_type_id'], 'card') !== false) {
                $this->orderMeta->update($order, $metaPrefix . PaymentMetadata::INSTALLMENTS_META_SUFFIX, $payment['installments'] ?? 0);
                $this->orderMeta->update($order, $metaPrefix . PaymentMetadata::INSTALLMENT_AMOUNT_META_SUFFIX, $payment['transaction_details']['installment_amount'] ?? 0);
                $this->orderMeta->update($order, $metaPrefix . PaymentMetadata::TRANSACTION_AMOUNT_META_SUFFIX, $payment['transaction_amount'] ?? 0);
                $this->orderMeta->update($order, $metaPrefix . PaymentMetadata::TOTAL_PAID_AMOUNT_META_SUFFIX, $payment['transaction_details']['total_paid_amount'] ?? 0);

                if (isset($payment['card']) && !empty($payment['card']['last_four_digits'])) {
                    $this->orderMeta->update($order, $metaPrefix . PaymentMetadata::CARD_LAST_FOUR_DIGITS_META_SUFFIX, $payment['card']['last_four_digits']);
                }
            }

            $this->orderMeta->update(
                $order,
                PaymentMetadata::getPaymentMetaKey($payment['id']),
                PaymentMetadata::formatPaymentMetadata($mappedPayment, $mappedPayment['refunded_amount'])
            );
        }

        $order->save();
    }

    /**
     * Check if metadata field exists
     *
     * @param WC_Order $order
     * @param string $key
     * @param string $value
     *
     * @return bool
    */
    public function hasMetadataField(WC_Order $order, string $key, string $value): bool
    {
        $existingMetadata = $order->get_meta($key);
        return !empty($existingMetadata) && strpos($existingMetadata, $value) !== false;
    }

    /**
     * Get metadata field value
     *
     * @param WC_Order $order
     * @param string $key
     * @param string $value
     *
     * @return string|false
    */
    public function getMetadataFieldValue(WC_Order $order, string $key, string $value)
    {
        $existingMetadata = $order->get_meta($key);
        if (!empty($existingMetadata) && preg_match('/\[' . $value . ' ([0-9.]+)\]/', $existingMetadata, $matches)) {
            return $matches[1];
        }
        return false;
    }
}
