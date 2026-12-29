<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Libraries\Logs\Transports\File;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\PaymentAttempt;
use MercadoPago\Woocommerce\Order\PaymentReconciliation;
use MercadoPago\Woocommerce\Tests\Order\Support\PaymentRaceOrder;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class PaymentReconciliationRaceTest extends TestCase
{
    use UsesPaymentEvidence;

    protected function setUp(): void
    {
        WP_Mock::setUp();
        $this->installOwnershipDatabase();
        $GLOBALS['wpdb']->prefix = 'wp_';
        WP_Mock::userFunction('clean_post_cache')->andReturn(null);
        WP_Mock::userFunction('wp_cache_delete')->andReturn(true);
        WP_Mock::onFilter('woocommerce_mercadopago_pix_status_lock_enabled')->with(true)->reply(false);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->previousDatabase;
        WP_Mock::tearDown();
        Mockery::close();
    }

    /** @dataProvider cancellationResponses */
    public function testCancellationResponseCannotOverrideUnprovenOrVerifiedApproval(int $http, array $changes, bool $approved): void
    {
        // Declare the external WooCommerce class in this unit environment before loading its boundary double.
        Mockery::mock(\WC_Order::class);
        $order = new PaymentRaceOrder();
        $order->metadata = ['_Mercado_Pago_Payment_IDs' => '100', 'is_production_mode' => 'no'];
        PaymentAttempt::record($order, 'payment', '100', [
            'reference' => 'WC-75', 'currency' => 'BRL', 'amount' => 27, 'collector' => '310', 'ratio' => 1,
        ]);
        $before = $order->metadata;
        $pending = [
            'id' => '100', 'external_reference' => 'WC-75', 'currency_id' => 'BRL', 'collector_id' => 310,
            'status' => 'pending', 'payment_method_id' => 'visa', 'payment_type_id' => 'credit_card',
            'transaction_amount' => 27, 'transaction_amount_refunded' => 0,
            'transaction_details' => ['total_paid_amount' => 27],
        ];
        $response = array_replace($pending, ['status' => 'approved'], $changes);
        $requester = Mockery::mock(Requester::class);
        $read = $requester->shouldReceive('get')->with('/v1/payments/100', ['Authorization: Bearer fixture-310']);
        if ($approved) {
            $read->twice()->andReturn(new HttpResponse(200, [], '', $pending), new HttpResponse(200, [], '', $response));
        } else {
            $read->once()->andReturn(new HttpResponse(200, [], '', $pending));
        }
        $requester->shouldReceive('put')->once()->with('/v1/payments/100', ['Authorization: Bearer fixture-310'], ['status' => 'cancelled'])
            ->andReturn(new HttpResponse($http, [], '', $response));
        $requester->shouldNotReceive('post');
        $seller = Mockery::mock(Seller::class);
        $seller->shouldReceive('getCredentialsAccessTokenTest')->andReturn('fixture-310');
        $logs = Mockery::mock(Logs::class);
        $logs->file = Mockery::mock(File::class)->shouldIgnoreMissing();
        $translations = Mockery::mock(StoreTranslations::class);
        $translations->orderStatus = ['payment_approved' => 'Payment Approved'];
        $translations->commonMessages = [];
        $metadata = new OrderMetadata(new OrderMeta(), $logs);
        $status = new OrderStatus($translations, $metadata, $seller, $requester, $logs);
        WP_Mock::onFilter('woocommerce_payment_complete_order_status')->with('processing', 75, $order)->reply('processing');

        self::assertFalse((new PaymentReconciliation($metadata, $status, $requester, $logs))
            ->canCancelOrder($order, 'WC-75', 'woo-mercado-pago-custom'));

        self::assertSame($approved ? 'processing' : 'pending', $order->status);
        self::assertSame($approved ? 1 : 0, $order->completions);
        self::assertSame($approved ? ['processing'] : [], $order->statusUpdates);
        if ($approved) {
            self::assertSame('100', $order->metadata['_Mercado_Pago_Payment_IDs']);
            self::assertSame([['Mercado Pago: Payment Approved', 0], ['Mercado Pago: Payment Approved', 1]], $order->notes);
            self::assertGreaterThan(0, $order->saves);
        } else {
            self::assertSame($before, $order->metadata);
            self::assertSame([], $order->notes);
            self::assertSame(0, $order->saves);
        }
    }

    public static function cancellationResponses(): array
    {
        return [
            'verified approval wins cancellation race' => [200, [], true],
            'created response also verifies approval' => [201, [], true],
            'JSON object transaction details' => [200, ['transaction_details' => (object) ['total_paid_amount' => 27]], true],
            'approval without principal' => [200, ['transaction_amount' => null], false],
            'approval without transaction details' => [200, ['transaction_details' => null], false],
            'approval without cash amount' => [200, ['transaction_details' => []], false],
            'approval without payment type' => [200, ['payment_type_id' => null], false],
            'approval without payment method' => [200, ['payment_method_id' => null], false],
            'approval without refund balance' => [200, ['transaction_amount_refunded' => null], false],
            'unknown payment state' => [200, ['status' => 'unexpected'], false],
            'different payment' => [200, ['id' => '101'], false],
            'different order reference' => [200, ['external_reference' => 'WC-76'], false],
            'provider error' => [503, [], false],
        ];
    }
}
