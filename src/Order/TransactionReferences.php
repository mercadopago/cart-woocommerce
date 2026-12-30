<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\Order;

use WC_Meta_Data;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

/** Reads identifiers without treating an index or prefix as proof of ownership. */
final class TransactionReferences
{
    public const ORDER_IDS_META_KEY = '_Mercado_Pago_Order_IDs';

    public const RECOVERY_ORDER_IDS_META_KEY = '_mp_fast_payments_recovery_orders';

    /** One row per recovery reference: the attempt's amount, currency and quote when it was saved. */
    public const RECOVERY_CONTEXTS_META_KEY = '_mp_fast_payments_recovery_contexts';

    /** One row per charge accepted at checkout without a final result: its payment title, and whether it took the order out of failed. */
    public const UNSETTLED_CHARGES_META_KEY = '_mp_fast_payments_unsettled_charges';

    /** @return array<string, string> Payment title of each accepted charge that still has no final result. */
    public static function unsettledCharges(WC_Order $order): array
    {
        return array_column(self::unsettledRows($order), 'payment_method_title', 'order_reference');
    }

    public static function reopenedOrder(WC_Order $order, string $reference): bool
    {
        return array_column(self::unsettledRows($order), 'reopened', 'order_reference')[$reference] ?? false;
    }

    /** Replaces the mark of this charge; the caller saves the order. */
    public static function markUnsettledCharge(WC_Order $order, string $reference, string $title, bool $reopened): void
    {
        self::forgetUnsettledCharge($order, $reference);
        $order->add_meta_data(self::UNSETTLED_CHARGES_META_KEY, [
            'order_reference' => $reference, 'payment_method_title' => $title, 'reopened' => $reopened,
        ]);
    }

    /** @return array<int, array{order_reference: string, payment_method_title: string, reopened: bool}> */
    private static function unsettledRows(WC_Order $order): array
    {
        $rows = [];
        foreach ($order->get_meta(self::UNSETTLED_CHARGES_META_KEY, false) as $entry) {
            $value = self::value($entry);
            if (is_array($value) && self::isOrderId($value['order_reference'] ?? null)) {
                $rows[] = [
                    'order_reference' => $value['order_reference'],
                    'payment_method_title' => (string) ($value['payment_method_title'] ?? ''),
                    'reopened' => ($value['reopened'] ?? false) === true,
                ];
            }
        }
        return $rows;
    }

    /**
     * Payment title of every charge the provider accepted and this order has not settled, or '' when unknown.
     * The mark and the recovery reference are written separately: either one is enough. A reference saved with
     * the refusal that checkout received only waits to be linked.
     *
     * @return array<string, string>
     */
    public static function acceptedCharges(WC_Order $order): array
    {
        $refused = array_column(array_filter(array_map([self::class, 'value'], $order->get_meta(self::RECOVERY_CONTEXTS_META_KEY, false)),
            static function ($row): bool {
                return is_array($row) && ($row['refused'] ?? false) === true;
            }), 'order_reference');
        return self::unsettledCharges($order) + array_fill_keys(array_diff(self::recoveryOrderIds($order), $refused), '');
    }

    /** @return string[] Every reference of this order that an authenticated read must link or settle. */
    public static function pendingReads(WC_Order $order): array
    {
        return array_values(array_unique(array_merge(array_keys(self::unsettledCharges($order)), self::recoveryOrderIds($order))));
    }

    /** Drops the mark of one settled charge; the caller saves the order. */
    public static function forgetUnsettledCharge(WC_Order $order, string $reference): void
    {
        self::deleteRows($order, self::UNSETTLED_CHARGES_META_KEY, $reference);
    }

    /** @return string[] References awaiting authenticated reconciliation. */
    public static function recoveryOrderIds(WC_Order $order): array
    {
        return array_values(array_unique(array_merge(
            self::orderIds($order->get_meta(self::RECOVERY_ORDER_IDS_META_KEY, false)),
            array_column(self::recoveryContextRows($order), 'order_reference')
        )));
    }

    /** @return array{order_reference: string, amount: string, currency: string, ratio: float, native_currency: string}|null */
    public static function recoveryContext(WC_Order $order, string $reference): ?array
    {
        foreach (self::recoveryContextRows($order) as $row) {
            if ($row['order_reference'] === $reference) {
                return $row;
            }
        }
        return null;
    }

