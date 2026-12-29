<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\PaymentEvidence;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class LegacyPaymentEvidenceTest extends TestCase
{
    use UsesPaymentEvidence;

    private const HEADERS = ['Authorization: Bearer fixture-310'];
    private OrderMetadata $metadata;
    private Requester $requester;
    private PaymentEvidence $evidence;
    private \WC_Order $order;

    protected function setUp(): void
    {
        WP_Mock::setUp();
        $this->installOwnershipDatabase();
        $this->metadata = Mockery::mock(OrderMetadata::class);
        $this->metadata->shouldReceive('getPaymentContract')->andReturn('');
        $this->requester = Mockery::mock(Requester::class);
        $this->evidence = new PaymentEvidence($this->metadata, $this->requester);
        $this->order = Mockery::mock(\WC_Order::class);
        $this->order->shouldReceive('get_id')->andReturn(42);
        $this->order->shouldReceive('get_currency')->andReturn('BRL');
        $this->order->shouldReceive('get_total')->andReturn('100.00');
        $this->order->shouldReceive('get_meta')->andReturn('')->byDefault();
        WP_Mock::userFunction('get_option')->with('siteurl')->andReturn('https://merchant.example');
        WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->previousDatabase;
        WP_Mock::tearDown();
        Mockery::close();
    }

    private function payment(string $reference, float $amount): array
    {
        return [
            'id' => 81,
            'external_reference' => $reference,
            'metadata' => ['seller_website' => 'https://merchant.example'],
            'currency_id' => 'BRL',
            'collector_id' => 310,
            'payment_method_id' => 'visa',
            'payment_type_id' => 'credit_card',
            'status' => 'approved',
            'transaction_amount' => $amount,
            'transaction_amount_refunded' => 0,
            'transaction_details' => ['total_paid_amount' => $amount],
        ];
    }

    private function respond(string $url, array $body): void
    {
        $this->requester->shouldReceive('get')->with($url, self::HEADERS)
            ->andReturn(new HttpResponse(200, [], '', $body));
    }

    /** @dataProvider legacyDirectLinks */
    public function testDirectLegacyPaymentNeedsIndependentOrderEvidence(string $transactionId, bool $pix, string $ratio, bool $valid): void
    {
        $this->metadata->shouldReceive('getPreferenceIds')->andReturn([]);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['81']);
        $this->order->shouldReceive('get_transaction_id')->with('edit')->andReturn($transactionId);
        $this->order->shouldReceive('get_meta')->with(OrderMetadata::CURRENCY_RATIO)->andReturn($ratio);

        $payment = $this->payment('WC-42', 100);
        if ($pix) {
            $payment['payment_method_id'] = 'pix';
            $payment['payment_type_id'] = 'bank_transfer';
            $payment['point_of_interaction'] = ['transaction_data' => ['qr_code' => 'fixture-only']];
            $this->metadata->shouldReceive('getPixQrCodeMeta')->with($this->order)->andReturn('fixture-only');
        }
        $this->respond('/v1/payments/81', $payment);
        if (!$valid) {
            $this->expectException(\DomainException::class);
        }
        self::assertSame([81], array_column($this->evidence->payments($this->order, self::HEADERS), 'id'));
    }

    public static function legacyDirectLinks(): array
    {
        return [
            'stored WooCommerce transaction' => ['81', false, '1', true],
            'stored Pix charge QR' => ['', true, '1', true],
            'only an imported payment identifier' => ['', false, '1', false],
            'missing original exchange terms' => ['81', false, '2', false],
        ];
    }

    /** @dataProvider historicalTimestamps */
    public function testLegacyCardUsesTheTimestampOriginallySavedByCheckout(string $historicalDate, string $created, bool $valid): void
    {
        $store = new OrderMetadata(new OrderMeta(), Mockery::mock(Logs::class));
        $this->order->shouldReceive('get_meta')->with('PAYMENT_ID: DATE', true)->andReturn('81: ' . $historicalDate);
        $this->metadata->shouldReceive('getPreferenceIds')->andReturn([]);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['81']);
        $this->order->shouldReceive('get_transaction_id')->with('edit')->andReturn('');
        $this->metadata->shouldReceive('hasCreatedPayment')->once()->with($this->order, '81', $created)
            ->andReturnUsing([$store, 'hasCreatedPayment']);
        $payment = $this->payment('WC-42', 100);
        $this->respond('/v1/payments/81', $payment + ['date_created' => $created]);

        if (!$valid) {
            $this->expectException(\DomainException::class);
        }
        self::assertSame([81], array_column($this->evidence->payments($this->order, self::HEADERS), 'id'));
    }

    public static function historicalTimestamps(): array
    {
        return [
            'identical timestamp' => ['2026-10-08T12:00:00.000-03:00', '2026-10-08T12:00:00.000-03:00', true],
            'lookup returns whole seconds' => ['2026-10-08T12:00:00.738-03:00', '2026-10-08T12:00:00.000-03:00', true],
            'different second' => ['2026-10-08T12:00:01.738-03:00', '2026-10-08T12:00:00.000-03:00', false],
            'different offset' => ['2026-10-08T12:00:00.738-04:00', '2026-10-08T12:00:00.000-03:00', false],
            'lookup retains differing milliseconds' => ['2026-10-08T12:00:00.738-03:00', '2026-10-08T12:00:00.739-03:00', false],
            'malformed stored fraction' => ['2026-10-08T12:00:00.any-03:00', '2026-10-08T12:00:00.000-03:00', false],
        ];
    }

    /** @dataProvider legacyPreferenceBalances */
    public function testUsesOriginalPreferenceItemsAndShipping(string $reference, float $paid, bool $valid): void
    {
        $this->metadata->shouldReceive('getPreferenceIds')->andReturn(['original-preference']);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn([]);
        $this->respond('/merchant_orders/search?preference_id=original-preference', [
            'total' => 1,
            'elements' => [[
                'id' => 71,
                'preference_id' => 'original-preference',
                'external_reference' => $reference,
                'payments' => [['id' => 81]],
            ]],
        ]);
        $this->respond('/checkout/preferences/original-preference', [
            'id' => 'original-preference',
            'collector_id' => 310,
            'external_reference' => $reference,
            'items' => [['quantity' => 2, 'unit_price' => 45.0, 'currency_id' => 'BRL']],
            'shipments' => ['cost' => 10.0],
        ]);
        $this->respond('/v1/payments/81', $this->payment($reference, $paid) + ['order' => ['id' => 71]]);
        if (!$valid) {
            $this->expectException(\DomainException::class);
        }
        self::assertSame([81], array_column($this->evidence->payments($this->order, self::HEADERS), 'id'));
    }

    public static function legacyPreferenceBalances(): array
    {
        return [
            'items and shipping covered' => ['WC-42', 100.0, true],
            'shipping still due' => ['WC-42', 90.0, false],
            'different order with overlapping digits' => ['WC-142', 100.0, false],
        ];
    }

    /** @dataProvider attemptLookups */
    public function testNotificationResolvesOnlyAUniqueOrderAndItsOriginalReference(
        array $notification,
        int $matches,
        array $terms,
        bool $resolved
    ): void {
        $notification += ['external_reference' => 'OLD-42'];
        $keys = ['relation' => 'OR'];
        if (isset($notification['preference_id'])) {
            $keys[] = ['key' => '_mp_attempt_preference_' . hash('sha256', 'pref'), 'compare' => 'EXISTS'];
        }
        if (isset($notification['payments'])) {
            $keys[] = ['key' => '_mp_attempt_payment_' . hash('sha256', '81'), 'compare' => 'EXISTS'];
        }
        WP_Mock::userFunction('wc_get_orders')->once()->with(['limit' => 2, 'meta_query' => $keys])
            ->andReturn(array_fill(0, $matches, $this->order));
        $this->order->shouldReceive('get_meta')->with($keys[0]['key'])->andReturn($terms);
        $found = \MercadoPago\Woocommerce\Order\PaymentAttempt::findOrderForNotification($notification);
        self::assertSame($resolved ? $this->order : null, $found);
    }

    public static function attemptLookups(): array
    {
        $terms = ['reference' => 'OLD-42', 'order_id' => '42'];
        $payments = ['payments' => [['id' => 81], ['id' => 81]]];
        return [
            'deduplicate payment ids' => [$payments, 1, $terms, true],
            'preference after prefix change' => [['preference_id' => 'pref'], 1, $terms, true],
            'ambiguous matches' => [$payments, 2, $terms, false],
            'no order' => [$payments, 0, $terms, false],
            'different order' => [$payments, 1, array_replace($terms, ['order_id' => '43']), false],
            'different reference' => [$payments, 1, array_replace($terms, ['reference' => 'WC-42']), false],
        ];
    }

    /** @dataProvider notificationPaymentCounts */
    public function testNotificationPaymentLimitIsCheckedBeforeLookingUpOrders(int $count, bool $resolved): void
    {
        $payments = [];
        $query = ['relation' => 'OR'];
        for ($id = 81; $id < 81 + $count; $id++) {
            $payments[] = ['id' => $id];
            $query[] = ['key' => '_mp_attempt_payment_' . hash('sha256', (string) $id), 'compare' => 'EXISTS'];
        }
        $lookups = [];
        $order = $this->order;
        WP_Mock::userFunction('wc_get_orders', [
            'times' => $resolved ? 1 : 0,
            'args' => [['limit' => 2, 'meta_query' => $query]],
            'return' => static function (array $args) use (&$lookups, $order): array {
                $lookups[] = $args;
                return [$order];
            },
        ]);
        if ($resolved) {
            $this->order->shouldReceive('get_meta')->once()
                ->with('_mp_attempt_payment_' . hash('sha256', '81'))
                ->andReturn(['reference' => 'OLD-42', 'order_id' => '42']);
        }

        $found = \MercadoPago\Woocommerce\Order\PaymentAttempt::findOrderForNotification([
            'external_reference' => 'OLD-42', 'payments' => $payments,
        ]);

        self::assertSame($resolved ? $this->order : null, $found);
        self::assertSame($resolved ? [['limit' => 2, 'meta_query' => $query]] : [], $lookups);
        if (!$resolved) {
            $this->order->shouldNotHaveReceived('get_meta');
        }
    }

    public static function notificationPaymentCounts(): array
    {
        return ['ten payments remain eligible' => [10, true], 'eleven payments stop before lookup' => [11, false]];
    }

    /** @dataProvider legacyGatewayProof */
    public function testHistoricalGatewayEvidenceMatchesTheOriginalOrder(array $changes, bool $valid): void
    {
        $this->metadata->shouldReceive('getPreferenceIds')->andReturn([]);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn(['81']);
        $this->order->shouldReceive('get_transaction_id')->with('edit')->andReturn('');
        $this->order->shouldReceive('get_checkout_order_received_url')->andReturn('https://merchant.example/order/42');
        $this->metadata->shouldReceive('getTicketTransactionDetailsMeta')->andReturn('https://provider.example/ticket/81');
        $this->respond('/v1/payments/81', array_replace_recursive($this->payment('WC-42', 100), $changes));
        if (!$valid) {
            $this->expectException(\DomainException::class);
        }
        self::assertSame([81], array_column($this->evidence->payments($this->order, self::HEADERS), 'id'));
    }

    public static function legacyGatewayProof(): array
    {
        return [
            'ticket' => [['payment_type_id' => 'ticket', 'transaction_details' => ['external_resource_url' => 'https://provider.example/ticket/81']], true],
            'PSE callback' => [['payment_method_id' => 'pse', 'callback_url' => 'https://merchant.example/order/42'], true],
            'PSE callback for another order' => [['payment_method_id' => 'pse', 'callback_url' => 'https://merchant.example/order/43'], false],
            'Super Token checkout' => [['metadata' => ['checkout_type' => 'super_token'], 'additional_info' => ['items' => [['id' => '42', 'title' => 'Consolidated Items']]]], true],
            'different merchant website' => [['metadata' => ['seller_website' => 'https://different.example']], false],
        ];
    }

    /** @dataProvider incompleteLegacyPreference */
    public function testIncompleteHistoricalPreferenceDoesNotAuthorizeThePayment(array $changes): void
    {
        $this->metadata->shouldReceive('getPreferenceIds')->andReturn(['p42']);
        $this->metadata->shouldReceive('getPaymentIds')->andReturn([]);
        $this->respond('/merchant_orders/search?preference_id=p42', ['total' => 1, 'elements' => [[
            'id' => 71, 'preference_id' => 'p42', 'external_reference' => 'WC-42', 'payments' => [['id' => 81]],
        ]]]);
        $this->respond('/checkout/preferences/p42', array_replace([
            'id' => 'p42', 'external_reference' => 'WC-42', 'collector_id' => 310,
            'items' => [['unit_price' => 100, 'quantity' => 1, 'currency_id' => 'BRL']],
        ], $changes));
        $this->requester->shouldNotReceive('get')->with('/v1/payments/81', self::HEADERS);
        $this->expectException(\DomainException::class);
        $this->evidence->payments($this->order, self::HEADERS);
    }

    public static function incompleteLegacyPreference(): array
    {
        $item = ['quantity' => 1, 'currency_id' => 'BRL', 'unit_price' => '50.00'];
        return [
            'wrong preference' => [['id' => 'p43']],
            'missing items' => [['items' => []]],
            'mixed currencies' => [['items' => [$item, array_replace($item, ['currency_id' => 'CLP'])]]],
            'missing currency' => [['items' => [['quantity' => 1, 'unit_price' => 50]]]],
            'invalid price' => [['items' => [array_replace($item, ['unit_price' => 'unknown'])]]],
            'invalid quantity' => [['items' => [array_replace($item, ['quantity' => 1.5])]]],
            'zero quantity' => [['items' => [array_replace($item, ['quantity' => 0])]]],
            'invalid shipping' => [['shipments' => ['cost' => -1]]],
        ];
    }
}
