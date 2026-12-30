<?php

namespace MercadoPago\Woocommerce\Tests\Order\Support;

use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\RefundReconciliationLock;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Order\TransactionEffectOwnership;
use MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor;
use MercadoPago\Woocommerce\Tests\Mocks\MercadoPagoMock;
use MercadoPago\Woocommerce\Tests\SuperToken\TransactionFixtures;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WP_Mock;

abstract class FastPaymentsPostPaymentFixture extends TestCase
{
    use MockeryPHPUnitIntegration;

    protected $plugin;
    protected TransactionMetadataStore $store;
    protected TransactionAttemptRepository $attempts;
    protected OrdersPostPaymentProcessor $processor;
    protected $http;
    protected $lock;
    protected array $metrics = [];
    protected array $requests = [];
    protected array $body;
    protected array $notification;
    protected string $nativeStatus = 'pending';
    protected string $nativeCurrency = 'BRL';
    protected string $nativeTotal = '27.00';
    protected string $nativeMethod = CustomGateway::ID;
    protected string $nativeMethodTitle = 'Synthetic card';
    protected bool $nativePaid = false;
    protected bool $nativeHadPaid = false;
    protected ?bool $failedStatusWriteResult = null;
    protected int $completions = 0;
    protected array $nativeRefunds = [];
    protected array $scheduled = [];
    protected bool $scheduleSucceeds = true;
    protected array $notes = [];
    protected bool $busy = false;
    protected TransactionEffectDatabase $database;
    private $previousDatabase;

    protected function setUp(): void
    {
        require_once __DIR__ . '/TransactionHookRegistry.php';
        TransactionHookRegistry::$actions = [];
        WP_Mock::setUp();
        $this->previousDatabase = $GLOBALS['wpdb'] ?? null;
        WP_Mock::userFunction('wp_is_mobile')->andReturn(false);
        WP_Mock::userFunction('wc_get_order')->andReturnUsing(function ($id) { return $this->order((int) $id); });
        WP_Mock::userFunction('clean_post_cache')->andReturn(null);
        WP_Mock::userFunction('wp_cache_delete')->andReturn(true);
        WP_Mock::userFunction('home_url')->andReturn('https://store.example.test');
        WP_Mock::userFunction('wp_next_scheduled')->andReturn(false);
        WP_Mock::userFunction('wp_schedule_single_event')->andReturnUsing(function (...$args): bool {
            if (!$this->scheduleSucceeds) {
                return false;
            }
            $this->scheduled[] = $args;
            return true;
        });
        WP_Mock::userFunction('current_user_can')->byDefault()->andReturn(true);
        $this->store = new TransactionMetadataStore();
        $this->plugin = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        $this->plugin->orderMetadata = new OrderMetadata(new OrderMeta(), $this->plugin->logs);
        $this->plugin->sellerConfig->shouldReceive('getCredentialsAccessToken', 'getCredentialsAccessTokenProd', 'getCredentialsAccessTokenTest')->andReturn('synthetic-credential-1234');
        $this->plugin->sellerConfig->shouldReceive('getSiteId')->andReturn('MLB');
        $this->plugin->sellerConfig->shouldReceive('getCustIdFromAT')->andReturn('1234');
        $this->plugin->storeConfig->shouldReceive('getStoreId')->andReturn('STORE');
        $this->plugin->storeConfig->shouldReceive('getIntegratorId')->andReturn('synthetic-integrator');
        $this->plugin->storeConfig->shouldReceive('isTestMode')->andReturn(false);
        $this->plugin->storeTranslations->orderStatus = ['payment_approved' => 'Approved', 'rejected' => 'Rejected',
            'cancelled' => 'Cancelled', 'in_process' => 'Processing', 'in_mediation' => 'Disputed', 'charged_back' => 'Charged back'];
        $this->plugin->storeTranslations->commonMessages = [];
        $this->plugin->orderStatus = new OrderStatus($this->plugin->storeTranslations, $this->plugin->orderMetadata,
            $this->plugin->sellerConfig, $this->plugin->helpers->requester, $this->plugin->logs);
        $this->attempts = new TransactionAttemptRepository(function ($id) { return $this->order($id); });
        $this->database = new TransactionEffectDatabase();
        $database = $this->database->create();
        $this->lock = Mockery::mock(RefundReconciliationLock::class);
        $this->lock->shouldReceive('acquire')->andReturnUsing(function () { return $this->busy ? null : ['name' => 'test', 'value' => 'owner']; });
        $this->lock->shouldReceive('release')->andReturn(true);
        $metrics = Mockery::mock(Datadog::class);
        $metrics->shouldReceive('sendEvent')->andReturnUsing(function (...$args): void { $this->metrics[] = $args; });
        $this->http = Mockery::mock(HttpClientInterface::class);
        $this->processor = new OrdersPostPaymentProcessor($this->plugin, $this->http, $this->attempts, $this->lock,
            static function ($scope) use ($database) { return new TransactionEffectOwnership($database, null, 'test_' . hash('sha256', $scope) . '_'); }, $metrics);
        $this->body = TransactionFixtures::response() + ['currency' => 'BRL', 'product_id' => MP_PRODUCT_ID_DESKTOP,
            'metadata' => ['checkout_type' => 'super_token'], 'store' => ['id' => 'STORE', 'url' => 'https://store.example.test']];
        $this->notification = ['notification_id' => 'PPORDTESTA', 'transaction_type' => 'pp_order', 'platform_id' => MP_PLATFORM_ID,
            'external_reference' => 'STORE75', 'payments_details' => [['id' => 'PPPAYTESTA', 'refunds' => []]], 'refunds_notifying' => null];
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->previousDatabase;
        WP_Mock::tearDown();
    }

