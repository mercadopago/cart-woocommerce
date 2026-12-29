<?php

namespace MercadoPago\Woocommerce\Tests\Hooks;

use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use MercadoPago\Woocommerce\Hooks\Blocks;
use MercadoPago\Woocommerce\Blocks\AbstractBlock;
use MercadoPago\Woocommerce\Blocks\BasicBlock;
use MercadoPago\Woocommerce\Gateways\BasicGateway;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Helpers;
use MercadoPago\Woocommerce\Helpers\Currency;
use MercadoPago\Woocommerce\Helpers\Session;
use MercadoPago\Woocommerce\WoocommerceMercadoPago;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use WP_Mock;

if (!defined('ABSPATH')) {
    exit;
}

class BlocksTest extends TestCase
{
    protected function setUp(): void
    {
        WP_Mock::setUp();
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
        Mockery::close();
    }

    public function testCheckoutScriptsActionPreservesTheCallbackAndPlatformDefaults(): void
    {
        $callback = [$this->block(), 'resetCheckoutSession'];
        $registered = false;
        WP_Mock::onActionAdded('woocommerce_blocks_enqueue_checkout_block_scripts_before')
            ->with($callback, 10, 1)
            ->perform(function () use (&$registered) {
                $registered = true;
            });

        (new Blocks())->registerBlocksEnqueueCheckoutScriptsBefore($callback);

        $this->assertTrue($registered, 'The real Blocks hook must register before checkout scripts are enqueued.');
    }

    public function testStoreApiRegistrationPreservesNamespaceAndInvocableRealCallback(): void
    {
        $callback = [$this->block(), 'updateCartToRegisterDiscountAndCommission'];
        $registration = null;
        WP_Mock::userFunction('woocommerce_store_api_register_update_callback', [
            'return' => function ($receivedRegistration) use (&$registration) {
                $registration = $receivedRegistration;
            },
        ]);

        (new Blocks())->registerBlocksUpdated('mercadopago_blocks_update_cart', $callback);

        $this->assertSame(['namespace' => 'mercadopago_blocks_update_cart', 'callback' => $callback], $registration);
        $writes = [];
        $session = Mockery::mock('WC_Session');
        $session->shouldReceive('set')->twice()
            ->andReturnUsing(function ($key, $value) use (&$writes) {
                $writes[] = [$key, $value];
            });
        WP_Mock::userFunction('WC', ['return' => (object) ['session' => $session]]);

        // Execute the actual production callback through real AbstractBlock and Session code.
        ($registration['callback'])(['action' => 'add', 'gateway' => 'woo-mercado-pago-basic']);

        $this->assertSame([
            ['mercadopago_blocks_action', 'add'],
            ['mercadopago_blocks_gateway', 'woo-mercado-pago-basic'],
        ], $writes);
    }

    private function block(): BasicBlock
    {
        // Skip unrelated constructor wiring; the callback and session helper remain real.
        $helpers = (new ReflectionClass(Helpers::class))->newInstanceWithoutConstructor();
        $helpers->session = new Session();
        $mercadopago = (new ReflectionClass(WoocommerceMercadoPago::class))->newInstanceWithoutConstructor();
        $mercadopago->helpers = $helpers;
        $block = (new ReflectionClass(BasicBlock::class))->newInstanceWithoutConstructor();
        $property = new ReflectionProperty(AbstractBlock::class, 'mercadopago');
        $property->setAccessible(true);
        $property->setValue($block, $mercadopago);

        return $block;
    }

