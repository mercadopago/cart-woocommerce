<?php

namespace MercadoPago\Woocommerce\Helpers;

if (!function_exists(__NAMESPACE__ . '\\add_action')) {
    function add_action($tag, $callback, $priority = 10, $acceptedArgs = 1)
    {
        if (!empty($GLOBALS['__test_capture_generic_notice']) && $tag === 'admin_notices') {
            $GLOBALS['__test_generic_notice_callback'] = $callback;
        }
        if (isset($GLOBALS['__test_capture_notice_callbacks']) && $tag === 'admin_notices') {
            $GLOBALS['__test_capture_notice_callbacks'][] = $callback;
        }
        return \add_action($tag, $callback, $priority, $acceptedArgs);
    }
}

namespace MercadoPago\Woocommerce\Tests\Helpers;

use Closure;
use WP_Mock;
use Mockery;
use Mockery\LegacyMockInterface;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;
use MercadoPago\Woocommerce\Helpers\Notices;
use MercadoPago\Woocommerce\Translations\AdminTranslations;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Helpers\CurrentUser;
use MercadoPago\Woocommerce\Helpers\Links;
use MercadoPago\Woocommerce\Helpers\Nonce;
use MercadoPago\Woocommerce\Helpers\Paths;
use MercadoPago\Woocommerce\Helpers\Strings;
use MercadoPago\Woocommerce\Helpers\Url;
use MercadoPago\Woocommerce\Hooks\Endpoints;
use MercadoPago\Woocommerce\Hooks\Options;
use MercadoPago\Woocommerce\Hooks\Scripts;
use MercadoPago\Woocommerce\Gateways\BasicGateway;
use MercadoPago\Woocommerce\Gateways\PixGateway;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Libraries\Logs\Transports\File;
use MercadoPago\Woocommerce\Libraries\Logs\Transports\Remote;

class NoticesTest extends TestCase
{
    private Notices $notices;
    /** @var LegacyMockInterface|MockInterface */
    private $isAdmin;
    /** @var LegacyMockInterface|MockInterface */
    private $isNetworkAdmin;
    /** @var LegacyMockInterface|MockInterface */
    private $isUserAdmin;
    /** @var LegacyMockInterface|MockInterface */
    private $addAction;
    /** @var LegacyMockInterface|MockInterface */
    private $scripts;
    /** @var LegacyMockInterface|MockInterface */
    private $adminTranslations;
    /** @var LegacyMockInterface|MockInterface */
    private $url;
    /** @var LegacyMockInterface|MockInterface */
    private $links;
    /** @var LegacyMockInterface|MockInterface */
    private $currentUser;
    /** @var LegacyMockInterface|MockInterface */
    private $store;
    /** @var LegacyMockInterface|MockInterface */
    private $nonce;
    /** @var LegacyMockInterface|MockInterface */
    private $endpoints;
    /** @var LegacyMockInterface|MockInterface */
    private $seller;
    private $noticeLog;

    public function setUp(): void
    {
        WP_Mock::setUp();

        $this->isAdmin = WP_Mock::userFunction('is_admin')->andReturn(false);
        $this->isNetworkAdmin = WP_Mock::userFunction('is_network_admin')->andReturn(false);
        $this->isUserAdmin = WP_Mock::userFunction('is_user_admin')->andReturn(false);
        $this->addAction = WP_Mock::userFunction('add_action');
        $this->scripts = Mockery::mock(Scripts::class);
        $this->adminTranslations = Mockery::mock(AdminTranslations::class);
        $this->url = Mockery::mock(Url::class);
        $this->links = Mockery::mock(Links::class);
        $this->links->shouldReceive('getLinks')->andReturn([
            'admin_settings_page' => 'https://shop.example.test/wp-admin/admin.php?page=mercadopago-settings',
            'wordpress_review_link' => 'https://wordpress.org/support/plugin/woocommerce-mercadopago/reviews/#new-post',
            'mercadopago_pix_config' => 'https://www.mercadopago.com.br/stop/pix',
        ]);
        $this->currentUser = Mockery::mock(CurrentUser::class);
        $this->store = Mockery::mock(Store::class);
        $this->nonce = Mockery::mock(Nonce::class);
        $this->endpoints = Mockery::mock(Endpoints::class);
        $this->endpoints->shouldReceive('registerAjaxEndpoint');
        $this->seller = Mockery::mock(Seller::class);

        WP_Mock::expectActionAdded('woocommerce_order_status_processing', [new \WP_Mock\Matcher\AnyInstance(Notices::class), 'checkOrderCompleted']);

        $this->notices = new Notices(
            $this->scripts,
            $this->adminTranslations,
            $this->url,
            $this->links,
            $this->currentUser,
            $this->store,
            $this->nonce,
            $this->endpoints,
            $this->seller
        );
    }

    public function tearDown(): void
    {
        WP_Mock::tearDown();
        Mockery::close();
    }

    private function useScreen(string $path, string $page = '', ?string $adminScript = null): void
    {
        $this->url->shouldReceive('getCurrentAdminScript')->andReturn($adminScript ?? $path . '.php');
        $this->url->shouldReceive('validateUrl')->andReturnUsing(static function (string $expected) use ($path): bool {
            return $expected === $path;
        });
        $this->url->shouldReceive('validatePage')->andReturnUsing(static function (string $expected) use ($page): bool {
            return $expected === $page;
        });
    }

