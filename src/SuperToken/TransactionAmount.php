<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

use MercadoPago\Woocommerce\Helpers\Numbers;

if (!defined('ABSPATH')) {
    exit;
}

/** Canonical monetary observations; no binary arithmetic when comparing provider facts. */
final class TransactionAmount
{
    public static function normalize($value, string $currency): string
    {
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,18})?\z/D', $value) !== 1) {
            throw new TransactionException('invalid_amount');
        }
        $parts = explode('.', $value, 2);
        $precision = Numbers::getDecimalsForCurrency($currency);
        $fraction = rtrim($parts[1] ?? '', '0');
        if (strlen($fraction) > $precision) {
            throw new TransactionException('invalid_amount');
        }
        return $parts[0] . ($precision > 0 ? '.' . str_pad($fraction, $precision, '0') : '');
    }

    public static function isPositive(string $value): bool
    {
        return trim(str_replace('.', '', $value), '0') !== '';
    }

    public static function compare(string $left, string $right): int
    {
        $left = ltrim(str_replace('.', '', $left), '0');
        $right = ltrim(str_replace('.', '', $right), '0');
        return strlen($left) === strlen($right) ? strcmp($left, $right) : strlen($left) <=> strlen($right);
    }

    public static function add(string $left, string $right, string $currency): string
    {
        $a = self::minor($left, $currency);
        $b = self::minor($right, $currency);
        if ($a > PHP_INT_MAX - $b) {
            throw new TransactionException('invalid_amount');
        }
        return self::fromMinor($a + $b, $currency);
    }

    public static function subtract(string $left, string $right, string $currency): string
    {
        $a = self::minor($left, $currency);
        $b = self::minor($right, $currency);
        if ($a < $b) {
            throw new TransactionException('invalid_amount');
        }
        return self::fromMinor($a - $b, $currency);
    }

    private static function minor(string $value, string $currency): int
    {
        $digits = str_replace('.', '', self::normalize($value, $currency));
        if (self::compare($digits, (string) PHP_INT_MAX) > 0) {
            throw new TransactionException('invalid_amount');
        }
        return (int) $digits;
    }

    private static function fromMinor(int $value, string $currency): string
    {
        $precision = Numbers::getDecimalsForCurrency($currency);
        $digits = str_pad((string) $value, $precision + 1, '0', STR_PAD_LEFT);
        return $precision === 0 ? $digits : substr($digits, 0, -$precision) . '.' . substr($digits, -$precision);
    }
}
