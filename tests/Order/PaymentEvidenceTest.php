<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Exceptions\PaymentEvidenceUnavailableException;
use MercadoPago\Woocommerce\Gateways\PixGateway;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\PaymentAttempt;
use MercadoPago\Woocommerce\Order\PaymentEvidence;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use Mockery;
use PHPUnit\Framework\TestCase;
use WC_Order;

class PaymentEvidenceTest extends TestCase
{
    private $previousDatabase;
    private $metadata;
    private $requester;
    private PaymentEvidence $evidence;

    protected function setUp(): void
    {
        $this->previousDatabase = $GLOBALS['wpdb'] ?? null;
        $db = Mockery::mock(\stdClass::class);
        $db->options = 'wp_options';
        $db->shouldReceive('prepare')->andReturnUsing(static function ($sql, ...$args) {
            return $args;
        });
        $owners = [];
        $db->shouldReceive('query')->andReturnUsing(static function (array $values) use (&$owners) {
            [$key, $id] = $values;
            if (isset($owners[$key])) {
                return 0;
            }
            $owners[$key] = $id;
            return 1;
        })->byDefault();
        $db->shouldReceive('get_var')->andReturnUsing(static function (array $values) use (&$owners) {
            return $owners[$values[0]] ?? null;
        })->byDefault();
        $GLOBALS['wpdb'] = $db;
        $this->metadata = Mockery::mock(OrderMetadata::class);
        $this->metadata->shouldReceive('getPaymentContract')->andReturn('')->byDefault();
        $this->metadata->shouldReceive('getPreferenceIds')->andReturn([])->byDefault();
        $this->requester = Mockery::mock(Requester::class);
        $this->evidence = new PaymentEvidence($this->metadata, $this->requester);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->previousDatabase;
        Mockery::close();
    }

    private function order(int $id, string $method = PixGateway::ID): WC_Order
    {
        $values = [];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn($id);
        $order->shouldReceive('get_payment_method')->andReturn($method);
        $order->shouldReceive('get_meta')->andReturnUsing(static function ($key) use (&$values) {
            return $values[$key] ?? '';
        });
        $order->shouldReceive('update_meta_data')->andReturnUsing(static function ($key, $value) use (&$values) {
            $values[$key] = $value;
        });
        $order->shouldReceive('save_meta_data');
        return $order;
    }

    private function payment(string $id, int $amount): array
    {
        return [
            'id' => $id,
            'status' => 'approved',
            'payment_method_id' => 'pix',
            'payment_type_id' => 'bank_transfer', 'collector_id' => '900',
            'external_reference' => 'WC-42',
            'currency_id' => 'BRL',
            'transaction_amount' => $amount,
            'transaction_amount_refunded' => 0,
            'transaction_details' => ['total_paid_amount' => $amount],
        ];
    }

    private function respond(string $path, array $data): void
    {
        $this->requester->shouldReceive('get')->with($path, [])->andReturn(new HttpResponse(200, [], '', $data));
    }

    private function terms(): array
    {
        return ['reference' => 'WC-42', 'currency' => 'BRL', 'amount' => 100, 'collector' => '900'];
    }

