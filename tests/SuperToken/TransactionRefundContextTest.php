<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\SuperToken\TransactionException;
use MercadoPago\Woocommerce\SuperToken\TransactionRefundContext;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Refund;
use WP_Mock;

class TransactionRefundContextTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    protected function setUp(): void
    {
        WP_Mock::setUp();
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
    }

    public function testZeroedPanelLineRowsMarkTheFastPaymentsRefundForWooCommercePartialRule(): void
    {
        $this->orderWithGateway(CustomGateway::ID);
        $refund = Mockery::mock(WC_Order_Refund::class);
        $refund->shouldReceive('update_meta_data')->once()->with(TransactionRefundContext::LINE_ITEMS_REQUESTED_META, 'yes');

        (new TransactionRefundContext())->capture($refund, [
            'order_id' => 75, 'refund_payment' => true,
            'line_items' => [11 => ['qty' => 0, 'refund_total' => 0, 'refund_tax' => []]],
        ]);
    }

    /** @testWith [[], "woo-mercado-pago-custom"]
     *            [{"11": {"qty": 1, "refund_total": 10}}, "woo-mercado-pago-pix"]
     */
    public function testRefundWithoutRequestedLinesOrFromAnotherGatewayIsNotMarked(array $lineItems, string $gateway): void
    {
        if ($lineItems !== []) {
            $this->orderWithGateway($gateway);
        }
        $refund = Mockery::mock(WC_Order_Refund::class);
        $refund->shouldNotReceive('update_meta_data');

        (new TransactionRefundContext())->capture($refund, ['order_id' => 75, 'refund_payment' => true, 'line_items' => $lineItems]);
    }

    public function testOnlyAGatewayRefundIsKeptForTheOrdersRefund(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(75);
        $refund = Mockery::mock(WC_Order_Refund::class);
        $context = new TransactionRefundContext();

        // A manual refund (refund_payment false) must not become the Orders refund target.
        $context->capture($refund, ['order_id' => 75, 'refund_payment' => false]);

        $this->expectException(TransactionException::class);
        $context->resolve($order, 10.0);
    }

    private function orderWithGateway(string $gateway): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_payment_method')->andReturn($gateway);
        WP_Mock::userFunction('wc_get_order')->with(75)->andReturn($order);
    }
}
