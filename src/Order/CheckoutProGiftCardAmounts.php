<?php

namespace MercadoPago\Woocommerce\Order;

use MercadoPago\Woocommerce\Exceptions\InvalidCheckoutDataException;
use MercadoPago\Woocommerce\Helpers\Numbers;
use Generator;
use WC_Order;
use WC_Order_Item_Product;

if (!defined('ABSPATH')) {
    exit;
}

final class CheckoutProGiftCardAmounts
{
    public const DEBIT_NONE = 'none';
    public const DEBIT_UNCONFIRMED = 'unconfirmed';
    public const DEBIT_ACTIVE = 'active';
    public const DEBIT_UNKNOWN = 'unknown';

    private const REDEMPTION_TYPE = 'pw_gift_card';

    private const DEBITED_META = '_pw_gift_card_debited';

    /**
     * @return array{gift_card: float, payable: float}|null
     */
    public static function read(WC_Order $order): ?array
    {
        $giftCardAmount = 0.0;
        foreach (self::positiveRedemptions($order) as [$amount, $confirmed]) {
            if (!$confirmed) {
                throw self::invalidAdjustment('unconfirmed_redemption');
            }
            $giftCardAmount += $amount;
        }
        if ($giftCardAmount === 0.0) {
            return null;
        }

        // PW reverses the debit when an order fails and cannot reserve it on this retry.
        if ($order->has_status('failed')) {
            throw self::invalidAdjustment('unconfirmed_redemption');
        }

        $payable = (float) $order->get_total();
        self::validateOrderBalance($order, $giftCardAmount, $payable);

        return ['gift_card' => $giftCardAmount, 'payable' => $payable];
    }

    public static function retryDebitState(WC_Order $order): string
    {
        $state = self::DEBIT_NONE;
        try {
            foreach (self::positiveRedemptions($order, true) as [, $confirmed]) {
                if ($confirmed) {
                    return self::DEBIT_ACTIVE;
                }
                $state = self::DEBIT_UNCONFIRMED;
            }
        } catch (InvalidCheckoutDataException $error) {
            return self::DEBIT_UNKNOWN;
        }

        return $state;
    }

    /** @return Generator<int, array{float, bool}> */
    private static function positiveRedemptions(WC_Order $order, bool $requireAllRedemptions = false): Generator
    {
        $redemptions = array_filter($order->get_items(self::REDEMPTION_TYPE), static function ($item): bool {
            return $item->get_type() === self::REDEMPTION_TYPE;
        });
        if (!$redemptions || $requireAllRedemptions) {
            // A filter can hide persisted rows even when PW can construct the items.
            $persisted = $order->get_data_store()->read_items($order, self::REDEMPTION_TYPE);
            $visibleIds = array_map(static function ($redemption): int {
                return $redemption->get_id();
            }, $redemptions);
            if (array_diff_key($persisted, array_fill_keys($visibleIds, true))) {
                throw self::invalidAdjustment('unavailable_redemption');
            }
        }

        foreach ($redemptions as $redemption) {
            if (!is_callable([$redemption, 'get_amount'])) {
                throw self::invalidAdjustment('invalid_redemption');
            }

            // PW persists the amount in its default currency. Use its order-currency contract.
            $storedAmount = $redemption->get_amount();
            $value = apply_filters('pwgc_to_order_currency', $storedAmount, $order);
            if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0) {
                throw self::invalidAdjustment('invalid_redemption');
            }

            // For retries, a debit in PW's currency can remain active even if it rounds to zero on the order.
            $positiveInPwCurrency = $requireAllRedemptions && is_numeric($storedAmount) && (float) $storedAmount > 0.0;
            // Read persisted item metadata: the order's loaded items can predate PW returning the credit.
            if ((float) $value > 0.0 || $positiveInPwCurrency) {
                yield [(float) $value, (bool) wc_get_order_item_meta($redemption->get_id(), self::DEBITED_META, true)];
            }
        }
    }

    private static function validateOrderBalance(WC_Order $order, float $giftCardAmount, float $payable): void
    {
        $decimals = wc_get_price_decimals();
        $subtotal = 0.0;
        /** @var WC_Order_Item_Product $item */
        foreach ($order->get_items() as $item) {
            $subtotal += Numbers::format((float) $item->get_total(), $decimals);
        }
        foreach ($order->get_fees() as $fee) {
            $subtotal += Numbers::format((float) $fee->get_total(), $decimals);
        }

        // PW calculates the payable balance using the stored aggregate taxes, which can differ
        // from a sum of individually rounded taxes on the preference's product and fee lines.
        $gross = Numbers::format(
            $subtotal + (float) $order->get_shipping_total() + (float) $order->get_cart_tax() + (float) $order->get_shipping_tax(),
            $decimals
        );
        $expectedPayable = Numbers::format(max(0.0, $gross - $giftCardAmount), $decimals);

        if (Numbers::format($payable, $decimals) !== $expectedPayable) {
            throw self::invalidAdjustment('balance_mismatch');
        }
    }

    private static function invalidAdjustment(string $reason): InvalidCheckoutDataException
    {
        return new InvalidCheckoutDataException('preference_gift_card_' . $reason, 0, null, [
            'preference_gift_card_reason' => $reason,
        ]);
    }
}
