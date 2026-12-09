<?php

namespace MercadoPago\Woocommerce\Tests\Traits;

use MercadoPago\Woocommerce\Helpers\PaymentMethods;
use MercadoPago\Woocommerce\Helpers\Strings;
use MercadoPago\Woocommerce\Helpers\Url;
use MercadoPago\Woocommerce\Order\OrderBilling;
use MercadoPago\Woocommerce\Order\OrderShipping;
use MercadoPago\Woocommerce\Tests\Mocks\MercadoPagoMock;
use Mockery;
use WP_Mock;

trait TransactionPayloadFixture
{
    private array $payloadFixtureGlobals = [];

    private ?string $payloadFixtureTimezone = null;

    private function prepareTransactionPayloadFixture(string $gatewayClass, array $options = []): array
    {
        foreach (['mercadopago', '_POST', '_SESSION', '_SERVER'] as $key) {
            $this->payloadFixtureGlobals[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
        }
        $this->payloadFixtureTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $_POST = [];
        $_SESSION = [];
        $_SERVER = ['SERVER_ADDR' => '192.0.2.10'];

        $siteId = $options['site_id'] ?? 'MLB';
        $country = $options['country'] ?? 'BR';
        $currency = $options['currency'] ?? 'BRL';
        $gatewayOptions = $options['gateway_options'] ?? [];
        $gateway = Mockery::mock($gatewayClass);
        $gateway->shouldReceive('processBlocksCheckoutData')->with('mercadopago_checkout_session', [])->andReturn([]);
        $gateway->shouldReceive('get_return_url')->andReturn('https://shop.example.test/return?order=101&#038;key=synthetic');
        $gateway->shouldReceive('getCheckoutExpirationDate')->byDefault()->andReturn($options['expiration'] ?? '1');

        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn(101);
        $order->shouldReceive('get_cancel_order_url')->andReturn('https://shop.example.test/cancel?order=101&#038;key=synthetic');
        foreach ([
            'first_name' => 'Test', 'last_name' => 'Buyer', 'phone' => '11999990000',
            'email' => 'buyer@example.test', 'postcode' => '12345-678',
            'address_1' => 'Rua do Teste 42', 'address_2' => 'Sala 2',
            'city' => 'Sao Paulo', 'state' => 'SP', 'country' => $country,
        ] as $field => $value) {
            $order->shouldReceive('get_billing_' . $field)->andReturn($value);
        }
        foreach ([
            'postcode' => '22222-333', 'address_1' => 'Shipping Street 84', 'address_2' => 'Unit 7',
            'city' => 'Shipping City', 'state' => 'RJ', 'country' => $country,
        ] as $field => $value) {
            $order->shouldReceive('get_shipping_' . $field)->andReturn($value);
        }
        $order->shouldReceive('get_shipping_total')->andReturn('10.00');
        $order->shouldReceive('get_shipping_tax')->andReturn('2.00');
        $order->shouldReceive('get_shipping_method')->andReturn('Delivery');
        $order->shouldReceive('save', 'update_meta_data', 'add_meta_data', 'delete_meta_data')->never();

        $product = Mockery::mock('WC_Product');
        $product->shouldReceive('get_name')->andReturn('Product');
        $product->shouldReceive('get_description')->andReturn('Product details');
        $product->shouldReceive('get_image_id')->andReturn(77);
        $item = Mockery::mock('WC_Order_Item_Product');
        $item->shouldReceive('get_product')->andReturn($product);
        $item->shouldReceive('get_quantity')->andReturn(2);
        $item->shouldReceive('get_product_id')->andReturn(11);
        $item->shouldReceive('get_total')->andReturn(40.0);
        $item->shouldReceive('get_total_tax')->andReturn(4.0);
        $order->shouldReceive('get_items')->withNoArgs()->andReturn([$item]);
        $fee = Mockery::mock('WC_Order_Item_Fee, ArrayAccess');
        $fee->shouldReceive('get_total')->andReturn('3.00');
        $fee->shouldReceive('get_total_tax')->andReturn('1.00');
        $fee->shouldReceive('offsetGet')->with('name')->andReturn('Handling');
        $order->shouldReceive('get_fees')->andReturn([$fee]);

        $mercadopago = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        $GLOBALS['mercadopago'] = $mercadopago;
        $mercadopago->helpers->strings = new Strings();
        $mercadopago->helpers->url = new Url($mercadopago->helpers->strings);
        $mercadopago->helpers->paymentMethods = new PaymentMethods($mercadopago->helpers->url);
        $mercadopago->orderBilling = new OrderBilling();
        $mercadopago->orderShipping = new OrderShipping();
        $mercadopago->woocommerce->version = '9.0.0';
        $mercadopago->helpers->currency->shouldReceive('getRatio')->with($gateway)->andReturn(1.5);
        $mercadopago->helpers->country->shouldReceive('getCountryConfigs')->andReturn([
            'site_id' => $siteId, 'currency' => $currency, 'sponsor_id' => 123456,
        ]);
        $mercadopago->hooks->options->shouldReceive('getGatewayOption')
            ->withArgs(function ($actualGateway, $key, $default = null) use ($gateway) {
                return $actualGateway === $gateway && is_string($key);
            })
            ->andReturnUsing(function ($actualGateway, $key, $default = null) use ($gatewayOptions) {
                return $gatewayOptions[$key] ?? $default;
            });
        $mercadopago->hooks->options->shouldReceive('get')->with('siteurl')->andReturn('https://shop.example.test');
        $mercadopago->storeConfig->shouldReceive('getStoreId')->andReturn('store-');
        $mercadopago->storeConfig->shouldReceive('getStoreName')->with('Mercado Pago')->andReturn('Synthetic Store');
        $mercadopago->storeConfig->shouldReceive('getStoreCategory')->with('others')->andReturn('others');
        $mercadopago->storeConfig->shouldReceive('getCustomDomain')->andReturn('https://notify.example.test/hooks');
        $mercadopago->storeConfig->shouldReceive('getCustomDomainOptions')->andReturn('yes');
        $mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn($options['test_mode'] ?? false);
        $mercadopago->sellerConfig->shouldReceive('getSiteId')->andReturn($siteId);
        $mercadopago->sellerConfig->shouldReceive('getCollectorId')->andReturn('654321');
        $mercadopago->sellerConfig->shouldReceive('getClientId')->andReturn('654321');
        $mercadopago->sellerConfig->shouldReceive('isAutoUpdate')->andReturn(true);
        $mercadopago->sellerConfig->shouldReceive('isTestUser')->andReturn($options['test_user'] ?? false);
        $mercadopago->sellerConfig->shouldReceive('getExPayments')->with($gateway)->andReturn($options['ex_payments'] ?? []);
        $mercadopago->metadataConfig->shouldReceive('getGatewaySettings')->with($gatewayClass::ID)->andReturn(['fixture' => 'enabled']);
        $mercadopago->orderMetadata->shouldReceive('getPaymentBlocks')->with($order)->andReturn('no');
        $mercadopago->helpers->session->shouldReceive('getSession')->with('mp_checkout_session_101')->once()->andReturn(['_mp_flow_id' => 'flow-synthetic']);
        $mercadopago->helpers->session->shouldReceive('deleteSession')->with('mp_checkout_session_101')->once();
        $mercadopago->helpers->currentUser->shouldReceive('isUserLoggedIn')->andReturn(false);
        $user = Mockery::mock('WP_User');
        $user->shouldReceive('exists')->andReturn(false);
        $mercadopago->helpers->currentUser->shouldReceive('getCurrentUser')->andReturn($user);
        $mercadopago->storeTranslations->commonCheckout = ['shipping_title' => 'Shipping'];
        $mercadopago->coreApi->payments->shouldReceive('create')->never();
        $mercadopago->coreApi->preferences->shouldReceive('create')->never();

        $theme = Mockery::mock('WP_Theme');
        $theme->shouldReceive('get')->with('Name')->andReturn('Fixture theme');
        $theme->shouldReceive('get')->with('Version')->andReturn('1.0');
        WP_Mock::userFunction('wp_get_theme')->andReturn($theme);
        WP_Mock::userFunction('home_url')->andReturn('https://shop.example.test');
        WP_Mock::userFunction('get_site_url')->andReturn('https://shop.example.test');
        WP_Mock::userFunction('wp_get_attachment_url')->with(77)->andReturn('https://shop.example.test/product.png');
        foreach (['sanitize_post', 'sanitize_text_field', 'sanitize_file_name', 'wp_unslash', 'esc_url'] as $function) {
            WP_Mock::userFunction($function)->andReturnUsing(function ($value) {
                return $value;
            })->byDefault();
        }
        WP_Mock::userFunction('map_deep')->andReturnUsing(function ($value, $callback) {
            return array_map($callback, $value);
        });
        foreach (['wp_remote_request', 'wp_remote_get', 'wp_remote_post'] as $function) {
            WP_Mock::userFunction($function)->never();
        }

        return compact('gateway', 'order', 'mercadopago');
    }

    protected function tearDown(): void
    {
        $this->restoreTransactionPayloadFixture();
        parent::tearDown();
    }

    public function restoreTransactionPayloadFixture(): void
    {
        foreach ($this->payloadFixtureGlobals as $key => [$existed, $value]) {
            if ($existed) {
                $GLOBALS[$key] = $value;
            } else {
                unset($GLOBALS[$key]);
            }
        }
        $this->payloadFixtureGlobals = [];
        if ($this->payloadFixtureTimezone !== null) {
            date_default_timezone_set($this->payloadFixtureTimezone);
            $this->payloadFixtureTimezone = null;
        }
    }

    private function assertTransactionPayloadItems(array $payload, string $currency = 'BRL', bool $preference = false): void
    {
        $expected = [
            ['id' => 11, 'title' => 'Product x 2', 'description' => 'Product details',
                'picture_url' => 'https://shop.example.test/product.png', 'category_id' => 'others',
                'unit_price' => 66.0, 'currency_id' => $currency, 'quantity' => 1],
            ['id' => 'shipping', 'title' => 'Delivery', 'description' => 'Shipping', 'category_id' => 'others',
                'unit_price' => 18.0, 'currency_id' => $currency, 'quantity' => 1],
            ['id' => 'fee', 'title' => 'Handling', 'description' => 'Handling', 'category_id' => 'others',
                'unit_price' => 6.0, 'currency_id' => $currency, 'quantity' => 1],
        ];
        $this->assertSame($expected, $payload['additional_info']['items']);
        if ($preference) {
            $this->assertSame($expected, $payload['items']);
            foreach (['transaction_amount', 'payment_method_id', 'date_of_expiration'] as $key) {
                $this->assertArrayNotHasKey($key, $payload);
            }
        } else {
            $this->assertSame(90.0, $payload['transaction_amount']);
            $this->assertSame('Product x 2', $payload['description']);
        }
    }

    private function assertTransactionPayloadMetadata(array $payload, string $checkout, string $checkoutType, string $siteId = 'mlb'): void
    {
        $this->assertFalse($payload['binary_mode']);
        $this->assertSame('store-101', $payload['external_reference']);
        $this->assertSame('Synthetic Store', $payload['statement_descriptor']);
        $metadata = $payload['metadata'];
        foreach ([
            'platform' => MP_PLATFORM_ID, 'platform_version' => '9.0.0', 'module_version' => MP_VERSION,
            'php_version' => PHP_VERSION, 'site_id' => $siteId, 'sponsor_id' => '123456', 'collector' => '654321',
            'details' => '', 'seller_website' => 'https://shop.example.test', 'checkout' => $checkout,
            'checkout_type' => $checkoutType, 'settings' => ['fixture' => 'enabled'], 'blocks_payment' => 'no',
            'auto_update' => true, 'flow_id' => 'flow-synthetic',
        ] as $key => $expected) {
            $this->assertSame($expected, $metadata[$key], $key);
        }
        $this->assertSame('12345678', $metadata['billing_address']->zip_code);
        $this->assertSame('Rua do Teste 42', $metadata['billing_address']->street_name);
        $this->assertSame('no', $metadata['user']->registered_user);
        $this->assertNull($metadata['user']->user_email);
        $this->assertSame('9.0.0', $metadata['cpp_extra']->platform_version);
        $this->assertSame(MP_VERSION, $metadata['cpp_extra']->module_version);
        $this->assertSame('Fixture theme', $metadata['theme']->theme_name);
        $this->assertSame('1.0', $metadata['theme']->theme_version);
    }

    private function assertTransactionPreferenceDetails(array $payload): void
    {
        $this->assertSame([
            'phone' => ['number' => '11999990000'],
            'address' => ['zip_code' => '12345-678', 'street_name' => 'Rua do Teste 42 / Sala 2 - Sao Paulo - SP - BR'],
            'email' => 'buyer@example.test', 'name' => 'Test', 'surname' => 'Buyer',
        ], $payload['payer']);
        $shipments = ['receiver_address' => [
            'street_name' => 'Shipping Street 84', 'zip_code' => '22222-333', 'city' => 'Shipping City',
            'state' => 'RJ', 'country' => 'BR', 'apartment' => 'Unit 7',
        ]];
        $this->assertSame($shipments, $payload['shipments']);
        $this->assertSame($shipments, $payload['additional_info']['shipments']);
        $this->assertSame('192.0.2.10', $payload['additional_info']['ip_address']);
        $this->assertSame('https://shop.example.test', $payload['additional_info']['referral_url']);
        $this->assertSame([
            'store_id' => 'store-', 'business_type' => 'others', 'collector' => '654321',
            'website' => 'https://shop.example.test', 'platform_url' => 'https://shop.example.test',
            'referral_url' => 'https://shop.example.test',
        ], $payload['additional_info']['seller']);
        $this->assertSame([
            'phone' => ['number' => '11999990000'], 'mobile' => ['number' => '11999990000'],
            'address' => ['city' => 'Sao Paulo', 'state' => 'SP', 'country' => 'BR',
                'zip_code' => '12345-678', 'street_name' => 'Rua do Teste 42', 'apartment' => 'Sala 2'],
            'identification' => [], 'first_name' => 'Test', 'last_name' => 'Buyer', 'user_email' => 'buyer@example.test',
        ], $payload['additional_info']['payer']);
    }
}
