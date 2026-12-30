<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\SuperToken\TransactionException;
use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Api\Http\TransportException;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Gateways\AbstractGateway;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Helpers\ErrorMessages;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\RefundReconciliationLock;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\SuperToken\Adapters\OrdersTransactionResultAdapter;
use MercadoPago\Woocommerce\SuperToken\OrdersTransactionProcessor;
use MercadoPago\Woocommerce\SuperToken\TransactionCheckoutResultHandler;
use MercadoPago\Woocommerce\SuperToken\TransactionRequestBuilder;
use MercadoPago\Woocommerce\Tests\Mocks\MercadoPagoMock;
use MercadoPago\Woocommerce\Tests\Mocks\ArrayMock;
use MercadoPago\Woocommerce\Tests\Order\Support\TransactionMetadataStore;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class OrdersTransactionProcessorTest extends TestCase
{
    private TransactionMetadataStore $store;
    private OrdersTransactionProcessor $processor;
    private $gateway;
    private $http;
    private RefundReconciliationLock $lock;
    private bool $lockBusy = false;
    private bool $recoverySaveFails = false;
    /** @var (callable(): void)|null Runs once, before the next order read, as a concurrent worker. */
    private $beforeNextRead = null;
    /** Fails the n-th order read after this is set (counted down). */
    private int $failReadAfterLink = 0;
    private string $nativeStatus = 'pending';
    private array $approvalNotices = [];
    private array $metrics = [];
    private array $loggedDiagnostics = [];
    private array $originalPost;
    private ?string $originalUserAgent;
    private array $session = [];
    private int $uuidSequence = 0;
    private string $siteId = 'MLB';

    protected function setUp(): void
    {
        WP_Mock::setUp();
        $this->originalPost = $_POST;
        $this->originalUserAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        unset($_SERVER['HTTP_USER_AGENT']);
        $_POST = [];
        WP_Mock::userFunction('wp_generate_uuid4')->andReturnUsing(function () { return sprintf('00000000-0000-4000-8000-%012d', ++$this->uuidSequence); });
        WP_Mock::userFunction('wp_is_mobile')->andReturn(false);
        WP_Mock::userFunction('home_url')->andReturn('https://store.example.test');
        WP_Mock::userFunction('get_site_url')->andReturn('https://store.example.test');
        WP_Mock::userFunction('is_wp_error')->andReturn(false);
        WP_Mock::userFunction('wc_get_order')->andReturnUsing(function ($id) { return $this->order($id); });
        $this->store = new TransactionMetadataStore();
        $this->gateway = Mockery::mock(CustomGateway::class);
        $this->gateway->shouldReceive('setPaymentMethodName')->with('woo-mercado-pago-super-token')->byDefault();
        $this->gateway->shouldReceive('getRejectedPaymentErrorKey')->passthru();
        $this->gateway->mercadopago = $plugin = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        $this->gateway->datadog = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Metrics\Datadog::class);
        $this->gateway->datadog->shouldReceive('sendEvent')->byDefault()->andReturnUsing(function (...$arguments): void { $this->metrics[] = $arguments; });
        $this->gateway->shouldReceive('returnTransactionCheckoutResult')->andReturnUsing(static function ($result) { return $result; });
        $this->gateway->shouldReceive('processReturnFail')->andReturnUsing(static function ($error) {
            return ['result' => 'failure', 'reason' => $error->category()];
        })->byDefault();
        $plugin->helpers->currency->shouldReceive('getRatio')->andReturn(1.0);
        $plugin->helpers->currency->shouldReceive('getCurrencyCode')->andReturn('BRL');
        $plugin->helpers->country->shouldReceive('getCountryConfigs')->andReturn(['sponsor_id' => 12345]);
        $plugin->sellerConfig->shouldReceive('getSiteId')->andReturnUsing(fn (): string => $this->siteId);
        $plugin->sellerConfig->shouldReceive('getCustIdFromAT')->andReturn('1234');
        $plugin->sellerConfig->shouldReceive('getCredentialsAccessToken')->andReturn('synthetic-credential');
        $plugin->storeConfig->shouldReceive('getStoreId')->andReturn('STORE');
        $plugin->storeConfig->shouldReceive('isTestMode')->byDefault()->andReturn(false);
        $plugin->storeConfig->shouldReceive('getStoreName')->andReturn('Synthetic Store');
        $plugin->storeConfig->shouldReceive('getStoreCategory')->andReturn('others');
        $plugin->storeConfig->shouldReceive('getCustomDomain')->andReturn('https://store.example.test/callback');
        $plugin->storeConfig->shouldReceive('getCustomDomainOptions')->andReturn('no');
        $plugin->storeConfig->shouldReceive('getIntegratorId')->andReturn('synthetic-integrator');
        $plugin->hooks->options->shouldReceive('getGatewayOption')->with(Mockery::any(), 'binary_mode', 'no')->andReturn('no');
        $plugin->storeTranslations->orderStatus = ['cancelled' => 'Synthetic cancellation'];
        $plugin->storeTranslations->commonMessages = ['cho_accredited' => 'Synthetic approval', 'cho_default' => 'Synthetic message'];
        $plugin->storeTranslations->buyerRefusedMessages = ['buyer_default' => 'Synthetic verification failure'];
        $plugin->woocommerce->version = '10.9.4';
        $plugin->helpers->cart->shouldReceive('emptyCart');
        $plugin->helpers->notices->shouldReceive('storeApprovedStatusNotice')->with('Synthetic approval')->andReturnUsing(function ($message): void { $this->approvalNotices[] = $message; });
        $plugin->helpers->session->shouldReceive('getSession')->andReturnUsing(function ($key) { return $this->session[$key] ?? null; });
        $plugin->helpers->session->shouldReceive('setSession')->andReturnUsing(function ($key, $value): void { $this->session[$key] = $value; });
        $plugin->helpers->session->shouldReceive('deleteSession')->andReturnUsing(function ($key): void { unset($this->session[$key]); });
        $this->gateway->shouldReceive('processBlocksCheckoutData')->andReturn([]);
        $plugin->orderMetadata = new OrderMetadata(new OrderMeta(), $plugin->logs);
        $plugin->orderStatus = new OrderStatus($plugin->storeTranslations, $plugin->orderMetadata, $plugin->sellerConfig, $plugin->helpers->requester, $plugin->logs);
        $this->http = Mockery::mock(HttpClientInterface::class);
        $repository = new TransactionAttemptRepository(function ($id) { return $this->order($id); });
        $this->lock = Mockery::mock(RefundReconciliationLock::class);
        $this->lock->shouldReceive('acquire')->with(75, OrderStatus::TRANSACTION_LOCK_CONTEXT)
            ->andReturnUsing(fn () => $this->lockBusy ? null : ['name' => 'test', 'value' => 'owner'])->byDefault();
        $this->lock->shouldReceive('release')->with(['name' => 'test', 'value' => 'owner'])->andReturn(true)->byDefault();
        $this->processor = new OrdersTransactionProcessor($repository, new TransactionRequestBuilder(),
            new OrdersTransactionResultAdapter(), new TransactionCheckoutResultHandler(), $this->http, $this->lock);
    }

    protected function tearDown(): void
    {
        $_POST = $this->originalPost;
        if ($this->originalUserAgent === null) {
            unset($_SERVER['HTTP_USER_AGENT']);
        } else {
            $_SERVER['HTTP_USER_AGENT'] = $this->originalUserAgent;
        }
        Mockery::close();
        WP_Mock::tearDown();
    }

    private function order(int $id = 75, array $billingAddress = [], array $shippingAddress = [])
    {
        if ($this->beforeNextRead !== null) {
            $concurrentWorker = $this->beforeNextRead;
            $this->beforeNextRead = null;
            $concurrentWorker();
        } elseif ($this->failReadAfterLink > 0 && --$this->failReadAfterLink === 0) {
            throw new \RuntimeException('Synthetic re-read failure');
        }
        $order = $this->store->order($id);
        $order->shouldReceive('is_paid')->andReturnUsing(fn () => in_array($this->nativeStatus, ['processing', 'completed'], true));
        $order->shouldReceive('get_status')->andReturnUsing(function () { return $this->nativeStatus; });
        $order->shouldReceive('set_status')->with('pending')->andReturnUsing(function (): void { $this->nativeStatus = 'pending'; });
        $order->shouldReceive('get_payment_method_title')->andReturn('Synthetic card');
        $order->shouldReceive('get_total')->andReturn('27.00');
        $order->shouldReceive('get_currency')->andReturn('BRL');
        $order->shouldReceive('get_billing_email')->andReturn('buyer@example.test');
        $order->shouldReceive('get_billing_first_name')->andReturn('Synthetic');
        $order->shouldReceive('get_billing_last_name')->andReturn('Buyer');
        $order->shouldReceive('get_billing_postcode')->andReturn($billingAddress['zip_code'] ?? '');
        $order->shouldReceive('get_billing_address_1')->andReturn($billingAddress['street_name'] ?? '');
        $order->shouldReceive('get_billing_city')->andReturn($billingAddress['city'] ?? '');
        $order->shouldReceive('get_billing_state')->andReturn($billingAddress['state'] ?? '');
        $order->shouldReceive('get_billing_country')->andReturn($billingAddress['country'] ?? '');
        $order->shouldReceive('get_shipping_country')->andReturn($shippingAddress['country'] ?? '');
        $order->shouldReceive('get_shipping_postcode')->andReturn($shippingAddress['zip_code'] ?? '');
        $order->shouldReceive('get_shipping_address_1')->andReturn($shippingAddress['street_name'] ?? '');
        $order->shouldReceive('get_shipping_city')->andReturn($shippingAddress['city'] ?? '');
        $order->shouldReceive('get_shipping_state')->andReturn($shippingAddress['state'] ?? '');
        $order->shouldReceive('get_customer_ip_address')->andReturn('');
        $order->shouldReceive('get_checkout_order_received_url')->andReturn('https://store.example.test/received');
        $order->shouldNotReceive('payment_complete');
        if ($this->recoverySaveFails) {
            $order->shouldReceive('save_meta_data')->andThrow(new \RuntimeException('Synthetic recovery failure'));
        }
        return $order;
    }

    private function publicProcessor(): \MercadoPago\Woocommerce\SuperToken\SuperTokenPaymentProcessor
    {
        return new \MercadoPago\Woocommerce\SuperToken\SuperTokenPaymentProcessor(
            new \MercadoPago\Woocommerce\SuperToken\SuperTokenValidator(), $this->processor
        );
    }

    /**
     * @testWith [false]
     *           [true]
     */
    public function testCreationCallsOrdersBeforePersistingItsReferencesAndUsesThePublicEntry(bool $testMode): void
    {
        $plugin = $this->gateway->mercadopago;
        $plugin->storeConfig->shouldReceive('isTestMode')->andReturn($testMode);
        $plugin->hooks->options->shouldReceive('get')->with('_site_id_v1', '')->andReturn('MLB');
        $plugin->hooks->options->shouldReceive('get')->with('_mp_access_token_test', '')->andReturn('synthetic-test-1234');
        $plugin->hooks->options->shouldReceive('get')->with('_mp_access_token_prod', '')->andReturn('synthetic-prod-1234');
        $plugin->sellerConfig = new Seller($plugin->helpers->cache, $plugin->hooks->options,
            $plugin->helpers->requester, $plugin->storeConfig, $plugin->logs);
        $this->http->shouldReceive('request')->once()->withArgs(function ($method, $path, $headers, $body) use ($testMode): bool {
            $this->assertSame('POST', $method);
            $this->assertSame('/plugins-platforms/v1/orders', $path);
            $this->assertSame($testMode ? 'true' : 'false', $headers['x-test-token']);
            $this->assertSame('Bearer synthetic-' . ($testMode ? 'test' : 'prod') . '-1234', $headers['Authorization']);
            $this->assertSame('00000000-0000-4000-8000-000000000001', $headers['x-idempotency-key']);
            $this->assertSame([], $this->store->rows, 'No local admission record is required before the API call.');
            $this->assertSame(0, $this->store->saves);
            $this->assertArrayNotHasKey('x-super-token', $headers);
            $payload = json_decode($body, true);
            $this->assertSame('synthetic-authorized-token', $payload['payments'][0]['payment_method']['token']);
            $this->assertSame('27.00', $payload['transaction_amount']);
            $this->assertSame('27.00', $payload['payments'][0]['amount']);
            $this->assertSame('27.00', $payload['items'][0]['unit_price']);
            return true;
        })->andReturn(new HttpResponse(201, ['x-request-id' => 'created-1'], '', TransactionFixtures::response()));
        $result = $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout());
        $this->assertSame(['result' => 'success', 'redirect' => 'https://store.example.test/received'], $result);
        $fresh = $this->order();
        $this->assertSame('PPPAYTESTA', $fresh->get_meta('_Mercado_Pago_Payment_IDs'));
        $this->assertSame('PPORDTESTA', $fresh->get_meta('_Mercado_Pago_Order_IDs'));
        $record = (new TransactionAttemptRepository())->all($fresh)['PPORDTESTA'];
        $this->assertSame('production', $record['environment']);
        $this->assertSame('30.00', $fresh->get_meta('mp_total_paid_amount'));
        $this->assertSame(['Synthetic approval'], $this->approvalNotices);
        $this->assertSame('pending', $this->nativeStatus);
    }

    /** @dataProvider orderAddressProvider */
    public function testSerializesOnlyAvailableOrderAddresses(array $billingAddress, array $shippingAddress): void
    {
        $body = null;
        $this->http->shouldReceive('request')->once()
            ->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::capture($body))
            ->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));

        $order = $this->order(75, $billingAddress, $shippingAddress);
        $result = $this->publicProcessor()->process($this->gateway, $order, TransactionFixtures::checkout());

        $this->assertSame('success', $result['result']);
        $this->assertIsString($body);
        $payload = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('buyer@example.test', $payload->payer->email);

        if ($billingAddress === []) {
            $this->assertFalse(property_exists($payload->payer, 'address'));
            $this->assertFalse(property_exists($payload, 'billing'));
        } else {
            $this->assertEquals((object) $billingAddress, $payload->payer->address);
            $this->assertEquals((object) $billingAddress, $payload->billing->address);
        }
        if ($shippingAddress === []) {
            $this->assertFalse(property_exists($payload, 'shipment'));
        } else {
            $this->assertEquals((object) $shippingAddress, $payload->shipment->address);
        }
    }

    public static function orderAddressProvider(): array
    {
        $billing = ['zip_code' => '01001000', 'street_name' => 'Billing street', 'city' => 'São Paulo', 'state' => 'SP'];
        $shipping = ['zip_code' => '20040002', 'street_name' => 'Shipping street', 'city' => 'Rio de Janeiro', 'state' => 'RJ'];

        return [
            'order without addresses' => [[], []],
            'order with a billing postcode only' => [['zip_code' => '01001000'], []],
            'order with shipping only' => [[], $shipping],
            'order with distinct billing and shipping addresses' => [$billing, $shipping],
        ];
    }

    /** @dataProvider stateProvider */
    public function testSendsAStateTheProviderAccepts(string $site, string $state, string $country, ?string $expected): void
    {
        $this->siteId = $site;
        $body = null;
        $this->http->shouldReceive('request')->once()
            ->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::capture($body))
            ->andReturn(new HttpResponse(201, [], '', array_replace(TransactionFixtures::response(), ['site_id' => $site])));
        $address = ['zip_code' => '1001', 'street_name' => 'Street', 'city' => 'City', 'state' => $state, 'country' => $country];

        $this->publicProcessor()->process($this->gateway, $this->order(75, $address, $address), TransactionFixtures::checkout());

        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        foreach ([$payload['payer']['address'], $payload['billing']['address'], $payload['shipment']['address']] as $sent) {
            $this->assertSame($expected, $sent['state'] ?? null);
            $this->assertSame('City', $sent['city']);
            $this->assertArrayNotHasKey('country', $sent);
        }
    }

    public static function stateProvider(): array
    {
        return [
            'Argentina, Buenos Aires City' => ['MLA', 'C', 'AR', 'AR-C'],
            'Spain, Madrid' => ['MLA', 'M', 'ES', 'ES-M'],
            'one letter without a country' => ['MLA', 'C', '', null],
            'one typed character' => ['MLA', '-', 'AR', null],
            'one multibyte character' => ['MLA', 'Ñ', 'AR', null],
            'longest accepted text' => ['MLA', str_repeat('á', 50), 'AR', str_repeat('á', 50)],
            'too long' => ['MLA', str_repeat('á', 51), 'AR', null],
            'Chile already uses the full code' => ['MLC', 'CL-RM', 'CL', 'CL-RM'],
            'Brazilian seller' => ['MLB', 'SP', 'BR', 'SP'],
            'Brazilian seller, Argentine address' => ['MLB', 'C', 'AR', null],
            'Brazilian seller, Chilean address' => ['MLB', 'CL-RM', 'CL', null],
        ];
    }

    public function testLimitsBothAddressesToTheLengthsTheProviderAccepts(): void
    {
        $body = null;
        $this->http->shouldReceive('request')->once()
            ->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::capture($body))
            ->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        $address = ['zip_code' => str_repeat('9', 21), 'street_name' => str_repeat('é', 201),
            'city' => 'Dolores Hidalgo Cuna de la Independencia Nacional', 'state' => 'SP', 'country' => 'BR'];

        $this->publicProcessor()->process($this->gateway, $this->order(75, $address, $address), TransactionFixtures::checkout());

        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        foreach ([$payload['payer']['address'], $payload['billing']['address'], $payload['shipment']['address']] as $sent) {
            $this->assertSame([
                'zip_code' => str_repeat('9', 20), 'street_name' => str_repeat('é', 200),
                'city' => 'Dolores Hidalgo Cuna de la Independencia', 'state' => 'SP',
            ], $sent);
        }
    }

    /**
     * @testWith [64]
     *           [231]
     */
    public function testSdkSessionDoesNotBecomeABodyDeviceIdentifier(int $length): void
    {
        $checkout = array_replace(TransactionFixtures::checkout(), ['session_id' => str_repeat('s', $length)]);
        $this->http->shouldReceive('request')->once()->withArgs(function ($method, $path, $headers, $body): bool {
            $this->assertSame('POST', $method);
            $this->assertSame('/plugins-platforms/v1/orders', $path);
            $this->assertArrayNotHasKey('x-meli-session-id', $headers);
            $this->assertArrayNotHasKey('device_id', json_decode($body, true));
            return true;
        })->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        $this->assertSame('success', $this->publicProcessor()->process($this->gateway, $this->order(), $checkout)['result']);
    }

    /** @dataProvider metricContextProvider */
    public function testCreationMetricsPreserveTheHistoricalContext(bool $testMode, ?string $flow, string $userAgent, string $device, bool $posted): void
    {
        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')->andReturn($testMode);
        $_SERVER['HTTP_USER_AGENT'] = $userAgent;
        WP_Mock::userFunction('wp_unslash')->andReturnUsing(static function ($value) { return $value; });
        WP_Mock::userFunction('sanitize_text_field')->andReturnUsing(static function ($value) { return $value; });
        $this->session['mp_checkout_session_75'] = ['_mp_flow_id' => $posted ? 'older-flow' : $flow];
        if ($posted) $_POST['mercadopago_checkout_session'] = ['_mp_flow_id' => $flow];
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));

        $this->assertSame('success', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);

        $events = $this->creationMetrics();
        $this->assertCount(1, $events);
        $this->assertSame(['mp_payment_create_result', '2xx', 'success', 'super_token'], array_slice($events[0], 0, 4));
        $context = ['team' => 'big', 'api_route' => '/plugins-platforms/v1/orders', 'environment' => $testMode ? 'homol' : 'prod',
            'cust_id' => '1234', 'site_id' => 'MLB', 'sdk_instance_id' => $flow, 'device' => $device];
        $this->assertSame($context + ['alert_type' => 'success', 'payment_status' => 'approved'], $events[0][4]);
        $complementary = array_values(array_filter($this->metrics, static function ($event): bool {
            return strpos($event[0], 'fast_payments_orders_create_') === 0;
        }));
        $this->assertCount(2, $complementary);
        foreach ($complementary as $event) {
            $this->assertSame($context, array_intersect_key($event[4], $context));
        }
        $this->assertGreaterThanOrEqual(0.0, $complementary[1][1]);
    }

    public static function metricContextProvider(): array
    {
        return [[false, 'synthetic-flow', 'Mozilla/5.0 (Windows NT 10.0)', 'desktop', false],
            [true, 'posted-flow', 'Mozilla/5.0 (iPhone)', 'ios', true],
            [false, 'android-flow', 'Mozilla/5.0 (Linux; Android 14)', 'android', false],
            [true, null, '', 'unknown', false]];
    }

    /** @dataProvider metricResponseProvider */
    public function testCreationMetricSeparatesHttpAndFinancialResults(int $httpStatus, $body, string $statusClass, ?string $paymentStatus): void
    {
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse($httpStatus, [], '', $body));
        $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout());

        $events = $this->creationMetrics();
        $this->assertCount(1, $events);
        $this->assertSame($statusClass, $events[0][1]);
        $this->assertSame('super_token', $events[0][3]);
        $this->assertSame($statusClass === '2xx' ? 'success' : 'error', $events[0][4]['alert_type']);
        $this->assertSame($paymentStatus, $events[0][4]['payment_status']);
        $this->assertSame('big', $events[0][4]['team']);
        $this->assertArrayNotHasKey('transport_code', $events[0][4]);
        $this->assertStringNotContainsString('PRIVATE_SENTINEL', json_encode($events));
    }

    public static function metricResponseProvider(): array
    {
        return [[200, TransactionFixtures::response(), '2xx', 'approved'],
            [201, TransactionFixtures::response('processed', 'partially_refunded'), '2xx', 'approved'],
            [201, TransactionFixtures::response('failed', 'insufficient_amount'), '2xx', 'rejected'],
            [201, TransactionFixtures::response('created', 'created'), '2xx', 'pending'],
            [201, TransactionFixtures::response('processing', 'in_process'), '2xx', 'in_process'],
            [201, TransactionFixtures::response('in_review', 'pending_review'), '2xx', 'in_process'],
            [201, TransactionFixtures::response('processed', 'waiting_capture'), '2xx', null],
            [201, TransactionFixtures::response('PRIVATE_SENTINEL', 'PRIVATE_SENTINEL'), '2xx', null],
            [201, null, '2xx', null], [201, ['payments' => []], '2xx', null],
            [201, ['payments' => [['status' => ['PRIVATE_SENTINEL']]]], '2xx', null],
            [201, ['payments' => ['PRIVATE_SENTINEL']], '2xx', null],
            [400, ['status' => 500, 'message' => 'PRIVATE_SENTINEL'], '4xx', null],
            [401, TransactionFixtures::response(), '4xx', null],
            [422, TransactionFixtures::response('failed', 'insufficient_amount'), '4xx', null],
            [429, [], '4xx', null], [500, [], '5xx', null], [503, ['status' => 400, 'message' => 'PRIVATE_SENTINEL'], '5xx', null]];
    }

    /** @testWith ["timed out PRIVATE_SENTINEL"]
     *            ["connection refused PRIVATE_SENTINEL"]
     */
    public function testTransportFailureKeepsTheHistorical5xxFallback(string $diagnostic): void
    {
        $this->http->shouldReceive('request')->once()->andThrow(new TransportException('http_request_failed', $diagnostic));
        $this->assertSame('failure', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $events = $this->creationMetrics();
        $this->assertCount(1, $events);
        $this->assertSame('5xx', $events[0][1]);
        $this->assertSame('error', $events[0][4]['alert_type']);
        $this->assertNull($events[0][4]['payment_status']);
        $this->assertSame('http_request_failed', $events[0][4]['transport_code']);
        $this->assertStringNotContainsString('PRIVATE_SENTINEL', json_encode($this->metrics));
    }

    /** @testWith [false]
     *            [true]
     */
    public function testLocalValidationDoesNotCountAsAnApiCreation(bool $serialization): void
    {
        $checkout = TransactionFixtures::checkout();
        if ($serialization) {
            $checkout['authorized_pseudotoken'] = "\xB1\x31";
        } else {
            $checkout['amount'] = '99.00';
        }
        $this->http->shouldNotReceive('request');
        $this->assertSame('failure', $this->processor->process($this->gateway, $this->order(), $checkout)['result']);
        $this->assertSame([], $this->creationMetrics());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCreationMetricUsesTheExistingMonitorEndpointAndPayload(): void
    {
        $requests = [];
        if (!defined('MP_PLATFORM_NAME')) define('MP_PLATFORM_NAME', 'woocommerce');
        $this->gateway->datadog = \MercadoPago\Woocommerce\Libraries\Metrics\Datadog::getInstance();
        WP_Mock::userFunction('site_url')->andReturn('https://store.example.test');
        WP_Mock::userFunction('wp_json_encode')->andReturnUsing('json_encode');
        WP_Mock::userFunction('wp_remote_post')->andReturnUsing(static function ($url, $options) use (&$requests): array {
            $requests[] = [$url, $options];
            return [];
        });
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        $this->assertSame('success', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);

        $this->assertCount(3, $requests);
        $this->assertSame('https://api.mercadopago.com/ppcore/prod/monitor/v1/event/datadog/big/mp_payment_create_result', $requests[0][0]);
        $this->assertFalse($requests[0][1]['blocking']);
        $payload = json_decode($requests[0][1]['body'], true);
        $this->assertSame('2xx', $payload['value']);
        $this->assertSame(MP_VERSION, $payload['plugin_version']);
        $this->assertSame('https://store.example.test', $payload['platform']['url']);
        $this->assertSame('super_token', $payload['details']['payment_method']);
        $this->assertSame('approved', $payload['details']['payment_status']);
        foreach ($requests as [$url]) $this->assertStringContainsString('/datadog/big/', $url);
    }

    private function creationMetrics(): array
    {
        return array_values(array_filter($this->metrics, static function ($event): bool {
            return $event[0] === 'mp_payment_create_result';
        }));
    }

    public function testCheckoutContentionContinuesFromAcceptedResponseAndSchedulesOnlyARead(): void
    {
        $this->lockBusy = true;
        $plugin = $this->gateway->mercadopago;
        $plugin->fastPaymentsPostPayment = new \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor(
            $plugin, $this->http, null, $this->lock
        );
        $hook = \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::RECONCILIATION_HOOK;
        WP_Mock::userFunction('wp_next_scheduled')->once()->with($hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        WP_Mock::userFunction('wp_schedule_single_event')->once()
            ->with(Mockery::type('int'), $hook, [75, 'PPORDTESTA', 1])->andReturn(true);
        $this->http->shouldReceive('request')->once()
            ->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::type('string'))
            ->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response('processing', 'in_process')));
        $this->lock->shouldNotReceive('release');

        $result = $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout());

        $this->assertSame(['result' => 'success', 'redirect' => 'https://store.example.test/received'], $result);
        // Only the attempt's financial context is appended for the scheduled read: no attempt and no recovery hint.
        $this->assertSame(['_mp_fast_payments_recovery_contexts'], array_values(array_unique(array_column($this->store->rows, 'key'))));
        $this->assertSame([
            'order_reference' => 'PPORDTESTA', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
        ], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryContext($this->order(), 'PPORDTESTA'));
        $this->assertSame(['PPORDTESTA'], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryOrderIds($this->order()));
        $this->assertSame(1, $this->store->saves);
    }

    /** @testWith ["failed", "rejected_by_issuer", []]
     *            ["processing", "in_process", ["PPORDTESTA"]]
     */
    public function testABusyCheckoutSavesTheRefusalItAlreadyKnows(string $status, string $detail, array $held): void
    {
        $this->lockBusy = true;
        $this->expectReconciliation(true);
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response($status, $detail)));

        $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout());

        $references = \MercadoPago\Woocommerce\Order\TransactionReferences::class;
        $this->assertSame(['PPORDTESTA'], $references::recoveryOrderIds($this->order()));
        $this->assertSame($held, array_keys($references::acceptedCharges($this->order())));
    }

    public function testAScheduledReadStillContinuesWhenItsContextCannotBeSaved(): void
    {
        $this->lockBusy = true;
        $this->recoverySaveFails = true;
        $plugin = $this->gateway->mercadopago;
        $plugin->fastPaymentsPostPayment = new \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor(
            $plugin, $this->http, null, $this->lock
        );
        $hook = \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::RECONCILIATION_HOOK;
        WP_Mock::userFunction('wp_next_scheduled')->once()->with($hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        WP_Mock::userFunction('wp_schedule_single_event')->once()
            ->with(Mockery::type('int'), $hook, [75, 'PPORDTESTA', 1])->andReturn(true);
        $this->http->shouldReceive('request')->once()
            ->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::type('string'))
            ->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response('processing', 'in_process')));

        $result = $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout());

        // The read is already scheduled: a lost context only falls back to the current-total rule.
        $this->assertSame(['result' => 'success', 'redirect' => 'https://store.example.test/received'], $result);
        $outcomes = array_map(static function (array $event): array {
            return [$event[1], $event[4]['failure_type'] ?? null];
        }, array_values(array_filter($this->metrics, static function (array $event): bool {
            return $event[0] === 'fast_payments_orders_create_result';
        })));
        $this->assertContains(['recovery_context_not_saved', 'RuntimeException'], $outcomes);
    }

    /** @testWith [true]
     *            [false]
     */
    public function testBusyCheckoutRecordsARecoveryReferenceWhenCronRejectsTheEvent(bool $canPersist): void
    {
        $this->lockBusy = true;
        $this->store->discardWrites = !$canPersist;
        $plugin = $this->gateway->mercadopago;
        $plugin->fastPaymentsPostPayment = new \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor(
            $plugin, $this->http, null, $this->lock
        );
        $hook = \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::RECONCILIATION_HOOK;
        WP_Mock::userFunction('wp_next_scheduled')->once()->with($hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        WP_Mock::userFunction('wp_schedule_single_event')->once()
            ->with(Mockery::type('int'), $hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        $this->http->shouldReceive('request')->once()
            ->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::type('string'))
            ->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        $this->lock->shouldNotReceive('release');
        if (!$canPersist) {
            $this->gateway->shouldReceive('processReturnFail')->once()
                ->with(Mockery::on(static function (TransactionException $error): bool {
                    return $error->category() === 'reconciliation_unavailable';
                }), 'cho_payment_processing_check_status', Mockery::type('string'), ['reason' => 'reconciliation_unavailable'], true)
                ->andReturn(['result' => 'failure']);
        }
        $this->assertSame($canPersist ? 'success' : 'failure',
            $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $this->assertSame($canPersist ? ['PPORDTESTA'] : [], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryOrderIds($this->order()));
        // The attempt's financial context travels with the hint for a later historical read.
        $this->assertSame($canPersist ? [
            'order_reference' => 'PPORDTESTA', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
        ] : null, \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryContext($this->order(), 'PPORDTESTA'));
        $this->assertSame([], (new TransactionAttemptRepository())->all($this->order()));
    }

    /** @testWith [true]
     *            [false]
     */
    public function testLocalWriteFailureAfterAnAcceptedOrderKeepsTheOrderRecoverable(bool $cronAccepts): void
    {
        $plugin = $this->gateway->mercadopago;
        $plugin->fastPaymentsPostPayment = new \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor(
            $plugin, $this->http, null, $this->lock
        );
        $hook = \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::RECONCILIATION_HOOK;
        WP_Mock::userFunction('wp_next_scheduled')->once()->with($hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        WP_Mock::userFunction('wp_schedule_single_event')->once()
            ->with(Mockery::type('int'), $hook, [75, 'PPORDTESTA', 1])->andReturn($cronAccepts);
        $this->http->shouldReceive('request')->once()
            ->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::type('string'))
            ->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        $checkoutOrder = $this->order();
        $checkoutOrder->shouldReceive('save')->once()->andThrow(new \RuntimeException('Synthetic write failure'));
        $this->lock->shouldReceive('release')->once()->with(['name' => 'test', 'value' => 'owner'])->andReturn(true);
        $this->gateway->shouldNotReceive('processReturnFail');

        $result = $this->publicProcessor()->process($this->gateway, $checkoutOrder, TransactionFixtures::checkout());

        $this->assertSame(['result' => 'success', 'redirect' => 'https://store.example.test/received'], $result);
        $this->assertSame(['PPORDTESTA'], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryOrderIds($this->order()));
        $this->assertSame([], (new TransactionAttemptRepository())->all($this->order()));
        $outcomes = array_map(static function (array $event): array {
            return [$event[1], $event[4]['failure_type'] ?? null];
        }, array_values(array_filter($this->metrics, static function (array $event): bool {
            return $event[0] === 'fast_payments_orders_create_result';
        })));
        $this->assertContains(['checkout_persistence_failed', 'RuntimeException'], $outcomes);
        $this->assertContains(['reconciliation_pending', null], $outcomes);
    }

    /** @testWith [true]
     *            [false]
     */
    public function testThrowingCronStillSavesTheRecoveryReferenceOfAnAcceptedOrder(bool $lockBusy): void
    {
        $this->lockBusy = $lockBusy;
        $plugin = $this->gateway->mercadopago;
        $plugin->fastPaymentsPostPayment = new \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor(
            $plugin, $this->http, null, $this->lock
        );
        $hook = \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::RECONCILIATION_HOOK;
        WP_Mock::userFunction('wp_next_scheduled')->once()->with($hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        WP_Mock::userFunction('wp_schedule_single_event')->once()->andReturnUsing(static function (): bool {
            throw new \RuntimeException('Synthetic cron failure');
        });
        $this->http->shouldReceive('request')->once()
            ->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::type('string'))
            ->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        $checkoutOrder = $this->order();
        if (!$lockBusy) {
            $checkoutOrder->shouldReceive('save')->once()->andThrow(new \RuntimeException('Synthetic write failure'));
        }
        $this->gateway->shouldNotReceive('processReturnFail');

        $result = $this->publicProcessor()->process($this->gateway, $checkoutOrder, TransactionFixtures::checkout());

        $this->assertSame(['result' => 'success', 'redirect' => 'https://store.example.test/received'], $result);
        $this->assertSame(['PPORDTESTA'], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryOrderIds($this->order()));
        $outcomes = array_map(static function (array $event): array {
            return [$event[1], $event[4]['failure_type'] ?? null];
        }, array_values(array_filter($this->metrics, static function (array $event): bool {
            return $event[0] === 'fast_payments_orders_create_result';
        })));
        $this->assertContains(['reconciliation_schedule_failed', 'RuntimeException'], $outcomes);
    }

    public function testLocalWriteFailureKeepsTheRefusalOfADeclinedOrderWhenCronRejectsTheRead(): void
    {
        $plugin = $this->gateway->mercadopago;
        $plugin->fastPaymentsPostPayment = new \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor(
            $plugin, $this->http, null, $this->lock
        );
        $hook = \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::RECONCILIATION_HOOK;
        WP_Mock::userFunction('wp_next_scheduled')->once()->with($hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        WP_Mock::userFunction('wp_schedule_single_event')->once()
            ->with(Mockery::type('int'), $hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        $this->http->shouldReceive('request')->once()
            ->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::type('string'))
            ->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response('failed', 'rejected_by_issuer')));
        $checkoutOrder = $this->order();
        $checkoutOrder->shouldReceive('save')->once()->andThrow(new \RuntimeException('Synthetic write failure'));

        $result = $this->publicProcessor()->process($this->gateway, $checkoutOrder, TransactionFixtures::checkout());

        // A declined Order charged nothing: the buyer keeps the refusal and no recovery hint is stored.
        $this->assertSame(['result' => 'failure', 'reason' => 'declined'], $result);
        $this->assertSame([], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryOrderIds($this->order()));
    }

    /** @testWith ["confirmed", false, "success"]
     *            ["declined", false, "stale_observation"]
     *            ["processing", false, "reconciliation_unavailable"]
     *            ["confirmed", true, "reconciliation_unavailable"]
     */
    public function testRecoveryReferenceConsumedByReconciliationPresentsTheLinkedAttempt(string $linkedState, bool $finalReadFails, string $expected): void
    {
        $this->lockBusy = true;
        $plugin = $this->gateway->mercadopago;
        $plugin->fastPaymentsPostPayment = new \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor(
            $plugin, $this->http, null, $this->lock
        );
        $hook = \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::RECONCILIATION_HOOK;
        WP_Mock::userFunction('wp_next_scheduled')->once()->with($hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        WP_Mock::userFunction('wp_schedule_single_event')->once()
            ->with(Mockery::type('int'), $hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        $this->http->shouldReceive('request')->once()
            ->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::type('string'))
            ->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        $checkoutOrder = $this->order();
        $checkoutOrder->shouldReceive('save_meta_data')->never();
        $this->store->rows = [];
        $this->consumeTheHintAndLink($linkedState, $finalReadFails);

        $result = $this->publicProcessor()->process($this->gateway, $checkoutOrder, TransactionFixtures::checkout());

        $this->assertSame($expected === 'success'
            ? ['result' => 'success', 'redirect' => 'https://store.example.test/received']
            : ['result' => 'failure', 'reason' => $expected], $result);
        // The context remains discoverable until cleanup finishes, but checkout already uses the link's state.
        $this->assertSame(['PPORDTESTA'], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryOrderIds($this->order()));
    }

    /** Reconciliation links the PPORD and consumes the hint between checkout's write and its re-read. */
    private function consumeTheHintAndLink(string $linkedState, bool $finalReadFails): void
    {
        $recoveryKey = \MercadoPago\Woocommerce\Order\TransactionReferences::RECOVERY_ORDER_IDS_META_KEY;
        $sources = ['confirmed' => ['processed', 'accredited'], 'declined' => ['failed', 'rejected_by_issuer'],
            'processing' => ['processing', 'in_process']];
        $this->beforeNextRead = function () use ($recoveryKey, $linkedState, $finalReadFails, $sources): void {
            $this->beforeNextRead = function () use ($recoveryKey, $linkedState, $finalReadFails, $sources): void {
                $this->assertContains('PPORDTESTA', array_column(array_filter($this->store->rows, static function (array $row) use ($recoveryKey): bool {
                    return $row['key'] === $recoveryKey;
                }), 'value'));
                $this->store->rows = array_filter($this->store->rows, static function (array $row) use ($recoveryKey): bool {
                    return $row['key'] !== $recoveryKey;
                });
                (new TransactionAttemptRepository())->save($this->order(), array_replace(TransactionMetadataStore::linked('PPORDTESTA'), [
                    'external_reference' => 'STORE75', 'state' => $linkedState, 'idempotency_key' => null,
                    'source_status' => $sources[$linkedState][0], 'source_status_detail' => $sources[$linkedState][1],
                ]));
                if ($finalReadFails) {
                    // Reads 1 and 2 belong to the attempt lookup (already guarded); read 3 is checkout's re-read.
                    $this->failReadAfterLink = 3;
                }
            };
        };
    }

    public function testUnsavedRecoveryReferenceReportsThatTheAcceptedOrderIsStillProcessing(): void
    {
        $plugin = $this->gateway->mercadopago;
        $plugin->fastPaymentsPostPayment = new \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor(
            $plugin, $this->http, null, $this->lock
        );
        $hook = \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::RECONCILIATION_HOOK;
        WP_Mock::userFunction('wp_next_scheduled')->once()->with($hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        WP_Mock::userFunction('wp_schedule_single_event')->once()
            ->with(Mockery::type('int'), $hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        $this->http->shouldReceive('request')->once()
            ->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::type('string'))
            ->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        $checkoutOrder = $this->order();
        $checkoutOrder->shouldReceive('save')->once()->andThrow(new \RuntimeException('Synthetic write failure'));
        $this->recoverySaveFails = true;

        $result = $this->publicProcessor()->process($this->gateway, $checkoutOrder, TransactionFixtures::checkout());

        $this->assertSame(['result' => 'failure', 'reason' => 'reconciliation_unavailable'], $result);
        $outcomes = array_column(array_filter($this->metrics, static function (array $event): bool {
            return $event[0] === 'fast_payments_orders_create_result';
        }), 1);
        $this->assertContains('reconciliation_not_saved', $outcomes);
    }

    /** @testWith ["confirmed", "success"]
     *            ["refunded", "failure"]
     */
    public function testDelayedCreateResponseUsesThePersistedApprovalWithoutReplacingReceipt(string $state, string $expected): void
    {
        $checkoutOrder = $this->order();
        // There are no dirty checkout fields. The saved notification metadata survives the caller's save.
        $checkoutOrder->shouldReceive('save')->once()->andReturn(75);
        $repository = new TransactionAttemptRepository();
        $this->http->shouldReceive('request')->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::type('string'))
            ->once()->andReturnUsing(function () use ($repository, $state) {
                $record = array_replace(TransactionMetadataStore::linked('PPORDTESTA'), [
                    'external_reference' => 'STORE75', 'state' => $state,
                    'source_status' => $state === 'confirmed' ? 'processed' : 'refunded',
                    'source_status_detail' => $state === 'confirmed' ? 'accredited' : 'refunded',
                    'idempotency_key' => null,
                ]);
                $repository->save($this->order(), $record);
                $this->store->seed('mp_total_paid_amount', '30.00');
                $this->nativeStatus = $state === 'confirmed' ? 'completed' : 'refunded';
                return new HttpResponse(201, [], '', TransactionFixtures::response('processing', 'in_process'));
            });

        $response = $this->publicProcessor()->process($this->gateway, $checkoutOrder, TransactionFixtures::checkout());
        $this->assertSame($expected === 'success'
            ? ['result' => 'success', 'redirect' => 'https://store.example.test/received']
            : ['result' => 'failure', 'reason' => 'stale_observation'], $response);
        $fresh = $this->order();
        $this->assertSame($state, $repository->all($fresh)['PPORDTESTA']['state']);
        $this->assertSame('30.00', $fresh->get_meta('mp_total_paid_amount'));
        $this->assertSame($state === 'confirmed' ? 'completed' : 'refunded', $this->nativeStatus);
        $this->assertSame([], $this->approvalNotices);
    }

    /** @testWith [true]
     *            [false]
     */
    public function testPendingAttemptPreservesTheReceiptOfAnAlreadyPaidOrder(bool $paidThroughOrders): void
    {
        $checkoutOrder = $this->order();
        $checkoutOrder->shouldReceive('save')->once()->andReturn(75);
        $repository = new TransactionAttemptRepository();
        $paidReference = \MercadoPago\Woocommerce\SuperToken\TransactionStateApplicator::PAID_REFERENCE;
        $this->http->shouldReceive('request')->once()->andReturnUsing(function () use ($paidThroughOrders, $paidReference, $repository) {
            // A different payment completes while the create request is still in flight.
            $this->nativeStatus = 'completed';
            $this->store->seed('mp_total_paid_amount', '30.00');
            $this->store->seed('mp_installments', 3);
            $this->store->seed('mp_transaction_details', '10.00');
            if ($paidThroughOrders) {
                $this->store->seed($paidReference, 'PPPAYFIRST');
                $repository->save($this->order(), array_replace(TransactionMetadataStore::linked('PPORDFIRST'), [
                    'external_reference' => 'STORE75', 'state' => 'confirmed', 'order_reference' => 'PPORDFIRST',
                    'payments' => [['reference' => 'PPPAYFIRST', 'amount' => '27.00', 'currency' => 'BRL']],
                ]));
            } else {
                $this->store->seed('_Mercado_Pago_Payment_IDs', '123');
            }
            $body = TransactionFixtures::response('processing', 'in_process');
            unset($body['total_paid_amount'], $body['payments'][0]['paid_amount'], $body['payments'][0]['payment_method']['installments']);
            return new HttpResponse(201, [], '', $body);
        });

        $response = $this->publicProcessor()->process($this->gateway, $checkoutOrder, TransactionFixtures::checkout());
        $this->assertSame(['result' => 'success', 'redirect' => 'https://store.example.test/received'], $response);
        $fresh = $this->order();
        $this->assertSame('completed', $fresh->get_status());
        $this->assertSame($paidThroughOrders ? 'PPPAYFIRST' : '', $fresh->get_meta($paidReference));
        $this->assertSame('30.00', $fresh->get_meta('mp_total_paid_amount'));
        $this->assertSame(3, $fresh->get_meta('mp_installments'));
        $this->assertSame('10.00', $fresh->get_meta('mp_transaction_details'));
        $this->assertSame('processing', $repository->all($fresh)['PPORDTESTA']['state']);
    }

    public function testTimeoutReturnsAnErrorAndDoesNotVetoTheNextSubmission(): void
    {
        $keys = [];
        $this->http->shouldReceive('request')->twice()->andReturnUsing(static function ($method, $path, $headers) use (&$keys) {
            $keys[] = $headers['x-idempotency-key'];
            if (count($keys) === 1) throw new TransportException('http_request_failed', 'timed out PRIVATE_SENTINEL');
            return new HttpResponse(201, [], '', TransactionFixtures::response());
        });
        $this->assertSame('timeout', $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['reason']);
        $this->assertSame([], $this->store->rows);
        $this->assertSame('success', $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $this->assertNotSame($keys[0], $keys[1]);
        $this->assertStringNotContainsString('PRIVATE_SENTINEL', json_encode($this->store->rows));
    }

    /** @dataProvider buyerFailureProvider */
    public function testFailurePreservesTheExistingBuyerMessage(
        bool $orderPay,
        ?string $detail,
        string $scenario,
        string $expectedKey,
        string $paymentType,
        array $apiError = []
    ): void
    {
        $plugin = $this->gateway->mercadopago;
        WP_Mock::userFunction('_x')->andReturnUsing(static function ($text) { return 'Localized: ' . $text; });
        WP_Mock::userFunction('__')->andReturnUsing(static function ($text) { return 'Localized: ' . $text; });
        foreach (['setbuyerRefusedMessagesTranslations', 'setSuperTokenApiErrorTranslations', 'setSuperTokenOriginalMessageErrorTranslations'] as $initializer) {
            $catalog = new \ReflectionMethod(StoreTranslations::class, $initializer);
            $catalog->setAccessible(true);
            $catalog->invoke($plugin->storeTranslations);
        }
        foreach (['commonMessages', 'checkoutErrorMessages', 'checkoutErrorMessagesV2'] as $field) {
            $plugin->storeTranslations->$field = new ArrayMock(static function () { return 'Unused translation'; });
        }
        $plugin->helpers->errorMessages = new ErrorMessages($plugin->storeTranslations);
        $this->gateway->storeTranslations = ['default_error_message' => 'Synthetic default error'];
        $this->gateway->shouldReceive('setPaymentMethodName')->passthru();
        $this->gateway->shouldReceive('processReturnFail')->passthru();
        $plugin->helpers->url->shouldReceive('validateGetVar')->with('pay_for_order')->andReturn($orderPay);
        $notices = [];
        $plugin->helpers->notices->shouldReceive('storeNotice')->once()->andReturnUsing(static function ($message, $type) use (&$notices): void {
            $notices[] = [$message, $type];
        });
        if ($orderPay) WP_Mock::userFunction('wp_json_encode')->once()->andReturnUsing('json_encode');

        $response = TransactionFixtures::response('failed', $detail ?? 'processing_error');
        $response['payments'][0]['status_detail'] = $detail;
        $response['message'] = '<script>PRIVATE_SENTINEL</script>';
        $method = in_array($paymentType, ['account_money', 'digital_currency'], true) ? $paymentType : 'master';
        $checkout = array_replace(TransactionFixtures::checkout(), ['payment_type_id' => $paymentType, 'payment_method_id' => $method]);
        $response['payments'][0]['payment_method']['type'] = $paymentType;
        $response['payments'][0]['payment_method']['id'] = $method;
        if (!in_array($paymentType, ['credit_card', 'digital_currency'], true)) {
            unset($checkout['installments'], $response['payments'][0]['payment_method']['installments']);
        }
        if ($scenario === 'timeout') {
            $this->http->shouldReceive('request')->once()->andThrow(new TransportException('http_request_failed',
                'timed out insufficient_amount PRIVATE_SENTINEL'));
        } else {
            $status = $scenario === 'http_error' ? 422 : 201;
            $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse($status, [], '', $apiError + $response));
        }

        $messages = $plugin->storeTranslations->buyerRefusedMessages
            + $plugin->storeTranslations->superTokenApiErrors
            + $plugin->storeTranslations->superTokenOriginalMessageErrors;
        $expected = $messages[$expectedKey];
        ob_start();
        try {
            $result = $this->publicProcessor()->process($this->gateway, $this->order(), $checkout);
        } finally {
            $output = ob_get_clean();
        }
        $this->assertSame(['result' => 'fail', 'redirect' => '', 'message' => $expected], $result);
        $this->assertSame([[$expected, 'error']], $notices);
        $this->assertSame($orderPay ? ['result' => 'fail', 'redirect' => false, 'messages' => $expected] : null,
            $output === '' ? null : json_decode($output, true));
        $this->assertStringNotContainsString('PRIVATE_SENTINEL', $output . json_encode($result));
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertSame([], $this->approvalNotices);
        $events = array_values(array_filter($this->metrics, static function ($event) { return $event[0] === 'fast_payments_orders_create_result'; }));
        $this->assertSame($scenario === 'timeout' ? 'timeout' : ($scenario === 'http_error' ? 'unavailable' : 'declined'), $events[0][1]);
        if ($scenario === 'declined') {
            $this->assertSame('PPPAYTESTA', $this->order()->get_meta('_Mercado_Pago_Payment_IDs'));
        }
    }

    public static function buyerFailureProvider(): array
    {
        $cases = [];
        foreach ([false, true] as $orderPay) {
            foreach ([
                ['insufficient_amount', 'buyer_cc_rejected_insufficient_amount', 'credit_card'],
                ['insufficient_amount', 'buyer_insufficient_amount', 'debit_card'],
                ['insufficient_amount', 'buyer_default', 'prepaid_card'],
                ['insufficient_amount', 'buyer_default', 'account_money'],
                ['insufficient_amount', 'buyer_default', 'digital_currency'],
                ['high_risk', 'buyer_cc_rejected_high_risk', 'credit_card'],
                ['bad_filled_card_data', 'buyer_cc_rejected_bad_filled_other', 'credit_card'],
                ['required_call_for_authorize', 'buyer_cc_rejected_call_for_authorize', 'credit_card'],
                ['rejected_by_issuer', 'buyer_rejected_by_bank', 'credit_card'],
                ['processing_error', 'buyer_default', 'credit_card'],
                ['insufficient_amount_PRIVATE_SENTINEL', 'buyer_default', 'credit_card'],
                [null, 'buyer_default', 'credit_card'],
            ] as [$detail, $key, $type]) {
                $cases[] = [$orderPay, $detail, 'declined', $key, $type];
            }
            $cases[] = [$orderPay, 'insufficient_amount', 'timeout', 'buyer_default', 'credit_card'];
            $cases[] = [$orderPay, 'insufficient_amount', 'http_error', 'buyer_default', 'credit_card'];
            $cases[] = [$orderPay, null, 'http_error', 'CPP_AT_0103004', 'credit_card', [
                'code' => 'CPP_AT_0103004',
            ]];
            $cases[] = [$orderPay, null, 'http_error', 'pseudotoken_payment_method_gone', 'credit_card', [
                'code' => 'CPP_OA_0000004',
                'original_message' => 'Upstream errors: [code: pseudotoken_payment_method_gone, diagnostic: PRIVATE_SENTINEL]',
            ]];
            $cases[] = [$orderPay, null, 'http_error', 'CPP_AT_0103004', 'credit_card', [
                'code' => 'CPP_OA_0000004',
                'original_message' => 'Upstream errors: [code: CPP_AT_0103004, diagnostic: PRIVATE_SENTINEL]',
            ]];
            $cases[] = [$orderPay, null, 'http_error', 'buyer_default', 'credit_card', [
                'code' => 'CPP_OA_0000004',
                'original_message' => 'Unknown code: not_pseudotoken_payment_method_gone PRIVATE_SENTINEL',
            ]];
        }
        return $cases;
    }

    public function testADeclineDoesNotVetoAnotherCreationAndEachResourceRetainsItsAssociation(): void
    {
        $second = TransactionFixtures::response();
        $second['id'] = 'PPORDTESTB';
        $second['payments'][0]['id'] = 'PPPAYTESTB';
        $this->http->shouldReceive('request')->twice()->andReturn(
            new HttpResponse(201, [], '', TransactionFixtures::response('failed', 'processing_error')),
            new HttpResponse(201, [], '', $second)
        );
        $this->assertSame('declined', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['reason']);
        $this->assertSame('success', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $records = (new TransactionAttemptRepository(function ($id) { return $this->order($id); }))->all($this->order());
        $this->assertCount(2, $records);
        $this->assertSame('PPPAYTESTA', $records['PPORDTESTA']['payments'][0]['reference']);
        $this->assertSame('PPPAYTESTB', $records['PPORDTESTB']['payments'][0]['reference']);
        $this->assertSame(['Synthetic approval'], $this->approvalNotices);
    }

    public function testAnExistingPendingResourceDoesNotBecomeACreationGate(): void
    {
        $second = TransactionFixtures::response('processing', 'in_process');
        $second['id'] = 'PPORDTESTB';
        $second['payments'][0]['id'] = 'PPPAYTESTB';
        $this->http->shouldReceive('request')->twice()->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response('processing', 'in_process')),
            new HttpResponse(201, [], '', $second));
        $this->assertSame('success', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $this->assertSame('success', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $this->assertSame(2, $this->uuidSequence);
    }

    public function testAnIdempotentApiResponseReusesTheRemoteAssociation(): void
    {
        $this->http->shouldReceive('request')->twice()->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()),
            new HttpResponse(200, [], '', TransactionFixtures::response()));
        $this->assertSame('success', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $this->assertSame('success', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $this->assertCount(1, (new TransactionAttemptRepository(function ($id) { return $this->order($id); }))->all($this->order()));
    }

    /** @dataProvider failedResponseProvider */
    public function testFailedResponsesDoNotCreateLocalAdmissionState(int $status, $body, string $category): void
    {
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse($status, ['x-request-id' => "unsafe\nprivate"], '', $body));
        $this->assertSame($category, $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['reason']);
        $this->assertSame([], $this->store->rows);
    }

    public static function failedResponseProvider(): array
    {
        return [[400, ['code' => 'CPP_OA_0000013', 'message' => 'PRIVATE_SENTINEL'], 'validation'],
            [401, [], 'authentication'], [409, [], 'conflict'], [418, [], 'unavailable'], [422, [], 'unavailable'],
            [423, [], 'locked'], [201, null, 'invalid_response'], [201, ['id' => 'PPORDUNBOUND'], 'invalid_response']];
    }

    public function testMetadataFailureHappensAfterTheApiCallAndDoesNotIntroduceARetryVeto(): void
    {
        $this->store->discardWrites = true;
        $this->http->shouldReceive('request')->twice()->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        // The accepted Order cannot be saved or recovered locally: the buyer is told it is still processing.
        $this->assertSame('reconciliation_unavailable', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['reason']);
        $this->assertSame([], $this->store->rows);
        $this->store->discardWrites = false;
        $this->assertSame('success', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
    }

    /** @testWith ["persistence"]
     *            ["presentation"]
     */
    public function testFailureAfterAValidatedCreationRetainsItsResourceDiagnostics(string $boundary): void
    {
        $this->captureLogContexts();
        if ($boundary === 'persistence') {
            $this->store->discardWrites = true;
        } else {
            $this->failApprovalNotice();
        }
        $response = TransactionFixtures::response();
        $response['private'] = 'PRIVATE_SENTINEL';
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, ['x-request-id' => 'validated-1'], '', $response));
        $category = $boundary === 'persistence' ? 'reconciliation_unavailable' : 'persistence';
        $this->assertSame($category, $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['reason']);
        $this->assertValidatedFailureDiagnostic($category);
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertSame([], $this->approvalNotices);
        $this->assertSame(1, $this->uuidSequence);
        $events = $this->creationMetrics();
        $this->assertCount(1, $events, 'Local failure must neither duplicate nor overwrite the API observation.');
        $this->assertSame('2xx', $events[0][1]);
        $this->assertSame('approved', $events[0][4]['payment_status']);
    }

    public function testUnsupportedOrderActionDoesNotOpenAChallengeOrQueryPayments(): void
    {
        $this->session = ['mp_order_id' => 99, 'mp_payment_id' => '123',
            'mp_3ds_url' => 'https://acs.example.test/existing', 'mp_3ds_creq' => 'existing-creq'];
        $originalSession = $this->session;
        $response = TransactionFixtures::response('action_required', 'pending_challenge');
        $response['payments'][0]['payment_method']['three_ds_info'] = ['external_resource_url' => 'https://acs.example.test/challenge'];
        $this->http->shouldReceive('request')->once()->with('POST', '/plugins-platforms/v1/orders', Mockery::type('array'), Mockery::type('string'))
            ->andReturn(new HttpResponse(201, [], '', $response));
        $this->gateway->mercadopago->helpers->requester->shouldNotReceive('get');
        $this->gateway->mercadopago->helpers->session->shouldNotReceive('setSession', 'deleteSession');

        $result = $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout());

        $this->assertSame(['result' => 'failure', 'reason' => 'unresolved_transaction'], $result);
        $this->assertSame($originalSession, $this->session);
        $this->assertSame('requires_action', (new TransactionAttemptRepository())->all($this->order())['PPORDTESTA']['state']);
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertSame([], $this->approvalNotices);
        $this->assertSame(1, $this->uuidSequence);
    }

    private function failApprovalNotice(): void
    {
        $notices = Mockery::mock(\MercadoPago\Woocommerce\Helpers\Notices::class);
        $notices->shouldReceive('storeApprovedStatusNotice')->once()->andThrow(new \RuntimeException('PRIVATE_SENTINEL'));
        $this->gateway->mercadopago->helpers->notices = $notices;
    }

    private function captureLogContexts(): void
    {
        $file = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $file->shouldReceive('info', 'warning')->andReturnUsing(function ($message, $source, array $details = []): void {
            $this->loggedDiagnostics[] = $details;
        });
        $this->gateway->mercadopago->logs->file = $file;
    }

    private function assertValidatedFailureDiagnostic(string $category): void
    {
        $events = array_values(array_filter($this->metrics, static function ($event) use ($category): bool {
            return $event[0] === 'fast_payments_orders_create_result' && $event[1] === $category;
        }));
        $this->assertCount(1, $events);
        $context = $events[0][4];
        $this->assertSame('PPORDTESTA', $context['order_reference']);
        $this->assertSame('PPPAYTESTA', $context['transaction_reference']);
        $this->assertSame('confirmed', $context['state']);
        $this->assertSame('validated-1', $context['request_id']);
        $this->assertContains($context, $this->loggedDiagnostics);
        $this->assertStringNotContainsString('PRIVATE_SENTINEL', json_encode([$events, $this->loggedDiagnostics]));
    }

    /** @dataProvider unverifiedAcceptanceProvider */
    public function testAnAcceptedOrderThatCannotBeVerifiedIsNeverShownAsARefusal(int $status, string $case, string $reason): void
    {
        $body = $this->unverifiableBody($case);
        $body['private'] = 'PRIVATE_SENTINEL';
        $warning = [];
        $this->gateway->mercadopago->logs->file = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $this->gateway->mercadopago->logs->file->shouldReceive('info');
        $this->gateway->mercadopago->logs->file->shouldReceive('warning')->once()->withArgs(static function ($message, $source, $context) use (&$warning): bool {
            $warning = [$message, $context];
            return $message === 'Fast Payments Orders transaction result.';
        });
        $this->expectReconciliation(true);
        $this->gateway->shouldNotReceive('processReturnFail');
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse($status, ['x-request-id' => 'rejected-result-1'], '', $body));

        $result = $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout());

        $this->assertSame(['result' => 'success', 'redirect' => 'https://store.example.test/received'], $result);
        // The authenticated read decides the result: nothing is confirmed or associated from this response.
        $this->assertSame([], (new TransactionAttemptRepository())->all($this->order()));
        $this->assertSame(['PPORDTESTA'], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryOrderIds($this->order()));
        $this->assertSame('27.00', \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryContext($this->order(), 'PPORDTESTA')['amount']);
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertSame([], $this->approvalNotices);
        $this->assertSame($status, $warning[1]['http_status']);
        $this->assertSame('rejected-result-1', $warning[1]['request_id']);
        $this->assertSame($reason, $warning[1]['reason']);
        $this->assertStringNotContainsString('PRIVATE_SENTINEL', json_encode([$warning, $this->metrics]));
    }

    public static function unverifiedAcceptanceProvider(): array
    {
        return [
            'payment facts missing' => [200, 'payments', 'invalid_response'],
            'unreadable amount' => [201, 'amount', 'invalid_amount'],
            'paid amount below the purchase' => [201, 'paid', 'invalid_response'],
            'still processing' => [201, 'processing', 'invalid_response'],
        ];
    }

    /** @testWith [true]
     *            [false]
     */
    public function testAnUnverifiedAcceptanceStopsAFailedOrderFromAskingForAnotherPayment(bool $cronAccepts): void
    {
        $this->nativeStatus = 'failed';
        $this->expectReconciliation($cronAccepts);
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', $this->unverifiableBody('paid')));
        $this->lock->shouldReceive('release')->once()->with(['name' => 'test', 'value' => 'owner'])->andReturn(true);

        $result = $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout());

        $this->assertSame(['result' => 'success', 'redirect' => 'https://store.example.test/received'], $result);
        // WooCommerce shows its pay button on the receipt only while the order is failed.
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertSame([], $this->approvalNotices);
        // The next payment of this order reads this charge first.
        $this->assertSame(['PPORDTESTA' => 'Synthetic card'],
            \MercadoPago\Woocommerce\Order\TransactionReferences::unsettledCharges($this->order()));
    }

    public function testAVerifiedPendingChargeDoesNotHoldTheNextPayment(): void
    {
        $this->http->shouldReceive('request')->once()
            ->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response('processing', 'in_process')));

        $this->assertSame('success', $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $this->assertSame([], \MercadoPago\Woocommerce\Order\TransactionReferences::unsettledCharges($this->order()));
    }

    /** @testWith [true]
     *            [false]
     */
    public function testAnUnverifiedAcceptanceKeepsItsRecoveryReferenceWhenOnlyTheMarkIsLost(bool $cronAccepts): void
    {
        $this->store->discardKeys = [\MercadoPago\Woocommerce\Order\TransactionReferences::UNSETTLED_CHARGES_META_KEY];
        $this->expectReconciliation($cronAccepts);
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', $this->unverifiableBody('paid')));

        $this->assertSame('success', $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        // The next payment finds this charge by its recovery reference.
        $this->assertSame([], \MercadoPago\Woocommerce\Order\TransactionReferences::unsettledCharges($this->order()));
        $this->assertSame(['PPORDTESTA'], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryOrderIds($this->order()));
    }

    public function testTheMarkHoldsTheOrderWhenNoRecoveryReferenceCanBeSaved(): void
    {
        $this->store->discardKeys = [\MercadoPago\Woocommerce\Order\TransactionReferences::RECOVERY_ORDER_IDS_META_KEY,
            \MercadoPago\Woocommerce\Order\TransactionReferences::RECOVERY_CONTEXTS_META_KEY];
        $this->expectReconciliation(false);
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', $this->unverifiableBody('paid')));

        $result = $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout());

        $this->assertSame(['result' => 'failure', 'reason' => 'reconciliation_unavailable'], $result);
        $this->assertSame(['PPORDTESTA'], array_keys(\MercadoPago\Woocommerce\Order\TransactionReferences::acceptedCharges($this->order())));
    }

    public function testAnUnverifiedAcceptanceStillContinuesWhenItsMarkCannotBeSaved(): void
    {
        $this->recoverySaveFails = true;
        $this->expectReconciliation(true);
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', $this->unverifiableBody('paid')));

        $this->assertSame('success', $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $this->assertContains('accepted_charge_not_held', array_column(array_filter($this->metrics, static function (array $event): bool {
            return $event[0] === 'fast_payments_orders_create_result';
        }), 1));
    }

    public function testAnUnverifiedAcceptanceKeepsThePaymentThatANotificationAlreadyConfirmed(): void
    {
        $this->expectReconciliation(true);
        $checkoutOrder = $this->order();
        $checkoutOrder->shouldReceive('get_status')->andReturn('failed');
        $this->http->shouldReceive('request')->once()->andReturnUsing(function (): HttpResponse {
            $this->nativeStatus = 'processing';
            return new HttpResponse(201, [], '', $this->unverifiableBody('paid'));
        });

        $this->assertSame('success', $this->publicProcessor()->process($this->gateway, $checkoutOrder, TransactionFixtures::checkout())['result']);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertSame([], \MercadoPago\Woocommerce\Order\TransactionReferences::unsettledCharges($this->order()));
    }

    /** @testWith ["declined", "failed"]
     *            ["canceled", "cancelled"]
     *            ["expired", "cancelled"]
     */
    public function testALateCheckoutKeepsTheRefusalThatItsNotificationAlreadyApplied(string $state, string $native): void
    {
        // The result is final: nothing is left to read.
        WP_Mock::userFunction('wp_schedule_single_event')->never();
        $this->http->shouldReceive('request')->once()->andReturnUsing(function () use ($state, $native): HttpResponse {
            (new TransactionAttemptRepository(function ($id) { return $this->order($id); }))->save($this->order(),
                array_replace(TransactionMetadataStore::linked('PPORDTESTA'), ['external_reference' => 'STORE75', 'state' => $state]));
            $this->nativeStatus = $native;
            return new HttpResponse(201, [], '', $this->unverifiableBody('paid'));
        });

        $result = $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout());

        $this->assertSame(['result' => 'failure', 'reason' => 'stale_observation'], $result);
        $this->assertSame($native, $this->nativeStatus);
        $this->assertSame([], \MercadoPago\Woocommerce\Order\TransactionReferences::unsettledCharges($this->order()));
    }

    public function testAnUnverifiedAcceptanceLeavesTheStatusToAConcurrentWriter(): void
    {
        $this->nativeStatus = 'failed';
        $this->lockBusy = true;
        $this->expectReconciliation(true);
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', $this->unverifiableBody('paid')));
        $this->lock->shouldNotReceive('release');

        $this->assertSame('success', $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $this->assertSame('failed', $this->nativeStatus);
    }

    public function testAnUnverifiedAcceptanceStillContinuesWhenTheOrderCannotBeReopened(): void
    {
        $this->nativeStatus = 'failed';
        $this->expectReconciliation(true);
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', $this->unverifiableBody('paid')));
        $this->lock->shouldReceive('acquire')->once()->andThrow(new \RuntimeException('Synthetic lock failure'));
        $this->gateway->shouldNotReceive('processReturnFail');

        $this->assertSame('success', $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $this->assertContains('accepted_charge_not_held', array_column(array_filter($this->metrics, static function (array $event): bool {
            return $event[0] === 'fast_payments_orders_create_result';
        }), 1));
    }

    public function testAnUnverifiedAcceptanceThatCannotBeRecordedReportsThatItIsStillProcessing(): void
    {
        $this->store->discardWrites = true;
        $this->expectReconciliation(false);
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', $this->unverifiableBody('paid')));
        $this->gateway->shouldReceive('processReturnFail')->once()
            ->with(Mockery::on(static function (TransactionException $error): bool {
                return $error->category() === 'reconciliation_unavailable';
            }), 'cho_payment_processing_check_status', Mockery::type('string'), ['reason' => 'reconciliation_unavailable'], true)
            ->andReturn(['result' => 'failure']);

        $this->assertSame('failure', $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
    }

    /** @dataProvider unacceptedResponseProvider */
    public function testAResponseThatProvesNoAcceptedChargeKeepsTheRefusal(string $case): void
    {
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', $this->unverifiableBody($case)));

        $result = $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout());

        $this->assertSame(['result' => 'failure', 'reason' => 'invalid_response'], $result);
        $this->assertSame([], $this->store->rows);
        $this->assertSame('pending', $this->nativeStatus);
    }

    public static function unacceptedResponseProvider(): array
    {
        return array_map(static function (string $case): array { return [$case]; },
            ['failed', 'canceled', 'expired', 'action_required', 'other_purchase', 'other_site', 'invalid_id']);
    }

    private function unverifiableBody(string $case): array
    {
        $body = TransactionFixtures::response();
        switch ($case) {
            case 'amount': $body['total_amount'] = 27; return $body;
            case 'paid': $body['payments'][0]['paid_amount'] = '20'; return $body;
            case 'other_purchase': $body['external_reference'] = 'STORE76'; return $body;
            case 'other_site': $body['site_id'] = 'MLA'; return $body;
            case 'invalid_id': $body['id'] = '123'; return $body;
            case 'payments': break;
            default: $body['status'] = $case;
        }
        $body['payments'] = [];
        return $body;
    }

    private function expectReconciliation(bool $scheduled): void
    {
        $plugin = $this->gateway->mercadopago;
        $plugin->fastPaymentsPostPayment = new \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor($plugin, $this->http, null, $this->lock);
        $hook = \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::RECONCILIATION_HOOK;
        WP_Mock::userFunction('wp_next_scheduled')->once()->with($hook, [75, 'PPORDTESTA', 1])->andReturn(false);
        WP_Mock::userFunction('wp_schedule_single_event')->once()
            ->with(Mockery::type('int'), $hook, [75, 'PPORDTESTA', 1])->andReturn($scheduled);
    }

    /** @dataProvider receiptProvider */
    public function testOrdersCreationRendersOnlyAuthoritativeInstallmentFacts(bool $staleMetadata, bool $interest, bool $installments): void
    {
        if ($staleMetadata) {
            $this->store->seed('mp_transaction_details', '123.00');
            $this->store->seed('mp_installments', '99');
            $this->store->seed('mp_total_paid_amount', '999.00');
        }
        $response = TransactionFixtures::response();
        if (!$interest) $response['total_paid_amount'] = $response['payments'][0]['paid_amount'] = '27';
        if (!$installments) unset($response['payments'][0]['payment_method']['installments']);
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', $response));
        $this->assertSame('success', $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $html = $this->receipt();
        $this->assertSame('', $this->order()->get_meta('mp_transaction_details'));
        $this->assertStringNotContainsString('123,00', $html);
        $this->assertStringNotContainsString('999,00', $html);
        $this->assertStringNotContainsString('10,00', $html, 'The installment amount must not be inferred by division.');
        if ($interest) {
            $this->assertStringContainsString('R$ 30,00', $html);
            $this->assertStringContainsString('R$ 3,00', $html);
            $this->assertSame($installments, strpos($html, '3 Installments') !== false);
            $this->assertStringNotContainsString('installments of', $html);
        } else {
            $this->assertSame('', $html);
        }
        $this->assertSame($installments ? 3 : '', $this->order()->get_meta('mp_installments'));
    }

    public static function receiptProvider(): array
    {
        return [[false, true, true], [true, true, true], [true, false, true], [true, true, false], [false, false, false]];
    }

    public function testAbsentOptionalAmountsDoNotRetainAnotherTransactionsDisplayData(): void
    {
        $this->store->seed('mp_transaction_details', '123.00');
        $this->store->seed('mp_installments', '99');
        $this->store->seed('mp_total_paid_amount', '999.00');
        $body = TransactionFixtures::response('processing', 'in_process');
        unset($body['total_paid_amount'], $body['payments'][0]['paid_amount'], $body['payments'][0]['payment_method']['installments']);
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', $body));
        $this->assertSame('success', $this->publicProcessor()->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        foreach (['mp_transaction_details', 'mp_installments', 'mp_total_paid_amount'] as $key) $this->assertSame('', $this->order()->get_meta($key));
        $this->assertSame('', $this->receipt());
    }

    public function testLegacyPaymentsKeepsItsRecordedInstallmentAmountOnTheReceipt(): void
    {
        $this->gateway->mercadopago->orderMetadata->setSupertokenMetadata($this->order(), [
            'id' => '123', 'installments' => 3, 'transaction_amount' => 27,
            'transaction_details' => ['installment_amount' => 10, 'total_paid_amount' => 30],
        ], (object) ['checkout' => 'custom', 'checkout_type' => 'super_token']);
        $html = $this->receipt();
        $this->assertStringContainsString('R$ 30,00', $html);
        $this->assertStringContainsString('R$ 3,00', $html);
        $this->assertStringContainsString('3 installments of R$ 10,00', $html);
    }

    private function receipt(): string
    {
        $country = new \ReflectionProperty(AbstractGateway::class, 'countryConfigs');
        $country->setAccessible(true);
        $country->setValue($this->gateway, ['currency_symbol' => 'R$']);
        $this->gateway->storeTranslations = ['title_installment_cost' => 'Interest', 'title_installment_total' => 'Total',
            'text_installments' => 'installments of', 'card_installments_label' => 'Installments'];
        $this->gateway->shouldReceive('renderInstallmentsRateDetails')->passthru();
        WP_Mock::userFunction('esc_html')->andReturnUsing(static function ($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); });
        $this->gateway->mercadopago->hooks->template->shouldReceive('getWoocommerceTemplate')->andReturnUsing(static function ($path, $arguments): void {
            extract($arguments, EXTR_SKIP);
            require dirname(__DIR__, 2) . '/templates/' . $path;
        });
        ob_start();
        try {
            $this->gateway->renderInstallmentsRateDetails(75);
            return trim(preg_replace('/\s+/', ' ', strip_tags(ob_get_contents())));
        } finally {
            ob_end_clean();
        }
    }

    /** @dataProvider nonApprovedStateProvider */
    public function testNonApprovedStatesNeverCompleteTheOrder(string $status, string $detail, string $expected): void
    {
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response($status, $detail)));
        $this->assertSame($expected, $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
    }

    public static function nonApprovedStateProvider(): array
    {
        return [['in_review', 'pending_review', 'success'], ['failed', 'processing_error', 'failure'],
            ['processed', 'waiting_capture', 'failure'], ['action_required', 'unsupported_action', 'failure'], ['expired', 'expired', 'failure']];
    }

    public function testTelemetryFailureDoesNotChangeTheFinancialResult(): void
    {
        $this->gateway->datadog->shouldReceive('sendEvent')->andThrow(new \RuntimeException('PRIVATE_SENTINEL'));
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        $checkout = array_replace(TransactionFixtures::checkout(), ['super_token_validation' => 'false']);
        $this->assertSame('success', $this->processor->process($this->gateway, $this->order(), $checkout)['result']);
        $this->assertStringNotContainsString('PRIVATE_SENTINEL', json_encode($this->store->rows));
    }

    public function testConfirmedCreationResetsAFailedOrderToPendingWhileWaitingForNotification(): void
    {
        $this->nativeStatus = 'failed';
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        $this->assertSame('success', $this->processor->process($this->gateway, $this->order(), TransactionFixtures::checkout())['result']);
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertSame(['Synthetic approval'], $this->approvalNotices);
    }


    /** @testWith ["false", "synthetic-flow"]
     *            ["false", null]
     *            ["true", "synthetic-flow"]
     */
    public function testValidationTelemetryPreservesTheSelectedFlowAndUnknownFallback(string $validation, ?string $flow): void
    {
        if ($flow !== null) $this->session['mp_checkout_session_75'] = ['_mp_flow_id' => $flow];
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(201, [], '', TransactionFixtures::response()));
        $checkout = array_replace(TransactionFixtures::checkout(), ['super_token_validation' => $validation]);
        $this->assertSame('success', $this->publicProcessor()->process($this->gateway, $this->order(), $checkout)['result']);
        $events = array_values(array_filter($this->metrics, static function ($event) { return $event[0] === 'super_token_validation_failed'; }));
        $expected = $validation === 'false' ? [['super_token_validation_failed', 'true', 'INCOMPLETE_SUPER_TOKEN_VALIDATION', 'super_token',
            ['site_id' => 'MLB', 'environment' => 'prod', 'cust_id' => '1234', 'sdk_instance_id' => $flow ?? 'Unknown']]] : [];
        $this->assertSame($expected, $events);
    }

}
