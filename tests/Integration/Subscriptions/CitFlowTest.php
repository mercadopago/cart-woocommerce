<?php

namespace MercadoPago\Woocommerce\Tests\Integration\Subscriptions;

use MercadoPago\Woocommerce\Api\Http\HttpResponse as Response;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Helpers\AutomaticPaymentsClient;
use MercadoPago\Woocommerce\Libraries\Logs\Transports\File;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use MercadoPago\Woocommerce\Tests\Mocks\MercadoPagoMock;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * Integration tests for the CIT (Customer Initiated Transaction) flow.
 *
 * Covers the first payment of a subscription: checkout -> AP v2 CIT -> metadata persistence.
 * Uses fixture JSON responses from ./fixtures/ to simulate the AP v2 API.
 *
 * Tests invoke process_subscription_initial_payment() directly (bypassing the routing
 * logic tested in CustomGatewaySubscriptionsTest) to avoid static method mocking issues.
 *
 * AC-3 Datadog Validation Strategy:
 * - The handler (gateway) does NOT call Datadog directly for CIT operations
 * - Datadog mp_api_error metrics are instrumented automatically by {@see Requester}
 * - This is validated in {@see RequesterTest} with 15+ scenarios covering success (no metric)
 *   and failure cases (mp_api_error with correct status codes)
 * - These integration tests verify that the handler correctly delegates to AutomaticPaymentsClient
 *   and does not emit duplicate metrics
 *
 * @spec feat-001 US-3, US-6, US-7 | DD-1, DD-3, DD-7
 * @covers \MercadoPago\Woocommerce\Gateways\CustomGateway::process_subscription_initial_payment
 * @covers \MercadoPago\Woocommerce\Helpers\AutomaticPaymentsClient::cit
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CitFlowTest extends TestCase
{
    /**
     * @var Mockery\MockInterface|CustomGateway
     */
    private $gateway;

    /**
     * @var Mockery\MockInterface|Datadog
     */
    private $datadogMock;

    protected function setUp(): void
    {
        parent::setUp();
        WP_Mock::setUp();

        if (!function_exists('wcs_get_subscriptions_for_order')) {
            require_once __DIR__ . '/../../Mocks/WcsStubs.php';
        }

        $this->gateway = Mockery::mock(CustomGateway::class)
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();

        $this->gateway->mercadopago = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        MercadoPagoMock::mockTranslations($this->gateway, ['storeTranslations', 'adminTranslations']);

        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')->byDefault()->andReturn('TEST-public-key');
        $this->gateway->mercadopago->sellerConfig
            ->shouldReceive('getCredentialsAccessToken')->byDefault()->andReturn('TEST-access-token');
        $this->gateway->mercadopago->storeConfig
            ->shouldReceive('getProductionMode')->byDefault()->andReturn('yes');

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setIsProductionModeData')->byDefault();
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setUsedGatewayData')->byDefault();
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setCurrencyRatioData')->byDefault();
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setCustomMetadata')->byDefault();

        $this->datadogMock = Mockery::mock(Datadog::class);
        $this->gateway->datadog = $this->datadogMock;

        $this->gateway->settings = [
            'currency_conversion' => 'no',
            'enabled'             => 'yes',
            'title'               => 'Test Gateway',
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wcs_subscriptions'], $GLOBALS['__wcs_subs_for_order']);
        Mockery::close();
        WP_Mock::tearDown();
        parent::tearDown();
    }

    /**
     * Loads a stub JSON file as an associative array.
     *
     * The handler casts Response::getData() to array at the top level, so nested
     * objects become arrays. We load as assoc array for consistency in assertions.
     */
    private function loadStubAsArray(string $name): array
    {
        $path = __DIR__ . "/fixtures/{$name}.json";
        return json_decode(file_get_contents($path), true);
    }

    /**
     * Loads a stub JSON file as stdClass (for Response::setData()).
     *
     * Response::getData() returns what was set, then handler casts to array.
     * Using stdClass at top level with array children mimics real behavior.
     */
    private function loadStub(string $name): object
    {
        $path = __DIR__ . "/fixtures/{$name}.json";
        $data = json_decode(file_get_contents($path), true);
        return (object) $data;
    }

    /**
     * Creates a Response mock with the given status and data.
     */
    private function makeResponse(int $status, object $data): Response
    {
        $response = new Response();
        $response->setStatus($status);
        $response->setData($data);
        return $response;
    }

    /**
     * Creates a WC_Order mock with common expectations.
     */
    private function makeOrderMock(int $orderId): Mockery\MockInterface
    {
        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('get_id')->andReturn($orderId);
        $order->shouldReceive('get_billing_country')->andReturn('BR');
        $order->shouldReceive('get_billing_state')->andReturn('SP');
        $order->shouldReceive('get_currency')->andReturn('BRL');
        $order->shouldReceive('get_items')->andReturn([]);
        $order->shouldReceive('get_total')->andReturn(49.90);
        $order->shouldReceive('update_status')->byDefault()->andReturnTrue();
        $order->shouldReceive('save')->byDefault();
        return $order;
    }

    /**
     * Creates a WC_Subscription mock.
     */
    private function makeSubscriptionMock(int $subId): Mockery\MockInterface
    {
        $subscription = Mockery::mock(\WC_Subscription::class);
        $subscription->shouldReceive('get_id')->andReturn($subId);
        $subscription->shouldReceive('get_billing_interval')->andReturn(1);
        $subscription->shouldReceive('get_billing_period')->andReturn('month');
        return $subscription;
    }

    /**
     * Invokes the private process_subscription_initial_payment() method via reflection.
     */
    private function invokeInitialPayment(\WC_Order $order): array
    {
        $reflection = new \ReflectionClass(CustomGateway::class);
        $method     = $reflection->getMethod('process_subscription_initial_payment');
        $method->setAccessible(true);
        return $method->invoke($this->gateway, $order);
    }

    /**
     * A paid CIT keeps the existing webhook completion flow.
     * AC-3: Handler does NOT emit Datadog metrics directly (delegated to Requester layer).
     */
    public function testPaidCitApprovedPersistsMetadataAndKeepsWebhookFlow(): void
    {
        $orderId = 101;
        $subId   = 789;
        $stubArr = $this->loadStubAsArray('cit-approve');
        $stub    = $this->loadStub('cit-approve');

        $order        = $this->makeOrderMock($orderId);
        $subscription = $this->makeSubscriptionMock($subId);

        $order->shouldReceive('get_checkout_order_received_url')
            ->andReturn('https://store.test/order-received');
        $order->shouldNotReceive('payment_complete');
        $this->gateway->mercadopago->storeConfig->shouldReceive('isProductionMode')->andReturn(true);
        $order->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1);
        $order->shouldReceive('update_meta_data')->with(Mockery::pattern('/^_mp_attempt_payment_/'), Mockery::type('array'))->once();
        $order->shouldReceive('save_meta_data')->once();

        $GLOBALS['__wcs_subscriptions'] = [$subscription];

        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('resolveAccessToken')
            ->once()
            ->andReturn('TEST-preapproval-token');

        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('setSubscriptionMeta')
            ->once()->with($subscription, '_mp_subscription_id', 'CPP-WSUB-1001');
        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('setSubscriptionMeta')
            ->once()->with($subscription, '_mp_customer_id', 'MOCK-CUST-2001');
        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('setSubscriptionMeta')
            ->once()->with($subscription, '_mp_active_card_id', '9876543210');
        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('setSubscriptionMeta')
            ->once()->with($subscription, '_mp_active_card_last_four', '6351');
        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('setSubscriptionMeta')
            ->once()->with($subscription, '_mp_active_card_brand', 'master');
        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('setSubscriptionMeta')
            ->once()->with($subscription, '_mp_subscription_created_at', Mockery::type('string'));

        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('mapApiErrorToUserMessage')
            ->byDefault()
            ->andReturn('Erro genérico');

        $this->gateway->mercadopago->automaticPaymentsClient
            ->shouldReceive('cit')
            ->once()
            ->andReturn($this->makeResponse(201, $stub));

        $this->datadogMock->shouldNotReceive('sendEvent');

        // handleResponseStatus() approved path
        $this->gateway->mercadopago->helpers->cart->shouldReceive('emptyCart')->byDefault()->andReturnNull();
        $this->gateway->mercadopago->helpers->url->shouldReceive('validateGetVar')->byDefault()->andReturn(false);
        $this->gateway->mercadopago->orderStatus->shouldReceive('getOrderStatusMessage')->byDefault()->andReturn('Aprovado');
        $this->gateway->mercadopago->helpers->notices->shouldReceive('storeApprovedStatusNotice')->byDefault()->andReturnNull();
        $this->gateway->mercadopago->orderStatus->shouldReceive('setOrderStatus')->byDefault()->andReturnNull();

        $this->gateway->shouldReceive('getCheckoutFormData')
            ->once()
            ->andReturn(['token' => 'tok_123', 'payment_method_id' => 'master', 'doc_number' => '12345678909']);

        $this->gateway->shouldReceive('buildCitPayload')
            ->once()
            ->andReturn(['token' => 'tok_123', 'transaction' => ['amount' => 49.90, 'external_reference' => 'WC-101', 'currency' => 'BRL']]);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setCustomMetadata')
            ->once()
            ->with($order, Mockery::on(fn($data) => ($data['id'] ?? null) === $stubArr['payment']['id']));

        $result = $this->invokeInitialPayment($order);

        $this->assertSame('success', $result['result']);
        $this->assertSame('https://store.test/order-received', $result['redirect']);
    }

    /**
     * A complete approved ZDA response persists its identifiers before
     * payment_complete() and finishes without the generic pending/webhook path.
     */
    public function testZeroDollarCitApprovedCompletesSynchronouslyAfterPersistingMetadata(): void
    {
        $orderId = 104;
        $subId   = 790;
        $stubArr = $this->loadStubAsArray('cit-zda-approve');
        $stub    = $this->loadStub('cit-zda-approve');

        $order        = $this->makeOrderMock($orderId);
        $subscription = $this->makeSubscriptionMock($subId);
        $metadataPersisted = false;

        $order->shouldReceive('get_checkout_order_received_url')
            ->once()
            ->andReturn('https://store.test/order-received');
        $order->shouldReceive('payment_complete')
            ->once()
            ->with($stubArr['payment']['id'])
            ->andReturnUsing(function () use (&$metadataPersisted) {
                $this->assertTrue($metadataPersisted, 'Payment metadata must be persisted before payment_complete().');
                return true;
            });

        $GLOBALS['__wcs_subscriptions'] = [$subscription];

        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('resolveAccessToken')
            ->once()
            ->andReturn('TEST-preapproval-token');

        $expectedMetas = [
            '_mp_subscription_id'       => $stubArr['subscription']['id'],
            '_mp_customer_id'           => $stubArr['customer']['id'],
            '_mp_active_card_id'        => $stubArr['card']['id'],
            '_mp_active_card_last_four' => $stubArr['card']['last_four_digits'],
            '_mp_active_card_brand'     => $stubArr['card']['payment_method'],
        ];
        foreach ($expectedMetas as $key => $value) {
            $this->gateway->mercadopago->subscriptionsHelper
                ->shouldReceive('setSubscriptionMeta')
                ->once()
                ->with($subscription, $key, $value);
        }
        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('setSubscriptionMeta')
            ->once()
            ->with($subscription, '_mp_subscription_created_at', Mockery::type('string'));

        $this->gateway->mercadopago->automaticPaymentsClient
            ->shouldReceive('cit')
            ->once()
            ->andReturn($this->makeResponse(201, $stub));

        $this->gateway->shouldReceive('getCheckoutFormData')
            ->once()
            ->andReturn(['token' => 'tok_zda_123', 'payment_method_id' => 'visa']);
        $this->gateway->shouldReceive('buildCitPayload')
            ->once()
            ->andReturn(['token' => 'tok_zda_123', 'transaction' => ['amount' => 0.0]]);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setCustomMetadata')
            ->once()
            ->with($order, Mockery::on(fn($payment) => ($payment['id'] ?? null) === $stubArr['payment']['id']))
            ->andReturnUsing(function () use (&$metadataPersisted): void {
                $metadataPersisted = true;
            });

        $this->gateway->mercadopago->helpers->cart->shouldReceive('emptyCart')->once();
        $this->gateway->mercadopago->helpers->url->shouldReceive('validateGetVar')->byDefault()->andReturn(false);
        $this->gateway->mercadopago->orderStatus->shouldReceive('getOrderStatusMessage')->once()->andReturn('Aprovado');
        $this->gateway->mercadopago->helpers->notices->shouldReceive('storeApprovedStatusNotice')->once();
        $this->gateway->mercadopago->orderStatus->shouldNotReceive('setOrderStatus');
        $this->datadogMock->shouldNotReceive('sendEvent');

        $result = $this->invokeInitialPayment($order);

        $this->assertSame('success', $result['result']);
        $this->assertSame('https://store.test/order-received', $result['redirect']);
    }

    /**
     * AC-2: CIT rejected -> order stays pending, user sees friendly message.
     * AC-3: Handler does NOT emit Datadog metrics directly (Requester emits mp_api_error
     *       automatically when it receives 4xx/5xx - tested in RequesterTest).
     */
    public function testCitRejectedKeepsOrderPendingWithFriendlyMessage(): void
    {
        $orderId = 102;
        $subId   = 790;
        $stubArr = $this->loadStubAsArray('cit-reject-422');

        $order        = $this->makeOrderMock($orderId);
        $subscription = $this->makeSubscriptionMock($subId);

        $order->shouldNotReceive('payment_complete');
        $order->shouldNotReceive('update_meta_data');
        $order->shouldNotReceive('save');

        $GLOBALS['__wcs_subscriptions'] = [$subscription];

        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('resolveAccessToken')
            ->once()
            ->andReturn('TEST-preapproval-token');

        $rejectedData = (object) [
            'payment' => [
                'id'            => null,
                'status'        => 'rejected',
                'status_detail' => 'cc_rejected_other_reason',
            ],
            'subscription' => ['id' => 'CPP-WSUB-XXX'],
            'error'        => $stubArr['error'],
        ];

        $this->gateway->mercadopago->automaticPaymentsClient
            ->shouldReceive('cit')
            ->once()
            ->andReturn($this->makeResponse(422, $rejectedData));

        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('mapApiErrorToUserMessage')
            ->once()
            ->andReturn('Pagamento recusado pelo emissor do cartão.');

        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with('Pagamento recusado pelo emissor do cartão.', 'error');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->once()
            ->with('pay_for_order')
            ->andReturn(false);

        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->gateway->shouldReceive('getCheckoutFormData')
            ->once()
            ->andReturn(['token' => 'tok_456', 'payment_method_id' => 'visa', 'doc_number' => '98765432100']);

        $this->gateway->shouldReceive('buildCitPayload')
            ->once()
            ->andReturn(['token' => 'tok_456']);

        $result = $this->invokeInitialPayment($order);

        $this->assertSame('fail', $result['result']);
        $this->assertStringContainsString('recusado', $result['message']);
    }

    /**
     * A ZDA 2xx without subscription.id must cross the real client boundary so
     * the gateway can emit its stable reason and use the controlled failure adapter.
     */
    public function testIncompleteZeroDollarCitReachesGatewayControlledFailure(): void
    {
        $orderId = 103;
        $subId   = 791;

        WP_Mock::userFunction('wp_is_mobile')->andReturn(false);

        $order        = $this->makeOrderMock($orderId);
        $subscription = $this->makeSubscriptionMock($subId);

        $order->shouldNotReceive('payment_complete');

        $GLOBALS['__wcs_subscriptions'] = [$subscription];

        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('resolveAccessToken')
            ->once()
            ->andReturn('TEST-preapproval-token');
        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('buildCitSeed')
            ->once()
            ->with($order, 'tok_zda_incomplete')
            ->andReturn('cit:103:zda-incomplete');
        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('generateIdempotencyKey')
            ->once()
            ->with('cit:103:zda-incomplete')
            ->andReturn('idem-zda-incomplete');
        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldNotReceive('setSubscriptionMeta');

        $response = $this->makeResponse(201, (object) [
            'payment'       => ['id' => 'PAY-ZDA-INCOMPLETE', 'status' => 'approved'],
            'subscription'  => [],
            'customer'      => ['id' => 'CUST-ZDA-INCOMPLETE'],
            'card'          => ['id' => 'CARD-ZDA-INCOMPLETE'],
            'profile'       => ['id' => 'PROFILE-ZDA-INCOMPLETE', 'status' => 'active'],
            'three_ds_info' => null,
        ]);

        $this->gateway->mercadopago->helpers->requester
            ->shouldReceive('post')
            ->once()
            ->with(
                Mockery::on(fn($path) => str_ends_with($path, '/intents/cit')),
                Mockery::type('array'),
                Mockery::type('array')
            )
            ->andReturn($response);

        $this->gateway->mercadopago->automaticPaymentsClient = new AutomaticPaymentsClient(
            $this->gateway->mercadopago->helpers->requester,
            $this->gateway->mercadopago->subscriptionsHelper,
            $this->gateway->mercadopago->logs
        );

        $logFile = Mockery::mock(File::class);
        $logFile->shouldReceive('info')->byDefault();
        $this->gateway->mercadopago->logs->file = $logFile;

        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->gateway->shouldReceive('getCheckoutFormData')
            ->once()
            ->andReturn(['token' => 'tok_zda_incomplete', 'payment_method_id' => 'amex']);

        $this->gateway->shouldReceive('buildCitPayload')
            ->once()
            ->andReturn([
                'token'       => 'tok_zda_incomplete',
                'transaction' => ['amount' => 0.0],
            ]);

        $this->gateway->storeTranslations['wcs_cit_failed_generic'] = 'Não foi possível ativar sua assinatura.';
        $logFile
            ->shouldReceive('warning')
            ->once()
            ->with(
                'op=cit step=zda_contract_violation reason=subscription_id_missing http_status=201 order_id=103',
                CustomGateway::LOG_SOURCE
            );
        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with('Não foi possível ativar sua assinatura.', 'error');
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('validateGetVar')
            ->once()
            ->with('pay_for_order')
            ->andReturn(false);
        $this->gateway->mercadopago->helpers->cart->shouldNotReceive('emptyCart');
        $this->gateway->mercadopago->orderMetadata->shouldNotReceive('setCustomMetadata');
        $order->shouldNotReceive('get_checkout_order_received_url');

        $result = $this->invokeInitialPayment($order);

        $this->assertSame('fail', $result['result']);
        $this->assertSame('', $result['redirect']);
        $this->assertSame('Não foi possível ativar sua assinatura.', $result['message']);
    }

    /**
     * When currency_conversion is active and getRatio() returns an invalid value (≤ 0),
     * _currency_ratio must NOT be saved AND a warning must be logged — both conditions
     * together prove the else branch was taken and remains observable.
     *
     * Uses a fresh File mock to avoid conflict with the base warning expectation
     * registered by MercadoPagoMock::setMocksForLogFunctions in setUp.
     */
    public function testCurrencyRatioSkipLogsWarningWhenRatioIsInvalid(): void
    {
        $this->gateway->settings['currency_conversion'] = 'yes';

        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getRatio')
            ->once()
            ->andReturn(0.0);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setCurrencyRatioData')
            ->never();

        $logFile = Mockery::mock(File::class);
        $logFile->shouldReceive('error')->byDefault();
        $logFile->shouldReceive('info')->byDefault();
        $logFile->shouldReceive('debug')->byDefault();
        $logFile->shouldReceive('notice')->byDefault();
        $logFile->shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $msg) => str_contains($msg, 'currency_ratio_skipped'));
        $this->gateway->mercadopago->logs->file = $logFile;

        $order        = $this->makeOrderMock(998);
        $subscription = $this->makeSubscriptionMock(887);

        $GLOBALS['__wcs_subscriptions'] = [$subscription];

        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('resolveAccessToken')
            ->andReturn('');

        // Access token is intentionally empty here — the currency ratio check (what this
        // test validates) runs before the token check. The subsequent token check now throws;
        // we catch it so the Mockery expectation on warning() can be verified in tearDown.
        try {
            $this->invokeInitialPayment($order);
        } catch (\MercadoPago\Woocommerce\Exceptions\InvalidCheckoutDataException $e) {
            // expected — token is empty; not what this test is asserting
        }

        $this->addToAssertionCount(1);
    }

    /**
     * A successful payment-time retry must replace the constructor's 1.0 UI fallback,
     * because buildCitPayload() converts payment items using the gateway ratio property.
     * The same fresh ratio must also be persisted as order metadata.
     */
    public function testCurrencyRatioRetryRefreshesInitialFallbackUsedByPayload(): void
    {
        $this->gateway->settings['currency_conversion'] = 'yes';

        $ratio         = 5.177;
        $ratioAttempts = 0;
        $this->gateway->mercadopago->helpers->currency
            ->shouldReceive('getRatio')
            ->twice()
            ->with($this->gateway)
            ->andReturnUsing(function () use (&$ratioAttempts, $ratio) {
                if (++$ratioAttempts === 1) {
                    throw new \Exception('Temporary currency conversion failure');
                }

                return $ratio;
            });

        $initialRatioMethod = new \ReflectionMethod(
            \MercadoPago\Woocommerce\Gateways\AbstractGateway::class,
            'getInitialCurrencyRatio'
        );
        $initialRatioMethod->setAccessible(true);
        $initialRatio = $initialRatioMethod->invoke($this->gateway);

        $ratioProperty = new \ReflectionProperty(CustomGateway::class, 'ratio');
        $ratioProperty->setAccessible(true);
        $ratioProperty->setValue($this->gateway, $initialRatio);

        $this->assertSame(1.0, $initialRatio);

        $this->gateway->shouldAllowMockingProtectedMethods();
        $this->gateway->shouldReceive('sendAmountCurrencyErrorMetric')
            ->once()
            ->with(null, 0.0, 'Temporary currency conversion failure');
        $this->gateway->mercadopago->helpers->cart->shouldNotReceive('isAvailable');
        $this->assertSame('', $this->gateway->getFeeTitle());
        $this->assertSame(1, $ratioAttempts);

        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(999);
        $subscription = $this->makeSubscriptionMock(888);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setCurrencyRatioData')
            ->once()
            ->with($order, $ratio);

        $GLOBALS['__wcs_subscriptions'] = [$subscription];

        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('resolveAccessToken')
            ->andReturn('');
        $this->gateway->mercadopago->logs->file->shouldReceive('error')->byDefault();

        // Access token is intentionally empty — currency ratio is set before the token check.
        // Catch the subsequent InvalidCheckoutDataException so Mockery can verify ->once() in tearDown.
        try {
            $this->invokeInitialPayment($order);
        } catch (\MercadoPago\Woocommerce\Exceptions\InvalidCheckoutDataException $e) {
            // expected — token is empty; not what this test is asserting
        }

        $this->assertSame($ratio, $ratioProperty->getValue($this->gateway));
        $this->assertSame(2, $ratioAttempts);

        $product = Mockery::mock(\WC_Product::class);
        $product->shouldReceive('get_description')->andReturn('Assinatura mensal');
        $product->shouldReceive('get_image_id')->andReturn(0);

        $item = Mockery::mock(\WC_Order_Item::class);
        $item->shouldReceive('get_product')->andReturn($product);
        $item->shouldReceive('get_name')->andReturn('Assinatura mensal');
        $item->shouldReceive('get_product_id')->andReturn(123);
        $item->shouldReceive('get_quantity')->andReturn(1);
        $item->shouldReceive('get_total')->andReturn(10.00);
        $item->shouldReceive('get_total_tax')->andReturn(0.0);

        $order->shouldReceive('get_items')->andReturn([$item]);
        $order->shouldReceive('get_shipping_total')->andReturn(0.0);
        $order->shouldReceive('get_shipping_tax')->andReturn(0.0);
        $order->shouldReceive('get_fees')->andReturn([]);
        $order->shouldReceive('get_billing_email')->andReturn('buyer@example.com');
        $order->shouldReceive('get_billing_first_name')->andReturn('Ana');
        $order->shouldReceive('get_billing_last_name')->andReturn('Silva');
        $order->shouldReceive('get_billing_country')->andReturn('BR');
        $order->shouldReceive('get_billing_state')->andReturn('SP');
        $order->shouldReceive('get_billing_phone')->andReturn('11999999999');
        $order->shouldReceive('get_billing_address_1')->andReturn('Rua Teste, 123');
        $order->shouldReceive('get_billing_city')->andReturn('São Paulo');
        $order->shouldReceive('get_billing_postcode')->andReturn('01310-100');

        $countryConfigsProperty = new \ReflectionProperty(CustomGateway::class, 'countryConfigs');
        $countryConfigsProperty->setAccessible(true);
        $countryConfigsProperty->setValue($this->gateway, ['currency' => 'BRL', 'sponsor_id' => null]);

        $this->gateway->mercadopago->storeConfig->shouldReceive('getStoreCategory')->andReturn('others');
        $this->gateway->mercadopago->storeConfig->shouldReceive('getStoreName')->andReturn('Minha Loja');
        $this->gateway->mercadopago->storeConfig->shouldReceive('getCustomDomain')->andReturn('');
        $this->gateway->mercadopago->storeConfig->shouldReceive('getCustomDomainOptions')->andReturn('no');
        $this->gateway->mercadopago->helpers->strings->shouldReceive('sanitizeAndTruncateText')->andReturnArg(0);
        $this->gateway->mercadopago->woocommerce->shouldReceive('api_request_url')->andReturn('https://store.test/webhook');
        WP_Mock::userFunction('wp_get_attachment_url')->andReturn('');
        WP_Mock::userFunction('get_site_url')->andReturn('https://store.test');
        WP_Mock::userFunction('get_option')->byDefault()->andReturn('WC-');

        $payload = $this->gateway->buildCitPayload($order, $subscription, ['token' => 'tok_cit']);

        $this->assertSame(51.77, $payload['transaction']['amount']);
        $this->assertSame('51.77', $payload['additional_info']['items'][0]['unit_price']);

        // Mockery::close() in tearDown enforces the ->once() expectation above.
        $this->addToAssertionCount(1);
    }

    /**
     * Edge case: AP v2 returns approved status but without an 'id' field in payment.
     * setCustomMetadata receives the partial payment array: extractPaymentId returns null,
     * _Mercado_Pago_Payment_IDs is not written (field left empty).
     * Probability is minimal (AP v2 always returns id on 2xx approved), but the test
     * documents and guards the known behaviour of null-safe extractPaymentId.
     */
    public function testCitWithMissingPaymentIdDoesNotSetPaymentIds(): void
    {
        $orderId      = 997;
        $subId        = 886;
        $stubArr      = $this->loadStubAsArray('cit-approve');
        $stub         = $this->loadStub('cit-approve');

        // Override payment to have status=approved but no id.
        $partialPayment = (object) array_merge(
            (array) $stub,
            ['payment' => ['status' => 'approved']] // no 'id'
        );

        $order        = $this->makeOrderMock($orderId);
        $subscription = $this->makeSubscriptionMock($subId);

        $order->shouldReceive('get_checkout_order_received_url')
            ->andReturn('https://store.test/order-received');
        $GLOBALS['__wcs_subscriptions'] = [$subscription];

        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('resolveAccessToken')->once()->andReturn('TEST-preapproval-token');
        $this->gateway->mercadopago->subscriptionsHelper
            ->shouldReceive('setSubscriptionMeta')->byDefault();

        $this->gateway->mercadopago->automaticPaymentsClient
            ->shouldReceive('cit')->once()
            ->andReturn($this->makeResponse(200, $partialPayment));

        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->gateway->mercadopago->helpers->cart->shouldReceive('emptyCart')->byDefault();
        $this->gateway->mercadopago->helpers->url->shouldReceive('validateGetVar')->byDefault()->andReturn(false);
        $this->gateway->mercadopago->orderStatus->shouldReceive('getOrderStatusMessage')->byDefault()->andReturn('OK');
        $this->gateway->mercadopago->helpers->notices->shouldReceive('storeApprovedStatusNotice')->byDefault();
        $this->gateway->mercadopago->orderStatus->shouldReceive('setOrderStatus')->byDefault();

        $this->gateway->shouldReceive('getCheckoutFormData')->once()
            ->andReturn(['token' => 'tok_partial', 'payment_method_id' => 'visa', 'doc_number' => '12345678900']);
        $this->gateway->shouldReceive('buildCitPayload')->once()
            ->andReturn(['token' => 'tok_partial']);

        // setCustomMetadata called with partial data — extractPaymentId returns null
        // → _Mercado_Pago_Payment_IDs not written.
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setCustomMetadata')
            ->once()
            ->with($order, ['status' => 'approved']);

        $this->gateway->mercadopago->logs->file->shouldReceive('info')->byDefault();
        $order->shouldReceive('update_status')->byDefault()->andReturnTrue();

        $result = $this->invokeInitialPayment($order);

        $this->assertSame('success', $result['result']);
    }
}
