<?php

namespace MercadoPago\Woocommerce\Tests\Gateways;

use MercadoPago\Woocommerce\Api\Core\Exceptions\ApiException;
use MercadoPago\Woocommerce\Api\Http\TransportException;
use MercadoPago\Woocommerce\Refund\RefundHandler;
use MercadoPago\Woocommerce\Tests\Traits\GatewayMock;
use MercadoPago\Woocommerce\Tests\Traits\AssertArrayMap;
use MercadoPago\Woocommerce\Tests\Traits\FormMock;
use MercadoPago\Woocommerce\Tests\Mocks\ArrayMock;
use Mockery\MockInterface;
use Mockery\Exception\MockeryExceptionInterface;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\TestCase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use MercadoPago\Woocommerce\Helpers\Form;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Gateways\AbstractGateway;
use MercadoPago\Woocommerce\Tests\Mocks\MercadoPagoMock;
use MercadoPago\Woocommerce\Translations\AdminTranslations;
use MercadoPago\Woocommerce\Notification\NotificationFactory;
use MercadoPago\Woocommerce\Notification\NotificationHandler;
use Mockery;
use WP_Error;
use WP_Mock;

class AbstractGatewayTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use GatewayMock;
    use AssertArrayMap;
    use FormMock;

    private $sellerConfigMock;
    private $mercadopagoMock;
    private $adminTranslationsMock;
    private $gatewayClass = AbstractGateway::class;

    // PHPDoc type: a native intersection type needs PHP 8.1 and the plugin supports PHP 7.4.
    /**
     * @var MockInterface|AbstractGateway
     */
    private $gateway;

    public function setUp(): void
    {
        $this->mercadopagoMock = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        $this->sellerConfigMock = Mockery::mock(Seller::class);
        $this->adminTranslationsMock = Mockery::mock(AdminTranslations::class);
    }

    public function tearDown(): void
    {
        // backupGlobals is off in phpunit.xml, so a UA set by a device-bucket test would leak
        // into sibling tests that expect the 'unknown' fallback.
        unset($_SERVER['HTTP_USER_AGENT']);
        parent::tearDown();
    }

    /** @dataProvider returnOrderStates */
    public function testReturningFromCheckoutReconcilesOnlyAnUnpaidOrderOfThisGateway(
        string $paymentMethod,
        bool $needsPayment,
        bool $reconcile
    ): void {
        $this->gateway->id = 'woo-mercado-pago-basic';
        $this->gateway->mercadopago = $this->mercadopagoMock;
        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('get_payment_method')->andReturn($paymentMethod);
        $order->shouldReceive('needs_payment')->andReturn($needsPayment);
        WP_Mock::userFunction('wc_get_order')->once()->with('45')->andReturn($order);
        $this->mercadopagoMock->orderMetadata->shouldNotReceive('updatePaymentsOrderMetadata');
        $this->mercadopagoMock->hooks->order->shouldNotReceive('syncOrderStatus');
        WP_Mock::userFunction('wp_next_scheduled')->andReturn(false);
        WP_Mock::userFunction('wp_schedule_single_event')->times($reconcile ? 1 : 0)
            ->with(Mockery::type('int'), \MercadoPago\Woocommerce\Hooks\Order::RETURNED_PREFERENCE_HOOK, [45]);
        $this->gateway->reconcileReturnedPreference('45');
    }

    public function testRefreshWhileReturnedPreferenceRetryIsPendingAvoidsDuplicateWork(): void
    {
        $this->gateway->id = 'woo-mercado-pago-basic';
        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-basic');
        $order->shouldReceive('needs_payment')->andReturn(true);
        WP_Mock::userFunction('wc_get_order')->with('45')->andReturn($order);
        WP_Mock::userFunction('wp_next_scheduled')->once()
            ->with(\MercadoPago\Woocommerce\Hooks\Order::RETURNED_PREFERENCE_HOOK, [45, 1])->andReturn(123);
        WP_Mock::userFunction('wp_schedule_single_event')->never();
        $this->gateway->reconcileReturnedPreference('45');
        $this->addToAssertionCount(1);
    }

    public static function returnOrderStates(): array
    {
        return [
            'own unpaid checkout' => ['woo-mercado-pago-basic', true, true],
            'own paid checkout' => ['woo-mercado-pago-basic', false, false],
            'different gateway' => ['woo-mercado-pago-pix', true, false],
        ];
    }

    public function testProcessPayment()
    {
        $order = Mockery::mock('WC_Order');

        // Mock get_id() specifically for this test
        $order->shouldReceive('get_id')
            ->andReturn(1)
            ->byDefault();

        WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(1)
            ->andReturn($order);

        $orderTotal = 100;
        $order->total = $orderTotal;

        $order->shouldReceive('get_total')
            ->andReturn($orderTotal);

        $discountValue = 10;
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithDiscount')
            ->once()
            ->with($this->gateway)
            ->andReturn($discountValue);

        $comissionValue = 1;
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithCommission')
            ->once()
            ->with($this->gateway)
            ->andReturn($comissionValue);

        $productionMode = 'yes';

        $this->gateway->mercadopago->storeConfig->shouldReceive('getProductionMode')
            ->once()
            ->andReturn($productionMode);

        $this->gateway->mercadopago->orderMetadata->shouldReceive('setIsProductionModeData')
            ->once()
            ->with($order, $productionMode)
            ->andReturnSelf();

        $this->gateway->mercadopago->orderMetadata->shouldReceive('setUsedGatewayData')
            ->once()
            ->with($order, '')
            ->andReturnSelf();

        $this->gateway->mercadopago = $this->gateway->mercadopago;

        $this->gateway->discount = $discountValue;

        $text = 'discount of';
        $this->gateway->mercadopago->storeTranslations->commonCheckout['discount_title'] = $text;

        $currencySymbol = '$';
        $this->gateway->mercadopago->helpers->currency->shouldReceive('getCurrencySymbol')
            ->once()
            ->andReturn($currencySymbol);

        $this->gateway->mercadopago->orderMetadata->shouldReceive('setDiscountData')
            ->once()
            ->with($order, 'discount of 9.09% = $ 10,00')
            ->andReturnSelf();

        $this->gateway->commission = $comissionValue;

        $text = 'fee of';
        $this->gateway->mercadopago->storeTranslations->commonCheckout['fee_title'] = $text;

        $currencySymbol = '$';
        $this->gateway->mercadopago->helpers->currency->shouldReceive('getCurrencySymbol')
            ->once()
            ->andReturn($currencySymbol);

        $this->gateway->mercadopago->orderMetadata->shouldReceive('setCommissionData')
            ->once()
            ->with($order, "fee of 0.99% = $ 1,00")
            ->andReturnSelf();

        $this->gateway->mercadopago->helpers->notices->shouldReceive('storeNotice')
            ->andReturnNull();

        // Mock WordPress functions to avoid errors
        WP_Mock::userFunction('sanitize_post', [
            'return' => function ($data) {
                return $data;
            }
        ]);
        WP_Mock::userFunction('map_deep', [
            'return' => function ($data, $callback) {
                return is_array($data) ? array_map($callback, $data) : $callback($data);
            }
        ]);
        WP_Mock::userFunction('sanitize_text_field', [
            'return' => function ($data) {
                return $data;
            }
        ]);

        // A payment with another method ends an earlier Smart Pix attempt before it is processed.
        $this->gateway->mercadopago->orderMetadata->expects()->endSmartPixAttempt($order)->once()->globally()->ordered();
        $this->gateway->expects()->proccessPaymentInternal($order)->once()->globally()->ordered()->andReturn($result = []);

        $this->assertSame($result, $this->gateway->process_payment(1));
    }

    /**
     * A gateway that hands its order over (Fast Payments in the Checkout Pro row) makes this one
     * describe the order with its fees: here the source only has a discount, this gateway only a
     * commission, and the order gets only the discount description.
     */
    public function testProcessPaymentDescribesTheOrderWithTheFeeSource()
    {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn(1)->byDefault();
        $order->shouldReceive('get_total')->andReturn(100);
        WP_Mock::userFunction('wc_get_order')->once()->with(1)->andReturn($order);

        $source = Mockery::mock(\MercadoPago\Woocommerce\Gateways\AbstractGateway::class);
        $source->discount = 10;
        $source->commission = 0;
        $this->gateway->discount = 0;
        $this->gateway->commission = 10;
        $this->gateway->describeFeesWith($source);

        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithDiscount')
            ->once()->with($source)->andReturn(10);
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithCommission')
            ->once()->with($source)->andReturn(0);
        $this->gateway->mercadopago->storeConfig->shouldReceive('getProductionMode')->once()->andReturn('yes');
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setIsProductionModeData')->once()->andReturnSelf();
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setUsedGatewayData')->once()->andReturnSelf();
        $this->gateway->mercadopago->storeTranslations->commonCheckout['discount_title'] = 'discount of';
        $this->gateway->mercadopago->helpers->currency->shouldReceive('getCurrencySymbol')->once()->andReturn('$');
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setDiscountData')
            ->once()->with($order, 'discount of 9.09% = $ 10,00')->andReturnSelf();
        $this->gateway->mercadopago->orderMetadata->shouldNotReceive('setCommissionData');
        $this->gateway->mercadopago->helpers->notices->shouldReceive('storeNotice')->andReturnNull();
        WP_Mock::userFunction('sanitize_post', ['return' => fn($data) => $data]);
        WP_Mock::userFunction('map_deep', [
            'return' => fn($data, $callback) => is_array($data) ? array_map($callback, $data) : $callback($data),
        ]);
        WP_Mock::userFunction('sanitize_text_field', ['return' => fn($data) => $data]);
        $this->gateway->mercadopago->orderMetadata->shouldReceive('endSmartPixAttempt')->once();
        $this->gateway->shouldReceive('proccessPaymentInternal')->once()->with($order)->andReturn([]);

        $this->assertSame([], $this->gateway->process_payment(1));
    }

    public function testValidCredentialsReturnEmptyNotice()
    {
        $this->mercadopagoMock->sellerConfig = $this->sellerConfigMock;
        $this->mercadopagoMock->adminTranslations = $this->adminTranslationsMock;

        $this->mercadopagoMock->hooks->admin->shouldReceive('isAdmin')
            ->once()
            ->andReturn(false);

        $this->gateway->id = 'test_gateway';
        $this->gateway->mercadopago = $this->mercadopagoMock;

        $result = $this->gateway->getCredentialExpiredNotice();
        $this->assertEquals(['type' => 'title', 'value' => ''], $result);
    }

    public function testReturnsNoticeForExpiredCredentialsNoCache()
    {
        $this->mercadopagoMock->sellerConfig = $this->sellerConfigMock;
        $this->mercadopagoMock->adminTranslations = $this->adminTranslationsMock;

        $this->mercadopagoMock->hooks->admin->shouldReceive('isAdmin')
            ->once()
            ->andReturn(true);

        $this->mercadopagoMock->helpers->url->shouldReceive('validatePage')
            ->once()
            ->andReturn(true);

        $this->mercadopagoMock->helpers->url->shouldReceive('validateSection')
            ->once()
            ->andReturn(true);

        WP_Mock::userFunction('get_transient')
            ->once()
            ->andReturn(false);

        $this->sellerConfigMock->shouldReceive('getCredentialsPublicKeyProd')
            ->once()
            ->andReturn('test_public_key');

        $this->sellerConfigMock->shouldReceive('isExpiredPublicKey')
            ->once()
            ->with('test_public_key')
            ->andReturn(true);

        WP_Mock::userFunction('set_transient')
            ->once()
            ->andReturn(true);

        $this->adminTranslationsMock->credentialsSettings = [
            'title_invalid_credentials' => 'Invalid Credentials',
            'subtitle_invalid_credentials' => 'Please update your credentials.',
            'button_invalid_credentials' => 'Update Credentials'
        ];

        $linksMock = [
            'admin_settings_page' => 'http://localhost.com/settings'
        ];

        $this->gateway->mercadopago = $this->mercadopagoMock;

        $reflection = new \ReflectionClass($this->gateway);
        $property = $reflection->getProperty('links');
        $property->setAccessible(true);
        $property->setValue($this->gateway, $linksMock);

        $this->gateway->id = 'test_gateway';
        $result = $this->gateway->getCredentialExpiredNotice();

        $expected = [
            'type'  => 'mp_card_info',
            'value' => [
                'title'       => 'Invalid Credentials',
                'subtitle'    => 'Please update your credentials.',
                'button_text' => 'Update Credentials',
                'button_url'  => 'http://localhost.com/settings',
                'icon'        => 'mp-icon-badge-warning',
                'color_card'  => 'mp-alert-color-error',
                'size_card'   => 'mp-card-body-size',
                'target'      => '_blank',
            ]
        ];

        $this->assertEquals($expected, $result);
    }

    public function testReturnsNoticeForExpiredCredentialsWithCache()
    {
        $this->mercadopagoMock->sellerConfig = $this->sellerConfigMock;
        $this->mercadopagoMock->adminTranslations = $this->adminTranslationsMock;

        $this->mercadopagoMock->hooks->admin->shouldReceive('isAdmin')
            ->once()
            ->andReturn(true);

        $this->mercadopagoMock->helpers->url->shouldReceive('validatePage')
            ->once()
            ->andReturn(true);

        $this->mercadopagoMock->helpers->url->shouldReceive('validateSection')
            ->once()
            ->andReturn(true);

        $expected = [
            'type'  => 'mp_card_info',
            'value' => [
                'title'       => 'Invalid Credentials',
                'subtitle'    => 'Please update your credentials.',
                'button_text' => 'Update Credentials',
                'button_url'  => 'http://localhost.com/settings',
                'icon'        => 'mp-icon-badge-warning',
                'color_card'  => 'mp-alert-color-error',
                'size_card'   => 'mp-card-body-size',
                'target'      => '_blank',
            ]
        ];

        WP_Mock::userFunction('get_transient')
            ->once()
            ->andReturn($expected);

        $this->gateway->mercadopago = $this->mercadopagoMock;

        $this->gateway->id = 'test_gateway';
        $result = $this->gateway->getCredentialExpiredNotice();
        $this->assertEquals($expected, $result);
    }

    public function testGetCredentialExpiredNoticeReturnsEmptyNoticeWhenNotAdminOrInvalidPageOrSection()
    {
        $this->mercadopagoMock->hooks->admin->shouldReceive('isAdmin')
            ->once()
            ->andReturn(false);

        $this->mercadopagoMock->helpers->url->shouldReceive('validatePage')
            ->never();

        $this->mercadopagoMock->helpers->url->shouldReceive('validateSection')
            ->never();

        $this->gateway->mercadopago = $this->mercadopagoMock;

        $result = $this->gateway->getCredentialExpiredNotice();

        $this->assertEquals(['type' => 'title', 'value' => ''], $result);
    }

    public function testGetCredentialExpiredNoticeReturnsCachedResult()
    {
        WP_Mock::userFunction('get_transient')
            ->once()
            ->with('mp_credentials_expired_result')
            ->andReturn(['type' => 'cached', 'value' => 'cached_value']);

        $this->mercadopagoMock->hooks->admin->shouldReceive('isAdmin')
            ->once()
            ->andReturn(true);

        $this->mercadopagoMock->helpers->url->shouldReceive('validatePage')
            ->once()
            ->andReturn(true);

        $this->gateway->id = 'test_gateway';

        $this->mercadopagoMock->helpers->url->shouldReceive('validateSection')
            ->once()
            ->with($this->gateway->id)
            ->andReturn(true);

        $this->gateway->mercadopago = $this->mercadopagoMock;

        $result = $this->gateway->getCredentialExpiredNotice();

        $this->assertEquals(['type' => 'cached', 'value' => 'cached_value'], $result);
    }

    public function testGetCredentialExpiredNoticeWithEmptyCachedResultAndValidCredentials()
    {
        $this->gateway->mercadopago = $this->mercadopagoMock;
        $this->mercadopagoMock->sellerConfig = $this->sellerConfigMock;

        $this->mercadopagoMock->hooks->admin->shouldReceive('isAdmin')
            ->once()
            ->andReturn(true);

        $this->mercadopagoMock->helpers->url->shouldReceive('validatePage')
            ->once()
            ->andReturn(true);

        $this->mercadopagoMock->helpers->url->shouldReceive('validateSection')
            ->once()
            ->andReturn(true);

        $this->sellerConfigMock->shouldReceive('getCredentialsPublicKeyProd')
            ->once()
            ->andReturn('test_public_key');

        $this->sellerConfigMock->shouldReceive('isExpiredPublicKey')
            ->once()
            ->with('test_public_key')
            ->andReturn(false);

        WP_Mock::userFunction('get_transient')
            ->once()
            ->with('mp_credentials_expired_result')
            ->andReturn([]);

        WP_Mock::userFunction('set_transient')
            ->once()
            ->andReturn(true);

        $expected = ['type' => 'title', 'value' => ''];

        $this->gateway->id = 'test_gateway';
        $result = $this->gateway->getCredentialExpiredNotice();

        $this->assertEquals($expected, $result);
    }

    public function testGetConnectionUrl()
    {
        $linksMock = [
            'admin_settings_page' => 'http://localhost.com/wp-admin/admin.php?page=mercadopago-settings'
        ];

        $this->gateway->mercadopago = $this->mercadopagoMock;

        $reflection = new \ReflectionClass($this->gateway);
        $property = $reflection->getProperty('links');
        $property->setAccessible(true);
        $property->setValue($this->gateway, $linksMock);

        $result = $this->gateway->get_connection_url();

        $this->assertEquals('http://localhost.com/wp-admin/admin.php?page=mercadopago-settings', $result);
    }

    public function testGetSettingsUrl()
    {
        WP_Mock::userFunction('admin_url')
            ->once()
            ->with('admin.php?page=wc-settings&tab=checkout&section=woo-mercado-pago-basic')
            ->andReturn('http://localhost.com/wp-admin/admin.php?page=wc-settings&tab=checkout&section=woo-mercado-pago-basic');

        $this->gateway->id = 'woo-mercado-pago-basic';

        $result = $this->gateway->get_settings_url();

        $this->assertEquals('http://localhost.com/wp-admin/admin.php?page=wc-settings&tab=checkout&section=woo-mercado-pago-basic', $result);
    }

    public function testGetConnectionUrlWithDifferentUrls()
    {
        $linksMock = [
            'admin_settings_page' => 'https://localhost.com/wp-admin/custom-page-mercadopago'
        ];

        $this->gateway->mercadopago = $this->mercadopagoMock;

        $reflection = new \ReflectionClass($this->gateway);
        $property = $reflection->getProperty('links');
        $property->setAccessible(true);
        $property->setValue($this->gateway, $linksMock);

        $result = $this->gateway->get_connection_url();

        $this->assertEquals('https://localhost.com/wp-admin/custom-page-mercadopago', $result);
        $this->assertIsString($result);
    }

    public function testGetConnectionUrlWithEmptyLinks()
    {
        $linksMock = [
            'admin_settings_page' => ''
        ];

        $reflection = new \ReflectionClass($this->gateway);
        $property = $reflection->getProperty('links');
        $property->setAccessible(true);
        $property->setValue($this->gateway, $linksMock);

        $result = $this->gateway->get_connection_url();

        $this->assertEquals('', $result);
        $this->assertIsString($result);
    }

    public function testGetSettingsUrlWithUppercaseId()
    {
        WP_Mock::userFunction('admin_url')
            ->once()
            ->with('admin.php?page=wc-settings&tab=checkout&section=woo-mercado-pago-custom')
            ->andReturn('http://localhost.com/wp-admin/admin.php?page=wc-settings&tab=checkout&section=woo-mercado-pago-custom');

        $this->gateway->id = 'WOO-MERCADO-PAGO-CUSTOM';

        $result = $this->gateway->get_settings_url();

        $this->assertEquals('http://localhost.com/wp-admin/admin.php?page=wc-settings&tab=checkout&section=woo-mercado-pago-custom', $result);
    }

    public function testGetSettingsUrlWithMixedCaseId()
    {
        WP_Mock::userFunction('admin_url')
            ->once()
            ->with('admin.php?page=wc-settings&tab=checkout&section=test_gateway_123')
            ->andReturn('http://localhost.com/wp-admin/admin.php?page=wc-settings&tab=checkout&section=test_gateway_123');

        $this->gateway->id = 'Test_Gateway_123';

        $result = $this->gateway->get_settings_url();

        $this->assertEquals('http://localhost.com/wp-admin/admin.php?page=wc-settings&tab=checkout&section=test_gateway_123', $result);
    }

    /**
     * @testWith ["no_permission"]
     *           ["some_other_error", "unknown_error"]
     */
    public function testProcessRefundError(string $type, ?string $message = null)
    {
        WP_Mock::userFunction('wc_get_order')->once();

        Mockery::mock('overload:' . RefundHandler::class)
            ->shouldReceive('processRefund')
            ->once()
            ->with(100.00, '')
            ->andThrow(new \Exception($type));

        $this->gateway->mercadopago->adminTranslations->refund->except('some_other_error');

        Mockery::mock('overload:' . WP_Error::class)
            ->shouldReceive('__construct')
            ->once()
            ->with('refund_error', $this->gateway->mercadopago->adminTranslations->refund[$message ?? $type]);

        $this->assertInstanceOf(WP_Error::class, $this->gateway->process_refund(123, 100.00, ''));
    }

    /**
     * @testWith [true, true, false, false]
     *           [true, true, false, true]
     *           [false, false, false, false]
     */
    public function testFormFieldsHeaderSection(bool $homologValidate, bool $canCheckCredentials, bool $isCredentialsCached, bool $isCredentialsExpired)
    {
        $this->gateway->mercadopago->sellerConfig
            ->expects()
            ->getHomologValidate()
            ->andReturn($homologValidate);

        $credentialNotice = [
            'type' => IsType::TYPE_STRING,
            'value' => IsType::TYPE_STRING,
        ];

        if ($canCheckCredentials) {
            $this->gateway->id = 'abstract';
            $this->gateway->mercadopago->hooks->admin
                ->expects()
                ->isAdmin()
                ->andReturn(true);

            $this->gateway->mercadopago->helpers->url
                ->expects()
                ->validatePage('wc-settings')
                ->andReturn(true)
                ->getMock()
                ->expects()
                ->validateSection($this->gateway->id)
                ->andReturn(true);

            $getTransientMock = WP_Mock::userFunction('get_transient')
                ->with('mp_credentials_expired_result');

            if ($isCredentialsCached) {
                $getTransientMock->andReturn($credentialNotice);
            } else {
                $getTransientMock->andReturn([]);

                $this->gateway->mercadopago->sellerConfig
                    ->expects()
                    ->getCredentialsPublicKeyProd()
                    ->andReturn($publicKey = random()->uuid());

                $this->gateway->mercadopago->sellerConfig
                    ->expects()
                    ->isExpiredPublicKey($publicKey)
                    ->andReturn($isCredentialsExpired);

                if ($isCredentialsExpired) {
                    $credentialNotice = [
                        'type' => IsType::TYPE_STRING,
                        'value' => [
                            'title' => IsType::TYPE_STRING,
                            'subtitle' => IsType::TYPE_STRING,
                            'button_text' => IsType::TYPE_STRING,
                            'button_url' => IsType::TYPE_STRING,
                            'icon' => IsType::TYPE_STRING,
                            'color_card' => IsType::TYPE_STRING,
                            'size_card' => IsType::TYPE_STRING,
                            'target' => IsType::TYPE_STRING,
                        ]
                    ];
                }

                WP_Mock::userFunction('set_transient')
                    ->with('mp_credentials_expired_result', Mockery::type('array'), 3600);
            }
        } else {
            $this->gateway->mercadopago->hooks->admin
                ->expects()
                ->isAdmin()
                ->andReturn(false);

            $credentialNotice = [
                'type' => IsType::TYPE_STRING,
                'value' => IsType::TYPE_STRING,
            ];
        }

        $this->assertArrayMap(
            [
                'header' => [
                    'type' => IsType::TYPE_STRING,
                    'title' => IsType::TYPE_STRING,
                    'description' => IsType::TYPE_STRING,
                ],
                'card_homolog_validate' => $homologValidate
                    ? [
                        'type' => IsType::TYPE_STRING,
                        'value' => IsType::TYPE_STRING,
                    ]
                    : [
                        'type' => IsType::TYPE_STRING,
                        'value' => [
                            'title' => IsType::TYPE_STRING,
                            'subtitle' => IsType::TYPE_STRING,
                            'button_text' => IsType::TYPE_STRING,
                            'button_url' => IsType::TYPE_STRING,
                            'icon' => IsType::TYPE_STRING,
                            'color_card' => IsType::TYPE_STRING,
                            'size_card' => IsType::TYPE_STRING,
                            'target' => IsType::TYPE_STRING,
                        ]
                    ],
                'card_invalid_credentials' => $credentialNotice,
                'card_settings' => [
                    'type' => IsType::TYPE_STRING,
                    'value' => [
                        'title' => IsType::TYPE_STRING,
                        'subtitle' => IsType::TYPE_STRING,
                        'button_text' => IsType::TYPE_STRING,
                        'button_url' => IsType::TYPE_STRING,
                        'icon' => IsType::TYPE_STRING,
                        'color_card' => IsType::TYPE_STRING,
                        'size_card' => IsType::TYPE_STRING,
                        'target' => IsType::TYPE_STRING,
                    ],
                ],
                'enabled' => [
                    'type' => IsType::TYPE_STRING,
                    'title' => IsType::TYPE_STRING,
                    'subtitle' => IsType::TYPE_STRING,
                    'default' => IsType::TYPE_STRING,
                    'descriptions' => [
                        'enabled' => IsType::TYPE_STRING,
                        'disabled' => IsType::TYPE_STRING,
                    ],
                ],
                'title' => [
                    'type' => IsType::TYPE_STRING,
                    'title' => IsType::TYPE_STRING,
                    'description' => IsType::TYPE_STRING,
                    'default' => IsType::TYPE_STRING,
                    'desc_tip' => IsType::TYPE_STRING,
                    'class' => IsType::TYPE_STRING,
                ],
            ],
            $this->gateway->formFieldsHeaderSection()
        );
    }

    public function testFormFieldsFooterSection()
    {
        $this->assertArrayMap(
            [
                'gateway_discount' => [
                    'type' => IsType::TYPE_STRING,
                    'title' => IsType::TYPE_STRING,
                    'input_type' => IsType::TYPE_STRING,
                    'description' => IsType::TYPE_STRING,
                    'checkbox_label' => IsType::TYPE_STRING,
                    'default' => IsType::TYPE_STRING,
                    'custom_attributes' => [
                        'step' => IsType::TYPE_STRING,
                        'min' => IsType::TYPE_STRING,
                        'max' => IsType::TYPE_STRING,
                    ],
                ],
                'commission' => [
                    'type' => IsType::TYPE_STRING,
                    'title' => IsType::TYPE_STRING,
                    'input_type' => IsType::TYPE_STRING,
                    'description' => IsType::TYPE_STRING,
                    'checkbox_label' => IsType::TYPE_STRING,
                    'default' => IsType::TYPE_STRING,
                    'custom_attributes' => [
                        'step' => IsType::TYPE_STRING,
                        'min' => IsType::TYPE_STRING,
                        'max' => IsType::TYPE_STRING,
                    ],
                ],
                'split_section' => [
                    'type' => IsType::TYPE_STRING,
                    'title' => IsType::TYPE_STRING,
                ],
                'support_link' => [
                    'type' => IsType::TYPE_STRING,
                    'bold_text' => IsType::TYPE_STRING,
                    'text_before_link' => IsType::TYPE_STRING,
                    'text_with_link' => IsType::TYPE_STRING,
                    'text_after_link' => IsType::TYPE_STRING,
                    'support_link' => IsType::TYPE_STRING,
                ],
            ],
            $this->gateway->formFieldsFooterSection()
        );
    }

    /**
     * Data provider for processReturnFail test cases
     *
     * @return array[]
     */
    public function processReturnFailProvider(): array
    {
        return [
            'with_known_error_and_notice' => [
                'error_message' => 'Invalid users involved',
                'expected_message' => 'Translated error message',
                'with_notice' => true
            ],
            'with_unknown_error_and_notice' => [
                'error_message' => 'Some unknown error',
                'expected_message' => 'Default error message',
                'with_notice' => true
            ],
            'without_notice' => [
                'error_message' => 'Any error message',
                'expected_message' => 'Any translated message',
                'with_notice' => false
            ]
        ];
    }

    /**
     * Test processReturnFail method behavior
     * Tests that the method correctly calls the errorMessages helper and returns the expected result
     *
     * @dataProvider processReturnFailProvider
     * @param string $error_message The error message to test
     * @param string $expected_message The expected message in the result
     * @param bool $with_notice Whether to show notice or not
     */
    public function testProcessReturnFail(string $error_message, string $expected_message, bool $with_notice)
    {
        // Create a fresh logs->file mock without byDefault() to avoid conflicts
        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock
            ->shouldReceive('error')
            ->once()
            ->with(Mockery::type('string'), Mockery::type('string'), Mockery::type('array'))
            ->andReturnNull();

        // Replace the logs->file mock in mercadopagoMock
        $this->mercadopagoMock->logs->file = $logsFileMock;

        // getCustIdFromAT required since processReturnFail now includes cust_id in woo_checkout_error metric
        $this->mercadopagoMock->sellerConfig
            ->shouldReceive('getCustIdFromAT')
            ->andReturn('test-cust-id');

        // Now assign mercadopago to gateway
        $this->gateway->mercadopago = $this->mercadopagoMock;

        // Mock the errorMessages helper to return the expected message
        $this->mercadopagoMock->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->with($error_message)
            ->once()
            ->andReturn($expected_message);

        // Mock datadog->sendEvent — 5th arg must include cust_id
        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with('woo_checkout_error', $expected_message, Mockery::type('string'), Mockery::any(), ['cust_id' => 'test-cust-id', 'device' => 'unknown']);

        // Mock notices only if with_notice is true
        if ($with_notice) {
            $this->mercadopagoMock->helpers->notices
                ->shouldReceive('storeNotice')
                ->with($expected_message, 'error')
                ->once();
        } else {
            $this->mercadopagoMock->helpers->notices
                ->shouldReceive('storeNotice')
                ->never();
        }

        $exception = Mockery::mock(\Exception::class);
        $exception->shouldReceive('getMessage')->andReturn($error_message);

        $result = $this->gateway->processReturnFail(
            $exception,
            $error_message,
            'test_source',
            [],
            $with_notice
        );

        $this->assertEquals('fail', $result['result']);
        $this->assertEquals('', $result['redirect']);
        $this->assertEquals($expected_message, $result['message']);
    }

    /**
     * GIVEN an exception is handled by processReturnFail
     * WHEN woo_checkout_error Datadog event is sent
     * THEN it must include cust_id from sellerConfig in the extra tags array
     */
    public function testProcessReturnFailIncludesCustIdInWooCheckoutErrorMetric()
    {
        $custId = 'seller-123';
        $errorMessage = 'test error';
        $translatedMessage = 'translated test error';

        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock->shouldReceive('error')->once()->andReturnNull();
        $this->mercadopagoMock->logs->file = $logsFileMock;
        $this->gateway->mercadopago = $this->mercadopagoMock;

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCustIdFromAT')
            ->once()
            ->andReturn($custId);

        $this->mercadopagoMock->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->with($errorMessage)
            ->once()
            ->andReturn($translatedMessage);

        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with(
                'woo_checkout_error',
                $translatedMessage,
                Mockery::type('string'),
                Mockery::any(),
                ['cust_id' => $custId, 'device' => 'unknown']
            );

        $this->mercadopagoMock->helpers->notices
            ->shouldReceive('storeNotice')
            ->never();

        $exception = Mockery::mock(\Exception::class);
        $exception->shouldReceive('getMessage')->andReturn($errorMessage);

        $result = $this->gateway->processReturnFail($exception, $errorMessage, 'test_source');

        $this->assertEquals('fail', $result['result']);
    }

    public function testProcessReturnFailLogsApiExceptionMessageAndStructuredFields(): void
    {
        $apiException = new ApiException(
            'BankTransfers Api fail',
            'CPP_AT_0103070',
            424,
            'internal processor detail',
            424
        );
        $exceptionOrigin = basename($apiException->getFile()) . ':' . $apiException->getLine();

        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock
            ->shouldReceive('error')
            ->once()
            ->with('Checkout processing failed', 'test_source', [
                'exception_type' => 'ApiException',
                'exception_code' => '424',
                'exception_origin' => $exceptionOrigin,
                'context_fields' => [],
                'api_message' => 'BankTransfers Api fail',
                'http_status' => 424,
                'api_status' => 424,
                'api_error_code' => 'CPP_AT_0103070',
            ])
            ->andReturnNull();
        $this->mercadopagoMock->logs->file = $logsFileMock;
        $this->gateway->mercadopago = $this->mercadopagoMock;

        $this->mercadopagoMock->sellerConfig
            ->shouldReceive('getCustIdFromAT')
            ->once()
            ->andReturn('test-cust-id');
        $this->mercadopagoMock->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->with('BankTransfers Api fail')
            ->once()
            ->andReturn('translated error');
        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once();

        $result = $this->gateway->processReturnFail(
            $apiException,
            $apiException->getMessage(),
            'test_source'
        );

        $this->assertSame('fail', $result['result']);
    }

    public function testProcessReturnFailLogsTransportCodeWithoutTransportMessage(): void
    {
        $transportException = new TransportException('http_request_failed');

        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock
            ->shouldReceive('error')
            ->once()
            ->with(
                'Checkout processing failed',
                'test_source',
                Mockery::on(function (array $context) use ($transportException): bool {
                    return $context === [
                        'exception_type' => 'TransportException',
                        'exception_code' => '0',
                        'exception_origin' => basename($transportException->getFile()) . ':' . $transportException->getLine(),
                        'context_fields' => [],
                        'transport_code' => 'http_request_failed',
                    ];
                })
            )
            ->andReturnNull();
        $this->mercadopagoMock->logs->file = $logsFileMock;
        $this->gateway->mercadopago = $this->mercadopagoMock;

        $this->mercadopagoMock->sellerConfig
            ->shouldReceive('getCustIdFromAT')
            ->once()
            ->andReturn('test-cust-id');
        $this->mercadopagoMock->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->with('transport_error')
            ->once()
            ->andReturn('translated error');
        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once();

        $result = $this->gateway->processReturnFail(
            $transportException,
            'transport_error',
            'test_source'
        );

        $this->assertSame('fail', $result['result']);
    }

    /**
     * Guards the gateway → Device::getDeviceType() coupling end-to-end: the sibling tests all assert
     * 'device' => 'unknown', which is the no-UA fallback, so on their own they cannot tell a real
     * getDeviceType() call apart from a hardcoded literal. This one sets a buyer User-Agent and proves
     * the resolved bucket is what reaches Datadog.
     *
     * GIVEN an iOS buyer User-Agent
     * WHEN processReturnFail sends the woo_checkout_error event
     * THEN the device tag propagated to Datadog is 'ios' (not the 'unknown' fallback)
     */
    public function testProcessReturnFailPropagatesDeviceBucketFromUserAgent()
    {
        WP_Mock::userFunction('sanitize_text_field', ['return_arg' => 0]);
        WP_Mock::userFunction('wp_unslash', ['return_arg' => 0]);
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15';

        $errorMessage = 'test error';
        $translatedMessage = 'translated test error';

        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock->shouldReceive('error')->once()->andReturnNull();
        $this->mercadopagoMock->logs->file = $logsFileMock;
        $this->gateway->mercadopago = $this->mercadopagoMock;

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCustIdFromAT')
            ->once()
            ->andReturn('test-cust-id');

        $this->mercadopagoMock->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->with($errorMessage)
            ->once()
            ->andReturn($translatedMessage);

        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with(
                'woo_checkout_error',
                $translatedMessage,
                Mockery::type('string'),
                Mockery::any(),
                ['cust_id' => 'test-cust-id', 'device' => 'ios']
            );

        $this->mercadopagoMock->helpers->notices
            ->shouldReceive('storeNotice')
            ->never();

        $exception = Mockery::mock(\Exception::class);
        $exception->shouldReceive('getMessage')->andReturn($errorMessage);

        $result = $this->gateway->processReturnFail($exception, $errorMessage, 'test_source');

        $this->assertEquals('fail', $result['result']);
    }

    /**
     * Test that MockeryExceptionInterface is re-thrown and not handled
     *
     * This test ensures that Mockery exceptions (used for test assertions)
     * are properly re-thrown instead of being caught and handled as business errors.
     * This is critical for test infrastructure - it allows PHPUnit to properly
     * report test failures when mock expectations are not met.
     *
     * GIVEN a Mockery exception is passed to processReturnFail
     * WHEN the method checks the exception type
     * THEN it should re-throw the exception without any processing
     * AND not log or handle it as a business error
     */
    public function testProcessReturnFailShouldRethrowMockeryExceptions()
    {
        // Given - Create a concrete exception that implements MockeryExceptionInterface
        // We use an anonymous class to simulate a Mockery exception
        $mockeryException = new class ('Mockery expectation failed') extends \Exception implements MockeryExceptionInterface {
        };

        // Expect the exception to be re-thrown without any processing
        $this->expectException(MockeryExceptionInterface::class);
        $this->expectExceptionMessage('Mockery expectation failed');

        // When - processReturnFail is called with a Mockery exception
        // Then - The exception should be re-thrown immediately (line 632-633)
        $this->gateway->processReturnFail(
            $mockeryException,
            'test message',
            'test_source',
            [],
            false,
            false
        );

        // Note: Code after this point won't execute because the exception is thrown
        // The test passes if the MockeryExceptionInterface is thrown as expected
    }

    /**
     * Test that loadWooCommerceScripts calls registerWooCommerceScripts on the Scripts class
     */
    public function testLoadWooCommerceScriptsCallsRegisterMpBehaviorTrackingScript(): void
    {
        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerMpBehaviorTrackingScript')
            ->once();

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerHealthMonitorCheckoutScript')
            ->once();

        $result = $this->gateway->loadMpWooCommerceScripts();

        $this->assertNull($result);
    }

    /**
     * Test webhook method with array data
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @return void
     */
    public function testWebhookWithArrayData()
    {
        $data = ['source_news' => 'webhooks', 'notification_id' => '123456789'];

        $this->mockFormSanitizedGetData($data);

        $notificationHandlerMock = Mockery::mock(NotificationHandler::class);
        $notificationHandlerMock->shouldReceive('handleReceivedNotification')
            ->once()
            ->with($data);

        $notificationFactoryMock = Mockery::mock('overload:' . NotificationFactory::class);
        $notificationFactoryMock->shouldReceive('createNotificationHandler')
            ->once()
            ->with(Mockery::type(AbstractGateway::class), $data)
            ->andReturn($notificationHandlerMock);

        $this->gateway->mercadopago = $this->mercadopagoMock;

        // Execute webhook and verify it doesn't throw exceptions
        $result = $this->gateway->webhook();

        // Assert that webhook method completes successfully (returns void)
        $this->assertNull($result);
    }

    /**
     * Test webhook method with non-array data
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @return void
     */
    public function testWebhookWithNonArrayData()
    {
        $data = '';
        $expectedArrayData = [$data];

        $this->mockFormSanitizedGetData($data);

        $notificationHandlerMock = Mockery::mock(NotificationHandler::class);
        $notificationHandlerMock->shouldReceive('handleReceivedNotification')
            ->once()
            ->with($expectedArrayData);

        $notificationFactoryMock = Mockery::mock('overload:' . NotificationFactory::class);
        $notificationFactoryMock->shouldReceive('createNotificationHandler')
            ->once()
            ->with(Mockery::type(AbstractGateway::class), $expectedArrayData)
            ->andReturn($notificationHandlerMock);

        $this->gateway->mercadopago = $this->mercadopagoMock;

        // Execute webhook and verify it doesn't throw exceptions
        $result = $this->gateway->webhook();

        // Assert that webhook method completes successfully (returns void)
        $this->assertNull($result);
    }

    /**
     * Test setCheckoutSessionDataOnSessionHelperByOrderId with classic checkout
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @return void
     */
    public function testSetCheckoutSessionDataOnSessionHelperByOrderIdClassicCheckout()
    {
        $orderId = '123';
        $checkoutSessionData = ['_mp_flow_id' => 'test-flow-id-456'];

        // Mock classic checkout POST data
        $_POST['mercadopago_checkout_session'] = $checkoutSessionData;

        // Mock Form::sanitizedPostData
        $this->mockFormSanitizedPostData($checkoutSessionData, 'mercadopago_checkout_session');

        // Mock session helper
        $this->gateway->mercadopago->helpers->session
            ->expects()
            ->setSession('mp_checkout_session_' . $orderId, $checkoutSessionData)
            ->once();

        $result = $this->gateway->setCheckoutSessionDataOnSessionHelperByOrderId($orderId);

        // Assert method completes successfully (returns void)
        $this->assertNull($result);

        // Cleanup
        unset($_POST['mercadopago_checkout_session']);
    }

    /**
     * Test setCheckoutSessionDataOnSessionHelperByOrderId with blocks checkout
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @return void
     */
    public function testSetCheckoutSessionDataOnSessionHelperByOrderIdBlocksCheckout()
    {
        $orderId = '456';
        $checkoutSessionData = ['_mp_flow_id' => 'test-flow-id-789'];
        $postData = [];

        // Mock blocks checkout (no mercadopago_checkout_session in $_POST)
        unset($_POST['mercadopago_checkout_session']);

        // Mock Form::sanitizedPostData without arguments
        $this->mockFormSanitizedPostData($postData);

        // Mock processBlocksCheckoutData
        $this->gateway
            ->expects()
            ->processBlocksCheckoutData('mercadopago_checkout_session', $postData)
            ->andReturn($checkoutSessionData);

        // Mock session helper
        $this->gateway->mercadopago->helpers->session
            ->expects()
            ->setSession('mp_checkout_session_' . $orderId, $checkoutSessionData)
            ->once();

        $result = $this->gateway->setCheckoutSessionDataOnSessionHelperByOrderId($orderId);

        // Assert method completes successfully (returns void)
        $this->assertNull($result);
    }

    /**
     * Test setCheckoutSessionDataOnSessionHelperByOrderId with empty data
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @return void
     */
    public function testSetCheckoutSessionDataOnSessionHelperByOrderIdWithEmptyData()
    {
        $orderId = '789';
        $emptyData = [];

        // Mock classic checkout with empty data
        $_POST['mercadopago_checkout_session'] = $emptyData;

        // Mock Form::sanitizedPostData
        $this->mockFormSanitizedPostData($emptyData, 'mercadopago_checkout_session');

        // Session helper should NOT be called when data is empty
        $this->gateway->mercadopago->helpers->session
            ->expects()
            ->setSession(Mockery::any(), Mockery::any())
            ->never();

        $result = $this->gateway->setCheckoutSessionDataOnSessionHelperByOrderId($orderId);

        // Assert method completes successfully (returns void)
        $this->assertNull($result);

        // Cleanup
        unset($_POST['mercadopago_checkout_session']);
    }

    /**
     * @testWith [true, "yes"]
     *           [false, "no"]
     */
    public function testGetEnabled(bool $expected, string $option)
    {
        $this->gateway
            ->expects()
            ->get_option('enabled', 'no')
            ->andReturn($option);

        $this->assertEquals(
            $expected,
            $this->gateway->getEnabled()
        );
    }

    public function testGetPaymentMethodName()
    {
        $this->setNotAccessibleProperty($this->gateway, 'paymentMethodName', 'custom');

        $this->assertEquals('custom', $this->gateway->getPaymentMethodName());
    }

    /**
     * Test process payment behavior when currency conversion is enabled
     *
     * GIVEN a gateway with currency conversion enabled
     * WHEN process_payment is called
     * THEN it should calculate currency ratio and store it in order metadata
     */
    public function testProcessPaymentShouldSetCurrencyRatioWhenCurrencyConversionIsEnabled()
    {
        // Given - Setup basic order mock
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn(1);
        $order->shouldReceive('get_total')->andReturn(100.0);

        WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(1)
            ->andReturn($order);

        // Enable currency conversion in gateway settings
        $this->gateway->settings['currency_conversion'] = 'yes';

        // Mock basic dependencies
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithDiscount')->andReturn(0);
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithCommission')->andReturn(0);
        $this->gateway->mercadopago->storeConfig->shouldReceive('getProductionMode')->andReturn('yes');
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setIsProductionModeData')->andReturnSelf();
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setUsedGatewayData')->andReturnSelf();

        // Mock currency ratio calculation
        $expectedRatio = 3.85;
        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getRatio')
            ->once()
            ->with($this->gateway)
            ->andReturn($expectedRatio);

        // When - Currency ratio metadata should be set
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setCurrencyRatioData')
            ->once()
            ->with($order, $expectedRatio)
            ->andReturnSelf();

        // Initialize gateway properties
        $this->gateway->discount = 0;
        $this->gateway->commission = 0;

        // Mock WordPress functions
        WP_Mock::userFunction('sanitize_post', ['return' => function ($data) {
            return $data;
        }]);
        WP_Mock::userFunction('map_deep', ['return' => function ($data, $callback) {
            return is_array($data) ? array_map($callback, $data) : $callback($data);
        }]);
        WP_Mock::userFunction('sanitize_text_field', ['return' => function ($data) {
            return $data;
        }]);

        // Mock the internal payment processing
        $expectedResult = ['result' => 'success', 'redirect' => 'test-url'];
        $this->gateway->expects()->proccessPaymentInternal($order)->andReturn($expectedResult);

        // When - Execute process_payment
        $result = $this->gateway->process_payment(1);

        // Then - Verify the expected result is returned
        $this->assertSame($expectedResult, $result);
    }

    /**
     * Test process payment behavior when currency conversion is disabled
     *
     * GIVEN a gateway with currency conversion disabled
     * WHEN process_payment is called
     * THEN it should NOT calculate currency ratio or store it in order metadata
     *
     * A seller who never saved this gateway's settings has no value at all.
     *
     * @testWith ["no"]
     *           [null]
     */
    public function testProcessPaymentShouldNotSetCurrencyRatioWhenCurrencyConversionIsDisabled(?string $conversion)
    {
        // Given - Setup basic order mock
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn(1);
        $order->shouldReceive('get_total')->andReturn(100.0);

        WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(1)
            ->andReturn($order);

        // Currency conversion is disabled by default
        if ($conversion === null) {
            unset($this->gateway->settings['currency_conversion']);
        } else {
            $this->gateway->settings['currency_conversion'] = $conversion;
        }

        // Mock basic dependencies
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithDiscount')->andReturn(0);
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithCommission')->andReturn(0);
        $this->gateway->mercadopago->storeConfig->shouldReceive('getProductionMode')->andReturn('yes');
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setIsProductionModeData')->andReturnSelf();
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setUsedGatewayData')->andReturnSelf();

        // When - Currency helper methods should NOT be called
        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getRatio')
            ->never();

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setCurrencyRatioData')
            ->never();

        // Initialize gateway properties
        $this->gateway->discount = 0;
        $this->gateway->commission = 0;

        // Mock WordPress functions
        WP_Mock::userFunction('sanitize_post', ['return' => function ($data) {
            return $data;
        }]);
        WP_Mock::userFunction('map_deep', ['return' => function ($data, $callback) {
            return is_array($data) ? array_map($callback, $data) : $callback($data);
        }]);
        WP_Mock::userFunction('sanitize_text_field', ['return' => function ($data) {
            return $data;
        }]);

        // Mock the internal payment processing
        $expectedResult = ['result' => 'success', 'redirect' => 'test-url'];
        $this->gateway->expects()->proccessPaymentInternal($order)->andReturn($expectedResult);

        // When - Execute process_payment
        $result = $this->gateway->process_payment(1);

        // Then - Verify the expected result is returned
        $this->assertSame($expectedResult, $result);
    }


    /**
     * Test process payment behavior when currency conversion returns invalid ratio
     *
     * GIVEN a gateway with currency conversion enabled
     * AND currency helper returns zero or negative ratio
     * WHEN process_payment is called
     * THEN it should fail the payment and return error result
     *
     * @testWith [0]
     *           [-1]
     *           [0.0]
     *           [-0.5]
     */
    public function testProcessPaymentShouldFailWhenCurrencyRatioIsInvalid($invalidRatio)
    {
        // Given - Setup basic order mock
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn(1);
        $order->shouldReceive('get_total')->andReturn(100.0);

        WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(1)
            ->andReturn($order);

        // Enable currency conversion in gateway settings
        $this->gateway->settings['currency_conversion'] = 'yes';

        // Mock basic dependencies
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithDiscount')->andReturn(0);
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithCommission')->andReturn(0);
        $this->gateway->mercadopago->storeConfig->shouldReceive('getProductionMode')->andReturn('yes');
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setIsProductionModeData')->andReturnSelf();
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setUsedGatewayData')->andReturnSelf();

        // When - Currency ratio calculation returns invalid value
        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getRatio')
            ->once()
            ->with($this->gateway)
            ->andReturn($invalidRatio);

        // Mock notice storage for error handling
        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with(Mockery::type('string'), 'error');

        // When - Execute process_payment
        $result = $this->gateway->process_payment(1);

        // Then - Payment should fail due to invalid currency ratio
        $this->assertEquals('fail', $result['result']);
        $this->assertEquals('', $result['redirect']);
        $this->assertArrayHasKey('message', $result);
    }

    /**
     * Test process payment behavior when currency conversion throws exception
     *
     * GIVEN a gateway with currency conversion enabled
     * AND currency helper throws an exception during getRatio
     * WHEN process_payment is called
     * THEN it should fail the payment and return error result
     */
    public function testProcessPaymentShouldFailWhenCurrencyConversionThrowsException()
    {
        // Given - Setup basic order mock
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn(1);
        $order->shouldReceive('get_total')->andReturn(100.0);

        WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(1)
            ->andReturn($order);

        // Enable currency conversion in gateway settings
        $this->gateway->settings['currency_conversion'] = 'yes';

        // Mock basic dependencies
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithDiscount')->andReturn(0);
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithCommission')->andReturn(0);
        $this->gateway->mercadopago->storeConfig->shouldReceive('getProductionMode')->andReturn('yes');
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setIsProductionModeData')->andReturnSelf();
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setUsedGatewayData')->andReturnSelf();

        // When - Currency ratio calculation throws an exception
        $exceptionMessage = 'Currency conversion API unavailable';
        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getRatio')
            ->once()
            ->with($this->gateway)
            ->andThrow(new \Exception($exceptionMessage));

        // Mock notice storage for error handling
        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with(Mockery::type('string'), 'error');

        // When - Execute process_payment
        $result = $this->gateway->process_payment(1);

        // Then - Payment should fail due to currency conversion exception
        $this->assertEquals('fail', $result['result']);
        $this->assertEquals('', $result['redirect']);
        $this->assertArrayHasKey('message', $result);
    }

    /**
     * Test process payment behavior when RejectedPaymentException is thrown
     *
     * GIVEN a gateway processing a payment
     * AND proccessPaymentInternal throws a RejectedPaymentException
     * WHEN process_payment is called
     * THEN it should fail the payment with the translated rejection message
     * AND datadog should receive the event with original and translated messages
     */
    public function testProcessPaymentShouldFailWhenRejectedPaymentExceptionIsThrown()
    {
        // Given - Setup basic order mock
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn(1);
        $order->shouldReceive('get_total')->andReturn(100.0);

        WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(1)
            ->andReturn($order);

        // Mock basic dependencies
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithDiscount')->andReturn(0);
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithCommission')->andReturn(0);
        $this->gateway->mercadopago->storeConfig->shouldReceive('getProductionMode')->andReturn('yes');
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setIsProductionModeData')->andReturnSelf();
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setUsedGatewayData')->andReturnSelf();

        // Initialize discount and commission properties
        $this->gateway->discount = 0;
        $this->gateway->commission = 0;

        // Mock session helper - called before exception
        $this->gateway->shouldReceive('setCheckoutSessionDataOnSessionHelperByOrderId')
            ->once()
            ->with($order->get_id());

        // When - proccessPaymentInternal throws RejectedPaymentException
        $rejectionMessage = 'buyer_cc_rejected_high_risk';
        $translatedMessage = '<strong>For safety reasons, your payment was declined</strong>';
        $this->gateway
            ->shouldReceive('proccessPaymentInternal')
            ->once()
            ->with($order)
            ->andThrow(new \MercadoPago\Woocommerce\Exceptions\RejectedPaymentException($rejectionMessage));

        // Mock error messages helper - should be called to translate the message
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with($rejectionMessage)
            ->andReturn($translatedMessage);

        // Mock datadog - should be called with translated value, original message and cust_id
        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with('woo_checkout_error', $translatedMessage, Mockery::type('string'), Mockery::any(), ['cust_id' => 'test-cust-id', 'device' => 'unknown']);

        // Mock notice storage for error handling
        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with($translatedMessage, 'error');

        // When - Execute process_payment
        $result = $this->gateway->process_payment(1);

        // Then - Payment should fail with the translated rejection message
        $this->assertEquals('fail', $result['result']);
        $this->assertEquals('', $result['redirect']);
        $this->assertEquals($translatedMessage, $result['message']);
    }

    /**
     * Test process payment behavior when RejectedPaymentException is thrown with custom message
     *
     * GIVEN a gateway processing a payment
     * AND proccessPaymentInternal throws a RejectedPaymentException with specific message
     * WHEN process_payment is called
     * THEN it should fail the payment with the exact rejection message
     * AND not translate or modify the message
     */
    public function testProcessPaymentShouldPreserveRejectedPaymentExceptionMessage()
    {
        // Given - Setup basic order mock
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn(1);
        $order->shouldReceive('get_total')->andReturn(100.0);

        WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(1)
            ->andReturn($order);

        // Mock basic dependencies
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithDiscount')->andReturn(0);
        $this->gateway->mercadopago->helpers->cart->shouldReceive('calculateSubtotalWithCommission')->andReturn(0);
        $this->gateway->mercadopago->storeConfig->shouldReceive('getProductionMode')->andReturn('yes');
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setIsProductionModeData')->andReturnSelf();
        $this->gateway->mercadopago->orderMetadata->shouldReceive('setUsedGatewayData')->andReturnSelf();

        // Initialize discount and commission properties
        $this->gateway->discount = 0;
        $this->gateway->commission = 0;

        // Mock session helper - called before exception
        $this->gateway->shouldReceive('setCheckoutSessionDataOnSessionHelperByOrderId')
            ->once()
            ->with($order->get_id());

        // When - proccessPaymentInternal throws RejectedPaymentException with specific message
        $specificMessage = 'Card payment declined - insufficient funds';
        $this->gateway
            ->shouldReceive('proccessPaymentInternal')
            ->once()
            ->with($order)
            ->andThrow(new \MercadoPago\Woocommerce\Exceptions\RejectedPaymentException($specificMessage));

        // Mock notice storage
        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with($specificMessage, 'error');

        // When - Execute process_payment
        $result = $this->gateway->process_payment(1);

        // Then - Payment should fail with the exact message (not translated)
        $this->assertEquals('fail', $result['result']);
        $this->assertEquals($specificMessage, $result['message']);
    }

    /**
     * Data provider for status details that exist in translations
     *
     * @return array[]
     */
    public function existingStatusDetailProvider(): array
    {
        return [
            'high_risk' => ['cc_rejected_high_risk', 'buyer_cc_rejected_high_risk'],
            'insufficient_amount' => ['cc_rejected_insufficient_amount', 'buyer_cc_rejected_insufficient_amount'],
            'other_reason' => ['cc_rejected_other_reason', 'buyer_cc_rejected_other_reason'],
            'bad_filled_card_number' => ['cc_rejected_bad_filled_card_number', 'buyer_cc_rejected_bad_filled_card_number'],
            'bad_filled_date' => ['cc_rejected_bad_filled_date', 'buyer_cc_rejected_bad_filled_date'],
            'bad_filled_security_code' => ['cc_rejected_bad_filled_security_code', 'buyer_cc_rejected_bad_filled_security_code'],
            'call_for_authorize' => ['cc_rejected_call_for_authorize', 'buyer_cc_rejected_call_for_authorize'],
        ];
    }

    /**
     * Data provider for status details that do NOT exist in translations
     *
     * @return array[]
     */
    public function nonExistingStatusDetailProvider(): array
    {
        return [
            'unknown_error_code' => ['unknown_error_code', 'buyer_default'],
            'some_random_status' => ['some_random_status', 'buyer_default'],
            'non_existent_key' => ['non_existent_key', 'buyer_default'],
            'custom_invalid_status' => ['custom_invalid_status', 'buyer_default'],
        ];
    }

    /**
     * Test getRejectedPaymentErrorKey returns correct key when statusDetail exists in translations
     *
     * GIVEN a statusDetail that has a corresponding translation key
     * WHEN getRejectedPaymentErrorKey is called
     * THEN it should return the formatted key 'buyer_' + statusDetail
     *
     * @dataProvider existingStatusDetailProvider
     * @param string $statusDetail The status detail from Mercado Pago API
     * @param string $expectedKey The expected translation key
     */
    public function testGetRejectedPaymentErrorKeyReturnsKeyWhenTranslationExists(string $statusDetail, string $expectedKey)
    {
        // Given - Setup translations with the expected key
        $this->gateway->mercadopago->storeTranslations->buyerRefusedMessages[$expectedKey] = 'Some translated message';

        // When - Call the method
        $result = $this->gateway->getRejectedPaymentErrorKey($statusDetail);

        // Then - Should return the formatted key with 'buyer_' prefix
        $this->assertStringStartsWith('buyer_', $result);
        $this->assertEquals($expectedKey, $result);
    }

    /**
     * Test getRejectedPaymentErrorKey returns default key when statusDetail does not exist in translations
     *
     * GIVEN a statusDetail that does NOT have a corresponding translation key
     * WHEN getRejectedPaymentErrorKey is called
     * THEN it should return 'buyer_default'
     *
     * @dataProvider nonExistingStatusDetailProvider
     * @param string $statusDetail The status detail from Mercado Pago API
     * @param string $expectedKey The expected default key
     */
    public function testGetRejectedPaymentErrorKeyReturnsDefaultWhenTranslationNotExists(string $statusDetail, string $expectedKey)
    {
        // Given - Ensure the key does NOT exist in translations by using except()
        $keyToCheck = 'buyer_' . $statusDetail;
        $this->gateway->mercadopago->storeTranslations->buyerRefusedMessages->except($keyToCheck);

        // When - Call the method
        $result = $this->gateway->getRejectedPaymentErrorKey($statusDetail);

        // Then - Should return the default key
        $this->assertEquals($expectedKey, $result);
    }

    /**
     * Data provider for rejected payment responses with KNOWN status details (translations exist)
     *
     * @return array[]
     */
    public function rejectedPaymentWithKnownStatusProvider(): array
    {
        return [
            'high_risk_rejection' => [
                ['status' => 'rejected', 'status_detail' => 'cc_rejected_high_risk'],
                'buyer_cc_rejected_high_risk'
            ],
            'insufficient_amount_rejection' => [
                ['status' => 'rejected', 'status_detail' => 'cc_rejected_insufficient_amount'],
                'buyer_cc_rejected_insufficient_amount'
            ],
            'bad_filled_card_number_rejection' => [
                ['status' => 'rejected', 'status_detail' => 'cc_rejected_bad_filled_card_number'],
                'buyer_cc_rejected_bad_filled_card_number'
            ],
            'call_for_authorize_rejection' => [
                ['status' => 'rejected', 'status_detail' => 'cc_rejected_call_for_authorize'],
                'buyer_cc_rejected_call_for_authorize'
            ],
        ];
    }

    /**
     * Data provider for rejected payment responses with UNKNOWN status details (no translations)
     *
     * @return array[]
     */
    public function rejectedPaymentWithUnknownStatusProvider(): array
    {
        return [
            'unknown_error' => [
                ['status' => 'rejected', 'status_detail' => 'unknown_error'],
                'buyer_default'
            ],
            'random_rejection_code' => [
                ['status' => 'rejected', 'status_detail' => 'random_rejection_code_xyz'],
                'buyer_default'
            ],
            'unmapped_status' => [
                ['status' => 'rejected', 'status_detail' => 'some_unmapped_status'],
                'buyer_default'
            ],
        ];
    }

    /**
     * Data provider for non-rejected payment responses
     *
     * @return array[]
     */
    public function nonRejectedPaymentResponseProvider(): array
    {
        return [
            'approved_payment' => [
                ['status' => 'approved', 'status_detail' => 'accredited']
            ],
            'pending_payment' => [
                ['status' => 'pending', 'status_detail' => 'pending_contingency']
            ],
            'in_process_payment' => [
                ['status' => 'in_process', 'status_detail' => 'pending_review_manual']
            ],
            'authorized_payment' => [
                ['status' => 'authorized', 'status_detail' => 'pending_capture']
            ],
            'cancelled_payment' => [
                ['status' => 'cancelled', 'status_detail' => 'by_collector']
            ],
            'refunded_payment' => [
                ['status' => 'refunded', 'status_detail' => 'refunded']
            ],
        ];
    }

    /**
     * Test handleWithRejectPayment throws RejectedPaymentException with known status detail
     *
     * GIVEN a response with status 'rejected' and a KNOWN status_detail
     * WHEN handleWithRejectPayment is called
     * THEN it should throw a RejectedPaymentException with the correct translation key
     *
     * @dataProvider rejectedPaymentWithKnownStatusProvider
     * @param array $response The payment response from Mercado Pago API
     * @param string $expectedErrorKey The expected error key in the exception message
     */
    public function testHandleWithRejectPaymentThrowsExceptionWithKnownStatusDetail(array $response, string $expectedErrorKey)
    {
        // Given - Setup translation for the known status detail
        $translationKey = 'buyer_' . $response['status_detail'];
        $this->gateway->mercadopago->storeTranslations->buyerRefusedMessages[$translationKey] = 'Translated message';

        // Then - Expect RejectedPaymentException to be thrown with correct key
        $this->expectException(\MercadoPago\Woocommerce\Exceptions\RejectedPaymentException::class);
        $this->expectExceptionMessage($expectedErrorKey);

        // When - Call the method
        $this->gateway->handleWithRejectPayment($response);
    }

    /**
     * Test handleWithRejectPayment throws RejectedPaymentException with unknown status detail
     *
     * GIVEN a response with status 'rejected' and an UNKNOWN status_detail
     * WHEN handleWithRejectPayment is called
     * THEN it should throw a RejectedPaymentException with 'buyer_default' key
     *
     * @dataProvider rejectedPaymentWithUnknownStatusProvider
     * @param array $response The payment response from Mercado Pago API
     * @param string $expectedErrorKey The expected default error key
     */
    public function testHandleWithRejectPaymentThrowsExceptionWithUnknownStatusDetail(array $response, string $expectedErrorKey)
    {
        // Given - Ensure translation does NOT exist for the unknown status detail
        $translationKey = 'buyer_' . $response['status_detail'];
        $this->gateway->mercadopago->storeTranslations->buyerRefusedMessages->except($translationKey);

        // Then - Expect RejectedPaymentException to be thrown with default key
        $this->expectException(\MercadoPago\Woocommerce\Exceptions\RejectedPaymentException::class);
        $this->expectExceptionMessage($expectedErrorKey);

        // When - Call the method
        $this->gateway->handleWithRejectPayment($response);
    }

    /**
     * Test handleWithRejectPayment does not throw exception when payment is not rejected
     *
     * GIVEN a response with status other than 'rejected'
     * WHEN handleWithRejectPayment is called
     * THEN it should NOT throw any exception
     *
     * @dataProvider nonRejectedPaymentResponseProvider
     * @param array $response The payment response from Mercado Pago API
     */
    public function testHandleWithRejectPaymentDoesNotThrowExceptionWhenNotRejected(array $response)
    {
        // When - Call the method (should not throw)
        $result = $this->gateway->handleWithRejectPayment($response);

        // Then - Method should complete without throwing exception (returns void/null)
        $this->assertNull($result);
    }

    /**
     * Test handleWithRejectPayment correctly extracts status_detail from response
     *
     * GIVEN a rejected payment response with a specific status_detail
     * WHEN handleWithRejectPayment is called
     * THEN the exception message should contain the correct error key based on status_detail
     */
    public function testHandleWithRejectPaymentExtractsStatusDetailCorrectly()
    {
        // Given - A specific rejected response
        $statusDetail = 'cc_rejected_other_reason';
        $response = [
            'status' => 'rejected',
            'status_detail' => $statusDetail,
            'id' => '123456789',
            'payment_method_id' => 'visa'
        ];

        // Setup translation
        $expectedKey = 'buyer_' . $statusDetail;
        $this->gateway->mercadopago->storeTranslations->buyerRefusedMessages[$expectedKey] = 'Other reason message';

        // Then - Expect the correct exception
        $this->expectException(\MercadoPago\Woocommerce\Exceptions\RejectedPaymentException::class);
        $this->expectExceptionMessage($expectedKey);

        // When - Call the method
        $this->gateway->handleWithRejectPayment($response);
    }

    /**
     * Test handleWithRejectPayment uses getRejectedPaymentErrorKey method
     *
     * GIVEN a rejected payment with unknown status_detail
     * WHEN handleWithRejectPayment is called
     * THEN it should use getRejectedPaymentErrorKey and return 'buyer_default' for unknown errors
     */
    public function testHandleWithRejectPaymentUsesGetRejectedPaymentErrorKeyForUnknownErrors()
    {
        // Given - A rejected response with unknown status_detail
        $unknownStatusDetail = 'completely_unknown_error_xyz';
        $response = [
            'status' => 'rejected',
            'status_detail' => $unknownStatusDetail
        ];

        // Ensure the key does NOT exist in translations
        $keyToCheck = 'buyer_' . $unknownStatusDetail;
        $this->gateway->mercadopago->storeTranslations->buyerRefusedMessages->except($keyToCheck);

        // Then - Expect exception with default error key
        $this->expectException(\MercadoPago\Woocommerce\Exceptions\RejectedPaymentException::class);
        $this->expectExceptionMessage('buyer_default');

        // When - Call the method
        $this->gateway->handleWithRejectPayment($response);
    }

    /**
     * Test getAmountAndCurrency sends Datadog metric when getRatio throws exception
     *
     * GIVEN a gateway with currency conversion enabled
     * AND currency helper throws an exception during getRatio
     * WHEN getAmountAndCurrency is called
     * THEN it should send mp_get_amount_and_currency_error metric with ratio:0
     * AND return amount as null
     */
    public function testGetAmountAndCurrencySendsMetricWhenGetRatioFails(): void
    {
        $this->gateway->shouldAllowMockingProtectedMethods();
        $this->gateway->shouldReceive('getAmountAndCurrency')->passthru();

        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getRatio')
            ->once()
            ->with($this->gateway)
            ->andThrow(new \Exception('Currency conversion API unavailable'));

        $this->gateway
            ->shouldReceive('sendAmountCurrencyErrorMetric')
            ->once()
            ->with(null, 0, 'Currency conversion API unavailable');

        $result = $this->gateway->getAmountAndCurrency();

        $this->assertNull($result['amount']);
        $this->assertEquals(0, $result['currencyRatio']);
    }

    /**
     * Test getAmountAndCurrency sends Datadog metric when getAmount throws exception
     *
     * GIVEN a gateway where getRatio succeeds
     * AND getAmount throws an exception
     * WHEN getAmountAndCurrency is called
     * THEN it should send mp_get_amount_and_currency_error metric with ratio > 0
     * AND return amount as null
     */
    public function testGetAmountAndCurrencySendsMetricWhenGetAmountFails(): void
    {
        $this->gateway->shouldAllowMockingProtectedMethods();
        $this->gateway->shouldReceive('getAmountAndCurrency')->passthru();
        $this->gateway->shouldReceive('getAmount')->andThrow(new \Exception('Cart unavailable'));

        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getRatio')
            ->once()
            ->with($this->gateway)
            ->andReturn(1.35);

        $this->gateway
            ->shouldReceive('sendAmountCurrencyErrorMetric')
            ->once()
            ->with(null, 1.35, 'Cart unavailable');

        $result = $this->gateway->getAmountAndCurrency();

        $this->assertNull($result['amount']);
        $this->assertEquals(1.35, $result['currencyRatio']);
    }

    /**
     * Test sendAmountCurrencyErrorMetric sends correct details to Datadog
     *
     * GIVEN valid seller and store configuration
     * WHEN sendAmountCurrencyErrorMetric is called
     * THEN it should send sendEvent with team, site_id, environment, cust_id and from_currency
     */
    public function testSendAmountCurrencyErrorMetricSendsCorrectDetails(): void
    {
        $this->setupMetricErrorMocks();

        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with(
                'mp_get_amount_and_currency_error',
                'amount:null_ratio:0',
                'Test error',
                Mockery::type('string'),
                Mockery::on(function ($details) {
                    return $details['team'] === 'big'
                        && $details['site_id'] === 'MLB'
                        && $details['environment'] === 'prod'
                        && $details['cust_id'] === '198358065'
                        && $details['from_currency'] === 'USD';
                })
            );

        $this->gateway->sendAmountCurrencyErrorMetric(null, 0, 'Test error');
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
    }

    /**
     * Test sendAmountCurrencyErrorMetric only sends metric once per request
     *
     * GIVEN sendAmountCurrencyErrorMetric was already called once
     * WHEN sendAmountCurrencyErrorMetric is called again
     * THEN it should NOT send a second event to Datadog
     */
    public function testSendAmountCurrencyErrorMetricDeduplicates(): void
    {
        $this->setupMetricErrorMocks();

        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once();

        $this->gateway->sendAmountCurrencyErrorMetric(null, 0, 'First call');
        $this->gateway->sendAmountCurrencyErrorMetric(null, 0, 'Second call');
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
    }

    /**
     * GIVEN wc_get_order() returns false for an invalid order
     * WHEN the woocommerce_before_thankyou callback registered by loadMelidataStoreScripts fires
     * THEN registerMelidataStoreScript must NOT be called (null order guard — PSW-3862)
     */
    public function testLoadMelidataStoreScriptsSkipsRegisterScriptWhenOrderNotFound(): void
    {
        $capturedCallback = null;

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('prioritizeMelidataStoreScriptEarly')
            ->once()
            ->with('/checkout');

        $this->gateway->mercadopago->hooks->checkout
            ->shouldReceive('registerBeforePay')
            ->once()
            ->with(Mockery::type('callable'));

        $this->gateway->mercadopago->hooks->checkout
            ->shouldReceive('registerPayOrderBeforeSubmit')
            ->once()
            ->with(Mockery::type('callable'));

        $this->gateway->mercadopago->hooks->gateway
            ->shouldReceive('registerBeforeThankYou')
            ->once()
            ->andReturnUsing(function (callable $callback) use (&$capturedCallback) {
                $capturedCallback = $callback;
            });

        $this->gateway->loadMelidataStoreScripts();

        $this->assertIsCallable($capturedCallback, 'registerBeforeThankYou must receive a callable');

        WP_Mock::userFunction('wc_get_order', ['args' => [42], 'return' => false]);

        $this->gateway->mercadopago->hooks->scripts
            ->shouldNotReceive('registerMelidataStoreScript');

        $capturedCallback(42);

        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
    }

    /**
     * GIVEN wc_get_order() returns a valid order whose payment method matches an available gateway
     * WHEN the woocommerce_before_thankyou callback registered by loadMelidataStoreScripts fires
     * THEN registerMelidataStoreScript('/thankyou', $paymentMethod) must be called exactly once
     *      and the loop must stop after the first match (break statement — PSW-3862)
     */
    public function testLoadMelidataStoreScriptsEnqueuesMelidataOnThankYouPageForMatchingGateway(): void
    {
        $capturedCallback = null;

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('prioritizeMelidataStoreScriptEarly')
            ->once()
            ->with('/checkout');

        $this->gateway->mercadopago->hooks->checkout
            ->shouldReceive('registerBeforePay')
            ->once()
            ->with(Mockery::type('callable'));

        $this->gateway->mercadopago->hooks->checkout
            ->shouldReceive('registerPayOrderBeforeSubmit')
            ->once()
            ->with(Mockery::type('callable'));

        $this->gateway->mercadopago->hooks->gateway
            ->shouldReceive('registerBeforeThankYou')
            ->once()
            ->andReturnUsing(function (callable $callback) use (&$capturedCallback) {
                $capturedCallback = $callback;
            });

        $this->gateway->loadMelidataStoreScripts();

        $this->assertIsCallable($capturedCallback, 'registerBeforeThankYou must receive a callable');

        $paymentMethod = 'woo-mercado-pago-custom';

        $orderMock = Mockery::mock(\WC_Order::class);
        $orderMock->shouldReceive('get_payment_method')->once()->andReturn($paymentMethod);

        WP_Mock::userFunction('wc_get_order', ['args' => [99], 'return' => $orderMock]);

        $matchingGateway = new class {
            public const ID = 'woo-mercado-pago-custom';
        };

        $this->gateway->mercadopago->storeConfig
            ->shouldReceive('getAvailablePaymentGateways')
            ->once()
            ->andReturn([$matchingGateway]);

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerMelidataStoreScript')
            ->once()
            ->with('/thankyou', $paymentMethod);

        $capturedCallback(99);

        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
    }

    public function testGetFeeTitleWithDecimalDiscount(): void
    {
        $this->gateway->mercadopago->helpers->cart
            ->shouldReceive('isAvailable')
            ->once()
            ->andReturn(true);

        $this->gateway->mercadopago->helpers->cart
            ->shouldReceive('calculateSubtotalWithDiscount')
            ->once()
            ->with($this->gateway)
            ->andReturn(0.5);

        $this->gateway->mercadopago->helpers->cart
            ->shouldReceive('calculateSubtotalWithCommission')
            ->once()
            ->with($this->gateway)
            ->andReturn(0.0);

        $this->gateway->mercadopago->hooks->gateway
            ->shouldReceive('buildTitleWithDiscountAndCommission')
            ->once()
            ->with(0.5, 0.0, Mockery::type('string'), Mockery::type('string'))
            ->andReturn(' (Desconto R$ 0,50)');

        $result = $this->gateway->getFeeTitle();

        $this->assertSame(' (Desconto R$ 0,50)', $result);
    }

    public function testInitialCurrencyRatioUsesSuccessfulConversion(): void
    {
        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getRatio')
            ->once()
            ->with($this->gateway)
            ->andReturn(5.177);

        $method = new \ReflectionMethod(AbstractGateway::class, 'getInitialCurrencyRatio');
        $method->setAccessible(true);

        $this->assertSame(5.177, $method->invoke($this->gateway));
    }

    public function testInitialCurrencyRatioFallsBackWhenConversionFails(): void
    {
        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getRatio')
            ->once()
            ->with($this->gateway)
            ->andThrow(new \Exception('Currency conversion API unavailable'));

        $method = new \ReflectionMethod(AbstractGateway::class, 'getInitialCurrencyRatio');
        $method->setAccessible(true);

        $this->assertSame(1.0, $method->invoke($this->gateway));
    }

    public function testGetFeeTitleReturnEmptyWhenCartNotAvailable(): void
    {
        $this->gateway->mercadopago->helpers->cart
            ->shouldReceive('isAvailable')
            ->once()
            ->andReturn(false);

        $this->gateway->mercadopago->helpers->cart
            ->shouldNotReceive('calculateSubtotalWithDiscount');

        $this->gateway->mercadopago->helpers->cart
            ->shouldNotReceive('calculateSubtotalWithCommission');

        $result = $this->gateway->getFeeTitle();

        $this->assertSame('', $result);
    }

    public function testDiscountFloatPropertyAcceptsDecimalStringCoercion(): void
    {
        $this->gateway->discount = 0.5;
        $this->assertSame(0.5, $this->gateway->discount);
        $this->assertIsFloat($this->gateway->discount);
    }

    public function testCommissionFloatPropertyAcceptsDecimalStringCoercion(): void
    {
        $this->gateway->commission = 1.5;
        $this->assertSame(1.5, $this->gateway->commission);
        $this->assertIsFloat($this->gateway->commission);
    }

    public function testDiscountNotTruncatedForFractionalValues(): void
    {
        $this->gateway->discount = (float) '0.5';
        $this->assertGreaterThan(0.0, $this->gateway->discount);
        $this->assertSame(0.5, $this->gateway->discount);
    }

    public function testCommissionNotTruncatedForFractionalValues(): void
    {
        $this->gateway->commission = (float) '1.5';
        $this->assertSame(1.5, $this->gateway->commission);
    }

    private function setupMetricErrorMocks(): void
    {
        $this->resetAmountCurrencyErrorFlag();
        $this->gateway->shouldAllowMockingProtectedMethods();
        $this->gateway->shouldReceive('sendAmountCurrencyErrorMetric')->passthru();

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getSiteId')->andReturn('MLB');
        $this->gateway->mercadopago->storeConfig
            ->shouldReceive('isTestMode')->andReturn(false);
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCustIdFromAT')->andReturn('198358065');
        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getWoocommerceCurrency')->andReturn('USD');
    }

    private function resetAmountCurrencyErrorFlag(): void
    {
        $reflection = new \ReflectionProperty(AbstractGateway::class, 'amountCurrencyErrorSent');
        $reflection->setAccessible(true);
        $reflection->setValue(null, false);
    }

    /**
     * @testWith ["pk_live_abc", "at_live_xyz", false]
     *           ["",            "at_live_xyz", true]
     *           ["pk_live_abc", "",            true]
     *           ["",            "",            true]
     */
    public function testIsMissingCredentials(string $publicKey, string $accessToken, bool $expected): void
    {
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')->andReturn($publicKey)
            ->getMock()
            ->shouldReceive('getCredentialsAccessToken')->andReturn($accessToken);

        $method = new \ReflectionMethod(AbstractGateway::class, 'isMissingCredentials');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke($this->gateway));
    }

    public function testRegisterCheckoutScriptsRegistersSdkMetrics(): void
    {
        \WP_Mock::userFunction('get_stylesheet')->andReturn('test-theme');

        $this->gateway->mercadopago->woocommerce->version = '8.0.0';

        $countryConfigsProperty = (new \ReflectionClass($this->gateway))->getProperty('countryConfigs');
        $countryConfigsProperty->setAccessible(true);
        $countryConfigsProperty->setValue($this->gateway, [
            'site_id' => 'MLB',
            'currency' => 'BRL',
        ]);

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')->andReturn('test-public-key');

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCustIdFromAT')->andReturn('test-cust-id');

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getCssAsset')->andReturn('test-css-url');

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getJsAsset')
            ->with('checkouts/mp-sdk-metrics')
            ->once()
            ->andReturn('test-js-url');

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getJsAsset')
            ->withAnyArgs()
            ->byDefault()
            ->andReturn('test-js-url');

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerCheckoutStyle')->byDefault();

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerCheckoutScript')
            ->with('wc_mercadopago_sdk_metrics', 'test-js-url')
            ->once();

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerCheckoutScript')
            ->withAnyArgs()
            ->byDefault();

        $this->gateway->registerCheckoutScripts();
    }

    public function testIsAvailableReturnsFalseWhenParentIsNotAvailable(): void
    {
        $gateway = Mockery::mock($this->gatewayClass)->shouldAllowMockingProtectedMethods()->makePartial();
        $gateway->mercadopago = $this->gateway->mercadopago;
        $gateway->shouldReceive('isParentAvailable')->once()->andReturn(false);
        $gateway->shouldNotReceive('isMissingCredentials');

        $this->assertFalse($gateway->is_available());
    }

    public function testIsAvailableReturnsFalseWhenCredentialsAreMissing(): void
    {
        $gateway = Mockery::mock($this->gatewayClass)->shouldAllowMockingProtectedMethods()->makePartial();
        $gateway->mercadopago = $this->gateway->mercadopago;
        $gateway->shouldReceive('isParentAvailable')->once()->andReturn(true);

        $gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')->andReturn('');
        $gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsAccessToken')->andReturn('APP_USR-token');

        $this->assertFalse($gateway->is_available());
    }

    public function testIsAvailableReturnsTrueWhenParentAvailableAndCredentialsPresent(): void
    {
        $gateway = Mockery::mock($this->gatewayClass)->shouldAllowMockingProtectedMethods()->makePartial();
        $gateway->mercadopago = $this->gateway->mercadopago;
        $gateway->shouldReceive('isParentAvailable')->once()->andReturn(true);

        // sellerConfig already returns valid credentials by default via GatewayMock trait.
        $this->assertTrue($gateway->is_available());
    }

    public function testIsMissingCredentialsReturnsTrueWhenPublicKeyIsEmpty(): void
    {
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')->once()->andReturn('');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsAccessToken')->once()->andReturn('APP_USR-token');

        $this->assertTrue($this->gateway->isMissingCredentials());
    }

    public function testIsMissingCredentialsReturnsTrueWhenAccessTokenIsEmpty(): void
    {
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')->once()->andReturn('APP_USR-public-key');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsAccessToken')->once()->andReturn('');

        $this->assertTrue($this->gateway->isMissingCredentials());
    }

    public function testIsMissingCredentialsReturnsFalseWhenBothCredentialsArePresent(): void
    {
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')->once()->andReturn('APP_USR-public-key');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsAccessToken')->once()->andReturn('APP_USR-token');

        $this->assertFalse($this->gateway->isMissingCredentials());
    }

    public function testProcessPaymentBlocksAndReturnsFailWhenCredentialsAreMissing(): void
    {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_id')->andReturn(1)->byDefault();

        WP_Mock::userFunction('wc_get_order')->once()->with(1)->andReturn($order);

        // Override default credentials from GatewayMock trait — exercise the missing path.
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')->andReturn('');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsAccessToken')->andReturn('');

        // Replace the logs->file mock entirely — MercadoPagoMock::setMocksForLogFunctions()
        // pre-registers shouldReceive('error') with andReturn(null), which would
        // outrank an additive expectation here.
        $logCalls = [];
        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock->shouldReceive('error')->andReturnUsing(function (...$args) use (&$logCalls) {
            $logCalls[] = $args;
            return null;
        });
        $logsFileMock->shouldReceive('info')->andReturn(null);
        $logsFileMock->shouldReceive('warning')->andReturn(null);
        $logsFileMock->shouldReceive('debug')->andReturn(null);
        $this->gateway->mercadopago->logs->file = $logsFileMock;

        // Datadog mock comes from GatewayMock trait with sendEvent->byDefault() —
        // override here to capture both the guard event and processReturnFail event.
        $datadogCalls = [];
        $datadogMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Metrics\Datadog::class);
        $datadogMock->shouldReceive('sendEvent')->andReturnUsing(function (...$args) use (&$datadogCalls) {
            $datadogCalls[] = $args;
            return null;
        });
        $this->gateway->datadog = $datadogMock;

        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->with('missing_credentials_at_payment')
            ->andReturn('translated-error');

        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with('translated-error', 'error');

        // proccessPaymentInternal must NOT be reached.
        $this->gateway->shouldNotReceive('proccessPaymentInternal');

        $result = $this->gateway->process_payment(1);

        $this->assertSame('fail', $result['result']);
        $this->assertSame('translated-error', $result['message']);

        $guardLogFound = false;
        foreach ($logCalls as $call) {
            if (($call[0] ?? null) === 'Payment attempt blocked: gateway enabled without credentials') {
                $guardLogFound = true;
                $this->assertIsArray($call[2] ?? null);
                $this->assertSame(1, $call[2]['order_id'] ?? null);
                break;
            }
        }
        $this->assertTrue($guardLogFound, 'Guard error log was not emitted with the expected payload');

        $guardDatadogFound = false;
        foreach ($datadogCalls as $call) {
            if (($call[0] ?? null) === 'MP_CHECKOUT_BLOCKED_MISSING_CREDENTIALS') {
                $guardDatadogFound = true;
                break;
            }
        }
        $this->assertTrue($guardDatadogFound, 'Guard datadog event was not emitted');
    }

    public function testMissingCredentialsFormFieldNoticeReturnsExpectedStructure(): void
    {
        $method = new \ReflectionMethod(AbstractGateway::class, 'missingCredentialsFormFieldNotice');
        $method->setAccessible(true);

        $result = $method->invoke($this->gateway);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('card_info_validate', $result);
        $this->assertSame('mp_card_info', $result['card_info_validate']['type']);
        $this->assertArrayHasKey('value', $result['card_info_validate']);
        $this->assertArrayHasKey('title', $result['card_info_validate']['value']);
        $this->assertArrayHasKey('subtitle', $result['card_info_validate']['value']);
        $this->assertArrayHasKey('button_text', $result['card_info_validate']['value']);
        $this->assertArrayHasKey('button_url', $result['card_info_validate']['value']);
        $this->assertArrayHasKey('icon', $result['card_info_validate']['value']);
    }

    public function testRegisterAdminScriptsPassesSubscriptionModalTranslationKeys(): void
    {
        $capturedVars = null;

        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getJsAsset')->andReturn('js/admin/mp-admin-configs.js');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getCssAsset')->andReturn('css/admin/mp-admin-configs.css');

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerAdminScript')
            ->once()
            ->withArgs(function ($name, $file, $vars) use (&$capturedVars) {
                $capturedVars = $vars;
                return true;
            });

        $this->gateway->mercadopago->hooks->scripts
            ->shouldReceive('registerAdminStyle')
            ->once();

        $this->gateway->registerAdminScripts();

        $this->assertArrayHasKey('subscriptions_disable_modal_title', $capturedVars);
        $this->assertArrayHasKey('subscriptions_disable_modal_body', $capturedVars);
        $this->assertArrayHasKey('subscriptions_disable_modal_keep', $capturedVars);
        $this->assertArrayHasKey('subscriptions_disable_modal_confirm', $capturedVars);
        $this->assertNotEmpty($capturedVars['subscriptions_disable_modal_title']);
        $this->assertNotEmpty($capturedVars['subscriptions_disable_modal_body']);
        $this->assertNotEmpty($capturedVars['subscriptions_disable_modal_keep']);
        $this->assertNotEmpty($capturedVars['subscriptions_disable_modal_confirm']);
    }
}