    /** @dataProvider legacyOnlyAdminContexts */
    public function testNetworkAndUserAdminRetainLegacyClassificationWithoutNativeAssetsOrMarkup(bool $networkAdmin, bool $userAdmin, string $publicKey, string $accessToken): void
    {
        $this->isAdmin->andReturn(true);
        $this->isNetworkAdmin->andReturn($networkAdmin);
        $this->isUserAdmin->andReturn($userAdmin);
        $this->useScreen('plugins');
        $this->currentUser->shouldReceive('currentUserCan')->with('manage_woocommerce')->andReturn(true);
        $this->seller->shouldReceive('getCredentialsPublicKeyProd')->andReturn($publicKey);
        $this->seller->shouldReceive('getCredentialsAccessTokenProd')->andReturn($accessToken);
        $this->scripts->shouldNotReceive('registerNativeNoticesAdminScript');
        $this->nonce->shouldNotReceive('generateNonce');

        $this->assertFalse($this->notices->shouldShowNativeOnboardingNotice());
        $this->assertFalse($this->notices->registerOnboardingNotice());
        $this->notices->renderNoticesRegion();

        $this->assertSame('plugins', Notices::getNoticeScreen($this->url));
    }

    public function legacyOnlyAdminContexts(): array
    {
        return [
            'network without credentials' => [true, false, '', ''],
            'network with partial credentials' => [true, false, 'synthetic-public-key', ''],
            'network with complete credentials' => [true, false, 'synthetic-public-key', 'synthetic-access-token'],
            'user admin without credentials' => [false, true, '', ''],
            'user admin with partial credentials' => [false, true, 'synthetic-public-key', ''],
            'user admin with complete credentials' => [false, true, 'synthetic-public-key', 'synthetic-access-token'],
        ];
    }

    public function testShouldShowNoticesForSettingsSectionReturnTrue()
    {
        $this->isAdmin->andReturn(true);
        $this->url->shouldReceive('validatePage')->andReturn(true);
        $this->assertTrue($this->notices->shouldShowNoticesForSettingsSection());
    }

    public function testAdminNoticeError()
    {
        WP_Mock::expectActionAdded('admin_notices', Closure::class);

        $this->assertNull($this->notices->adminNoticeError(random()->word()));
    }

