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
            ['1234.000', 'CLP', '1234'], ['1234', 'COP', '1234'], ['999999999999.99', 'PEN', '999999999999.99'],
            // The provider echoes amounts that a store with a high serialize_precision expanded as binary doubles.
            'expanded above' => ['10.9000000000000003552713678800500929355621337890625', 'BRL', '10.90'],
            'expanded below' => ['41.8599999999999994315658113919198513031005859375', 'BRL', '41.86'],
            'seventeen digits' => ['79.620000000000005', 'MXN', '79.62']];
    }

    /** @dataProvider invalidDecimalProvider */
    public function testRejectsLossyOrUnknownAmounts($value, string $currency): void
    {
        $this->expectException(TransactionException::class);
        TransactionAmount::normalize($value, $currency);
    }

    public static function invalidDecimalProvider(): array
    {
        return [[null, 'BRL'], [27.0, 'BRL'], ['27.001', 'BRL'], ['27.5', 'CLP'], ['1e3', 'BRL'], ['027', 'BRL'], ['-1', 'BRL'],
            'near but distinct amount' => ['10.9000001', 'BRL'], 'unbounded fraction' => ['10.9' . str_repeat('0', 64), 'BRL']];
    }

    /** @dataProvider settlementProvider */
    public function testAPurchaseIsCoveredOnlyWithinTheRoundingOfItsInstallments(
        string $paid,
        string $amount,
        ?int $installments,
        string $currency,
        bool $expected
    ): void {
        $this->assertSame($expected, TransactionAmount::covers($paid, $amount, $installments, $currency));
    }

    public static function settlementProvider(): array
    {
        return [
            'exact' => ['27.00', '27.00', 1, 'BRL', true],
            'with interest' => ['115.57', '93.95', 13, 'BRL', true],
            'with taxes on balance' => ['1217.95', '1210.69', null, 'ARS', true],
            'eighteen installments of 18.00' => ['324.00', '323.91', 18, 'BRL', true],
            'five installments of 15.92' => ['79.60', '79.62', 5, 'BRL', true],
            'one cent beyond five roundings' => ['79.59', '79.62', 5, 'BRL', false],
            'single payment has no rounding' => ['79.61', '79.62', 1, 'BRL', false],
            'unknown installments have no rounding' => ['79.61', '79.62', null, 'BRL', false],
            'three installments without decimals' => ['9999', '10000', 3, 'CLP', true],
            'beyond the rounding without decimals' => ['9998', '10000', 3, 'CLP', false],
            'nothing paid' => ['0.00', '0.01', 3, 'BRL', false],
        ];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAPurchaseAboveThe32BitIntegerLimitIsCovered(): void
    {
        // The class reads the namespaced constant first, as it would read the native limit of a 32-bit PHP.
        define('MercadoPago\\Woocommerce\\SuperToken\\PHP_INT_MAX', 2147483647);

        $this->assertTrue(TransactionAmount::covers('21474836.47', '21474836.47', 1, 'BRL'));
        $this->assertTrue(TransactionAmount::covers('21474836.48', '21474836.48', 1, 'BRL'));
        $this->assertTrue(TransactionAmount::covers('2147483648', '2147483648', 1, 'COP'));
        $this->assertTrue(TransactionAmount::covers('999999999999.97', '999999999999.99', 5, 'BRL'));
        $this->assertFalse(TransactionAmount::covers('999999999999.96', '999999999999.99', 5, 'BRL'));
        $this->assertFalse(TransactionAmount::covers('999999999999.98', '999999999999.99', 1, 'BRL'));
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