    /** @testWith ["rejected", true]
     *            ["cancelled", true]
     *            ["pending", false]
     */
    public function testPixPollWithAnEarlierCardAttempt(string $cardStatus, bool $valid): void
    {
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['1', '2']);
        foreach (['1', '2'] as $id) {
            PaymentAttempt::record($order, 'payment', $id, $this->terms());
        }
        $this->respond('/v1/payments/1', array_replace($this->payment('1', 100), [
            'payment_method_id' => 'master', 'payment_type_id' => 'credit_card', 'status' => $cardStatus,
        ]));
        $this->respond('/v1/payments/2', array_replace($this->payment('2', 100), ['status' => 'pending']));
        if (!$valid) {
            $this->expectException(\DomainException::class);
        }
        self::assertSame(['2'], array_column($this->evidence->payments($order, [], true, [], false, true), 'id'));
    }

    public function testAttemptWithoutAProviderIdIsNotPersisted(): void
    {
        $order = $this->order(42);
        PaymentAttempt::record($order, 'payment', '', $this->terms());
        self::assertSame([], PaymentAttempt::terms($order, 'payment', ''));
    }

    public function testFailedAttemptPersistenceIsLoggedAfterProviderCreation(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(42);
        $order->shouldReceive('update_meta_data')->once();
        $order->shouldReceive('save_meta_data')->once()->andThrow(new \RuntimeException('Storage unavailable'));
        $logger = Mockery::mock(\WC_Logger_Interface::class);
        \WP_Mock::userFunction('wc_get_logger')->once()->andReturn($logger);
        $logger->shouldReceive('error')->once()->with('Payment attempt evidence could not be saved', ['source' => 'mercadopago']);
        PaymentAttempt::record($order, 'payment', '321', $this->terms());
        $this->addToAssertionCount(1);
    }

    public function testOnlyFullOwnChargeCanBeSelectedAcrossDirectAttempts(): void
    {
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['101', '102', '103', '104']);
        foreach (['101', '102', '103', '104'] as $id) {
            PaymentAttempt::record($order, 'payment', $id, $this->terms());
        }
        $this->respond('/v1/payments/101', array_merge($this->payment('101', 100), ['external_reference' => 'WC-7']));
        $this->respond('/v1/payments/102', $this->payment('102', 45));
        $this->respond('/v1/payments/103', $this->payment('103', 55));
        $this->respond('/v1/payments/104', $this->payment('104', 100));
        self::assertSame(['104'], array_column($this->evidence->payments($order, [], true), 'id'));
    }

    /** @dataProvider unavailablePaymentResponses */
    public function testVerifiedApprovalCanSettleButIncompleteEvidenceCannotAuthorizeFullRefund(int $status): void
    {
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['101', '102']);
        foreach (['101', '102'] as $id) {
            PaymentAttempt::record($order, 'payment', $id, $this->terms());
        }
        $this->requester->shouldReceive('get')->with('/v1/payments/101', [])
            ->andReturn(new HttpResponse($status, [], '', []));
        $this->respond('/v1/payments/102', $this->payment('102', 100));

        self::assertSame(['102'], array_column($this->evidence->payments($order, []), 'id'));
        $this->expectException(PaymentEvidenceUnavailableException::class);
        $this->evidence->payments($order, [], false, [], true, true);
    }

    public static function unavailablePaymentResponses(): array
    {
        return ['access denied' => [403], 'provider unavailable' => [503]];
    }

    public function testDistinctMembersOfSameMerchantOrderCoverItsBalance(): void
    {
        $order = $this->order(42, 'woo-mercado-pago-basic');
        PaymentAttempt::record($order, 'preference', 'pref42', $this->terms());
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['62']);
        $this->metadata->shouldReceive('getPreferenceIds')->andReturn(['pref42']);
        $this->respond('/merchant_orders/search?preference_id=pref42', ['total' => 1, 'elements' => [[
            'id' => 70, 'preference_id' => 'pref42', 'external_reference' => 'WC-42',
            'payments' => [['id' => 61], ['id' => 62]],
        ]]]);
        foreach (['61' => 40, '62' => 60] as $id => $amount) {
            $this->respond('/v1/payments/' . $id, $this->payment((string) $id, $amount) + ['order' => ['id' => 70]]);
        }
        self::assertEqualsCanonicalizing(['61', '62'], array_column($this->evidence->payments($order, []), 'id'));
    }

    public function testPaymentOwnerSurvivesRepeatedReadsAndCompetingOrder(): void
    {
        $order = $this->order(42);
        $second = $this->order(43);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['123']);
        $this->respond('/v1/payments/123', $this->payment('123', 100));
        foreach ([$order, $second] as $candidate) {
            PaymentAttempt::record($candidate, 'payment', '123', $this->terms());
        }
        self::assertCount(1, $this->evidence->payments($order, []));
        self::assertCount(1, $this->evidence->payments($order, []));
        $this->expectException(\DomainException::class);
        $this->evidence->payments($second, []);
    }

    /** @dataProvider invalidSettlement */
    public function testIncompleteFinancialEvidenceCannotSettle(array $changes): void
    {
        $payment = array_replace($this->payment('99', 100), $changes);
        self::assertFalse(PaymentAttempt::settled([$payment, $payment], $this->terms()));
    }

    public static function invalidSettlement(): array
    {
        return [
            [['currency_id' => 'USD']],
            [['transaction_amount' => 90]],
            [['transaction_amount_refunded' => 1]],
            [['transaction_details' => []]],
            [['transaction_details' => ['total_paid_amount' => 99.99]]],
            [['transaction_amount' => 99.999]],
        ];
    }

    public function testCouponCompletesBuyerCashAndFinancingCannotCoverMissingPrincipal(): void
    {
        $payment = $this->payment('99', 100);
        $payment['transaction_details']['total_paid_amount'] = 85;
        $payment['coupon_amount'] = 15;
        self::assertTrue(PaymentAttempt::settled([$payment], $this->terms()));
        $payment['transaction_amount'] = 95;
        $payment['transaction_details']['total_paid_amount'] = 120;
        self::assertFalse(PaymentAttempt::settled([$payment], $this->terms()));
    }

    public function testMismatchingCandidatesEmitOneAnonymousCounter(): void
    {
        $metric = Mockery::mock(Datadog::class);
        $metric->shouldReceive('sendEvent')->once()->with('payment_correlation', 'mismatch', null, null, [], '');
        $evidence = new PaymentEvidence($this->metadata, $this->requester, null, $metric);
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['101', '102']);
        foreach (['101', '102'] as $id) {
            PaymentAttempt::record($order, 'payment', $id, $this->terms());
            $this->respond('/v1/payments/' . $id, $this->payment($id, 30));
        }
        $this->expectException(\DomainException::class);
        $evidence->payments($order, [], true);
    }

    public function testZeroDecimalCurrencyRejectsFractionalCoverage(): void
    {
        $payment = $this->payment('99', 100);
        $payment['currency_id'] = 'CLP';
        $terms = array_replace($this->terms(), ['currency' => 'CLP']);
        self::assertTrue(PaymentAttempt::settled([$payment], $terms));
        $payment['transaction_amount'] = 99.99;
        self::assertFalse(PaymentAttempt::settled([$payment], $terms));
    }

    public function testPartiallyRefundedPaymentIsRenderedAsRefundHistory(): void
    {
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['81']);
        PaymentAttempt::record($order, 'payment', '81', $this->terms());
        $this->respond('/v1/payments/81', array_replace($this->payment('81', 100), ['transaction_amount_refunded' => 1]));
        $history = $this->evidence->payments($order, [], false, [], false, false, true);
        self::assertSame('refunded', $history[0]['status']);
        self::assertSame('partially_refunded', $history[0]['status_detail']);
        $this->expectException(\DomainException::class);
        $this->evidence->payments($order, []);
    }

    public function testShadowReadDoesNotChangeTheContractOfThePaymentReader(): void
    {
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentContract')->with($order)->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn([]);
        self::assertSame([], $this->evidence->observeLegacyNotificationOnSmartPix()->payments($order, []));
        $this->expectException(\DomainException::class);
        $this->evidence->payments($order, []);
    }

    /** @dataProvider ownershipOutcomes */
    public function testExistingOrContendedPaymentOwnershipIsReadWithoutOverwritingIt(
        ?string $existing,
        ?string $winner,
        bool $accepted
    ): void {
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['81']);
        PaymentAttempt::record($order, 'payment', '81', $this->terms());
        $this->respond('/v1/payments/81', $this->payment('81', 100));
        $key = '_mp_payment_owner_81';
        $db = $GLOBALS['wpdb'];
        $reads = $db->shouldReceive('get_var')->with([$key]);
        if ($existing === null) {
            $reads->twice()->andReturn(null, $winner);
            $db->shouldReceive('query')->once()->with([$key, '42'])->andReturn(0);
        } else {
            $reads->once()->andReturn($existing);
            $db->shouldNotReceive('query');
        }
        if (!$accepted) {
            $this->expectException(\DomainException::class);
        }
        $observed = $this->evidence->payments($order, []);
        self::assertSame(['81'], array_column($observed, 'id'));
    }

    public static function ownershipOutcomes(): array
    {
        return [
            'same owner requires only a read' => ['42', null, true],
            'different owner requires only a read' => ['99', null, false],
            'same owner wins concurrent insert' => [null, '42', true],
            'different owner wins concurrent insert' => [null, '99', false],
        ];
    }

    public function testStorageFailureDoesNotAuthorizeStatusApplication(): void
    {
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['81']);
        PaymentAttempt::record($order, 'payment', '81', $this->terms());
        $this->respond('/v1/payments/81', $this->payment('81', 100));
        $GLOBALS['wpdb']->shouldReceive('query')->once()->with(['_mp_payment_owner_81', '42'])->andReturn(false);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Payment ownership storage unavailable');
        $this->evidence->payments($order, []);
    }

    /** @dataProvider incompleteMerchantOrders */
    public function testRequiresACompleteAndConsistentPreferenceResult(array $search, string $exception): void
    {
        $order = $this->order(42);
        PaymentAttempt::record($order, 'preference', 'pref42', $this->terms());
        $this->metadata->shouldReceive('getPaymentIds')->andReturn([]);
        $this->metadata->shouldReceive('getPreferenceIds')->andReturn(['pref42']);
        $this->respond('/merchant_orders/search?preference_id=pref42', $search);
        $this->respond('/v1/payments/81', $this->payment('81', 100) + ['order' => ['id' => 82]]);
        $this->expectException($exception);
        $this->evidence->payments($order, []);
    }

    public static function incompleteMerchantOrders(): array
    {
        $merchant = ['id' => 71, 'preference_id' => 'pref42', 'external_reference' => 'WC-42', 'payments' => [['id' => 81]]];
        return [
            'missing search elements' => [['total' => 1], \RuntimeException::class],
            'truncated page' => [['total' => 5, 'elements' => [$merchant]], \RuntimeException::class],
            'conflicting orders' => [['total' => 2, 'elements' => [$merchant, array_replace($merchant, ['id' => 72])]], \DomainException::class],
            'payment for another merchant order' => [['total' => 1, 'elements' => [$merchant]], \DomainException::class],
        ];
    }

    public function testPixReadBudgetDoesNotDiscardTheVerifiedPendingPaymentForDisplay(): void
    {
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(array_merge(['invalid'], range(81, 91)));
        foreach (range(81, 89) as $id) {
            PaymentAttempt::record($order, 'payment', (string) $id, $this->terms());
            $this->respond('/v1/payments/' . $id, array_replace($this->payment((string) $id, 100), ['status' => 'pending']));
        }
        $this->requester->shouldNotReceive('get')->with('/v1/payments/90', []);
        $observed = $this->evidence->payments($order, [], true);
        self::assertSame(range(81, 89), array_map('intval', array_column($observed, 'id')));
        $this->expectException(\DomainException::class);
        $this->evidence->payments($order, [], true, [], false, true);
    }

    public function testStrictRefundStopsBeforeReadingTruncatedPaymentHistory(): void
    {
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(range(1, 51));
        $this->requester->shouldNotReceive('get');
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Refund requires complete payment history');
        $this->evidence->payments($order, [], false, [], true, true);
    }

    /** @testWith [false]
     *            [true]
     */
    public function testTruncatedSyncRequiresVerifiedApproval(bool $approved): void
    {
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(range(1, 51));
        foreach (range(1, 50) as $id) {
            PaymentAttempt::record($order, 'payment', (string) $id, $this->terms());
            $payment = $this->payment((string) $id, 100);
            $payment['status'] = $approved && $id === 1 ? 'approved' : 'rejected';
            $this->respond('/v1/payments/' . $id, $payment);
        }
        if (!$approved) {
            $this->expectException(\DomainException::class);
        }
        $payments = $this->evidence->payments($order, [], false, [], false, true, true);
        self::assertSame('approved', $payments[0]['status']);
    }

    public function testPreferenceLimitConsultsOnlyTheTenMostRecentAttempts(): void
    {
        $order = $this->order(42);
        $prefs = [];
        foreach (range(1, 11) as $sequence) {
            $pref = 'p' . $sequence;
            $prefs[] = $pref;
            if ($sequence > 1) {
                $this->respond('/merchant_orders/search?preference_id=' . $pref, ['total' => 0, 'elements' => null]);
            }
        }
        $this->metadata->shouldReceive('getPaymentIds')->andReturn([]);
        $this->metadata->shouldReceive('getPreferenceIds')->andReturn($prefs);
        $this->requester->shouldNotReceive('get')->with('/merchant_orders/search?preference_id=p1', []);
        $this->expectException(\DomainException::class);
        $this->evidence->payments($order, []);
    }

    /** @dataProvider invalidSettlementInputs */
    public function testSettlementRequiresUsableAmountsInOneCurrency(array $terms, array $changes): void
    {
        $payment = array_replace($this->payment('1', 100), $changes);
        self::assertFalse(PaymentAttempt::settled([$payment], array_replace($this->terms(), $terms)));
    }

    public static function invalidSettlementInputs(): array
    {
        return [
            'empty currency' => [['currency' => ''], []],
            'zero amount requested' => [['amount' => 0], []],
            'out of range' => [['amount' => PHP_INT_MAX], []],
            'different currency' => [[], ['currency_id' => 'CLP']],
            'no payment identity' => [[], ['id' => '']],
            'nonfinite principal' => [[], ['transaction_amount' => INF]],
            'invalid cash' => [[], ['transaction_details' => ['total_paid_amount' => -1]]],
            'incomplete coupon' => [[], ['coupon_amount' => 'unknown']],
        ];
    }

    /** @dataProvider unverifiableChargeHistories */
    public function testStrictRefundStopsOnAnOwnedChargeWithoutVerifiableDetails(array $override, bool $strict, ?array $expected): void
    {
        $order = $this->order(42);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['1', '2']);
        foreach (['1', '2'] as $id) {
            PaymentAttempt::record($order, 'payment', $id, $this->terms());
        }
        $this->respond('/v1/payments/1', $this->payment('1', 100));
        $this->respond('/v1/payments/2', array_replace($this->payment('2', 100), ['transaction_amount_refunded' => 40], $override));
        if ($expected === null) {
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('Refund requires complete payment history');
        }
        self::assertSame($expected, array_column($this->evidence->payments($order, [], false, [], $strict, $strict), 'id'));
    }

    public static function unverifiableChargeHistories(): array
    {
        return [
            'owned approval without payment type, strict refund' => [['payment_type_id' => ''], true, null],
            'owned approval without payment method, strict refund' => [['payment_method_id' => ''], true, null],
            'owned charge with an unknown status, strict refund' => [['status' => 'unexpected'], true, null],
            'owned approval without payment type, status read' => [['payment_type_id' => ''], false, ['1']],
            'foreign charge without payment type, strict refund' => [['payment_type_id' => '', 'external_reference' => 'WC-99'], true, ['1']],
        ];
    }
}
