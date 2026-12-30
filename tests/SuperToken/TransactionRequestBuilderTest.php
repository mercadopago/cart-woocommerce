<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\SuperToken\TransactionRequestBuilder;
use MercadoPago\Woocommerce\SuperToken\TransactionException;
use PHPUnit\Framework\TestCase;

class TransactionRequestBuilderTest extends TestCase
{
    /** @dataProvider eligibleSelectionProvider */
    public function testBuildsTheDocumentedOrdersShapeWithAuthoritativeAmounts(string $type, ?int $installments): void
    {
        $context = TransactionFixtures::context();
        $checkout = array_replace(TransactionFixtures::checkout(), ['payment_type_id' => $type, 'installments' => $installments]);
        $payload = (new TransactionRequestBuilder())->build($context, $checkout);
        $this->assertSame('online', $payload['type']);
        $this->assertSame('27.00', $payload['transaction_amount']);
        $this->assertSame('27.00', $payload['payments'][0]['amount']);
        $this->assertSame('synthetic-authorized-token', $payload['payments'][0]['payment_method']['token']);
        $this->assertSame($type, $payload['payments'][0]['payment_method']['type']);
        if ($installments === null) {
            $this->assertArrayNotHasKey('installments', $payload['payments'][0]['payment_method']);
        } else {
            $this->assertSame($installments, $payload['payments'][0]['payment_method']['installments']);
        }
        $this->assertSame([['id' => '75', 'title' => 'Consolidated Items', 'quantity' => 1, 'unit_price' => '27.00', 'type' => 'others']], $payload['items']);
        $this->assertSame(['capture' => true, 'binary_mode' => false, 'processing_mode' => 'automatic', 'currency_id' => 'BRL'], $payload['config']);
        $this->assertSame($context['platform'], $payload['platform']);
        $this->assertSame('12345', $payload['sponsor_id']);
        $this->assertArrayNotHasKey('additional_info', $payload);
    }

    public static function eligibleSelectionProvider(): array
    {
        return [['credit_card', 3], ['digital_currency', 3], ['debit_card', null], ['prepaid_card', null], ['account_money', null]];
    }

    /**
     * @testWith ["BRL", "10.90", "100"]
     *           ["BRL", "79.62", "17"]
     *           ["BRL", "41.86", "-1"]
     *           ["CLP", "2700", "100"]
     */
    public function testSerializedAmountsDoNotDependOnTheStorePrecisionSetting(string $currency, string $amount, string $precision): void
    {
        $context = array_replace(TransactionFixtures::context(), ['currency' => $currency, 'amount' => $amount]);
        $checkout = array_replace(TransactionFixtures::checkout(), ['amount' => $amount]);
        $original = ini_set('serialize_precision', $precision);
        try {
            $wire = json_decode(json_encode((new TransactionRequestBuilder())->build($context, $checkout), JSON_THROW_ON_ERROR), true);
        } finally {
            ini_set('serialize_precision', $original);
        }
        $this->assertSame($amount, $wire['items'][0]['unit_price']);
        $this->assertSame($amount, $wire['transaction_amount']);
        $this->assertSame($amount, $wire['payments'][0]['amount']);
    }

    /**
     * @testWith [null]
     *           ["brl"]
     *           ["BRL\n"]
     *           [["BRL"]]
     */
    public function testRejectsAnInvalidCurrencyBeforeDispatch($currency): void
    {
        try {
            (new TransactionRequestBuilder())->build(array_replace(TransactionFixtures::context(), ['currency' => $currency]), TransactionFixtures::checkout());
            $this->fail('An invalid currency must not be sent to Orders.');
        } catch (TransactionException $error) {
            $this->assertSame('validation', $error->category());
        }
    }

    /** @dataProvider invalidSelectionProvider */
    public function testRejectsStaleOrInvalidSelectionsBeforeDispatch(array $patch): void
    {
        $this->expectException(TransactionException::class);
        (new TransactionRequestBuilder())->build(TransactionFixtures::context(), array_replace(TransactionFixtures::checkout(), $patch));
    }

    public static function invalidSelectionProvider(): array
    {
        return [[['amount' => '100.00']], [['amount' => '27.001']], [['amount' => '-27']], [['authorized_pseudotoken' => '']],
            [['authorized_pseudotoken' => "unsafe\ntoken"]], [['installments' => 0]], [['installments' => '3.5']],
            [['payment_type_id' => 'smart_transfer']], [['payment_method_id' => ['master']]]];
    }
}