    /** Drops a consumed recovery reference and its saved context; the caller saves the order. */
    public static function forgetRecovery(WC_Order $order, string $reference): void
    {
        self::deleteRows($order, self::RECOVERY_ORDER_IDS_META_KEY, $reference);
        self::deleteRows($order, self::RECOVERY_CONTEXTS_META_KEY, $reference);
    }

    /** Deletes the saved rows of one reference. WooCommerce only deletes metadata by value from 7.7. */
    private static function deleteRows(WC_Order $order, string $key, string $reference): void
    {
        foreach ($order->get_meta($key, false) as $entry) {
            $value = self::value($entry);
            $id = $entry instanceof WC_Meta_Data ? (int) ($entry->get_data()['id'] ?? 0) : 0;
            if ($id > 0 && (is_array($value) ? $value['order_reference'] ?? null : $value) === $reference) {
                $order->delete_meta_data_by_mid($id);
            }
        }
    }

    /** @return mixed */
    private static function value($entry)
    {
        return $entry instanceof WC_Meta_Data ? ($entry->get_data()['value'] ?? null) : $entry;
    }

    /** @return array<int, array{order_reference: string, amount: string, currency: string, ratio: float, native_currency: string}> */
    private static function recoveryContextRows(WC_Order $order): array
    {
        $rows = [];
        foreach ($order->get_meta(self::RECOVERY_CONTEXTS_META_KEY, false) as $entry) {
            $value = self::value($entry);
            $ratio = is_array($value) ? ($value['ratio'] ?? null) : null;
            if (!is_array($value) || !self::isOrderId($value['order_reference'] ?? null)
                || !is_string($value['amount'] ?? null) || preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/D', $value['amount']) !== 1
                || !is_string($value['currency'] ?? null) || preg_match('/\A[A-Z]{3}\z/D', $value['currency']) !== 1
                || !is_string($value['native_currency'] ?? null) || preg_match('/\A[A-Z]{3}\z/D', $value['native_currency']) !== 1
                || (!is_float($ratio) && !is_int($ratio)) || !is_finite((float) $ratio) || $ratio <= 0) {
                continue;
            }
            $rows[] = ['order_reference' => $value['order_reference'], 'amount' => $value['amount'], 'currency' => $value['currency'],
                'ratio' => (float) $ratio, 'native_currency' => $value['native_currency']];
        }
        return $rows;
    }

    public static function isLegacyPaymentId($value): bool
    {
        return (is_string($value) || is_int($value)) && ctype_digit((string) $value);
    }

    public static function isOrderPaymentId($value): bool
    {
        return is_string($value) && preg_match('/\APPPAY[A-Za-z0-9]{1,123}\z/D', $value) === 1;
    }

    public static function isOrderId($value): bool
    {
        return is_string($value) && preg_match('/\APPORD[A-Za-z0-9]{1,123}\z/D', $value) === 1;
    }

    /** @return string[] */
    public static function paymentIds($stored): array
    {
        return array_values(array_filter(self::candidates($stored), static function (string $id): bool {
            return self::isLegacyPaymentId($id) || self::isOrderPaymentId($id);
        }));
    }

    /** @return string[] */
    public static function legacyPaymentIds($stored): array
    {
        return array_values(array_filter(self::candidates($stored), [self::class, 'isLegacyPaymentId']));
    }

    /** @return string[] */
    public static function orderPaymentIds($stored): array
    {
        return array_values(array_filter(self::candidates($stored), [self::class, 'isOrderPaymentId']));
    }

    /** @return string[] */
    public static function orderIds($stored): array
    {
        return array_values(array_filter(self::candidates($stored), [self::class, 'isOrderId']));
    }

    /** @return string[] */
    private static function candidates($stored): array
    {
        $entries = is_array($stored) ? $stored : [$stored];
        $result = [];
        foreach ($entries as $entry) {
            if ($entry instanceof WC_Meta_Data) {
                $entry = $entry->get_data()['value'] ?? null;
            }
            if (is_array($entry)) {
                $values = $entry;
            } elseif (is_string($entry) || is_int($entry)) {
                $values = explode(',', (string) $entry);
            } else {
                continue;
            }
            foreach ($values as $value) {
                if (is_string($value) || is_int($value)) {
                    $value = trim((string) $value);
                    if ($value !== '') {
                        $result[$value] = $value;
                    }
                }
            }
        }
        return array_values($result);
    }
}