    protected function order(int $id = 75): WC_Order
    {
        Mockery::mock(WC_Order::class);
        require_once __DIR__ . '/NativeTransactionOrder.php';
        $order = $this->store->order($id, NativeTransactionOrder::class);
        $unsavedStatus = null;
        $order->shouldReceive('get_payment_method')->andReturnUsing(function () { return $this->nativeMethod; });
        $order->shouldReceive('get_payment_method_title')->andReturnUsing(function () { return $this->nativeMethodTitle; });
        $order->shouldReceive('set_status')->andReturnUsing(function ($status): void { $this->nativeStatus = $status; });
        $order->shouldReceive('needs_payment')->andReturnUsing(function () { return in_array($this->nativeStatus, ['pending', 'failed'], true); });
        $order->shouldReceive('get_checkout_order_received_url')->andReturn('https://store.example.test/received');
        $order->shouldReceive('set_payment_method')->andReturnUsing(function ($method): void { $this->nativeMethod = $method; });
        $order->shouldReceive('set_payment_method_title')->andReturnUsing(function ($title): void { $this->nativeMethodTitle = $title; });
        $order->shouldReceive('get_currency')->andReturnUsing(function () { return $this->nativeCurrency; });
        $order->shouldReceive('get_total')->andReturnUsing(function () { return $this->nativeTotal; });
        $order->shouldReceive('get_status')->andReturnUsing(function () use (&$unsavedStatus) { return $unsavedStatus ?? $this->nativeStatus; });
        $order->shouldReceive('has_status')->andReturnUsing(function ($status) { return in_array($this->nativeStatus, (array) $status, true); });
        $order->shouldReceive('is_paid')->andReturnUsing(function () { return $this->nativePaid; });
        $order->shouldReceive('get_date_paid')->andReturnUsing(function () { return $this->nativePaid || $this->nativeHadPaid ? Mockery::mock(\WC_DateTime::class) : null; });
        $order->shouldReceive('needs_processing')->andReturn(true);
        $order->shouldReceive('get_refunds')->andReturnUsing(function () { return $this->nativeRefunds; });
        $order->shouldReceive('add_order_note')->andReturnUsing(function (...$note): int { $this->notes[] = $note; return count($this->notes); });
        $order->shouldReceive('payment_complete')->andReturnUsing(function () use ($order): void {
            $this->completeNativePayment($order);
        });
        $order->shouldReceive('update_status')->andReturnUsing(function ($status) use ($order, &$unsavedStatus): bool {
            if ($this->failedStatusWriteResult !== null) {
                $unsavedStatus = $status;
                return $this->failedStatusWriteResult;
            }
            $this->nativeStatus = $status;
            $this->nativePaid = in_array($status, ['processing', 'completed'], true);
            $order->save();
            return true;
        });
        $order->shouldReceive('apply_changes', 'set_object_read');
        $order->shouldReceive('get_data_store')->andReturnUsing(static function () use ($order, &$unsavedStatus) {
            $store = Mockery::mock();
            $store->shouldReceive('read')->with($order)->andReturnUsing(static function () use (&$unsavedStatus): void {
                $unsavedStatus = null;
            });
            return $store;
        });
        return $order;
    }

    protected function completeNativePayment(WC_Order $order): void
    {
        $this->completions++;
        $this->nativeStatus = 'processing';
        $this->nativePaid = true;
        $this->nativeHadPaid = true;
    }

    protected function bind(string $state = 'processing'): array
    {
        $record = array_replace(TransactionMetadataStore::linked('PPORDTESTA'), ['external_reference' => 'STORE75', 'state' => $state]);
        return $this->attempts->save($this->order(), $record);
    }

    protected function legacyPayment(string $status = 'rejected'): array
    {
        $GLOBALS['wpdb'] = $this->database->create();
        \MercadoPago\Woocommerce\Order\PaymentAttempt::record($this->order(), 'payment', '123', [
            'reference' => 'STORE75',
            'currency' => 'BRL',
            'amount' => 27,
            'collector' => '1234',
            'ratio' => 1,
        ]);

        return [
            'id' => 123,
            'external_reference' => 'STORE75',
            'collector_id' => 1234,
            'status' => $status,
            'status_detail' => $status === 'approved' ? 'accredited' : 'cc_rejected_other_reason',
            'notification_url' => 'https://store.example.test/callback',
            'payment_method_id' => 'master',
            'payment_type_id' => 'credit_card',
            'transaction_amount' => 27,
            'transaction_amount_refunded' => 0,
            'currency_id' => 'BRL',
            'installments' => 1,
            'transaction_details' => ['total_paid_amount' => 27],
        ];
    }

    protected function allowReads(array $references = ['PPORDTESTA']): void
    {
        $paths = [];
        foreach ($references as $reference) {
            $paths[] = '/plugins-platforms/v1/notification/order/' . $reference;
            $paths[] = '/plugins-platforms/v1/orders/' . $reference;
        }
        $this->http->shouldReceive('request')->andReturnUsing(function ($method, $path, $headers, $body = null) use ($paths) {
            $this->requests[] = [$method, $path, $headers, $body];
            $this->assertSame('GET', $method);
            $this->assertSame('Bearer synthetic-credential-1234', $headers['Authorization']);
            $this->assertContains($path, $paths);
            return new HttpResponse(200, ['x-request-id' => 'query-1'], '', strpos($path, '/notification/') !== false ? $this->notification : $this->body);
        });
    }
}
