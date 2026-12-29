<?php

namespace MercadoPago\Woocommerce;

if (!function_exists('MercadoPago\\Woocommerce\\add_action')) {
    function add_action(string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        // Capture the callable handed to WordPress, while retaining WP_Mock's hook checks.
        if (!empty($GLOBALS['__test_capture_refund_retry']) && $tag === 'mp_reconcile_payment_refund') {
            $GLOBALS['__test_refund_retry_registrations'][] = [
                'callback' => $callback,
                'priority' => $priority,
                'accepted_args' => $acceptedArgs,
            ];
        }
        \WP_Mock::onActionAdded($tag)->react($callback, $priority, $acceptedArgs);
        return true;
    }
}

namespace MercadoPago\Woocommerce\Tests;

use MercadoPago\Woocommerce\Admin\OnboardingNoticeMetrics;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Funnel\Funnel;
use MercadoPago\Woocommerce\Helpers;
use MercadoPago\Woocommerce\Helpers\CurrentUser;
use MercadoPago\Woocommerce\Helpers\Nonce;
use MercadoPago\Woocommerce\Helpers\Notices;
use MercadoPago\Woocommerce\Hooks;
use MercadoPago\Woocommerce\Hooks\Endpoints;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\PixStatusRetry;
use MercadoPago\Woocommerce\SmartPix\Adapters\WooCommerce\SmartPixRepaymentGuard;
use MercadoPago\Woocommerce\Tests\Mocks\MercadoPagoMock;
use MercadoPago\Woocommerce\WoocommerceMercadoPago;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WoocommerceMercadoPagoTest extends TestCase
{
    protected function setUp(): void
    {
        WP_Mock::setUp();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__test_capture_refund_retry'], $GLOBALS['__test_refund_retry_registrations']);
        Mockery::close();
        WP_Mock::tearDown();
    }

    public function testInitRegistersAndExecutesRefundRetryWithAllFourArguments(): void
    {
        // Only the construction container is replaced; init() and setProperties() stay real.
        $dependencies = Mockery::mock('overload:MercadoPago\\Woocommerce\\Dependencies', PluginInitDependenciesFixture::class);
        $fixture = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        $fixture->logs->file = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $fixture->pixStatusRetry = Mockery::mock(PixStatusRetry::class);
        $fixture->smartPixOperations = Mockery::mock(\MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderOperations::class);
        $fixture->subscriptionsCredentialsValidator = Mockery::mock(\MercadoPago\Woocommerce\Helpers\SubscriptionsCredentialsValidator::class);
        $fixture->subscriptionsHook = Mockery::mock(\MercadoPago\Woocommerce\Hooks\Subscriptions::class);
        $fixture->funnel = Mockery::mock(Funnel::class);
        $fixture->storeTranslations->orderStatus = [];
        $fixture->storeTranslations->commonMessages = [];
        $fixture->orderMetadata = new OrderMetadata(new OrderMeta(), $fixture->logs);
        $fixture->orderStatus = new OrderStatus(
            $fixture->storeTranslations,
            $fixture->orderMetadata,
            $fixture->sellerConfig,
            $fixture->helpers->requester,
            $fixture->logs
        );
        foreach (array_keys(get_class_vars(PluginInitDependenciesFixture::class)) as $property) {
            $fixtureProperty = $property === 'countryHelper' ? 'country' : $property;
            $dependencies->$property = $fixture->$fixtureProperty;
        }

        $plugin = $this->newPluginWithoutConstructor();
        WP_Mock::userFunction('wp_parse_url')->andReturnUsing('parse_url');
        WP_Mock::userFunction('is_admin')->twice()->andReturn(false);
        $fixture->pixStatusRetry->shouldReceive('register')->once();
        $fixture->hooks->order->shouldReceive('setFastPaymentsPostPayment')->once()
            ->with(Mockery::type(\MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::class));
        WP_Mock::expectActionAdded('woocommerce_create_refund', [WP_Mock\Functions::type(\MercadoPago\Woocommerce\SuperToken\TransactionRefundContext::class), 'capture'], 10, 2);
        WP_Mock::expectActionAdded(\MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::RECONCILIATION_HOOK,
            [WP_Mock\Functions::type(\MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::class), 'reconcile'], 10, 3);
        $fixture->helpers->links->shouldReceive('getLinks')->once()->andReturn([
            'admin_settings_page' => '/settings',
            'admin_gateways_list' => '/gateways',
            'docs_integration_introduction' => 'https://docs.test/integration',
        ]);
        $fixture->hooks->admin->shouldReceive('registerPluginActionLinks')->once()
            ->with('woocommerce-mercadopago/woocommerce-mercadopago.php', Mockery::type('array'));
        if (!extension_loaded('gd')) {
            $fixture->helpers->notices->shouldReceive('adminNoticeWarning')->once()
                ->with($fixture->adminTranslations->notices['missing_gd_extensions'], false);
        }
        $fixture->country->shouldReceive('isLanguageSupportedByPlugin')->once()->andReturn(true);
        $fixture->country->shouldReceive('getGatewayOrder')->once()->andReturn([]);
        $fixture->hooks->scripts->scriptHealthMonitor = Mockery::mock(\MercadoPago\Woocommerce\HealthMonitor\ScriptHealthMonitor::class);
        $fixture->hooks->scripts->scriptHealthMonitor->shouldReceive('register')->once();
        $fixture->helpers->actions->shouldReceive('registerActionWhenGatewayIsNotCalled')->once()->with(
            $fixture->hooks->product,
            'registerBeforeAddToCartForm',
            'MercadoPago\\Woocommerce\\Gateways\\CreditsGateway',
            'renderCreditsBanner'
        );
        $fixture->hooks->plugin->shouldReceive('registerEnableCreditsAction')->once()
            ->with([$fixture->helpers->creditsEnabled, 'enableCreditsAction']);
        $fixture->hooks->plugin->shouldReceive('executeCreditsAction')->once();
        $fixture->hooks->plugin->shouldReceive('executePluginLoadedAction')->once();
        $fixture->helpers->notices->shouldReceive('registerOnboardingNotice')->once()->andReturn(true);
        $fixture->hooks->plugin->shouldReceive('registerActivatePlugin')->once()->with([$plugin, 'activatePlugin']);
        $fixture->hooks->gateway->shouldReceive('registerSaveCheckoutSettings')->once();
        $fixture->hooks->gateway->shouldReceive('registerNativeTogglePaymentMethodsSync')->once();
        $fixture->storeConfig->shouldReceive('getExecuteActivate')->once()->andReturn(false);
        $fixture->storeConfig->shouldReceive('getExecuteAfterPluginUpdate')->once()->andReturn(false);

        WP_Mock::expectActionAdded('mp_reconcile_payment_refund', [$fixture->orderStatus, 'retryPaymentRefundReconciliation'], 10, 4);
        WP_Mock::expectActionAdded('mp_smart_pix_reconcile_order', WP_Mock\Functions::type(\Closure::class), 10, 2);
        WP_Mock::expectActionAdded('woocommerce_blocks_payment_method_type_registration', WP_Mock\Functions::type(\Closure::class));
        WP_Mock::expectActionAdded('template_redirect', WP_Mock\Functions::type(\Closure::class), 1);
        WP_Mock::expectFilterAdded(
            'woocommerce_create_order',
            [Helpers\CheckoutProRecovery::class, 'beforeClassicOrderCreation'],
            100,
            2
        );
        WP_Mock::expectActionAdded('woocommerce_resume_order', [Helpers\CheckoutProRecovery::class, 'guardClassicOrderResume']);
        WP_Mock::expectFilterAdded('woocommerce_my_account_my_orders_actions', WP_Mock\Functions::type(\Closure::class), 50, 2);
        foreach ([
            'woocommerce_valid_order_statuses_for_payment' => 'filterValidStatusesForPayment',
            'woocommerce_order_needs_payment' => 'filterNeedsPayment',
            'woocommerce_get_checkout_payment_url' => 'filterCheckoutPaymentUrl',
        ] as $hook => $method) {
            WP_Mock::expectFilterAdded($hook, [WP_Mock\Functions::type(SmartPixRepaymentGuard::class), $method], 20, 2);
        }
        WP_Mock::expectActionAdded(
            'woocommerce_before_checkout_process',
            [WP_Mock\Functions::type(SmartPixRepaymentGuard::class), 'releaseRejectedOrderFromSession'],
            20,
            0
        );
        WP_Mock::expectActionAdded(
            'woocommerce_resume_order',
            [WP_Mock\Functions::type(SmartPixRepaymentGuard::class), 'stopProcessingOrderResume'],
            20,
            1
        );
        $GLOBALS['__test_capture_refund_retry'] = true;
        $GLOBALS['__test_refund_retry_registrations'] = [];

        $plugin->init();

        $this->assertCount(1, $GLOBALS['__test_refund_retry_registrations']);
        $registration = $GLOBALS['__test_refund_retry_registrations'][0];
        $this->assertSame($fixture->orderStatus, $plugin->orderStatus);
        $this->assertSame([$plugin->orderStatus, 'retryPaymentRefundReconciliation'], $registration['callback']);
        $this->assertSame(10, $registration['priority']);
        $this->assertSame(4, $registration['accepted_args']);

        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('read_meta_data')->once()->with(true);
        $order->shouldReceive('get_meta')->once()->with('_Mercado_Pago_Payment_IDs', true)->andReturn('12345');
        $order->shouldReceive('get_meta')->once()->with('is_production_mode', true)->andReturn('');
        $order->shouldReceive('get_meta')->with('_mp_payment_contract', false)->andReturn([]);
        $order->shouldReceive('get_meta')->with(OrderMetadata::PREFERENCE_IDS, false)->andReturn([]);
        $order->shouldReceive('get_meta')->with('_Mercado_Pago_Payment_IDs', false)->andReturn(['12345']);
        $order->shouldReceive('get_meta')->with('PAYMENT_ID: DATE', true)->andReturn('');
        $order->shouldReceive('get_meta')->with('_mp_attempt_payment_' . hash('sha256', '12345'))->andReturn('');
        $order->shouldReceive('get_id')->once()->andReturn(41);
        $order->shouldNotReceive('save', 'update_meta_data', 'add_meta_data', 'update_status', 'payment_complete');
        WP_Mock::userFunction('wc_get_order')->once()->with(41)->andReturn($order);
        $fixture->sellerConfig->shouldReceive('getCredentialsAccessToken')->once()->andReturn('test-token');
        $fixture->helpers->requester->shouldReceive('get')->once()
            ->with('/v1/payments/12345', ['Authorization: Bearer test-token'])
            ->andThrow(new \RuntimeException('Provider unavailable'));
        $fixture->logs->file->shouldReceive('error')->once()
            ->with('Refund reconciliation deferred: ' . \MercadoPago\Woocommerce\Exceptions\PaymentEvidenceUnavailableException::class, OrderStatus::class);
        $nextArgs = [41, '12345', '00102', 4];
        WP_Mock::userFunction('wp_next_scheduled')->once()
            ->withArgs(static function ($hook, array $args) use ($nextArgs): bool {
                return $hook === 'mp_reconcile_payment_refund' && $args === $nextArgs;
            })->andReturn(false);
        $scheduledAt = null;
        WP_Mock::userFunction('wp_schedule_single_event')->once()
            ->withArgs(static function ($timestamp, $hook, array $args) use ($nextArgs): bool {
                return is_int($timestamp) && $hook === 'mp_reconcile_payment_refund' && $args === $nextArgs;
            })
            ->andReturnUsing(static function (int $timestamp) use (&$scheduledAt): bool {
                $scheduledAt = $timestamp;
                return true;
            });

        $before = time();
        ($registration['callback'])(41, '12345', '00102', 3);
        $after = time();

        $this->assertNotNull($scheduledAt);
        $this->assertGreaterThanOrEqual($before + 480, $scheduledAt);
        $this->assertLessThanOrEqual($after + 480, $scheduledAt);
        WP_Mock::assertHooksAdded();
    }

    /**
     * Builds the plugin instance without the heavy constructor (defineConstants + registerHooks),
     * so runMigrations() can be exercised in isolation.
     */
    private function newPluginWithoutConstructor(): WoocommerceMercadoPago
    {
        return (new ReflectionClass(WoocommerceMercadoPago::class))->newInstanceWithoutConstructor();
    }

    private function pluginVersion(): string
    {
        return (string) (new ReflectionClass(WoocommerceMercadoPago::class))->getConstant('PLUGIN_VERSION');
    }

    public function testInstructionEntryPointRegistersTheNoticeOnlyOnceAfterSuccess(): void
    {
        $plugin = $this->newPluginWithoutConstructor();
        $plugin->sellerConfig = Mockery::mock(Seller::class);
        $plugin->sellerConfig->shouldNotReceive('getCredentialsPublicKeyProd');
        $plugin->helpers = Mockery::mock(Helpers::class);
        $plugin->helpers->notices = Mockery::mock(Notices::class);
        $plugin->helpers->notices->shouldReceive('registerOnboardingNotice')->once()->andReturn(true);

        $this->assertNull($plugin->verifyCredentialsForInstructionNotice());
        $this->assertNull($plugin->verifyCredentialsForInstructionNotice());
    }

    public function testInstructionEntryPointCanRegisterAfterSellerDependenciesBecomeAvailable(): void
    {
        $plugin = $this->newPluginWithoutConstructor();
        $this->assertNull($plugin->verifyCredentialsForInstructionNotice());

        $plugin->sellerConfig = Mockery::mock(Seller::class);
        $plugin->helpers = Mockery::mock(Helpers::class);
        $plugin->helpers->notices = Mockery::mock(Notices::class);
        $plugin->helpers->notices->shouldReceive('registerOnboardingNotice')->once()->andReturn(true);

        $this->assertNull($plugin->verifyCredentialsForInstructionNotice());
        $this->assertNull($plugin->verifyCredentialsForInstructionNotice());
    }

    public function testInstructionEntryPointRetriesAfterARejectedRegistration(): void
    {
        $plugin = $this->newPluginWithoutConstructor();
        $plugin->sellerConfig = Mockery::mock(Seller::class);
        $plugin->helpers = Mockery::mock(Helpers::class);
        $plugin->helpers->notices = Mockery::mock(Notices::class);
        $plugin->helpers->notices->shouldReceive('registerOnboardingNotice')->twice()->andReturn(false, true);

        $this->assertNull($plugin->verifyCredentialsForInstructionNotice());
        $this->assertNull($plugin->verifyCredentialsForInstructionNotice());
        $this->assertNull($plugin->verifyCredentialsForInstructionNotice());
    }

    public function testFrontendDoesNotConstructTheAdminMetricsSubsystem(): void
    {
        WP_Mock::userFunction('is_admin')->once()->andReturn(false);

        $this->assertNull($this->newPluginWithoutConstructor()->registerOnboardingNoticeMetrics());
    }

    public function testAdminMetricsBootstrapRegistersOneAuthenticatedHandler(): void
    {
        WP_Mock::userFunction('is_admin')->andReturn(true);
        $plugin = $this->newPluginWithoutConstructor();
        $plugin->helpers = Mockery::mock(Helpers::class);
        $plugin->helpers->nonce = Mockery::mock(Nonce::class);
        $plugin->helpers->currentUser = Mockery::mock(CurrentUser::class);
        $plugin->hooks = Mockery::mock(Hooks::class);
        $plugin->hooks->endpoints = Mockery::mock(Endpoints::class);
        $callback = null;
        $plugin->hooks->endpoints->shouldReceive('registerAjaxEndpoint')
            ->once()
            ->with('mp_native_onboarding_notice_metric', Mockery::type('array'))
            ->andReturnUsing(static function (string $action, array $handler) use (&$callback): void {
                $callback = $handler;
            });

        $plugin->registerOnboardingNoticeMetrics();
        $plugin->registerOnboardingNoticeMetrics();

        $this->assertInstanceOf(OnboardingNoticeMetrics::class, $callback[0]);
        $this->assertSame('handleMetric', $callback[1]);
    }

    private function mockInstalledVersion(string $installedVersion): void
    {
        WP_Mock::userFunction('get_option', [
            'args'   => ['_mp_installed_version', '0.0.0'],
            'return' => $installedVersion,
        ]);
    }

    /**
     * Stores below 8.8.0 (including the 8.7.x line that still carried the stale ticket cache)
     * must have _all_payment_methods_ticket cleared so the consumer_credits fix (PSW-4081) takes effect.
     *
     * @dataProvider preReleaseVersionsProvider
     */
    public function testRunMigrationsClearsStaleTicketCacheForPreReleaseStores(string $installedVersion): void
    {
        $this->mockInstalledVersion($installedVersion);

        $deleted = false;
        WP_Mock::userFunction('delete_option', [
            'args'   => ['_all_payment_methods_ticket'],
            'return' => function () use (&$deleted) {
                $deleted = true;
                return true;
            },
        ]);
        WP_Mock::userFunction('update_option', ['return' => true]);

        $this->newPluginWithoutConstructor()->runMigrations();

        $this->assertTrue($deleted, "Stale ticket cache should be cleared when upgrading from $installedVersion");
    }

    public function preReleaseVersionsProvider(): array
    {
        return [
            'fresh install (default)'          => ['0.0.0'],
            'old major'                        => ['8.6.0'],
            'just before the fix'              => ['8.7.22'],
            'exactly 8.7.23 (regression case)' => ['8.7.23'],
            'late 8.7.x'                       => ['8.7.99'],
        ];
    }

    /**
     * A store already on the current version short-circuits: no cache clearing, no version write.
     */
    public function testRunMigrationsIsNoOpWhenAlreadyOnCurrentVersion(): void
    {
        $this->mockInstalledVersion($this->pluginVersion());

        $deleted = false;
        $updated = false;
        WP_Mock::userFunction('delete_option', [
            'return' => function () use (&$deleted) {
                $deleted = true;
                return true;
            },
        ]);
        WP_Mock::userFunction('update_option', [
            'return' => function () use (&$updated) {
                $updated = true;
                return true;
            },
        ]);

        $this->newPluginWithoutConstructor()->runMigrations();

        $this->assertFalse($deleted, 'Cache must not be cleared when already on the current version');
        $this->assertFalse($updated, 'Version must not be re-written when already on the current version');
    }

    /**
     * A store already above the release version still records the version but must not
     * re-clear the cache (the fix is already applied there).
     */
    public function testRunMigrationsDoesNotClearCacheForStoresAboveRelease(): void
    {
        $this->mockInstalledVersion('9.0.0');

        $deleted = false;
        $updated = false;
        WP_Mock::userFunction('delete_option', [
            'return' => function () use (&$deleted) {
                $deleted = true;
                return true;
            },
        ]);
        WP_Mock::userFunction('update_option', [
            'args'   => ['_mp_installed_version', $this->pluginVersion()],
            'return' => function () use (&$updated) {
                $updated = true;
                return true;
            },
        ]);

        $this->newPluginWithoutConstructor()->runMigrations();

        $this->assertFalse($deleted, 'Cache must not be cleared for stores already above the release version');
        $this->assertTrue($updated, 'Installed version should still be recorded');
    }

    /**
     * @dataProvider localeCatalogProvider
     */
    public function testLoadPluginTextDomainUsesCountrySpecificOrGenericCatalog(string $wordpressLocale, string $catalogLocale): void
    {
        if (!defined('MP_PLUGIN_FILE')) {
            define('MP_PLUGIN_FILE', '/tmp/woocommerce-mercadopago.php');
        }

        WP_Mock::userFunction('get_plugin_data', [
            'return' => [
                'TextDomain' => 'woocommerce-mercadopago',
                'DomainPath' => 'i18n/languages',
            ],
        ]);
        WP_Mock::userFunction('unload_textdomain', [
            'args' => ['woocommerce-mercadopago'],
        ]);
        WP_Mock::userFunction('get_locale', ['return' => $wordpressLocale]);
        WP_Mock::onFilter('plugin_locale')
            ->with($wordpressLocale, 'woocommerce-mercadopago')
            ->reply($wordpressLocale);
        $loaded = false;
        WP_Mock::userFunction('load_textdomain', [
            'args' => [
                'woocommerce-mercadopago',
                dirname(\MP_PLUGIN_FILE) . "/i18n/languages/woocommerce-mercadopago-$catalogLocale.mo",
            ],
            'return' => function () use (&$loaded) {
                $loaded = true;
                return true;
            },
        ]);

        $this->newPluginWithoutConstructor()->loadPluginTextDomain();

        $this->assertTrue($loaded);
    }

    public function localeCatalogProvider(): array
    {
        return [
            'Chile uses the Chilean catalog'    => ['es_CL', 'es_CL'],
            'Mexico uses the Mexican catalog'   => ['es_MX', 'es_MX'],
            'Argentina uses the Argentine catalog' => ['es_AR', 'es_AR'],
            'Spain uses the neutral default catalog' => ['es_ES', 'es'],
            'Colombia uses the Colombian catalog' => ['es_CO', 'es_CO'],
            'Peru uses the Peruvian catalog'    => ['es_PE', 'es_PE'],
            'Uruguay uses the Uruguayan catalog' => ['es_UY', 'es_UY'],
            'Other Spanish regions keep the neutral default catalog' => ['es_EC', 'es'],
        ];
    }

    /**
     * Builds the plugin with only the collaborators activatePlugin() touches. Both are
     * public properties, so no reflection is needed beyond skipping the constructor.
     *
     * @param MockInterface|Funnel $funnel
     * @param MockInterface|Store $store
     */
    private function newPluginWiredTo($funnel, $store): WoocommerceMercadoPago
    {
        $plugin = $this->newPluginWithoutConstructor();
        $plugin->funnel = $funnel;
        $plugin->storeConfig = $store;

        return $plugin;
    }

    /**
     * The seller contact step reaches production through exactly one line — the callback
     * activatePlugin() hands to create(). Every other test drives updateStepSellerContact()
     * directly, so dropping or reordering that callback keeps the whole suite green while
     * the feature silently stops running.
     */
    public function testGivenFunnelNotCreatedWhenPluginActivatesThenContactStepRunsRightAfterTheFlagIsCleared(): void
    {
        $calls = [];

        $funnel = Mockery::mock(Funnel::class);
        $funnel->shouldReceive('created')->once()->andReturn(false);
        $funnel->shouldReceive('updateStepActivate')->never();
        $funnel->shouldReceive('create')->once()->andReturnUsing(
            function (\Closure $after) use (&$calls) {
                $calls[] = 'create';
                $after();
            }
        );
        $funnel->shouldReceive('updateStepSellerContact')->once()->andReturnUsing(
            function () use (&$calls) {
                $calls[] = 'seller-contact';
            }
        );

        $store = Mockery::mock(Store::class);
        $store->shouldReceive('setExecuteActivate')->once()->with(false)->andReturnUsing(
            function () use (&$calls) {
                $calls[] = 'activation-flag-off';
            }
        );

        $this->newPluginWiredTo($funnel, $store)->activatePlugin();

        // Order matters: the flag has to be cleared before the second HTTP call, so a failure
        // there cannot leave the activation armed and fire the whole funnel again.
        $this->assertSame(['create', 'activation-flag-off', 'seller-contact'], $calls);
    }

    public function testGivenFunnelAlreadyCreatedWhenPluginActivatesThenNeitherCreateNorContactRuns(): void
    {
        $flagCleared = false;

        $funnel = Mockery::mock(Funnel::class);
        $funnel->shouldReceive('created')->once()->andReturn(true);
        $funnel->shouldReceive('sellerContactPending')->once()->andReturn(false);
        $funnel->shouldReceive('create')->never();
        $funnel->shouldReceive('updateStepSellerContact')->never();
        $funnel->shouldReceive('updateStepActivate')->once()->andReturnUsing(
            function (\Closure $after) {
                $after();
            }
        );

        $store = Mockery::mock(Store::class);
        $store->shouldReceive('setExecuteActivate')->once()->with(false)->andReturnUsing(
            function () use (&$flagCleared) {
                $flagCleared = true;
            }
        );

        $this->newPluginWiredTo($funnel, $store)->activatePlugin();

        $this->assertTrue($flagCleared, 'an already created funnel must still disarm the activation flag');
    }

    /**
     * A creation that published its identity but stopped before its callback leaves the
     * activation armed and the first contact owed: the next activation must send it once.
     */
    public function testGivenFunnelCreatedWithPendingContactWhenPluginActivatesThenTheFirstContactRunsAfterTheFlagIsCleared(): void
    {
        $calls = [];

        $funnel = Mockery::mock(Funnel::class);
        $funnel->shouldReceive('created')->once()->andReturn(true);
        $funnel->shouldReceive('create')->never();
        $funnel->shouldReceive('updateStepActivate')->once()->andReturnUsing(
            function (\Closure $after) use (&$calls) {
                $calls[] = 'activate';
                $after();
            }
        );
        $funnel->shouldReceive('sellerContactPending')->once()->andReturn(true);
        $funnel->shouldReceive('updateStepSellerContact')->once()->andReturnUsing(
            function () use (&$calls) {
                $calls[] = 'seller-contact';
            }
        );

        $store = Mockery::mock(Store::class);
        $store->shouldReceive('setExecuteActivate')->once()->with(false)->andReturnUsing(
            function () use (&$calls) {
                $calls[] = 'activation-flag-off';
            }
        );

        $this->newPluginWiredTo($funnel, $store)->activatePlugin();

        $this->assertSame(['activate', 'activation-flag-off', 'seller-contact'], $calls);
    }
}

/** Public composition slots copied by Mockery's instance overload into new Dependencies(). */
class PluginInitDependenciesFixture
{
    public $woocommerce;
    public $storeConfig;
    public $sellerConfig;
    public $metadataConfig;
    public $orderBilling;
    public $orderShipping;
    public $orderMetadata;
    public $smartPixOperations;
    public $smartPixNativeEffects;
    public $orderStatus;
    public $pixStatusRetry;
    public $helpers;
    public $hooks;
    public $logs;
    public $subscriptionsHelper;
    public $automaticPaymentsClient;
    public $coreApi;
    public $settings;
    public $adminTranslations;
    public $storeTranslations;
    public $countryHelper;
    public $funnel;
    public $subscriptionsCredentialsValidator;
    public $subscriptionsHook;
    public $superTokenPaymentProcessor;
}
