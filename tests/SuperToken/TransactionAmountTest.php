<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\SuperToken\TransactionAmount;
use MercadoPago\Woocommerce\SuperToken\TransactionException;
use PHPUnit\Framework\TestCase;

class TransactionAmountTest extends TestCase
{
    /** @dataProvider decimalProvider */
    public function testKeepsCanonicalPrecisionWithoutFloatArithmetic(string $value, string $currency, string $expected): void
    {
        $this->assertSame($expected, TransactionAmount::normalize($value, $currency));
    }

    public static function decimalProvider(): array
    {
        return [['120.5', 'BRL', '120.50'], ['27.0000', 'MXN', '27.00'], ['0', 'ARS', '0.00'],
            ['1234.000', 'CLP', '1234'], ['1234', 'COP', '1234'], ['999999999999.99', 'PEN', '999999999999.99']];
    }

    /** @dataProvider invalidDecimalProvider */
    public function testRejectsLossyOrUnknownAmounts($value, string $currency): void
    {
        $this->expectException(TransactionException::class);
        TransactionAmount::normalize($value, $currency);
    }

    public static function invalidDecimalProvider(): array
    {
        return [[null, 'BRL'], [27.0, 'BRL'], ['27.001', 'BRL'], ['27.5', 'CLP'], ['1e3', 'BRL'], ['027', 'BRL'], ['-1', 'BRL']];
    }

    public function testComparesLargeCanonicalAmountsExactly(): void
    {
        $this->assertLessThan(0, TransactionAmount::compare('999999999999.98', '999999999999.99'));
        $this->assertSame(0, TransactionAmount::compare('27.00', '27.00'));
        $this->assertGreaterThan(0, TransactionAmount::compare('100.00', '9.99'));
        $this->assertFalse(TransactionAmount::isPositive('0.00'));
        $this->assertTrue(TransactionAmount::isPositive('0.01'));
    }
    /** @testWith ["0.10", "0.20", "BRL", "0.30"]
     *            ["900", "99", "CLP", "999"]
     *            ["1000", "50", "COP", "1050"]
     */
    public function testAddsAndSubtractsRefundAmountsExactly(string $a, string $b, string $currency, string $sum): void
    {
        $this->assertSame($sum, TransactionAmount::add($a, $b, $currency));
        $this->assertSame(TransactionAmount::normalize($a, $currency), TransactionAmount::subtract($sum, $b, $currency));
    }

    public function testRejectsAnOverRefundInsteadOfCreatingANegativeBalance(): void
    {
        $this->expectException(TransactionException::class);
        TransactionAmount::subtract('5.00', '5.01', 'BRL');
    }
}
