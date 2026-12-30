<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\SuperToken\Adapters\OrdersTransactionResultAdapter;
use MercadoPago\Woocommerce\SuperToken\TransactionException;
use PHPUnit\Framework\TestCase;

class OrdersTransactionResultAdapterTest extends TestCase
{
    /** @dataProvider stateProvider */
    public function testTranslatesStatesWithoutLosingTheirOriginalObservations(string $status, string $detail, string $state): void
    {
        $result = (new OrdersTransactionResultAdapter())->adapt(new HttpResponse(201, [], '', TransactionFixtures::response($status, $detail)), TransactionFixtures::context());
        $data = $result->toArray();
        $this->assertSame($state, $result->state());
        $this->assertSame('PPORDTESTA', $result->orderReference());
        $this->assertSame('PPPAYTESTA', $result->transactionReference());
        $this->assertSame($status, $data['source_status']);
        $this->assertSame($detail, $data['transaction_source_status_detail']);
        $this->assertSame('27.00', $data['amount']);
        $this->assertSame($status === 'processed' ? '30.00' : '0.00', $data['charged_amount']);
        $this->assertSame(3, $data['installments']);
        $this->assertArrayNotHasKey('installment_amount', $data);
    }

    public static function stateProvider(): array
    {
        return [['processed', 'accredited', 'confirmed'], ['processing', 'in_process', 'processing'], ['created', 'created', 'processing'],
            ['failed', 'insufficient_amount', 'declined'], ['failed', 'high_risk', 'declined'],
            ['failed', 'bad_filled_card_data', 'declined'], ['failed', 'required_call_for_authorize', 'declined'],
            ['failed', 'rejected_by_issuer', 'declined'], ['failed', 'processing_error', 'declined'],
            ['action_required', 'waiting_capture', 'requires_action'],
            ['in_review', 'in_review', 'under_review'], ['canceled', 'canceled', 'canceled'], ['expired', 'expired', 'expired'],
            ['refunded', 'refunded', 'refunded'], ['in_mediation', 'in_mediation', 'disputed'], ['charged_back', 'charged_back', 'charged_back'],
            ['future_status', 'future_detail', 'unknown']];
    }

    /** @dataProvider invalidResponseProvider */
    public function testRejectsIncompatibleOrIncompleteFinancialFacts(string $field): void
    {
        $raw = TransactionFixtures::response();
        switch ($field) {
            case 'id': $raw['id'] = '123'; break;
            case 'site': $raw['site_id'] = 'MLA'; break;
            case 'external': $raw['external_reference'] = 'another-order'; break;
            case 'amount': $raw['total_amount'] = '270.00'; break;
            case 'paid': unset($raw['total_paid_amount']); break;
            case 'zero_paid': $raw['total_paid_amount'] = $raw['payments'][0]['paid_amount'] = '0'; break;
            case 'payments': $raw['payments'][] = $raw['payments'][0]; break;
            case 'payment_id': $raw['payments'][0]['id'] = '123'; break;
            case 'payment_amount': $raw['payments'][0]['amount'] = '20'; break;
            case 'method': $raw['payments'][0]['payment_method']['id'] = 'visa'; break;
            case 'state': $raw['payments'][0]['status'] = 'processing'; break;
            case 'installments': $raw['payments'][0]['payment_method']['installments'] = 2; break;
        }
        $this->expectException(TransactionException::class);
        (new OrdersTransactionResultAdapter())->adapt(new HttpResponse(200, [], '', $raw), TransactionFixtures::context());
    }

    public static function invalidResponseProvider(): array
    {
        return array_map(static function ($field): array { return [$field]; },
            ['id', 'site', 'external', 'amount', 'paid', 'zero_paid', 'payments', 'payment_id', 'payment_amount', 'method', 'state', 'installments']);
    }