    /** @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFastPaymentsRegistersThePhpRoundedTotalOfTheCurrentCart(): void
    {
        class_alias(FastPaymentsCartSchemaFixture::class, CartSchema::class);
        $registration = null;
        WP_Mock::userFunction('woocommerce_store_api_register_endpoint_data')->once()
            ->andReturnUsing(static function (array $data) use (&$registration): void {
                $registration = $data;
            });
        $currency = Mockery::mock(Currency::class);
        $gateway = $this->fastPaymentsGateway($currency);
        $currency->shouldReceive('getRatio')->with($gateway)->andReturn(0.5);
        $currency->shouldReceive('getCurrencyCode')->with($gateway)->andReturn('BRL');
        $this->mockWooCommerceCart([CustomGateway::ID => $gateway]);
        WP_Mock::userFunction('wc_add_number_precision')->with(31.13)->andReturn(3113);

        (new Blocks())->registerFastPaymentsCartAmount();

        $this->assertSame('cart', $registration['endpoint']);
        $this->assertSame('mercadopago_fast_payments', $registration['namespace']);
        $this->assertSame([
            'cart_total' => ['type' => 'string', 'readonly' => true],
            'amount' => ['type' => 'string', 'readonly' => true],
        ], ($registration['schema_callback'])());
        $this->assertSame(['cart_total' => '3113', 'amount' => '15.57'], ($registration['data_callback'])());
    }

    /** @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFastPaymentsCartAmountIsNotRegisteredWithoutTheStoreApi(): void
    {
        // Older WooCommerce: neither the registration function nor the cart schema exists.
        (new Blocks())->registerFastPaymentsCartAmount();

        $this->assertFalse(function_exists('woocommerce_store_api_register_endpoint_data'));
    }

    /** @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFastPaymentsCartAmountIsNotRegisteredWithoutTheCartSchema(): void
    {
        WP_Mock::userFunction('woocommerce_store_api_register_endpoint_data')->never();

        (new Blocks())->registerFastPaymentsCartAmount();

        $this->assertFalse(class_exists(CartSchema::class));
    }

    public function testFastPaymentsOmitsTheAmountWhenTheGatewayIsMissing(): void
    {
        $this->mockWooCommerceCart([]);

        $this->assertSame([], (new Blocks())->fastPaymentsCartAmount());
    }

    /**
     * With the card row off, the amount follows the Checkout Pro row that shows the list.
     *
     * @testWith [true, true, true]
     *           [true, false, false]
     *           [false, true, false]
     *           [null, true, false]
     */
    public function testFastPaymentsAmountFollowsTheCheckoutProRowWithoutTheCardRow(
        ?bool $basicAvailable,
        bool $fastPaymentsEnabled,
        bool $expected
    ): void {
        $currency = Mockery::mock(Currency::class);
        $gateway = $this->fastPaymentsGateway($currency, false);
        $currency->shouldReceive('getRatio')->with($gateway)->andReturn(1.0);
        $currency->shouldReceive('getCurrencyCode')->with($gateway)->andReturn('BRL');
        $gateways = [CustomGateway::ID => $gateway];
        if ($basicAvailable !== null) {
            $basic = Mockery::mock(BasicGateway::class);
            $basic->shouldReceive('is_available')->andReturn($basicAvailable);
            $basic->shouldReceive('isFastPaymentsEnabled')->andReturn($fastPaymentsEnabled);
            $gateways[BasicGateway::ID] = $basic;
        }
        $this->mockWooCommerceCart($gateways);
        WP_Mock::userFunction('wc_add_number_precision')->with(31.13)->andReturn(3113);

        $this->assertSame(
            $expected ? ['cart_total' => '3113', 'amount' => '31.13'] : [],
            (new Blocks())->fastPaymentsCartAmount()
        );
    }

    /** @testWith [0.0]
     *            [null]
     */
    public function testFastPaymentsOmitsTheAmountWhenCurrencyConversionIsUnavailable(?float $ratio): void
    {
        $currency = Mockery::mock(Currency::class);
        $gateway = $this->fastPaymentsGateway($currency);
        $currency->shouldReceive('getRatio')->with($gateway)->andReturnUsing(static function () use ($ratio): float {
            if ($ratio === null) {
                throw new RuntimeException('No exchange rate');
            }
            return $ratio;
        });
        $currency->shouldReceive('getCurrencyCode')->with($gateway)->andReturn('BRL');
        $this->mockWooCommerceCart([CustomGateway::ID => $gateway]);

        $this->assertSame([], (new Blocks())->fastPaymentsCartAmount());
    }

    private function fastPaymentsGateway(Currency $currency, bool $available = true): CustomGateway
    {
        $gateway = Mockery::mock(CustomGateway::class);
        $gateway->shouldReceive('is_available')->andReturn($available);
        $gateway->shouldReceive('isSuperTokenAvailable')->andReturn(true);
        $gateway->shouldReceive('isMissingCredentials')->andReturn(false);
        $plugin = (new ReflectionClass(WoocommerceMercadoPago::class))->newInstanceWithoutConstructor();
        $plugin->helpers = (new ReflectionClass(Helpers::class))->newInstanceWithoutConstructor();
        $plugin->helpers->currency = $currency;
        $gateway->mercadopago = $plugin;

        return $gateway;
    }

    private function mockWooCommerceCart(array $availableGateways): void
    {
        $cart = Mockery::mock(\WC_Cart::class);
        $cart->shouldReceive('get_total')->with('edit')->andReturn('31.13');
        $gateways = Mockery::mock(\WC_Payment_Gateways::class);
        $gateways->shouldReceive('payment_gateways')->andReturn($availableGateways);
        $woocommerce = Mockery::mock(\WooCommerce::class);
        $woocommerce->cart = $cart;
        $woocommerce->shouldReceive('payment_gateways')->andReturn($gateways);
        WP_Mock::userFunction('WC')->andReturn($woocommerce);
    }
}

final class FastPaymentsCartSchemaFixture
{
    public const IDENTIFIER = 'cart';
}