    public function testGenericNoticeCallbackRendersItsCapturedMessageAndType(): void
    {
        WP_Mock::expectActionAdded('admin_notices', Closure::class);
        $this->url->shouldReceive('getImageAsset')->once()->with('minilogo')->andReturn('https://shop.example.test/logo.svg');
        WP_Mock::userFunction('esc_attr')->andReturnUsing('htmlspecialchars');
        WP_Mock::userFunction('esc_url')->once()->with('https://shop.example.test/logo.svg')->andReturn('https://shop.example.test/logo.svg');
        WP_Mock::userFunction('wp_kses_post')->once()->with('Regression notice message')->andReturn('Rendered safe message');

        $GLOBALS['__test_capture_generic_notice'] = true;
        try {
            $this->notices->adminNoticeError('Regression notice message');
            $callback = $GLOBALS['__test_generic_notice_callback'];
        } finally {
            unset($GLOBALS['__test_capture_generic_notice'], $GLOBALS['__test_generic_notice_callback']);
        }
        ob_start();
        try {
            $callback();
            $markup = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $this->assertStringContainsString('notice-error', $markup);
        $this->assertStringContainsString('Rendered safe message', $markup);
        $this->assertStringContainsString('https://shop.example.test/logo.svg', $markup);
    }

    /** @dataProvider noticeScreens */
    public function testMapsOnlySupportedAdminNoticeScreens(string $path, string $page, string $screen): void
    {
        $this->useScreen($path, $page);

        $this->assertSame($screen, Notices::getNoticeScreen($this->url));
    }

    public function noticeScreens(): array
    {
        return [
            'dashboard'   => ['index', '', 'dashboard'],
            'plugins'     => ['plugins', '', 'plugins'],
            'wc home'     => ['admin', 'wc-admin', 'wc_home'],
            'wc settings' => ['admin', 'wc-settings', 'wc_settings'],
            'mp settings' => ['admin', 'mercadopago-settings', 'mp_settings'],
            'other admin' => ['edit', '', ''],
        ];
    }

    /** @dataProvider strictNativeScreens */
    public function testNativeNoticeUsesExactAdminScriptsAndPages(string $script, string $page, string $expected): void
    {
        $this->useScreen('admin', $page, $script);

        $this->assertSame($expected, Notices::getNativeNoticeScreen($this->url));
    }

    public function strictNativeScreens(): array
    {
        return [
            'dashboard script' => ['index.php', '', 'dashboard'],
            'plugins script' => ['plugins.php', '', 'plugins'],
            'wc home page' => ['admin.php', 'wc-admin', 'wc_home'],
            'wc settings page' => ['admin.php', 'wc-settings', 'wc_settings'],
            'mp settings page' => ['admin.php', 'mercadopago-settings', 'mp_settings'],
            'different page' => ['admin.php', 'wc-settings-extra', ''],
            'allowed page on unrelated script' => ['edit.php', 'wc-settings', ''],
            'ajax script' => ['admin-ajax.php', 'mercadopago-settings', ''],
        ];
    }

    /** @dataProvider unrelatedAdminQueryMatches */
    public function testLegacyRemoteUrlMatchesDoNotEnableNativeNotice(string $uri, string $remoteScreen): void
    {
        $previousServer = $_SERVER;
        $previousGet = $_GET;
        $hadPageNow = array_key_exists('pagenow', $GLOBALS);
        $previousPageNow = $GLOBALS['pagenow'] ?? null;
        $_SERVER['REQUEST_URI'] = $uri;
        $_GET = [];
        $GLOBALS['pagenow'] = 'edit.php';
        WP_Mock::userFunction('wp_unslash')->andReturnUsing(static function ($value) {
            return $value;
        });
        WP_Mock::userFunction('sanitize_text_field')->andReturnUsing(static function ($value) {
            return $value;
        });

        try {
            $url = new Url(new Strings());
            $this->assertSame($remoteScreen, Notices::getNoticeScreen($url));
            $this->assertSame('', Notices::getNativeNoticeScreen($url));
        } finally {
            $_SERVER = $previousServer;
            $_GET = $previousGet;
            if ($hadPageNow) {
                $GLOBALS['pagenow'] = $previousPageNow;
            } else {
                unset($GLOBALS['pagenow']);
            }
        }
    }

    public function unrelatedAdminQueryMatches(): array
    {
        return [
            'index in search query' => ['/wp-admin/edit.php?s=index', 'dashboard'],
            'plugins in search query' => ['/wp-admin/edit.php?s=plugins', 'plugins'],
        ];
    }

    /** @dataProvider productionCredentials */
    public function testNativeEligibilityUsesOnlyProductionCredentials(string $publicKey, string $accessToken, bool $eligible): void
    {
        $this->isAdmin->andReturn(true);
        $this->useScreen('index');
        $this->currentUser->shouldReceive('currentUserCan')->with('manage_woocommerce')->andReturn(true);
        $this->seller->shouldReceive('getCredentialsPublicKeyProd')->andReturn($publicKey);
        $this->seller->shouldReceive('getCredentialsAccessTokenProd')->andReturn($accessToken);
        $this->seller->shouldNotReceive('getCredentialsPublicKey');
        $this->seller->shouldNotReceive('getCredentialsAccessToken');
        $this->seller->shouldNotReceive('getCredentialsPublicKeyTest');
        $this->seller->shouldNotReceive('getCredentialsAccessTokenTest');
        $this->seller->shouldNotReceive('getSiteId');

        $this->assertSame($eligible, $this->notices->shouldShowNativeOnboardingNotice());
    }

    public function productionCredentials(): array
    {
        return [
            'none'           => ['', '', true],
            'only pk'        => ['synthetic-production-pk', '', true],
            'only token'     => ['', 'synthetic-production-token', true],
            'complete pair'  => ['synthetic-production-pk', 'synthetic-production-token', false],
        ];
    }

    public function testNativeNoticeIsNotEligibleWithoutCapability(): void
    {
        $this->isAdmin->andReturn(true);
        $this->useScreen('index');
        $this->currentUser->shouldReceive('currentUserCan')->with('manage_woocommerce')->andReturn(false);
        $this->seller->shouldNotReceive('getCredentialsPublicKeyProd');
        $this->seller->shouldNotReceive('getCredentialsAccessTokenProd');

        $this->assertFalse($this->notices->shouldShowNativeOnboardingNotice());
    }

    public function testNativeNoticeIsNotEligibleOutsideSupportedScreens(): void
    {
        $this->isAdmin->andReturn(true);
        $this->useScreen('edit');
        $this->currentUser->shouldNotReceive('currentUserCan');

        $this->assertFalse($this->notices->shouldShowNativeOnboardingNotice());
    }

    public function testFrontendNeitherDisplaysNorRegistersTheNoticeRegion(): void
    {
        $this->scripts->shouldNotReceive('registerNativeNoticesAdminScript');
        $this->currentUser->shouldNotReceive('currentUserCan');
        WP_Mock::userFunction('wc_get_template')->never();

        $this->assertFalse($this->notices->shouldShowNativeOnboardingNotice());
        $this->assertFalse($this->notices->registerOnboardingNotice());
        $this->notices->renderNoticesRegion();
    }

    public function testRegionRegistrationSucceedsEvenWhenNativeIsNotEligible(): void
    {
        $this->isAdmin->andReturn(true);
        $this->useScreen('index');
        $this->currentUser->shouldReceive('currentUserCan')->with('manage_woocommerce')->andReturn(false);
        $this->nonce->shouldNotReceive('generateNonce');
        $this->scripts->shouldReceive('registerNativeNoticesAdminScript')->once()->with([
            'enabled' => false,
            'ajax_url' => '',
            'nonce' => '',
            'screen' => 'dashboard',
        ]);
        WP_Mock::expectActionAdded('admin_notices', [$this->notices, 'renderNoticesRegion'], 10, 0);

        $this->assertTrue($this->notices->registerOnboardingNotice());
    }

    public function testUnsupportedAdminScreenDoesNotRegisterOrRenderARegion(): void
    {
        $this->isAdmin->andReturn(true);
        $this->useScreen('edit');
        $this->scripts->shouldNotReceive('registerNativeNoticesAdminScript');
        $this->currentUser->shouldNotReceive('currentUserCan');
        WP_Mock::userFunction('wc_get_template')->never();

        $this->assertFalse($this->notices->registerOnboardingNotice());
        $this->notices->renderNoticesRegion();

        $this->addToAssertionCount(1);
    }

    public function testLegacyRemoteOnlyScreenKeepsRegionWithoutEnablingNativeMetrics(): void
    {
        $this->isAdmin->andReturn(true);
        $this->useScreen('index', '', 'edit.php');
        $this->currentUser->shouldNotReceive('currentUserCan');
        $this->nonce->shouldNotReceive('generateNonce');
        $this->scripts->shouldReceive('registerNativeNoticesAdminScript')->once()->with([
            'enabled' => false,
            'ajax_url' => '',
            'nonce' => '',
            'screen' => 'dashboard',
        ]);
        WP_Mock::expectActionAdded('admin_notices', [$this->notices, 'renderNoticesRegion'], 10, 0);

        $this->assertTrue($this->notices->registerOnboardingNotice());
    }

    public function testEligibleNoticeRegistrationPassesOnlyPublicBootstrapParams(): void
    {
        $this->isAdmin->andReturn(true);
        $this->useScreen('admin', 'mercadopago-settings');
        $this->currentUser->shouldReceive('currentUserCan')->with('manage_woocommerce')->andReturn(true);
        $this->seller->shouldReceive('getCredentialsPublicKeyProd')->andReturn('');
        $this->nonce->shouldReceive('generateNonce')->once()->with('mp_native_onboarding_notice_metrics')->andReturn('synthetic-metrics-nonce');
        WP_Mock::userFunction('admin_url')->once()->with('admin-ajax.php')->andReturn('https://shop.example.test/wp-admin/admin-ajax.php');
        $this->scripts->shouldReceive('registerNativeNoticesAdminScript')->once()->with([
            'enabled' => true,
            'ajax_url' => 'https://shop.example.test/wp-admin/admin-ajax.php',
            'nonce' => 'synthetic-metrics-nonce',
            'screen' => 'mp_settings',
        ]);
        WP_Mock::expectActionAdded('admin_notices', [$this->notices, 'renderNoticesRegion'], 10, 0);

        $this->assertTrue($this->notices->registerOnboardingNotice());
    }

    /** @dataProvider dashboardAliases */
    public function testDashboardAliasesRegisterAndRenderTheNativeNoticeWithTheRealUrlHelper(string $uri): void
    {
        if (!defined('MP_PLUGIN_FILE')) {
            define('MP_PLUGIN_FILE', dirname(__DIR__, 2) . '/woocommerce-mercadopago.php');
        }
        $previousServer = $_SERVER;
        $previousGet = $_GET;
        $hadPageNow = array_key_exists('pagenow', $GLOBALS);
        $previousPageNow = $GLOBALS['pagenow'] ?? null;
        $_SERVER['REQUEST_URI'] = $uri;
        $_GET = [];
        $GLOBALS['pagenow'] = 'index.php';
        WP_Mock::userFunction('wp_unslash')->andReturnUsing(static function ($value) {
            return $value;
        });
        WP_Mock::userFunction('sanitize_text_field')->andReturnUsing(static function ($value) {
            return $value;
        });
        WP_Mock::userFunction('wp_get_environment_type')->andReturn('production');
        WP_Mock::userFunction('plugins_url')->andReturn('https://shop.example.test/plugin/assets/images/icons/icon-mp.png');

        try {
            $url = new Url(new Strings());
            $notices = new Notices(
                $this->scripts,
                $this->adminTranslations,
                $url,
                $this->links,
                $this->currentUser,
                $this->store,
                $this->nonce,
                $this->endpoints,
                $this->seller
            );
            $this->isAdmin->andReturn(true);
            $this->currentUser->shouldReceive('currentUserCan')->with('manage_woocommerce')->andReturn(true);
            $this->seller->shouldReceive('getCredentialsPublicKeyProd')->andReturn('');
            $this->nonce->shouldReceive('generateNonce')->once()->with('mp_native_onboarding_notice_metrics')->andReturn('synthetic-metrics-nonce');
            WP_Mock::userFunction('admin_url')->once()->with('admin-ajax.php')->andReturn('https://shop.example.test/wp-admin/admin-ajax.php');
            $bootstrap = null;
            $this->scripts->shouldReceive('registerNativeNoticesAdminScript')->once()->andReturnUsing(static function (array $params) use (&$bootstrap): void {
                $bootstrap = $params;
            });
            WP_Mock::expectActionAdded('admin_notices', [$notices, 'renderNoticesRegion'], 10, 0);
            $this->adminTranslations->notices = [
                'native_onboarding_title' => 'Complete your Mercado Pago setup',
                'native_onboarding_message' => 'Link your account to start receiving payments in your store.',
                'native_onboarding_button' => 'Link my account',
            ];
            $arguments = null;
            WP_Mock::userFunction('wc_get_template')->once()->with('/admin/notices/notices-region.php', Mockery::type('array'), '', Paths::templatesPath())->andReturnUsing(static function (string $template, array $args) use (&$arguments): void {
                $arguments = $args;
            });

            $this->assertTrue($notices->registerOnboardingNotice());
            $notices->renderNoticesRegion();

            $this->assertSame([
                'enabled' => true,
                'ajax_url' => 'https://shop.example.test/wp-admin/admin-ajax.php',
                'nonce' => 'synthetic-metrics-nonce',
                'screen' => 'dashboard',
            ], $bootstrap);
            $this->assertTrue($arguments['showNativeNotice']);
            $this->assertSame('Link my account', $arguments['buttonText']);
            $this->assertSame('https://shop.example.test/wp-admin/admin.php?page=mercadopago-settings', $arguments['buttonLink']);
            $this->assertSame($uri === '/wp-admin/' ? '' : 'dashboard', Notices::getNoticeScreen($url));
        } finally {
            $_SERVER = $previousServer;
            $_GET = $previousGet;
            if ($hadPageNow) {
                $GLOBALS['pagenow'] = $previousPageNow;
            } else {
                unset($GLOBALS['pagenow']);
            }
        }
    }

    public function dashboardAliases(): array
    {
        return [
            'dashboard directory' => ['/wp-admin/'],
            'dashboard script' => ['/wp-admin/index.php'],
        ];
    }

    /** @dataProvider nativeRenderingStates */
    public function testRegionRenderPassesEligibilityAndLocalPresentationToTheRealTemplateBoundary(bool $canManage, string $publicKey, string $accessToken, bool $showNative): void
    {
        if (!defined('MP_PLUGIN_FILE')) {
            define('MP_PLUGIN_FILE', dirname(__DIR__, 2) . '/woocommerce-mercadopago.php');
        }
        $this->isAdmin->andReturn(true);
        $this->useScreen('index');
        $this->currentUser->shouldReceive('currentUserCan')->with('manage_woocommerce')->andReturn($canManage);
        $this->seller->shouldReceive('getCredentialsPublicKeyProd')->andReturn($publicKey);
        $this->seller->shouldReceive('getCredentialsAccessTokenProd')->andReturn($accessToken);
        $this->adminTranslations->notices = [
            'native_onboarding_title' => 'Complete your Mercado Pago setup',
            'native_onboarding_message' => 'Link your account to start receiving payments in your store.',
            'native_onboarding_button' => 'Link my account',
        ];
        $this->url->shouldReceive('getImageAsset')->with('icons/icon-mp')->andReturn('https://shop.example.test/plugin/assets/images/icons/icon-mp.png');
        $arguments = null;
        WP_Mock::userFunction('wc_get_template')->once()->with('/admin/notices/notices-region.php', Mockery::type('array'), '', Paths::templatesPath())->andReturnUsing(static function (string $template, array $args) use (&$arguments): void {
            $arguments = $args;
        });

        $this->notices->renderNoticesRegion();

        $this->assertSame([
            'showNativeNotice' => $showNative,
            'title' => 'Complete your Mercado Pago setup',
            'message' => 'Link your account to start receiving payments in your store.',
            'buttonText' => 'Link my account',
            'buttonLink' => 'https://shop.example.test/wp-admin/admin.php?page=mercadopago-settings',
            'thumbnail' => 'https://shop.example.test/plugin/assets/images/icons/icon-mp.png',
        ], $arguments);
    }

    public function nativeRenderingStates(): array
    {
        return [
            'native visible' => [true, '', '', true],
            'production complete retains remote slot' => [true, 'synthetic-production-pk', 'synthetic-production-token', false],
            'no capability retains remote slot' => [false, '', '', false],
        ];
    }

    private function noticesWithRealStore(array &$options): Notices
    {
        WP_Mock::userFunction('get_option')->andReturnUsing(static function (string $key, $default = false) use (&$options) {
            return $options[$key] ?? $default;
        });
        $this->store = new Store(new Options());
        $this->noticeLog = Mockery::mock(File::class);
        $logs = new Logs($this->noticeLog, Mockery::mock(Remote::class));

        return new Notices(
            $this->scripts,
            $this->adminTranslations,
            $this->url,
            $this->links,
            new CurrentUser($logs, $this->store),
            $this->store,
            new Nonce($logs, $this->store),
            $this->endpoints,
            $this->seller
        );
    }

    private function captureNoticeCallbacks(callable $register): array
    {
        $GLOBALS['__test_capture_notice_callbacks'] = [];
        try {
            $register();
            return $GLOBALS['__test_capture_notice_callbacks'];
        } finally {
            unset($GLOBALS['__test_capture_notice_callbacks']);
        }
    }

    private function renderNoticeCallback(callable $callback): string
    {
        ob_start();
        try {
            $callback();
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function testStoreNoticePreservesCustomDataAndOwnsItsSource(): void
    {
        $received = [];
        WP_Mock::userFunction('wc_add_notice')->once()->with(
            '<strong>Payment pending</strong>',
            'notice',
            ['retry' => false, 'mp-source' => 'plugin', 'order_id' => 37]
        )->andReturnUsing(static function ($message, $type, $data) use (&$received): void {
            $received = [$message, $type, $data];
        });

        $this->notices->storeNotice('<strong>Payment pending</strong>', 'notice', [
            'retry' => false,
            'mp-source' => 'caller',
            'order_id' => 37,
        ]);

        $this->assertSame([
            '<strong>Payment pending</strong>',
            'notice',
            ['retry' => false, 'mp-source' => 'plugin', 'order_id' => 37],
        ], $received);
    }

    /** @dataProvider storeStatusNotices */
    public function testStoreStatusNoticesRetainTheirMessageAndSeverity(string $method, array $arguments, string $expected, string $type): void
    {
        WP_Mock::userFunction('wc_add_notice')->once()->with($expected, $type, ['mp-source' => 'plugin']);

        $this->notices->{$method}(...$arguments);

        $this->addToAssertionCount(1);
    }

    public function storeStatusNotices(): array
    {
        return [
            'default success' => ['storeNotice', ['Payment accepted'], 'Payment accepted', 'success'],
            'approved' => ['storeApprovedStatusNotice', ['Payment approved'], 'Payment approved', 'notice'],
            'pending' => ['storePendingStatusNotice', ['Awaiting payment', 'https://shop.example.test/pay?order=37', 'pix', 'Pay now'], "
            <p>Awaiting payment</p>
            <a id='mp_pending_payment_button' class='button' href='https://shop.example.test/pay?order=37' data-mp-checkout-type='woo-mercado-pago-pix'>
                Pay now
            </a>
        ", 'notice'],
            'rejected' => ['storeRejectedStatusNotice', ['Payment refused', 'Try another method', 'https://shop.example.test/retry?order=37', 'custom', 'Try again'], "
            <p>Payment refused</p>
            <span>Try another method</span>
            <a id='mp_failed_payment_button' class='button' href='https://shop.example.test/retry?order=37' data-mp-checkout-type='woo-mercado-pago-custom'>
                Try again
            </a>
        ", 'error'],
        ];
    }

    /** @dataProvider dismissEndpoints */
    public function testDismissPersistsOnlyAfterNonceAndPermissionValidation(string $method, string $option): void
    {
        $options = [];
        $notices = $this->noticesWithRealStore($options);
        $previousPost = $_POST;
        $_POST = ['nonce' => 'submitted-dismiss-nonce'];
        $trace = [];
        $response = new \Error('WordPress terminated the successful JSON response');
        WP_Mock::userFunction('sanitize_post')->once()->with($_POST)->andReturn($_POST);
        WP_Mock::userFunction('sanitize_text_field')->once()->with('submitted-dismiss-nonce')->andReturn('validated-dismiss-nonce');
        WP_Mock::userFunction('wp_verify_nonce')->once()->with('validated-dismiss-nonce', 'mp_notices_dismiss')->andReturnUsing(static function () use (&$trace): int {
            $trace[] = 'nonce';
            return 1;
        });
        WP_Mock::userFunction('current_user_can')->once()->with('manage_woocommerce')->andReturnUsing(static function () use (&$trace): bool {
            $trace[] = 'permission';
            return true;
        });
        WP_Mock::userFunction('update_option')->once()->with($option, 1)->andReturnUsing(static function ($key, $value) use (&$trace): bool {
            $trace[] = ['persist', $key, $value];
            return true;
        });
        WP_Mock::userFunction('wp_send_json_success')->once()->withNoArgs()->andReturnUsing(static function () use (&$trace, $response): void {
            $trace[] = 'response';
            throw $response;
        });
        WP_Mock::userFunction('wp_send_json_error')->never();
        $this->noticeLog->shouldNotReceive('error');

        try {
            $notices->{$method}();
            $this->fail('Expected WordPress to terminate the JSON response.');
        } catch (\Error $error) {
            $this->assertSame($response, $error);
        } finally {
            $_POST = $previousPost;
        }

        $this->assertSame(['nonce', 'permission', ['persist', $option, 1], 'response'], $trace);
    }

    public function dismissEndpoints(): array
    {
        return [
            'review' => ['reviewNoticeDismiss', '_mp_dismiss_review'],
            'saved cards' => ['savedCardsDismiss', '_mp_dismiss_saved_cards_notice'],
        ];
    }

    /** @dataProvider deniedDismissRequests */
    public function testDismissCannotPersistAfterAnInvalidNonceOrDeniedPermission(string $method, bool $validNonce): void
    {
        $options = [];
        $notices = $this->noticesWithRealStore($options);
        $previousPost = $_POST;
        $_POST = ['nonce' => 'dismiss-nonce'];
        $denial = new \Error('WordPress terminated the forbidden JSON response');
        WP_Mock::userFunction('sanitize_post')->once()->with($_POST)->andReturn($_POST);
        WP_Mock::userFunction('sanitize_text_field')->once()->with('dismiss-nonce')->andReturn('dismiss-nonce');
        WP_Mock::userFunction('wp_verify_nonce')->once()->with('dismiss-nonce', 'mp_notices_dismiss')->andReturn($validNonce ? 1 : false);
        if ($validNonce) {
            WP_Mock::userFunction('current_user_can')->once()->with('manage_woocommerce')->andReturn(false);
            $this->noticeLog->shouldReceive('error')->once()->with('User does not have permissions', CurrentUser::class);
        } else {
            WP_Mock::userFunction('current_user_can')->never();
            $this->noticeLog->shouldReceive('error')->once()->with('Security nonce mp_notices_dismiss check failed. Nonce: dismiss-nonce', Nonce::class);
        }
        WP_Mock::userFunction('wp_send_json_error')->once()->with('Forbidden', 403)->andThrow($denial);
        WP_Mock::userFunction('wp_send_json_success')->never();
        WP_Mock::userFunction('update_option')->never();

        try {
            $notices->{$method}();
            $this->fail('Expected WordPress to terminate the forbidden response.');
        } catch (\Error $error) {
            $this->assertSame($denial, $error);
        } finally {
            $_POST = $previousPost;
        }
    }

    public function deniedDismissRequests(): array
    {
        return [
            'review invalid nonce' => ['reviewNoticeDismiss', false],
            'review denied permission' => ['reviewNoticeDismiss', true],
            'saved cards invalid nonce' => ['savedCardsDismiss', false],
            'saved cards denied permission' => ['savedCardsDismiss', true],
        ];
    }

    /** @dataProvider completedOrderMethods */
    public function testFirstCompletedOrderMustUseAnAvailableMercadoPagoGateway(int $alreadyCompleted, string $paymentMethod, bool $shouldPersist): void
    {
        $options = ['_mp_any_order_completed' => $alreadyCompleted];
        $notices = $this->noticesWithRealStore($options);
        $readIds = [];
        $writes = [];
        $this->store->addAvailablePaymentGateway(BasicGateway::class);
        $this->store->addAvailablePaymentGateway(PixGateway::class);
        if ($alreadyCompleted) {
            WP_Mock::userFunction('wc_get_order')->never();
        } else {
            $order = Mockery::mock('WC_Order');
            $order->shouldReceive('get_payment_method')->once()->withNoArgs()->andReturn($paymentMethod);
            WP_Mock::userFunction('wc_get_order')->once()->with(37)->andReturnUsing(static function ($orderId) use (&$readIds, $order) {
                $readIds[] = $orderId;
                return $order;
            });
        }
        if ($shouldPersist) {
            WP_Mock::userFunction('update_option')->once()->with('_mp_any_order_completed', 1)->andReturnUsing(static function ($key, $value) use (&$writes): bool {
                $writes[] = [$key, $value];
                return true;
            });
        } else {
            WP_Mock::userFunction('update_option')->never();
        }

        $notices->checkOrderCompleted(37);

        $this->assertSame($alreadyCompleted ? [] : [37], $readIds);
        $this->assertSame($shouldPersist ? [['_mp_any_order_completed', 1]] : [], $writes);
    }

    public function completedOrderMethods(): array
    {
        return [
            'first Checkout Pro' => [0, BasicGateway::ID, true],
            'first Pix' => [0, PixGateway::ID, true],
            'other payment provider' => [0, 'bank-transfer', false],
            'already completed' => [1, PixGateway::ID, false],
        ];
    }

    /** @dataProvider genericAdminNoticeTypes */
    public function testGenericAdminCallbacksDeduplicateTheirArgumentsAndRenderTheirDismissState(string $method, string $type): void
    {
        $message = 'Test notice ' . $method;
        $this->url->shouldReceive('getImageAsset')->twice()->with('minilogo')->andReturn('https://shop.example.test/logo.svg');
        WP_Mock::expectActionAdded('admin_notices', Closure::class);
        WP_Mock::userFunction('esc_attr')->andReturnUsing('htmlspecialchars');
        WP_Mock::userFunction('esc_url')->twice()->with('https://shop.example.test/logo.svg')->andReturn('https://shop.example.test/logo.svg');
        WP_Mock::userFunction('wp_kses_post')->twice()->with($message)->andReturn('Safe notice content');

        $callbacks = $this->captureNoticeCallbacks(function () use ($method, $message): void {
            $this->notices->{$method}($message);
            $this->notices->{$method}($message);
            $this->notices->{$method}($message, false);
        });

        $this->assertCount(2, $callbacks);
        $dismissible = $this->renderNoticeCallback($callbacks[0]);
        $persistent = $this->renderNoticeCallback($callbacks[1]);
        $this->assertStringContainsString('notice ' . $type . ' is-dismissible', $dismissible);
        $this->assertStringContainsString('Safe notice content', $dismissible);
        $this->assertStringContainsString('notice ' . $type, $persistent);
        $this->assertStringNotContainsString('is-dismissible', $persistent);
        $this->assertStringContainsString('Safe notice content', $persistent);
    }

    public function genericAdminNoticeTypes(): array
    {
        return [
            'information' => ['adminNoticeInfo', 'notice-info'],
            'success' => ['adminNoticeSuccess', 'notice-success'],
            'warning' => ['adminNoticeWarning', 'notice-warning'],
            'error' => ['adminNoticeError', 'notice-error'],
        ];
    }

    public function testDeduplicationDoesNotSuppressAnotherSeverityForTheSameMessage(): void
    {
        WP_Mock::expectActionAdded('admin_notices', Closure::class);

        $callbacks = $this->captureNoticeCallbacks(function (): void {
            $this->notices->adminNoticeInfo('Shared test message across severities');
            $this->notices->adminNoticeWarning('Shared test message across severities');
        });

        $this->assertCount(2, $callbacks);
    }

    public function testMissingPixNoticeRegistersOnceAndRendersTheRealTemplate(): void
    {
        $this->adminTranslations->notices = ['miss_pix_text' => 'Register a Pix key.', 'miss_pix_link' => 'Configure Pix'];
        $this->url->shouldReceive('getImageAsset')->once()->with('minilogo')->andReturn('https://shop.example.test/logo.svg');
        WP_Mock::expectActionAdded('admin_notices', Closure::class);
        WP_Mock::userFunction('esc_url')->once()->with('https://shop.example.test/logo.svg')->andReturn('https://shop.example.test/logo.svg');
        WP_Mock::userFunction('esc_html')->andReturnUsing('htmlspecialchars');

        $callbacks = $this->captureNoticeCallbacks(function (): void {
            $this->notices->adminNoticeMissPix();
            $this->notices->adminNoticeMissPix();
        });

        $this->assertCount(1, $callbacks);
        $markup = $this->renderNoticeCallback($callbacks[0]);
        $this->assertStringContainsString('Register a Pix key.', $markup);
        $this->assertStringContainsString('Configure Pix', $markup);
        $this->assertStringContainsString('href="https://www.mercadopago.com.br/stop/pix"', $markup);
    }

    /** @dataProvider legacyNoticeEligibility */
    public function testLegacyNoticeCallbacksRespectDismissalCompletedOrderAndCredentials(int $reviewDismissed, int $completed, int $savedCardsDismissed, string $publicKey, string $token, bool $review, bool $savedCards): void
    {
        $options = [
            '_mp_dismiss_review' => $reviewDismissed,
            '_mp_any_order_completed' => $completed,
            '_mp_dismiss_saved_cards_notice' => $savedCardsDismissed,
        ];
        $notices = $this->noticesWithRealStore($options);
        $this->isAdmin->andReturn(true);
        $this->url->shouldReceive('validateSection')->once()->with('mercado-pago')->andReturn(true);
        $this->seller->shouldReceive('getCredentialsPublicKey')->andReturn($publicKey);
        $this->seller->shouldReceive('getCredentialsAccessToken')->andReturn($token);
        $this->adminTranslations->notices = [
            'dismissed_review_title' => 'Review our plugin',
            'dismissed_review_subtitle' => 'Tell us about your experience',
            'dismissed_review_button' => 'Write a review',
            'saved_cards_title' => 'Enable saved cards',
            'saved_cards_subtitle' => 'Pay with a Mercado Pago account',
            'saved_cards_button' => 'Configure saved cards',
        ];
        if ($review || $savedCards) {
            WP_Mock::expectActionAdded('admin_notices', Closure::class);
        }
        $this->url->shouldReceive('getImageAsset')->with('icons/icon-mp-card')->andReturn('https://shop.example.test/card.png');
        WP_Mock::userFunction('wp_kses_post')->andReturnUsing(static function (string $value): string {
            return $value;
        });
        WP_Mock::userFunction('esc_url')->andReturnUsing(static function (string $value): string {
            return $value;
        });

        $callbacks = $this->captureNoticeCallbacks(static function () use ($notices): void {
            $notices->insertDismissibleNotices();
        });
        $this->assertCount((int) $review + (int) $savedCards, $callbacks);
        $markup = '';
        foreach ($callbacks as $callback) {
            $markup .= $this->renderNoticeCallback($callback);
        }
        if ($review) {
            $this->assertStringContainsString('Review our plugin', $markup);
            $this->assertStringContainsString('href="https://wordpress.org/support/plugin/woocommerce-mercadopago/reviews/#new-post"', $markup);
        } else {
            $this->assertStringNotContainsString('mp-rating-message', $markup);
        }
        if ($savedCards) {
            $this->assertStringContainsString('Enable saved cards', $markup);
            $this->assertStringContainsString('https://shop.example.test/card.png', $markup);
            $this->assertStringContainsString('href="https://shop.example.test/wp-admin/admin.php?page=mercadopago-settings"', $markup);
        } else {
            $this->assertStringNotContainsString('saved-cards-notice', $markup);
        }
    }

    public function legacyNoticeEligibility(): array
    {
        return [
            'both eligible' => [0, 1, 0, 'public-key', 'access-token', true, true],
            'review dismissed' => [1, 1, 0, 'public-key', 'access-token', false, true],
            'no completed order' => [0, 0, 0, 'public-key', 'access-token', false, true],
            'saved cards dismissed' => [0, 1, 1, 'public-key', 'access-token', true, false],
            'public key missing' => [0, 1, 0, '', 'access-token', true, false],
            'access token missing' => [0, 1, 0, 'public-key', '', true, false],
            'both dismissed' => [1, 1, 1, 'public-key', 'access-token', false, false],
        ];
    }

    /** @dataProvider adminAssetContexts */
    public function testLegacyNoticeAssetsAreRegisteredOnlyInAdmin(bool $isAdmin): void
    {
        $this->isAdmin->andReturn($isAdmin);
        if ($isAdmin) {
            $this->url->shouldReceive('getCssAsset')->once()->with('public/mp-vars')->andReturn('https://shop.example.test/vars.css');
            $this->url->shouldReceive('getCssAsset')->once()->with('admin/mp-admin-notices')->andReturn('https://shop.example.test/notices.css');
            $this->url->shouldReceive('getJsAsset')->once()->with('admin/mp-admin-notices')->andReturn('https://shop.example.test/notices.js');
            $this->nonce->shouldReceive('generateNonce')->once()->with('mp_notices_dismiss')->andReturn('dismiss-nonce');
            $this->scripts->shouldReceive('registerAdminStyle')->once()->with('mercadopago_vars_css', 'https://shop.example.test/vars.css');
            $this->scripts->shouldReceive('registerAdminStyle')->once()->with('woocommerce-mercadopago-admin-notice-css', 'https://shop.example.test/notices.css');
            $this->scripts->shouldReceive('registerAdminScript')->once()->with('woocommerce_mercadopago_admin_notice_js', 'https://shop.example.test/notices.js', ['nonce' => 'dismiss-nonce']);
        } else {
            $this->scripts->shouldNotReceive('registerAdminStyle');
            $this->scripts->shouldNotReceive('registerAdminScript');
            $this->nonce->shouldNotReceive('generateNonce');
        }

        $this->notices->loadAdminNoticesCss();
        $this->notices->loadAdminNoticesJs();

        $this->addToAssertionCount(1);
    }

    public function adminAssetContexts(): array
    {
        return ['admin' => [true], 'storefront' => [false]];
    }

    /** @dataProvider legacyNoticeContexts */
    public function testLegacyNoticeSelectionStopsAtTheFirstMatchingAdminContext(bool $isAdmin, bool $section, bool $dashboard, bool $plugins, bool $expected): void
    {
        $this->isAdmin->andReturn($isAdmin);
        if (!$isAdmin) {
            $this->url->shouldNotReceive('validateSection');
            $this->url->shouldNotReceive('validateUrl');
        } else {
            $this->url->shouldReceive('validateSection')->once()->with('mercado-pago')->andReturn($section);
            if (!$section) {
                $this->url->shouldReceive('validateUrl')->once()->with('index')->andReturn($dashboard);
                if (!$dashboard) {
                    $this->url->shouldReceive('validateUrl')->once()->with('plugins')->andReturn($plugins);
                }
            }
        }

        $this->assertSame($expected, $this->notices->shouldShowNotices());
    }

    public function legacyNoticeContexts(): array
    {
        return [
            'storefront' => [false, false, false, false, false],
            'Mercado Pago section' => [true, true, false, false, true],
            'dashboard' => [true, false, true, false, true],
            'plugins' => [true, false, false, true, true],
            'unrelated admin screen' => [true, false, false, false, false],
        ];
    }
}
