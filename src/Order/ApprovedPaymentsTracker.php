<?php

namespace MercadoPago\Woocommerce\Order;

use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use MercadoPago\Woocommerce\SuperToken\TransactionResult;
use Throwable;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Records the approved payments of an order and counts each one that arrives after the first.
 *
 * An order can receive more than one approved payment, for example a conventional Pix paid after the buyer
 * paid the same order again with another method. The order status is not changed here: each approved payment
 * is stored as its own `_mp_approved_payment` row, and every payment after the first (by insertion order)
 * sends `mp_order_multiple_approved_payments` once. No lock is needed: rows are only added, and the writer
 * that inserts last always reads every row. Never throws, so the notification answer stays unchanged.
 */
class ApprovedPaymentsTracker
{
    private const METRIC = 'mp_order_multiple_approved_payments';

    /** Stands for the confirmed Smart Pix approval, an Orders payment that has no Payments id. */
    public const SMART_PIX_ENTRY = 'smart_pix';

    private OrderMetadata $orderMetadata;

    private ApprovedPaymentEventMarker $marker;

    public function __construct(OrderMetadata $orderMetadata, ?ApprovedPaymentEventMarker $marker = null)
    {
        $this->orderMetadata = $orderMetadata;
        $this->marker        = $marker ?? new ApprovedPaymentEventMarker();
    }

    /**
     * @param WC_Order $order
     * @param mixed $data Payment, merchant order or Core notification payload already fetched by the caller.
     */
    public function record(WC_Order $order, $data): void
    {
        try {
            $this->recordPayments($order, $this->approvedPayments($data));
        } catch (Throwable $exception) {
            // Observability only: a failure here never changes the order or the notification answer.
        }
    }

    /**
     * Lists the Smart Pix approval once the Orders attempt is confirmed paid, so a conventional payment
     * approved before or after it is counted (`<type>_to_smart_pix` or `smart_pix_to_<type>`).
     */
    public function recordSmartPixApproval(WC_Order $order): void
    {
        try {
            $this->recordPayments($order, [self::SMART_PIX_ENTRY => self::SMART_PIX_ENTRY]);
        } catch (Throwable $exception) {
            // Observability only.
        }
    }

    /** Lists an authenticated Fast Payments approval without interpreting Orders as a Payments payload. */
    public function recordTransactionApproval(WC_Order $order, TransactionResult $transaction): void
    {
        if ($transaction->state() !== 'confirmed' || !TransactionReferences::isOrderPaymentId($transaction->transactionReference())) {
            return;
        }
        try {
            $data = $transaction->toArray();
            $type = $data['payment_type_id'] ?? '';
            $this->recordPayments($order, [$transaction->transactionReference() => is_string($type) && $type !== '' ? $type : 'unknown']);
        } catch (Throwable $exception) {
            // Observability only.
        }
    }

    /**
     * Records each payment, then counts every payment listed after the first. Every extra payment seen is
     * claimed, not only this notification's: of two concurrent writers the later one always sees both rows,
     * and the once-only marker keeps a payment from being counted twice by either of them or by a redelivery.
     *
     * @param array<int|string, string> $payments payment id => payment type
     */
    private function recordPayments(WC_Order $order, array $payments): void
    {
        $orderId = (int) $order->get_id();
        if ($payments === [] || $orderId <= 0) {
            return;
        }

        $listed = null;
        foreach ($payments as $paymentId => $paymentType) {
            $recorded = $this->orderMetadata->recordApprovedPayment($order, (string) $paymentId, $paymentType);
            if ($recorded !== null) {
                $listed = $recorded;
            }
        }

        if ($listed === null || count($listed) < 2) {
            return;
        }

        $first = $listed[0];
        foreach (array_slice($listed, 1) as $extra) {
            if (!$this->marker->claim($orderId, $extra['id'])) {
                continue;
            }

            Datadog::getInstance()->sendEvent(
                self::METRIC,
                'approved',
                $this->combination($first['type'], $extra['type']),
                $this->paymentMethod($order),
                [
                    'payment_type'          => $extra['type'],
                    'previous_payment_type' => $first['type'],
                ]
            );
        }
    }

    /**
     * The metric payment_method: the order checkout_type, or the order gateway when it is missing.
     *
     * Only the Super Token flow stores checkout_type on the order, so without the gateway every other
     * method arrived as N/A. The shared getCheckoutType stays unchanged because the refund metrics use it.
     */
    private function paymentMethod(WC_Order $order): ?string
    {
        $checkoutType = $this->orderMetadata->getCheckoutType($order);
        if ($checkoutType !== null) {
            return $checkoutType;
        }

        /** @var mixed $gateway The WooCommerce property is filterable. */
        $gateway = $order->get_payment_method();

        return is_string($gateway) && $gateway !== '' ? $gateway : null;
    }

    /**
     * The payment types as one value, sent in the metric message.
     *
     * Datadog keeps only a fixed set of tag keys for this metric, and payment_type / previous_payment_type
     * in details arrived as N/A. The message is one of the indexed keys, so the pair travels there.
     */
    private function combination(string $previousType, string $paymentType): string
    {
        return $previousType . '_to_' . $paymentType;
    }

    /**
     * Approved payments of a payment, a merchant order (IPN) or a Core notification (`payments_details`).
     *
     * @param mixed $data
     *
     * @return array<int|string, string> payment id => payment type
     */
    private function approvedPayments($data): array
    {
        if (!is_array($data)) {
            return [];
        }

        if (isset($data['payments_details']) && is_array($data['payments_details'])) {
            $payments = $data['payments_details'];
        } elseif (isset($data['payments']) && is_array($data['payments'])) {
            $payments = $data['payments'];
        } else {
            $payments = [$data];
        }

        $approved = [];
        foreach ($payments as $payment) {
            if (!is_array($payment) || ($payment['status'] ?? null) !== 'approved') {
                continue;
            }

            $id = $payment['id'] ?? null;
            $id = is_int($id) ? (string) $id : (is_string($id) ? $id : '');
            if (!ctype_digit($id) || isset($approved[$id])) {
                continue;
            }

            $type = $payment['payment_type_id'] ?? '';
            $approved[$id] = is_string($type) && $type !== '' ? $type : 'unknown';
        }

        return $approved;
    }
}
