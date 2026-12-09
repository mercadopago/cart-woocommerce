<?php

namespace MercadoPago\Woocommerce\Transactions;

use MercadoPago\Woocommerce\Exceptions\InvalidCheckoutDataException;
use MercadoPago\Woocommerce\Helpers\Numbers;

if (!defined('ABSPATH')) {
    exit;
}

final class CheckoutProGiftCardAdjustment
{
    public static function apply(array $items, string $currency, float $ratio, float $giftCardAmount, float $payable): array
    {
        $scale = 10 ** Numbers::getDecimalsForCurrency($currency);
        $payableUnits = self::toMinorUnits($payable * $ratio, $scale);
        if ($payableUnits <= 0) {
            throw self::invalidAdjustment('amount_not_payable');
        }

        $prices = [];
        $deduction = self::toMinorUnits($giftCardAmount * $ratio, $scale);
        foreach ($items as $index => $item) {
            // Preference builders represent the total for each line as a price with quantity 1.
            $prices[$index] = self::toMinorUnits($item['unit_price'], $scale);
            if ($prices[$index] < 0) {
                // Fold any existing negative fee into the positive charge lines exactly once.
                $deduction -= $prices[$index];
                unset($prices[$index]);
            }
        }

        self::deduct($deduction, $items, $prices);

        // WC rounds the final balance, while preference items are converted and rounded per line.
        $residual = $payableUnits - array_sum($prices);
        if ($residual < 0) {
            self::deduct(-$residual, $items, $prices);
        } elseif ($residual > 0) {
            $indexes = self::rankLines($items, $prices, true);
            if (!$indexes) {
                throw self::invalidAdjustment('no_charge_items');
            }

            $prices[$indexes[0]] += $residual;
        }

        $chargedItems = [];
        foreach ($items as $index => $item) {
            if (($prices[$index] ?? 0) > 0) {
                $item['unit_price'] = (float) ($prices[$index] / $scale);
                $chargedItems[] = $item;
            }
        }

        return $chargedItems;
    }

    private static function toMinorUnits(float $value, int $scale): int
    {
        $scaled = $value * $scale;
        if (!is_finite($scaled) || abs($scaled) >= (float) PHP_INT_MAX) {
            throw self::invalidAdjustment('amount_not_payable');
        }

        return (int) Numbers::format($scaled, 0);
    }

    private static function deduct(int $amount, array $items, array &$prices): void
    {
        foreach (self::rankLines($items, $prices) as $index) {
            $deduction = min($amount, $prices[$index]);
            $prices[$index] -= $deduction;
            $amount -= $deduction;
            if ($amount === 0) {
                return;
            }
        }
    }

    private static function rankLines(array $items, array $prices, bool $includeZero = false): array
    {
        $indexes = array_keys(array_filter($prices, static fn (int $price): bool => $price > 0));
        $priority = ['shipping' => 1, 'fee' => 2];
        usort($indexes, static function (int $left, int $right) use ($items, $prices, $priority): int {
            return [$priority[$items[$left]['id']] ?? 0, -$prices[$left], $left]
                <=> [$priority[$items[$right]['id']] ?? 0, -$prices[$right], $right];
        });

        // A positive total can round from several amounts that round individually to zero.
        return $includeZero && !$indexes ? array_keys($prices) : $indexes;
    }

    private static function invalidAdjustment(string $reason): InvalidCheckoutDataException
    {
        return new InvalidCheckoutDataException('preference_gift_card_' . $reason, 0, null, [
            'preference_gift_card_reason' => $reason,
        ]);
    }
}
