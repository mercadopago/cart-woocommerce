<?php

// Namespace override: PHP resolves unqualified add_action() in the same namespace as Gateway.php first.
// This unified version is backward-compatible with ScriptsTest's capture mechanism so that whichever
// file is autoloaded first by PHPUnit, ScriptsTest's expectations continue to work.
namespace MercadoPago\Woocommerce\Hooks;

if (!function_exists('MercadoPago\\Woocommerce\\Hooks\\add_action')) {
    function add_action(string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        // ScriptsTest backward compat: capture wp_enqueue_scripts p.20 closure when trigger is set
        if (isset($GLOBALS['__test_capture_wp_enqueue_scripts']) && $tag === 'wp_enqueue_scripts' && $priority === 20) {
            $GLOBALS['__test_captured_wp_enqueue_closure'] = $callback;
        }
        // New hook tests: capture all actions indexed by tag
        $GLOBALS['__captured_actions'][$tag][] = ['callback' => $callback, 'priority' => $priority];

        // Opt-in capture stores the real callable; it does not execute or replace it.
        if (!empty($GLOBALS['__test_capture_script_actions'])) {
            $GLOBALS['__test_captured_script_actions'][] = [
                'tag' => $tag,
                'callback' => $callback,
                'priority' => $priority,
                'accepted_args' => $acceptedArgs,
            ];
        }
        \WP_Mock::onActionAdded($tag)->react($callback, $priority, $acceptedArgs);
        return true;
    }
}

if (!function_exists('MercadoPago\\Woocommerce\\Hooks\\add_filter')) {
    function add_filter(string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        $GLOBALS['__captured_filters'][$tag][] = ['callback' => $callback, 'priority' => $priority];
        return true;
    }
}

namespace MercadoPago\Woocommerce\Tests\Hooks;

