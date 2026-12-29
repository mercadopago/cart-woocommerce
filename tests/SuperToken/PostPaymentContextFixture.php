<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\SuperToken\TransactionPostPaymentContext;
use MercadoPago\Woocommerce\Tests\Mocks\MercadoPagoMock;
use MercadoPago\Woocommerce\Tests\Order\Support\TransactionMetadataStore;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WP_Mock;

/** Real correlation, metadata and repository; only WordPress/WooCommerce/config boundaries are doubled. */
abstract class PostPaymentContextFixture extends TestCase
{
    use MockeryPHPUnitIntegration;

    protected $plugin;
    protected TransactionMetadataStore $store;
    protected TransactionAttemptRepository $attempts;
    protected TransactionPostPaymentContext $context;
    protected WC_Order $order;
    protected string $credential = 'synthetic-credential-1234';
    protected string $nativeCurrency = 'BRL';
    protected string $nativeTotal = '27.00';
    protected array $lookups = [];
    protected $candidate;

    protected function setUp(): void
    {
        WP_Mock::setUp();
        WP_Mock::userFunction('wp_is_mobile')->andReturn(false);
        WP_Mock::userFunction('home_url')->andReturn('https://store.example.test');
        WP_Mock::userFunction('wc_get_order')->andReturnUsing(function ($id) {
            $this->lookups[] = $id;
            return $this->candidate;
        });
        $this->store = new TransactionMetadataStore();
        $this->order = $this->orderCopy();
        $this->candidate = $this->order;
        $this->plugin = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        $this->plugin->sellerConfig = Mockery::mock(Seller::class);
        $this->plugin->sellerConfig->shouldReceive('getCredentialsAccessToken')->andReturnUsing(function () { return $this->credential; });
        $this->plugin->sellerConfig->shouldReceive('getSiteId')->andReturn('MLB');
        $this->plugin->storeConfig->shouldReceive('getStoreId')->andReturn('STORE');
        $this->plugin->storeConfig->shouldReceive('getIntegratorId')->andReturn('synthetic-integrator');
        $this->plugin->storeTranslations->orderStatus = [];
        $this->plugin->storeTranslations->commonMessages = [];
        $this->plugin->orderMetadata = new OrderMetadata(new OrderMeta(), $this->plugin->logs);
        $this->plugin->orderStatus = new OrderStatus($this->plugin->storeTranslations, $this->plugin->orderMetadata,
            $this->plugin->sellerConfig, $this->plugin->helpers->requester, $this->plugin->logs);
        $this->attempts = new TransactionAttemptRepository(function () { return $this->orderCopy(); });
        $this->context = new TransactionPostPaymentContext($this->plugin, $this->attempts);
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
    }

    protected function orderCopy(): WC_Order
    {
        $order = $this->store->order();
        $order->shouldReceive('get_payment_method')->andReturn(CustomGateway::ID);
        $order->shouldReceive('get_currency')->andReturnUsing(function () { return $this->nativeCurrency; });
        $order->shouldReceive('get_total')->andReturnUsing(function () { return $this->nativeTotal; });
        $order->shouldNotReceive('payment_complete', 'update_status', 'add_order_note');
        return $order;
    }

    protected function recoverySnapshot(): array
    {
        return TransactionFixtures::response() + ['currency' => 'BRL', 'product_id' => MP_PRODUCT_ID_DESKTOP,
            'metadata' => ['checkout_type' => 'super_token'], 'store' => ['id' => 'STORE', 'url' => 'https://store.example.test']];
    }

    protected function assertNoAssociationOrNativeEffect(array $rows = [], int $saves = 0): void
    {
        $this->assertSame($rows, $this->store->rows);
        $this->assertSame($saves, $this->store->saves);
    }
}
