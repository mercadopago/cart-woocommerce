<?php

namespace MercadoPago\Woocommerce\Order;

use MercadoPago\Woocommerce\Helpers\Numbers;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

final class PaymentAttempt
{
    public const MAX_NOTIFICATION_PAYMENTS = 10;

    public static function record(WC_Order $order, string $kind, string $id, array $terms): void
    {
        if ($id === '') {
            return;
        }
        try {
            $terms['order_id'] = (string) $order->get_id();
            $order->update_meta_data(self::key($kind, $id), $terms);
            $order->save_meta_data();
        } catch (\Throwable $exception) {
            // The provider already accepted this request. Preserve its response and
            // the gateway's normal ID persistence so checkout cannot repeat a debit.
            wc_get_logger()->error('Payment attempt evidence could not be saved', ['source' => 'mercadopago']);
        }
    }

    public static function recordSubscription(WC_Order $order, string $id, array $transaction, bool $testMode): void
    {
        self::record($order, 'payment', $id, [
            'reference' => $transaction['external_reference'],
            'currency' => $transaction['currency'],
            'test_mode' => $testMode,
            'subscription' => true,
            'amount' => $transaction['amount'],
            'ratio' => (float) ($order->get_meta(OrderMetadata::CURRENCY_RATIO) ?: 1),
        ]);
    }

    public static function terms(WC_Order $order, string $kind, string $id): array
    {
        $terms = $order->get_meta(self::key($kind, $id));
        return is_array($terms) ? $terms : [];
    }

    public static function findOrderForNotification(array $notification): ?WC_Order
    {
        $keys = [];
        if (!empty($notification['preference_id']) && is_string($notification['preference_id'])) {
            $keys[] = self::key('preference', $notification['preference_id']);
        }
        $payments = $notification['payments_details'] ?? $notification['payments'] ?? [$notification];
        if (count((array) $payments) > self::MAX_NOTIFICATION_PAYMENTS) {
            return null;
        }
        foreach ((array) $payments as $payment) {
            $id = (string) (((array) $payment)['id'] ?? '');
            if (ctype_digit($id)) {
                $keys[] = self::key('payment', $id);
            }
        }
        if (!$keys) {
            return null;
        }
        $query = ['relation' => 'OR'];
        foreach (array_unique($keys) as $key) {
            $query[] = ['key' => $key, 'compare' => 'EXISTS'];
        }
        $orders = wc_get_orders(['limit' => 2, 'meta_query' => $query]);
        if (count($orders) !== 1 || !$orders[0] instanceof WC_Order) {
            return null;
        }
        $order = $orders[0];
        foreach ($keys as $key) {
            $terms = $order->get_meta($key);
            if (
                is_array($terms) && ($terms['order_id'] ?? '') === (string) $order->get_id()
                && ($terms['reference'] ?? '') === $notification['external_reference']
            ) {
                return $order;
            }
        }
        return null;
    }

    private static function key(string $kind, string $id): string
    {
        return '_mp_attempt_' . $kind . '_' . hash('sha256', $id);
    }

    /**
     * Transaction principal excludes buyer financing interest. Provider-funded coupons
     * reduce the cash paid by the buyer without reducing the principal of the sale.
     */
    public static function settled(array $payments, array $terms): bool
    {
        $currency = $terms['currency'] ?? '';
        $required = self::minorUnits($terms['amount'] ?? null, $currency);
        if ($required === null || $required <= 0) {
            return false;
        }
        $seen = [];
        $covered = 0;
        foreach ($payments as $payment) {
            $id = (string) ($payment['id'] ?? '');
            if (($payment['status'] ?? null) !== 'approved' || isset($seen[$id])) {
                continue;
            }
            if ($id === '' || ($payment['currency_id'] ?? '') !== $currency) {
                return false;
            }
            $principal = self::minorUnits($payment['transaction_amount'] ?? null, $currency);
            $refund = self::minorUnits($payment['transaction_amount_refunded'] ?? null, $currency);
            $details = (array) ($payment['transaction_details'] ?? []);
            $paid = self::minorUnits($details['total_paid_amount'] ?? null, $currency);
            $coupon = self::minorUnits($payment['coupon_amount'] ?? 0, $currency);
            if ($principal === null || $refund === null || $paid === null || $coupon === null || $refund > $principal) {
                return false;
            }
            $seen[$id] = true;
            $covered += max(0, min($principal, $paid + $coupon) - $refund);
        }
        return $covered >= $required;
    }

    private static function minorUnits($amount, string $currency): ?int
    {
        if (!preg_match('/^[A-Z]{3}$/D', $currency) || !is_numeric($amount) || !is_finite((float) $amount) || $amount < 0) {
            return null;
        }
        $scaled = (float) $amount * (10 ** Numbers::getDecimalsForCurrency($currency));
        if ($scaled >= PHP_INT_MAX || abs(round($scaled) - $scaled) > 0.000001) {
            return null;
        }
        return (int) round($scaled);
    }
}