use Mockery;
use PHPUnit\Framework\TestCase;
use MercadoPago\Woocommerce\Hooks\Checkout;
use MercadoPago\Woocommerce\Hooks\Gateway;
use MercadoPago\Woocommerce\Hooks\Options;
use MercadoPago\Woocommerce\Hooks\Template;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Gateways\AbstractGateway;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Helpers\Url;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use MercadoPago\Woocommerce\Funnel\Funnel;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class GatewayTest extends TestCase
{
    private Gateway $gateway;

    /** @var Mockery\MockInterface|Options */
    private $optionsMock;

    /** @var Mockery\MockInterface|Funnel */
    private $funnelMock;

    /** @var Mockery\MockInterface|Url */
    private $urlMock;

    private array $originalPost;

    /** @var Mockery\MockInterface|Checkout */
    private $checkoutMock;

    /** @var Mockery\MockInterface|StoreTranslations */
    private $storeTranslationsMock;

    protected function setUp(): void
    {
        WP_Mock::setUp();
        $this->originalPost = $_POST;
        $_POST = [];
        $GLOBALS['__captured_actions'] = [];
        $GLOBALS['__captured_filters'] = [];

        // AbstractGateway extends WC_Payment_Gateway; define the stub so it can be mocked.
        if (!class_exists('WC_Payment_Gateway')) {
            Mockery::mock('WC_Payment_Gateway');
        }

        $this->checkoutMock = Mockery::mock(Checkout::class);
        $this->storeTranslationsMock = Mockery::mock(StoreTranslations::class);

        $this->optionsMock = Mockery::mock(Options::class);
        $this->funnelMock = Mockery::mock(Funnel::class);
        $this->urlMock = Mockery::mock(Url::class);

        $this->gateway = new Gateway(
            $this->optionsMock,
            Mockery::mock(Template::class),
            Mockery::mock(Store::class),
            $this->checkoutMock,
            $this->storeTranslationsMock,
            $this->urlMock,
            $this->funnelMock
        );
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
        Mockery::close();
        unset($GLOBALS['__captured_actions']);
        unset($GLOBALS['__captured_filters']);
        unset($GLOBALS['mercadopago']);
        unset($GLOBALS['__test_capture_script_actions'], $GLOBALS['__test_captured_script_actions']);
        $_POST = $this->originalPost;
    }

    // -------------------------------------------------------------------------
    // registerBeforeThankYou — classic hook
    // -------------------------------------------------------------------------

    public function testRegisterBeforeThankYouAddsClassicHook(): void
    {
        $callback = function ($orderId) {
        };

        WP_Mock::expectActionAdded('woocommerce_before_thankyou', $callback);
        WP_Mock::expectActionAdded('wp', Mockery::type('callable'));

        $this->gateway->registerBeforeThankYou($callback);

        $this->assertSame($callback, $GLOBALS['__captured_actions']['woocommerce_before_thankyou'][0]['callback']);
    }

    // -------------------------------------------------------------------------
    // registerBeforeThankYou — block theme wp hook
    // -------------------------------------------------------------------------

    public function testRegisterBeforeThankYouAddsWpHookForBlockThemes(): void
    {
        WP_Mock::expectActionAdded('woocommerce_before_thankyou', Mockery::type('callable'));
        WP_Mock::expectActionAdded('wp', Mockery::type('callable'));

        $this->gateway->registerBeforeThankYou(function ($orderId) {
        });

        $this->assertIsCallable($GLOBALS['__captured_actions']['wp'][0]['callback']);
    }

    // -------------------------------------------------------------------------
    // registerBeforeThankYou — static flag deduplication
    // -------------------------------------------------------------------------

    public function testRegisterBeforeThankYouStaticFlagPreventsSecondRegistration(): void
    {
        WP_Mock::expectActionAdded('woocommerce_before_thankyou', Mockery::type('callable'), 10, 1);
        WP_Mock::expectActionAdded('wp', Mockery::type('callable'), 10, 1);

        $this->gateway->registerBeforeThankYou(function ($orderId) {
        });
        $this->gateway->registerBeforeThankYou(function ($orderId) {
        }); // must be no-op

        $this->assertCount(1, $GLOBALS['__captured_actions']['woocommerce_before_thankyou']);
        $this->assertCount(1, $GLOBALS['__captured_actions']['wp']);
    }

    // -------------------------------------------------------------------------
    // registerBeforeThankYou — block theme wp callback inner logic
    // -------------------------------------------------------------------------

    public function testRegisterBeforeThankYouBlockCallbackSkipsWhenNotOrderReceivedEndpoint(): void
    {
        WP_Mock::expectActionAdded('woocommerce_before_thankyou', Mockery::type('callable'));
        WP_Mock::expectActionAdded('wp', Mockery::type('callable'));

        $this->gateway->registerBeforeThankYou(function ($orderId) {
        });

        WP_Mock::userFunction('is_wc_endpoint_url', ['args' => ['order-received'], 'return' => false]);

        ($GLOBALS['__captured_actions']['wp'][0]['callback'])();

        $this->assertArrayNotHasKey('wp_enqueue_scripts', $GLOBALS['__captured_actions']);
    }

    public function testRegisterBeforeThankYouBlockCallbackSkipsWhenOrderIdIsZero(): void
    {
        WP_Mock::expectActionAdded('woocommerce_before_thankyou', Mockery::type('callable'));
        WP_Mock::expectActionAdded('wp', Mockery::type('callable'));

        $this->gateway->registerBeforeThankYou(function ($orderId) {
        });

        WP_Mock::userFunction('is_wc_endpoint_url', ['args' => ['order-received'], 'return' => true]);
        WP_Mock::userFunction('get_query_var', ['args' => ['order-received'], 'return' => '0']);
        WP_Mock::userFunction('absint', ['args' => ['0'], 'return' => 0]);

        ($GLOBALS['__captured_actions']['wp'][0]['callback'])();

        $this->assertArrayNotHasKey('wp_enqueue_scripts', $GLOBALS['__captured_actions']);
    }

    public function testBuildTitleWithOnlyDiscountDecimal(): void
    {
        WP_Mock::userFunction('wc_price')->with(0.5)->andReturn('R$&nbsp;0,50');
        WP_Mock::userFunction('wc_price')->with(0.0)->andReturn('R$&nbsp;0,00');
        WP_Mock::userFunction('wp_strip_all_tags')->andReturnUsing(fn($v) => strip_tags($v));

        $this->setCommonCheckoutTranslations(['text_concatenation' => 'e']);

        $result = $this->gateway->buildTitleWithDiscountAndCommission(0.5, 0.0, 'Desconto', 'Comissão');

        $this->assertStringContainsString('Desconto', $result);
        $this->assertStringNotContainsString('Comissão', $result);
    }

    public function testBuildTitleWithOnlyCommissionDecimal(): void
    {
        WP_Mock::userFunction('wc_price')->with(0.0)->andReturn('R$&nbsp;0,00');
        WP_Mock::userFunction('wc_price')->with(1.5)->andReturn('R$&nbsp;1,50');
        WP_Mock::userFunction('wp_strip_all_tags')->andReturnUsing(fn($v) => strip_tags($v));

        $this->setCommonCheckoutTranslations(['text_concatenation' => 'e']);

        $result = $this->gateway->buildTitleWithDiscountAndCommission(0.0, 1.5, 'Desconto', 'Comissão');

        $this->assertStringContainsString('Comissão', $result);
        $this->assertStringNotContainsString('Desconto', $result);
    }

    public function testBuildTitleWithBothDecimalValues(): void
    {
        WP_Mock::userFunction('wc_price')->with(0.5)->andReturn('R$&nbsp;0,50');
        WP_Mock::userFunction('wc_price')->with(1.5)->andReturn('R$&nbsp;1,50');
        WP_Mock::userFunction('wp_strip_all_tags')->andReturnUsing(fn($v) => strip_tags($v));

        $this->setCommonCheckoutTranslations(['text_concatenation' => 'e']);

        $result = $this->gateway->buildTitleWithDiscountAndCommission(0.5, 1.5, 'Desconto', 'Comissão');

        $this->assertStringContainsString('Desconto', $result);
        $this->assertStringContainsString('Comissão', $result);
    }

    public function testBuildTitleWithBothWholeNumberValues(): void
    {
        WP_Mock::userFunction('wc_price')->with(10.0)->andReturn('R$&nbsp;10,00');
        WP_Mock::userFunction('wc_price')->with(5.0)->andReturn('R$&nbsp;5,00');
        WP_Mock::userFunction('wp_strip_all_tags')->andReturnUsing(fn($v) => strip_tags($v));

        $this->setCommonCheckoutTranslations(['text_concatenation' => 'e']);

        $result = $this->gateway->buildTitleWithDiscountAndCommission(10.0, 5.0, 'Desconto', 'Comissão');

        $this->assertStringContainsString('Desconto', $result);
        $this->assertStringContainsString('Comissão', $result);
    }

    public function testBuildTitleReturnEmptyWhenBothAreZero(): void
    {
        WP_Mock::userFunction('wc_price')->andReturn('R$&nbsp;0,00');
        WP_Mock::userFunction('wp_strip_all_tags')->andReturnUsing(fn($v) => strip_tags($v));

        $this->setCommonCheckoutTranslations(['text_concatenation' => 'e']);

        $result = $this->gateway->buildTitleWithDiscountAndCommission(0.0, 0.0, 'Desconto', 'Comissão');

        $this->assertSame('', $result);
    }

    public function testRegisterGatewayTitleKeepsPlainTitleForNonMercadoPagoGateway(): void
    {
        $paymentGateway = Mockery::mock(AbstractGateway::class)->makePartial();
        $paymentGateway->id = 'stripe';

        $this->gateway->registerGatewayTitle($paymentGateway);
        $filter = $this->getGatewayTitleFilter();

        $this->assertSame('Stripe', $filter('Stripe', 'stripe'));
    }

    public function testRegisterGatewayTitleKeepsPlainTitleWhenBothFeesAreZero(): void
    {
        $paymentGateway = Mockery::mock(AbstractGateway::class)->makePartial();
        $paymentGateway->id         = 'woo-mercado-pago-custom';
        $paymentGateway->commission = 0.0;
        $paymentGateway->discount   = 0.0;

        $this->checkoutMock->shouldReceive('isCheckout')->andReturn(true);

        $this->gateway->registerGatewayTitle($paymentGateway);
        $filter = $this->getGatewayTitleFilter();

        $this->assertSame('Cartão de crédito', $filter('Cartão de crédito', 'woo-mercado-pago-custom'));
    }

    public function testRegisterGatewayTitleKeepsPlainTitleWhenFeesAreNegative(): void
    {
        // admin form enforces min=0; defensive guard covers values below zero
        $paymentGateway = Mockery::mock(AbstractGateway::class)->makePartial();
        $paymentGateway->id         = 'woo-mercado-pago-custom';
        $paymentGateway->commission = -1.0;
        $paymentGateway->discount   = 0.0;

        $this->checkoutMock->shouldReceive('isCheckout')->andReturn(true);

        $this->gateway->registerGatewayTitle($paymentGateway);
        $filter = $this->getGatewayTitleFilter();

        $this->assertSame('Cartão de crédito', $filter('Cartão de crédito', 'woo-mercado-pago-custom'));
    }

    public function testRegisterGatewayTitleAppendsSuffixWhenDiscountIsPositive(): void
    {
        $paymentGateway = Mockery::mock(AbstractGateway::class)->makePartial();
        $paymentGateway->id         = 'woo-mercado-pago-custom';
        $paymentGateway->commission = 0.0;
        $paymentGateway->discount   = 0.5;

        $this->checkoutMock->shouldReceive('isCheckout')->andReturn(true);

        global $mercadopago;
        $mercadopago = Mockery::mock(\MercadoPago\Woocommerce\WoocommerceMercadoPago::class);
        $cart = Mockery::mock(\MercadoPago\Woocommerce\Helpers\Cart::class);
        $cart->shouldReceive('calculateSubtotalWithDiscount')->with($paymentGateway)->andReturn(0.5);
        $cart->shouldReceive('calculateSubtotalWithCommission')->with($paymentGateway)->andReturn(0.0);
        $helpers = Mockery::mock(\MercadoPago\Woocommerce\Helpers::class);
        $helpers->cart = $cart;
        $mercadopago->helpers = $helpers;

        $this->storeTranslationsMock->commonCheckout = [
            'discount_title'     => 'Desconto',
            'fee_title'          => 'Taxa',
            'text_concatenation' => 'e',
        ];

        WP_Mock::userFunction('wc_price')->andReturnUsing(fn($v) => 'R$ ' . number_format($v, 2, ',', '.'));
        WP_Mock::userFunction('wp_strip_all_tags')->andReturnUsing(fn($v) => $v);

        $this->gateway->registerGatewayTitle($paymentGateway);
        $filter = $this->getGatewayTitleFilter();

        $result = $filter('Cartão de crédito', 'woo-mercado-pago-custom');

        $this->assertStringContainsString('Desconto', $result);
        $this->assertStringContainsString('R$ 0,50', $result);
        $this->assertStringNotContainsString('Taxa', $result);
    }

    private function getGatewayTitleFilter(): callable
    {
        return $GLOBALS['__captured_filters']['woocommerce_gateway_title'][0]['callback'];
    }

    /**
     * Sets commonCheckout translations on the gateway's translations mock via reflection.
     */
    private function setCommonCheckoutTranslations(array $commonCheckout): void
    {
        $translations = (new \ReflectionClass($this->gateway))->getProperty('translations');
        $translations->setAccessible(true);
        $translations->getValue($this->gateway)->commonCheckout = $commonCheckout;
    }

    public function testRegisterBeforeThankYouBlockCallbackRegistersEnqueueAtPriority20AndInvokesCallback(): void
    {
        $invoked  = false;
        $callback = function ($orderId) use (&$invoked) {
            $this->assertSame(99, $orderId);
            $invoked = true;
        };

        WP_Mock::expectActionAdded('woocommerce_before_thankyou', Mockery::type('callable'));
        WP_Mock::expectActionAdded('wp', Mockery::type('callable'));
        WP_Mock::expectActionAdded('wp_enqueue_scripts', Mockery::type('callable'), 20, 1);

        $this->gateway->registerBeforeThankYou($callback);

        WP_Mock::userFunction('is_wc_endpoint_url', ['args' => ['order-received'], 'return' => true]);
        WP_Mock::userFunction('get_query_var', ['args' => ['order-received'], 'return' => '99']);
        WP_Mock::userFunction('absint', ['args' => ['99'], 'return' => 99]);

        ($GLOBALS['__captured_actions']['wp'][0]['callback'])();

        $this->assertSame(20, $GLOBALS['__captured_actions']['wp_enqueue_scripts'][0]['priority']);

        ($GLOBALS['__captured_actions']['wp_enqueue_scripts'][0]['callback'])();

        $this->assertTrue($invoked);
    }

    public function testNativeToggleRegistersOneZeroArgumentListenerPerHookObject(): void
    {
        $this->captureNativeToggleListener(true);

        $registration = $GLOBALS['__test_captured_script_actions'][0];
        $this->assertSame('woocommerce_update_options', $registration['tag']);
        $this->assertSame(10, $registration['priority']);
        $this->assertSame(0, $registration['accepted_args']);
    }

    public function testIndividualGatewaySaveDefersWithoutInitializingTheWooCommerceRegistry(): void
    {
        $paymentGateway = $this->paymentGateway('woo-mercado-pago-custom');
        WP_Mock::userFunction('doing_action')->with('woocommerce_update_options_payment_gateways_' . $paymentGateway->id)->once()->andReturn(true);
        WP_Mock::userFunction('WC')->never();

        $this->assertTrue($this->gateway->shouldDeferPaymentMethodsUpdate($paymentGateway));
    }

    public function testNativeToggleDoesNotDeferWithoutAnInstalledFinalReporter(): void
    {
        $paymentGateway = $this->paymentGateway('woo-mercado-pago-custom');
        $this->nativeToggleContext(['action' => 'woocommerce_toggle_gateway_enabled', 'gateway_id' => $paymentGateway->id]);
        WP_Mock::userFunction('WC')->never();

        $this->assertFalse($this->gateway->shouldDeferPaymentMethodsUpdate($paymentGateway));
    }

    /** @dataProvider nativeToggleTargetProvider */
    public function testNativeToggleDefersMatchingInstanceWithoutInitializingTheRegistry(bool $useClassAlias): void
    {
        $paymentGateway = $this->paymentGateway('woo-mercado-pago-custom');
        $this->captureNativeToggleListener();
        $this->nativeToggleContext([
            'action' => 'woocommerce_toggle_gateway_enabled',
            'gateway_id' => $useClassAlias ? 'gateway-class-alias' : $paymentGateway->id,
        ]);
        WP_Mock::userFunction('WC')->never();

        $this->assertTrue($this->gateway->shouldDeferPaymentMethodsUpdate($paymentGateway));
    }

    public static function nativeToggleTargetProvider(): array
    {
        return ['gateway ID' => [false], 'WooCommerce class alias' => [true]];
    }

    /** @dataProvider ignoredNativeToggleContextProvider */
    public function testUnrelatedOrMalformedNativeContextsNeitherDeferNorEmit(array $post, bool $ajax, bool $nativeAction): void
    {
        $paymentGateway = $this->paymentGateway('woo-mercado-pago-custom');
        $listener = $this->captureNativeToggleListener();
        $this->nativeToggleContext($post, $ajax, $nativeAction);
        WP_Mock::userFunction('WC')->never();
        $this->funnelMock->shouldNotReceive('updateStepPaymentMethods');

        $this->assertFalse($this->gateway->shouldDeferPaymentMethodsUpdate($paymentGateway));
        $listener();
    }

    public static function ignoredNativeToggleContextProvider(): array
    {
        $valid = ['action' => 'woocommerce_toggle_gateway_enabled', 'gateway_id' => 'woo-mercado-pago-custom'];
        return [
            'ordinary settings request' => [$valid, false, false],
            'different AJAX handler' => [$valid, true, false],
            'not AJAX despite active hook' => [$valid, false, true],
            'missing action' => [['gateway_id' => 'woo-mercado-pago-custom'], true, true],
            'array action' => [['action' => ['woocommerce_toggle_gateway_enabled'], 'gateway_id' => 'woo-mercado-pago-custom'], true, true],
            'numeric action' => [['action' => 1, 'gateway_id' => 'woo-mercado-pago-custom'], true, true],
            'wrong action' => [['action' => 'mp_update_option_credentials', 'gateway_id' => 'woo-mercado-pago-custom'], true, true],
            'missing gateway' => [['action' => 'woocommerce_toggle_gateway_enabled'], true, true],
            'array gateway' => [['action' => 'woocommerce_toggle_gateway_enabled', 'gateway_id' => ['woo-mercado-pago-custom']], true, true],
            'numeric gateway' => [['action' => 'woocommerce_toggle_gateway_enabled', 'gateway_id' => 1], true, true],
            'boolean gateway' => [['action' => 'woocommerce_toggle_gateway_enabled', 'gateway_id' => false], true, true],
        ];
    }

    public function testNativeToggleForAnotherGatewayDoesNotDeferCustomValidation(): void
    {
        $paymentGateway = $this->paymentGateway('woo-mercado-pago-custom');
        $this->captureNativeToggleListener();
        $this->nativeToggleContext(['action' => 'woocommerce_toggle_gateway_enabled', 'gateway_id' => 'woo-mercado-pago-pix']);
        WP_Mock::userFunction('WC')->never();

        $this->assertFalse($this->gateway->shouldDeferPaymentMethodsUpdate($paymentGateway));
    }

    /** @dataProvider unmatchedNativeTargetProvider */
    public function testNativeListenerIgnoresUnregisteredAndThirdPartyTargets(string $target, string $registry): void
    {
        $listener = $this->captureNativeToggleListener();
        $this->nativeToggleContext(['action' => 'woocommerce_toggle_gateway_enabled', 'gateway_id' => $target]);
        $gateways = [];
        if ($registry === 'third-party') {
            $gateways = [(object) ['id' => $target]];
        } elseif ($registry === 'other-mercadopago') {
            $gateways = [$this->paymentGateway('woo-mercado-pago-pix')];
        }
        $this->registeredGateways($gateways);
        $this->optionsMock->shouldNotReceive('get');
        $this->funnelMock->shouldNotReceive('updateStepPaymentMethods');

        $listener();

        $this->assertIsCallable($listener);
    }

    public static function unmatchedNativeTargetProvider(): array
    {
        return [
            'unknown target' => ['unknown-gateway', 'empty'],
            'empty string target' => ['', 'empty'],
            'third party gateway' => ['stripe', 'third-party'],
            'unregistered MP object with same ID' => ['woo-mercado-pago-custom', 'third-party'],
            'different registered MP gateway' => ['woo-mercado-pago-custom', 'other-mercadopago'],
        ];
    }

    /** @dataProvider persistedCustomSettingsProvider */
    public function testNativeCustomSnapshotUsesPersistedSubscriptionFlagInsteadOfObjectFields($persisted, bool $expected): void
    {
        $paymentGateway = $this->paymentGateway('woo-mercado-pago-custom');
        // Deliberately oppose the persisted state: validation mutates the object before the option write.
        $paymentGateway->settings = ['subscriptions_enabled' => $expected ? 'no' : 'yes'];
        $paymentGateway->shouldReceive('get_option_key')->once()->andReturn('woocommerce_woo-mercado-pago-custom_settings');
        $this->optionsMock->shouldReceive('get')->once()->with('woocommerce_woo-mercado-pago-custom_settings', [])->andReturn($persisted);
        $listener = $this->captureNativeToggleListener();
        $this->nativeToggleContext(['action' => 'woocommerce_toggle_gateway_enabled', 'gateway_id' => $paymentGateway->id]);
        $this->registeredGateways([$paymentGateway]);
        $reported = [];
        $this->funnelMock->shouldReceive('updateStepPaymentMethods')->once()->with($expected)->andReturnUsing(static function ($flag) use (&$reported): void {
            $reported[] = $flag;
        });

        $listener();

        $this->assertSame([$expected], $reported);
    }

    public static function persistedCustomSettingsProvider(): array
    {
        return [
            'enabled subscriptions' => [['subscriptions_enabled' => 'yes'], true],
            'disabled subscriptions' => [['subscriptions_enabled' => 'no'], false],
            'missing subscriptions flag' => [[], false],
            'boolean flag is not yes' => [['subscriptions_enabled' => true], false],
            'non-array persisted settings' => [false, false],
        ];
    }

    /** @dataProvider nativeToggleTargetProvider */
    public function testNativeListenerReportsRegisteredPixWithoutOverwritingSubscriptionState(bool $useClassAlias): void
    {
        $paymentGateway = $this->paymentGateway('woo-mercado-pago-pix');
        $listener = $this->captureNativeToggleListener();
        $this->nativeToggleContext([
            'action' => 'woocommerce_toggle_gateway_enabled',
            'gateway_id' => $useClassAlias ? 'gateway-class-alias' : $paymentGateway->id,
        ]);
        $this->registeredGateways([$paymentGateway, $paymentGateway]);
        $this->optionsMock->shouldNotReceive('get');
        $reported = [];
        $this->funnelMock->shouldReceive('updateStepPaymentMethods')->once()->with(null)->andReturnUsing(static function ($flag) use (&$reported): void {
            $reported[] = $flag;
        });

        $listener();

        $this->assertSame([null], $reported, 'even a duplicate registry entry must emit only one final snapshot');
    }

    /** @dataProvider individualSaveProvider */
    public function testIndividualSaveReportsOnlyAfterPersistingSanitizedFields(string $id, ?bool $expected): void
    {
        $paymentGateway = $this->paymentGateway($id);
        $paymentGateway->settings = ['enabled' => 'no', 'subscriptions_enabled' => 'yes'];
        $key = 'woocommerce_' . $id . '_settings';
        $field = ['type' => 'mp_toggle_switch'];
        $post = ['enabled' => 'yes'];
        $paymentGateway->shouldReceive('init_settings')->once();
        $paymentGateway->shouldReceive('get_post_data')->once()->andReturn($post);
        $paymentGateway->shouldReceive('get_form_fields')->once()->andReturn(['enabled' => $field]);
        $paymentGateway->shouldReceive('get_field_type')->once()->with(['type' => 'checkbox'])->andReturn('checkbox');
        $paymentGateway->shouldReceive('get_field_value')->once()->with('enabled', ['type' => 'checkbox'], $post)->andReturn('yes');
        $paymentGateway->shouldReceive('get_option_key')->andReturn($key);
        $persisted = ['enabled' => 'no', 'subscriptions_enabled' => 'yes'];
        $sanitized = ['enabled' => 'yes', 'subscriptions_enabled' => 'no'];
        $timeline = [];
        WP_Mock::onFilter('woocommerce_settings_api_sanitized_fields_' . $id)->with(['enabled' => 'yes', 'subscriptions_enabled' => 'yes'])->reply($sanitized);
        $this->optionsMock->shouldReceive('set')->once()->with($key, $sanitized)->andReturnUsing(static function ($option, $fields) use (&$persisted, &$timeline): bool {
            $persisted = $fields;
            $timeline[] = 'persisted';
            return true;
        });
        if ($expected !== null) {
            $this->optionsMock->shouldReceive('get')->once()->with($key, [])->andReturnUsing(static function () use (&$persisted) {
                return $persisted;
            });
        }
        $this->funnelMock->shouldReceive('updateStepPaymentMethods')->once()->with($expected)->andReturnUsing(function () use (&$timeline, &$persisted, $sanitized): void {
            $this->assertSame($sanitized, $persisted);
            $timeline[] = 'reported';
        });
        WP_Mock::expectActionAdded('woocommerce_update_options_payment_gateways_' . $id, Mockery::type('callable'));

        $this->gateway->registerUpdateOptions($paymentGateway);
        ($GLOBALS['__captured_actions']['woocommerce_update_options_payment_gateways_' . $id][0]['callback'])();

        $this->assertSame(['persisted', 'reported'], $timeline);
        $this->assertSame('yes', $paymentGateway->settings['subscriptions_enabled'], 'the producer must read the sanitized persisted value, not the old object field');
    }

    public static function individualSaveProvider(): array
    {
        return [
            'Pix keeps subscription metadata absent' => ['woo-mercado-pago-pix', null],
            'Custom preserves final sanitized false' => ['woo-mercado-pago-custom', false],
        ];
    }

    public function testGeneralPaymentsSaveRetainsItsExistingSnapshotWithoutSubscriptionArgument(): void
    {
        $this->urlMock->shouldReceive('getCurrentSection')->once()->andReturn('');
        $this->funnelMock->shouldReceive('updateStepPaymentMethods')->once()->withNoArgs();
        WP_Mock::expectActionAdded('woocommerce_settings_save_checkout', Mockery::type('callable'));

        $this->gateway->registerSaveCheckoutSettings();
        $callback = $GLOBALS['__captured_actions']['woocommerce_settings_save_checkout'][0]['callback'];
        $callback();

        $this->assertIsCallable($callback);
    }

    public function testIndividualSectionDoesNotRegisterTheGeneralPaymentsSaveReporter(): void
    {
        $this->urlMock->shouldReceive('getCurrentSection')->once()->andReturn('woo-mercado-pago-custom');

        $this->gateway->registerSaveCheckoutSettings();

        $this->assertArrayNotHasKey('woocommerce_settings_save_checkout', $GLOBALS['__captured_actions']);
    }

    /** @return Mockery\MockInterface|AbstractGateway */
    private function paymentGateway(string $id)
    {
        $gateway = Mockery::mock($id === 'woo-mercado-pago-custom' ? CustomGateway::class : AbstractGateway::class)->makePartial();
        $gateway->id = $id;
        return $gateway;
    }

    private function nativeToggleContext(array $post, bool $ajax = true, bool $nativeAction = true): void
    {
        $_POST = $post;
        WP_Mock::userFunction('doing_action')->andReturnUsing(static function (string $tag) use ($nativeAction): bool {
            return $tag === 'wp_ajax_woocommerce_toggle_gateway_enabled' && $nativeAction;
        });
        WP_Mock::userFunction('wp_doing_ajax')->andReturn($ajax);
        WP_Mock::userFunction('wp_unslash')->andReturnArg(0);
        WP_Mock::userFunction('sanitize_text_field')->andReturnArg(0);
        WP_Mock::userFunction('sanitize_title')->andReturn('gateway-class-alias');
    }

    private function registeredGateways(array $gateways): void
    {
        $manager = Mockery::mock();
        $manager->shouldReceive('payment_gateways')->once()->andReturn($gateways);
        $woocommerce = Mockery::mock('WooCommerce');
        $woocommerce->shouldReceive('payment_gateways')->once()->andReturn($manager);
        WP_Mock::userFunction('WC')->once()->andReturn($woocommerce);
    }

    private function captureNativeToggleListener(bool $repeatRegistration = false): callable
    {
        $GLOBALS['__test_capture_script_actions'] = true;
        $GLOBALS['__test_captured_script_actions'] = [];
        WP_Mock::expectActionAdded('woocommerce_update_options', Mockery::type('callable'), 10, 0);
        $this->gateway->registerNativeTogglePaymentMethodsSync();
        if ($repeatRegistration) {
            $this->gateway->registerNativeTogglePaymentMethodsSync();
        }
        $this->assertCount(1, $GLOBALS['__test_captured_script_actions']);
        return $GLOBALS['__test_captured_script_actions'][0]['callback'];
    }
}