    /** @testWith ["26.98", "27.00"]
     *            ["27.00", "26.98"]
     */
    public function testRejectsAnApprovalWhenEitherPaidTotalFallsShort(string $orderPaid, string $paymentPaid): void
    {
        $raw = TransactionFixtures::response();
        $raw['total_paid_amount'] = $orderPaid;
        $raw['payments'][0]['paid_amount'] = $paymentPaid;
        $this->expectException(TransactionException::class);
        (new OrdersTransactionResultAdapter())->adapt(new HttpResponse(200, [], '', $raw), TransactionFixtures::context());
    }

    /** @dataProvider settledTotalsProvider */
    public function testAcceptsEachPaidTotalThatCoversThePurchase(string $amount, string $total, string $paid, ?int $installments, string $charged): void
    {
        $raw = TransactionFixtures::response();
        $raw['total_amount'] = $raw['payments'][0]['amount'] = $amount;
        $raw['total_paid_amount'] = $total;
        $raw['payments'][0]['paid_amount'] = $paid;
        $raw['payments'][0]['payment_method']['installments'] = $installments;
        $context = array_replace(TransactionFixtures::context(), ['amount' => $amount, 'installments' => $installments]);
        $data = (new OrdersTransactionResultAdapter())->adapt(new HttpResponse(201, [], '', $raw), $context)->toArray();
        $this->assertSame('confirmed', $data['state']);
        $this->assertSame($amount, $data['amount']);
        $this->assertSame($charged, $data['charged_amount']);
    }

    public static function settledTotalsProvider(): array
    {
        // Amounts returned by Orders in production or sandbox on 2026-12-30.
        return [
            'installments rounded down' => ['79.62', '79.62', '79.6', 5, '79.62'],
            'installments rounded up' => ['323.91', '323.91', '324', 18, '323.91'],
            'installments with interest' => ['93.95', '115.6', '115.57', 13, '115.60'],
            'taxes on Argentine balance' => ['1210.69', '1217.95', '1210.69', null, '1217.95'],
        ];
    }

    /** @dataProvider invalidInstallmentsProvider */
    public function testRejectsInvalidResponseInstallmentsWithoutAnExpectedInstallmentCount($installments): void
    {
        $raw = TransactionFixtures::response();
        $raw['payments'][0]['payment_method']['type'] = 'debit_card';
        $raw['payments'][0]['payment_method']['installments'] = $installments;
        $context = TransactionFixtures::context();
        $context['payment_type_id'] = 'debit_card';
        $context['installments'] = null;

        try {
            (new OrdersTransactionResultAdapter())->adapt(new HttpResponse(200, [], '', $raw), $context);
        } catch (TransactionException $failure) {
            self::assertSame('invalid_response', $failure->category());
            return;
        }
        self::fail('Invalid response installments were accepted.');
    }

    public static function invalidInstallmentsProvider(): array
    {
        return ['numeric string' => ['3'], 'zero' => [0], 'above supported maximum' => [1001]];
    }

    public function testApiErrorsKeepTheirCodeAndHttpStatusButNeverExposeTheRawMessage(): void
    {
        try {
            (new OrdersTransactionResultAdapter())->adapt(new HttpResponse(409, [], '', ['code' => 'CPP_OA_0000013', 'message' => 'PRIVATE_SENTINEL',
                'original_message' => 'buyer@example.test']), TransactionFixtures::context());
            $this->fail('Expected conflict.');
        } catch (TransactionException $failure) {
            $this->assertSame('conflict', $failure->category());
            $this->assertSame(409, $failure->getCode());
            $this->assertSame('CPP_OA_0000013', $failure->apiCode());
            $this->assertStringNotContainsString('PRIVATE_SENTINEL', $failure->getMessage());
            $this->assertStringNotContainsString('buyer@example.test', $failure->getMessage());
        }
    }

    public function testMissingOptionalAmountsAreNotInventedAsZero(): void
    {
        $raw = TransactionFixtures::response('processing', 'in_process');
        unset($raw['total_paid_amount'], $raw['payments'][0]['paid_amount'], $raw['payments'][0]['payment_method']['installments']);
        $data = (new OrdersTransactionResultAdapter())->adapt(new HttpResponse(200, [], '', $raw), TransactionFixtures::context())->toArray();
        $this->assertNull($data['charged_amount']);
        $this->assertNull($data['installments']);
    }
}
