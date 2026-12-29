<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\SuperToken\Adapters\OrdersRefundResultAdapter;
use MercadoPago\Woocommerce\SuperToken\TransactionException;
use PHPUnit\Framework\TestCase;

class OrdersRefundResultAdapterTest extends TestCase
{
    /** @testWith ["processed", "confirmed"]
     *            ["processing", "processing"]
     *            ["failed", "failed"]
     *            ["new_status", "unknown"]
     */
    public function testReceiptKeepsTheFinancialStateSeparateFromHttpSuccess(string $source, string $state): void
    {
        $body = ['pp_order_id' => 'PPORDTESTA', 'total_amount' => '5', 'payments' => [['pp_payment_id' => 'PPPAYTESTA',
            'status' => $source, 'amount' => '5', 'reference' => ['refund_payment_id' => '123', 'refund_order_id' => 'REFONE']]]];
        $result = (new OrdersRefundResultAdapter())->adapt(new HttpResponse(200, [], '', $body), 'PPORDTESTA', 'PPPAYTESTA', '5.00', 'BRL')->toArray();
        $this->assertSame('REFONE', $result['reference']);
        $this->assertSame($state, $result['state']);
        $this->assertSame(['refund_order_id' => 'REFONE', 'refund_payment_id' => '123'], $result['references']);
    }

    /** @testWith ["REFONE", "", "", "REFONE"]
     *            ["REFONE", "", "123", "123"]
     *            ["REFONE", "REFOTHER", "123", "REFOTHER"]
     */
    public function testNotificationUsesNonemptyAliasesBeforeItsObjectKey(string $key, string $order, string $payment, string $expected): void
    {
        $result = (new OrdersRefundResultAdapter())->notification(['status' => 'processed', 'amount' => 5,
            'references' => ['refund_order_id' => $order, 'refund_payment_id' => $payment]], $key, 'BRL')->toArray();
        $this->assertSame($expected, $result['reference']);
        $this->assertNotContains('', $result['references']);
    }

    /** @testWith ["0"]
     *            ["-5"]
     *            ["5.001"]
     */
    public function testRejectsInvalidMoney(string $amount): void
    {
        $this->expectException(TransactionException::class);
        (new OrdersRefundResultAdapter())->notification(['status' => 'processed', 'amount' => $amount], 'REFONE', 'BRL');
    }

    /** @dataProvider invalidAliases */
    public function testRejectsMalformedAliasesEvenWhenAnotherAliasIsValid($references): void
    {
        try {
            (new OrdersRefundResultAdapter())->notification([
                'status' => 'processed', 'amount' => '5', 'references' => $references,
            ], 'REFONE', 'BRL');
            $this->fail('Malformed aliases must not create a refund observation.');
        } catch (TransactionException $failure) {
            $this->assertSame('invalid_refund_response', $failure->category());
            $this->assertSame(0, $failure->getCode());
            $this->assertSame('Fast Payments transaction could not be completed.', $failure->getMessage());
        }
    }

    public static function invalidAliases(): array
    {
        return [
            'non-array references' => ['PRIVATE_SENTINEL'],
            'numeric order alias' => [['refund_order_id' => 123, 'refund_payment_id' => '123']],
            'array payment alias' => [['refund_order_id' => 'REFONE', 'refund_payment_id' => ['123']]],
            'path separator' => [['refund_order_id' => 'REF/ONE']],
            'leading whitespace' => [['refund_payment_id' => ' 123']],
            'overlong alias' => [['refund_order_id' => str_repeat('R', 129)]],
        ];
    }

    public function testReceiptWithoutAnAliasCannotInventAReferenceFromItsOrderOrPayment(): void
    {
        $body = ['pp_order_id' => 'PPORDTESTA', 'total_amount' => '5', 'payments' => [[
            'pp_payment_id' => 'PPPAYTESTA', 'status' => 'processed', 'amount' => '5',
        ]]];

        try {
            (new OrdersRefundResultAdapter())->adapt(new HttpResponse(200, [], '', $body), 'PPORDTESTA', 'PPPAYTESTA', '5.00', 'BRL');
            $this->fail('An HTTP receipt without a refund identity must remain unresolved.');
        } catch (TransactionException $failure) {
            $this->assertSame('unresolved_refund', $failure->category());
            $this->assertSame(0, $failure->getCode());
        }
    }

    /** @testWith [""]
     *            ["invalid/key"]
     */
    public function testNotificationWithoutValidAliasesRequiresAValidObjectKey(string $key): void
    {
        try {
            (new OrdersRefundResultAdapter())->notification([
                'status' => 'processed', 'amount' => '5',
                'references' => ['refund_order_id' => '', 'refund_payment_id' => null],
            ], $key, 'BRL');
            $this->fail('Missing aliases and an invalid fallback must remain unresolved.');
        } catch (TransactionException $failure) {
            $this->assertSame('unresolved_refund', $failure->category());
        }
    }

    public function testFiniteFractionalNotificationAmountAndMalformedStatusPreserveAnUnknownObservation(): void
    {
        $result = (new OrdersRefundResultAdapter())->notification([
            'status' => ['processed'], 'amount' => 5.25,
            'references' => ['refund_payment_id' => '123'],
        ], 'REFONE', 'BRL')->toArray();

        $this->assertSame([
            'reference' => '123', 'amount' => '5.25', 'currency' => 'BRL', 'state' => 'unknown',
            'references' => ['refund_payment_id' => '123'],
        ], $result);
    }

}
