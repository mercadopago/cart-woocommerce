<?php

namespace MercadoPago\Woocommerce\Tests\Notification;

use Exception;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Exceptions\OrderStatusLockException;
use MercadoPago\Woocommerce\Exceptions\PixCompletionException;
use MercadoPago\Woocommerce\Exceptions\TransactionLockBusyException;
use MercadoPago\Woocommerce\Interfaces\MercadoPagoGatewayInterface;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Notification\CoreNotification;
use MercadoPago\Woocommerce\Notification\WebhookNotification;
use MercadoPago\Woocommerce\Order\PixStatusRetry;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Libraries\Logs\Transports\File;
use MercadoPago\Woocommerce\Notification\AbstractNotification;
use MercadoPago\Woocommerce\Notification\IpnNotification;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Tests\Traits\WoocommerceMock;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;
use WC_Order;

class AbstractNotificationTest extends TestCase
{
    use \MercadoPago\Woocommerce\Tests\Traits\TransactionMetadataMock;
    use WoocommerceMock;
    use MockeryPHPUnitIntegration;

    /** @var MockInterface|IpnNotification */
    private $notification;

    /** @var MockInterface|File */
    private $file;

    public function setUp(): void
    {
        $this->notification = Mockery::mock(IpnNotification::class)->makePartial();
        $this->file = Mockery::mock(File::class);
        $this->notification->logs = Mockery::mock(Logs::class);
        $this->notification->logs->file = $this->file;
        $this->notification->gateway = Mockery::mock(MercadoPagoGatewayInterface::class);
    }

    public function testHandleReceivedNotificationLogsReceivedData(): void
    {
        $data = [];

        $this->file->shouldReceive('info')
            ->once()
            ->with('Received data content', AbstractNotification::class, $data);
        $this->file->shouldReceive('error')
            ->once()
            ->with('No ID or TOPIC param in Request IPN', IpnNotification::class, $data);
        $this->notification->shouldReceive('setResponse')
            ->once()
            ->with(422, 'No ID or TOPIC param in Request IPN');

        $this->notification->handleReceivedNotification($data);
    }

    public function testProcessStatusDelegatesToOrderStatus(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $data = ['status' => 'approved'];
        $gatewayClass = get_class($this->notification->gateway);
        $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $this->notification->orderStatus->shouldReceive('verifyNotification')->byDefault();
        $this->notification->orderStatus->shouldReceive('processStatus')
            ->once()
            ->with('approved', $data, $order, $gatewayClass, 'ipn')
            ->andReturn(true);

        $this->assertTrue($this->notification->processStatus('approved', $order, $data));
    }

    public function testUpdateMetaWritesOrderMetadata(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $order->shouldReceive('update_meta_data')
            ->once()
            ->with('_notification_status', 'approved');

        $this->notification->updateMeta($order, '_notification_status', 'approved');
    }

    public function testLegacyNotificationSnapshotPreservesOrdersPaymentReferences(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_meta')->with('_Mercado_Pago_Payment_IDs', false)->andReturn(['123, PPPAYTESTA']);
        $order->shouldReceive('update_meta_data')->once()->with('_Mercado_Pago_Payment_IDs', '456, PPPAYTESTA');
        $this->notification->updateMeta($order, '_Mercado_Pago_Payment_IDs', '456');
    }

    public function testSetResponseSendsJsonPayloadAndStatus(): void
    {
        $response = ['status' => 202, 'message' => 'Notification accepted'];
        \WP_Mock::userFunction('wp_send_json')
            ->once()
            ->with($response, 202);

        $this->notification->setResponse(202, 'Notification accepted');
    }

    /**
     * @testWith ["WC-"]
     *           [""]
     */
    public function testHandleSuccessfulRequestPassesOrderToHandler(string $prefix): void
    {
        $data = ['external_reference' => $prefix . '84'];
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        // Legacy notifications only skip Smart Pix Orders contracts (Smart Pix epic).
        $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $this->notification->orderStatus->shouldReceive('verifyNotification')->byDefault();
        $this->notification->orderStatus->shouldReceive('isOwnedBySmartPixOrders')->with($order)->andReturn(false);
        $order->shouldReceive('get_id')->once()->andReturn(84);

        \WP_Mock::userFunction('get_option')
            ->once()
            ->with('_mp_store_identificator', 'WC-')
            ->andReturn($prefix);
        \WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(84)
            ->andReturn($order);

        $this->file->shouldReceive('info')->twice()->withAnyArgs();
        $this->notification->shouldReceive('handleSuccessfulRequestInternal')
            ->once()
            ->with($data, $order);

        $this->notification->handleSuccessfulRequest($data);
    }

    public static function prefixCollisionCandidates(): array
    {
        return [[false], [true]];
    }

    /** @dataProvider prefixCollisionCandidates */
    public function testPrefixCollisionVerifiesTheOriginalAttemptBeforeDispatch(bool $smartPixCandidate): void
    {
        $data = ['external_reference' => 'WC-142', 'payments' => [['id' => 81]]];
        $wrong = Mockery::mock(WC_Order::class);
        $original = Mockery::mock(WC_Order::class);
        $wrong->shouldReceive('get_id')->andReturn(142);
        $original->shouldReceive('get_id')->andReturn(42);
        $original->shouldReceive('get_meta')->with('_mp_attempt_payment_' . hash('sha256', '81'))
            ->andReturn(['order_id' => '42', 'reference' => 'WC-142']);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')->once()->with(142)->andReturn($wrong);
        \WP_Mock::userFunction('wc_get_orders')->once()->andReturn([$original]);
        $status = $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $status->shouldReceive('isOwnedBySmartPixOrders')->with($wrong)->andReturn($smartPixCandidate);
        $status->shouldReceive('isOwnedBySmartPixOrders')->with($original)->andReturn(false);
        $arguments = $smartPixCandidate ? [$wrong, $data, true] : [$wrong, $data];
        $status->shouldReceive('verifyNotification')->once()->with(...$arguments)->andThrow(new \DomainException());
        $status->shouldReceive('verifyNotification')->once()->with($original, $data);
        $this->file->shouldReceive('info');
        $this->notification->shouldReceive('handleSuccessfulRequestInternal')->once()->with($data, $original);
        $this->notification->handleSuccessfulRequest($data);
        $this->addToAssertionCount(1);
    }

    public static function rejectedNotifications(): array
    {
        return [
            'direct' => [
                ['id' => 381, 'status' => 'approved', 'payer' => ['email' => 'buyer@example.test']],
                ['status' => 'approved', 'payment_ids' => ['381']],
            ],
            'merchant order' => [
                ['id' => 99, 'payments' => [['id' => '381'], ['id' => 382]], 'status' => 'pending'],
                ['status' => 'pending', 'payment_ids' => ['381', '382']],
            ],
            'core details take precedence' => [
                ['payments_details' => [['id' => '381'], ['id' => ['unexpected']]], 'payments' => [['id' => 2]]],
                ['payment_ids' => ['381']],
            ],
            'invalid fields' => [['id' => false, 'status' => "pending\ninvalid"], []],
            'bounded details' => [
                ['payments_details' => array_map(static fn ($id) => ['id' => $id], range(1, 12))],
                ['payment_ids' => array_map('strval', range(1, 10))],
            ],
        ];
    }

    /** @dataProvider rejectedNotifications */
    public function testHandleSuccessfulRequestSendsTerminal422WhenHandlerThrows(array $notice, array $expectedLog): void
    {
        $data = ['external_reference' => 'WC-84'] + $notice;
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        // Legacy notifications only skip Smart Pix Orders contracts (Smart Pix epic).
        $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $this->notification->orderStatus->shouldReceive('verifyNotification')->byDefault();
        $this->notification->orderStatus->shouldReceive('isOwnedBySmartPixOrders')->with($order)->andReturn(false);
        $order->shouldReceive('get_id')->once()->andReturn(84);
        $response = null;
        $status = null;
        $requestTerminated = new \Error('wp_send_json terminated the request');

        \WP_Mock::userFunction('get_option')
            ->once()
            ->with('_mp_store_identificator', 'WC-')
            ->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(84)
            ->andReturn($order);
        \WP_Mock::userFunction('wp_send_json')
            ->once()
            ->andReturnUsing(static function ($payload, $statusCode) use (&$response, &$status, $requestTerminated): void {
                $response = $payload;
                $status = $statusCode;

                // WordPress sends the response and terminates instead of returning.
                throw $requestTerminated;
            });

        $this->file->shouldReceive('info')->twice()->withAnyArgs();
        $this->file->shouldReceive('error')->once()
            ->with('processing failed', get_class($this->notification), ['external_reference' => 'WC-84'] + $expectedLog);
        $this->notification->shouldReceive('handleSuccessfulRequestInternal')
            ->once()
            ->with($data, $order)
            ->andThrow(new Exception('processing failed'));

        try {
            $this->notification->handleSuccessfulRequest($data);
            $this->fail('The JSON response must terminate the notification request.');
        } catch (\Error $termination) {
            $this->assertSame($requestTerminated, $termination);
        }

        $this->assertSame(422, $status);
        $this->assertIsArray($response);
        $this->assertSame(422, $response['status']);
        $this->assertArrayHasKey('message', $response);
        $this->assertSame('Notification could not be processed', $response['message']);
    }

    /**
     * @return array<string, array{0: \Throwable}>
     */
    public function pixContentionProvider(): array
    {
        return [
            'lock busy'          => [new OrderStatusLockException('busy')],
            'lock unavailable'   => [new OrderStatusLockException('unavailable')],
            'completion failed'  => [new PixCompletionException('Pix payment completion failed')],
        ];
    }

    /**
     * @dataProvider pixContentionProvider
     */
    public function testPixContentionPersistsARetryAndAnswersARecoverable503(\Throwable $contention): void
    {
        global $mercadopago;
        $previous = $mercadopago ?? null;
        $retry = Mockery::mock(PixStatusRetry::class);
        $mercadopago = (object) ['pixStatusRetry' => $retry];

        $data = ['external_reference' => 'WC-84', 'id' => 'M-1'];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(84);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')->with(84)->andReturn($order);

        $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $this->notification->orderStatus->shouldReceive('verifyNotification')->byDefault();
        $this->notification->orderStatus->shouldReceive('isOwnedBySmartPixOrders')->with($order)->andReturn(false);
        $this->file->shouldReceive('info')->twice()->withAnyArgs();
        $this->file->shouldReceive('warning')->once()->withAnyArgs();
        $this->notification->shouldReceive('handleSuccessfulRequestInternal')->once()->andThrow($contention);

        // The retry is persisted before the 503 is sent.
        $retry->shouldReceive('enqueue')->once()->with(84, 'ipn', 'M-1')->andReturn(7)->ordered();
        $this->notification->shouldReceive('setResponse')->once()->with(503, Mockery::type('string'))->ordered();

        try {
            $this->notification->handleSuccessfulRequest($data);
        } finally {
            $mercadopago = $previous;
        }
    }

    public function testPixContentionWithoutAnAvailableRetryServiceStillAnswers503(): void
    {
        global $mercadopago;
        $previous = $mercadopago ?? null;
        $mercadopago = (object) [];

        $data = ['external_reference' => 'WC-84'];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(84);
        \WP_Mock::userFunction('get_option')->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')->with(84)->andReturn($order);
        $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $this->notification->orderStatus->shouldReceive('verifyNotification')->byDefault();
        $this->notification->orderStatus->shouldReceive('isOwnedBySmartPixOrders')->with($order)->andReturn(false);
        $this->file->shouldReceive('info')->twice()->withAnyArgs();
        $this->file->shouldReceive('warning')->once()->withAnyArgs();
        $this->notification->shouldReceive('handleSuccessfulRequestInternal')->andThrow(new OrderStatusLockException('busy'));
        $this->notification->shouldReceive('setResponse')->once()->with(503, Mockery::type('string'));

        try {
            $this->notification->handleSuccessfulRequest($data);
        } finally {
            $mercadopago = $previous;
        }
    }

    public function testTransactionContentionAnswers503WithoutQueueingPixRetry(): void
    {
        global $mercadopago;
        $previous = $mercadopago ?? null;
        $retry = Mockery::mock(PixStatusRetry::class);
        $retry->shouldNotReceive('enqueue');
        $mercadopago = (object) ['pixStatusRetry' => $retry];

        $data = ['external_reference' => 'WC-84', 'id' => 'P-123'];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(84);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')->with(84)->andReturn($order);
        $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $this->notification->orderStatus->shouldReceive('isOwnedBySmartPixOrders')->with($order)->andReturn(false);
        $this->notification->orderStatus->shouldReceive('verifyNotification')->once()->with($order, $data)->andReturn(false);
        $this->file->shouldReceive('info')->twice()->withAnyArgs();
        $this->file->shouldReceive('warning')->once()->with('Transaction effects are busy.', get_class($this->notification));
        $this->file->shouldReceive('error')->never();
        $this->notification->shouldReceive('handleSuccessfulRequestInternal')->once()->with($data, $order)
            ->andThrow(new TransactionLockBusyException());
        $this->notification->shouldReceive('setResponse')->once()->with(503, 'Order is being processed, try again');

        try {
            $this->notification->handleSuccessfulRequest($data);
        } finally {
            $mercadopago = $previous;
        }
    }

    public function testRetrySourceIsTheChannelName(): void
    {
        $sourceOf = static function ($notification): string {
            $method = new \ReflectionMethod($notification, 'retrySource');
            $method->setAccessible(true);

            return $method->invoke($notification);
        };

        $this->assertSame('ipn', $sourceOf($this->notification));
        $this->assertSame('webhook', $sourceOf(Mockery::mock(WebhookNotification::class)->makePartial()));
        $this->assertSame('core', $sourceOf(Mockery::mock(CoreNotification::class)->makePartial()));
    }

    /** @testWith [null]
     *            [""]
     *            [42]
     */
    public function testMissingReferenceReturns422WithoutChangingAnOrder($reference): void
    {
        $this->file->shouldReceive('info', 'error');
        $this->notification->shouldNotReceive('handleSuccessfulRequestInternal');
        $this->notification->shouldReceive('setResponse')->once()->with(422, 'external_reference not found');
        $this->notification->handleSuccessfulRequest(['external_reference' => $reference]);
    }

    /** @testWith [false, "Order is invalid"]
     *            [true, "Order error"]
     */
    public function testUnresolvableNotificationStopsBeforeStatusHandling(bool $hasDifferentOrder, string $message): void
    {
        $data = ['external_reference' => 'WC-84'];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(85);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')->with(84)->andReturn($hasDifferentOrder ? $order : false);
        $this->file->shouldReceive('info', 'error');
        $this->notification->shouldNotReceive('handleSuccessfulRequestInternal');
        $this->notification->shouldReceive('setResponse')->once()->with(422, $message);
        $this->notification->handleSuccessfulRequest($data);
    }

    public function testMerchantOrderWithOnlyPendingPaymentsCannotApplyApproval(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $this->notification->orderStatus->shouldNotReceive('processStatus');
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Merchant order has no confirmed approval');
        $this->notification->processStatus('approved', $order, ['payments' => [['id' => '1', 'status' => 'pending']]]);
    }

    public function testShadowVerificationFailureLeavesTheSmartPixOrderWithItsNativeReceiver(): void
    {
        $data = ['external_reference' => 'WC-84'];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(84);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')->with(84)->andReturn($order);
        $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $this->notification->orderStatus->shouldReceive('isOwnedBySmartPixOrders')->with($order)->andReturn(true);
        $this->notification->orderStatus->shouldReceive('verifyNotification')->once()->with($order, $data, true)
            ->andThrow(new \DomainException('Unconfirmed evidence'));
        $this->notification->orderStatus->shouldNotReceive('recordApprovedPaymentsOnSmartPixOrder', 'processStatus');
        $this->file->shouldReceive('info');
        $this->notification->shouldNotReceive('handleSuccessfulRequestInternal');
        $this->notification->shouldReceive('setResponse')->once()->with(200, 'Notification ignored');
        $this->notification->handleSuccessfulRequest($data);
    }

    public function testTemporaryVerificationFailureRequestsRedeliveryWithoutApplyingStatus(): void
    {
        $data = ['external_reference' => 'WC-84'];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(84);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')->with(84)->andReturn($order);
        $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $this->notification->orderStatus->shouldReceive('isOwnedBySmartPixOrders')->with($order)->andReturn(false);
        $this->notification->orderStatus->shouldReceive('verifyNotification')->once()->with($order, $data)
            ->andThrow(new \MercadoPago\Woocommerce\Exceptions\PaymentEvidenceUnavailableException('Payment evidence unavailable'));
        $this->file->shouldReceive('info');
        $this->notification->shouldNotReceive('handleSuccessfulRequestInternal');
        $this->notification->shouldReceive('setResponse')->once()->with(503, 'Payment verification temporarily unavailable');
        $this->notification->handleSuccessfulRequest($data);
    }

    public function testUnclassifiedRuntimeFailureIsNotRedeliveredAsAnOutage(): void
    {
        $data = ['external_reference' => 'WC-84'];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(84);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')->with(84)->andReturn($order);
        $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $this->notification->orderStatus->shouldReceive('isOwnedBySmartPixOrders')->with($order)->andReturn(false);
        $this->notification->orderStatus->shouldReceive('verifyNotification')->once()->with($order, $data)
            ->andThrow(new \UnexpectedValueException('Unexpected library failure'));
        $this->file->shouldReceive('info');
        $this->file->shouldReceive('error')->once()->with('Unexpected library failure', Mockery::any(), ['external_reference' => 'WC-84']);
        $this->notification->shouldNotReceive('handleSuccessfulRequestInternal');
        $this->notification->shouldReceive('setResponse')->once()->with(422, 'Notification could not be processed');
        $this->notification->handleSuccessfulRequest($data);
    }

    /** @testWith [false, "approved"]
     *            [true, "refunded"]
     */
    public function testMerchantOrderStatusFollowsTheVerifiedRefundClassification(bool $verifiedRefund, string $forwarded): void
    {
        $data = ['external_reference' => 'WC-84', 'status' => 'closed', 'payments' => [
            ['id' => 81, 'status' => 'refunded', 'amount_refunded' => 20],
            ['id' => 82, 'status' => 'approved', 'amount_refunded' => 0],
        ]];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(84);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')->with(84)->andReturn($order);
        $status = $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $status->shouldReceive('isOwnedBySmartPixOrders')->with($order)->andReturn(false);
        $status->shouldReceive('verifyNotification')->once()->with($order, $data)->andReturn($verifiedRefund);
        $status->shouldReceive('processStatus')->once()
            ->with($forwarded, $data, $order, get_class($this->notification->gateway), 'ipn')->andReturn(true);
        $this->file->shouldReceive('info');
        $this->notification->shouldReceive('handleSuccessfulRequestInternal')->once()
            ->andReturnUsing(function (array $notice, WC_Order $target): void {
                // IPN computes "approved" from the merchant order totals before forwarding it.
                $this->notification->processStatus('approved', $target, $notice);
            });
        $this->notification->handleSuccessfulRequest($data);
        $this->addToAssertionCount(1);
    }

    public function testPrefixCollisionWithARefundObjectResolvesTheRecordedAttempt(): void
    {
        $data = ['external_reference' => 'WC-142', 'payments' => [['id' => 81]]];
        $refund = Mockery::mock(\WC_Order_Refund::class);
        $original = Mockery::mock(WC_Order::class);
        $original->shouldReceive('get_id')->andReturn(42);
        $original->shouldReceive('get_meta')->with('_mp_attempt_payment_' . hash('sha256', '81'))
            ->andReturn(['order_id' => '42', 'reference' => 'WC-142']);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')->once()->with(142)->andReturn($refund);
        \WP_Mock::userFunction('wc_get_orders')->once()->andReturn([$original]);
        $status = $this->notification->orderStatus = Mockery::mock(OrderStatus::class);
        $status->shouldReceive('isOwnedBySmartPixOrders')->with($original)->andReturn(false);
        $status->shouldReceive('verifyNotification')->once()->with($original, $data)->andReturn(false);
        $this->file->shouldReceive('info');
        $this->notification->shouldReceive('handleSuccessfulRequestInternal')->once()->with($data, $original);
        $this->notification->handleSuccessfulRequest($data);
        $this->addToAssertionCount(1);
    }

    /** @testWith [true]
     *            [false]
     */
    public function testRejectedConventionalEvidenceCannotChangeTheResolvedOrder(bool $resolvedByPrefix): void
    {
        $reference = $resolvedByPrefix ? 'WC-142' : 'ORIGINAL-42';
        $data = ['id' => '81', 'status' => 'approved', 'external_reference' => $reference];
        $order = $this->readOnlyNotificationOrder($resolvedByPrefix ? 142 : 42, false, $resolvedByPrefix ? null : $reference);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        if ($resolvedByPrefix) {
            \WP_Mock::userFunction('get_option')->with('siteurl')->andReturn('https://synthetic-store.invalid');
            \WP_Mock::userFunction('wc_get_order')->once()->with(Mockery::on(static fn ($id): bool => $id === 142))->andReturn($order);
            $this->expectNotificationAttemptLookup([]);
        } else {
            \WP_Mock::userFunction('wc_get_order')->never();
            $this->expectNotificationAttemptLookup([$order]);
        }
        $requester = Mockery::mock(Requester::class);
        $requester->shouldReceive('get')->once()->with('/v1/payments/81', ['Authorization: Bearer synthetic-token'])
            ->andReturn($this->rejectedNotificationPayment());
        $this->file->shouldReceive('info');
        $expectedContext = ['external_reference' => $reference, 'status' => 'approved', 'payment_ids' => ['81']];
        $this->file->shouldReceive('error')->once()->with(
            'Payment evidence mismatch', WebhookNotification::class,
            Mockery::on(static fn ($context): bool => $context === $expectedContext)
        );

        $this->assertTerminalNotificationResponse(
            $this->notificationWithRealEvidence($requester),
            $data,
            422,
            'Notification could not be processed'
        );
    }

    /** @testWith [false]
     *            [true]
     */
    public function testAttemptResolvedSmartPixOrderKeepsItsNativeReceiverWhenVerificationFails(bool $unavailable): void
    {
        $data = ['id' => '81', 'status' => 'approved', 'external_reference' => 'ORIGINAL-42'];
        $order = $this->readOnlyNotificationOrder(42, true, $data['external_reference']);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')->never();
        $this->expectNotificationAttemptLookup([$order]);
        $requester = Mockery::mock(Requester::class);
        $requester->shouldReceive('get')->once()->with('/v1/payments/81', ['Authorization: Bearer synthetic-token'])
            ->andReturn($unavailable ? new HttpResponse(503) : $this->rejectedNotificationPayment());
        $this->file->shouldReceive('info');
        $this->file->shouldReceive('error')->never();

        $this->assertTerminalNotificationResponse(
            $this->notificationWithRealEvidence($requester),
            $data,
            200,
            'Notification ignored'
        );
    }

    public function testPrefixCollisionVerifiesTheRecordedSmartPixOrderBeforeIgnoringTheNotification(): void
    {
        $data = ['id' => '81', 'status' => 'approved', 'external_reference' => 'WC-142'];
        $wrong = $this->readOnlyNotificationOrder(142, false, null);
        $original = $this->readOnlyNotificationOrder(42, true, $data['external_reference']);
        \WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
        \WP_Mock::userFunction('get_option')->with('siteurl')->andReturn('https://synthetic-store.invalid');
        \WP_Mock::userFunction('wc_get_order')->once()->with(Mockery::on(static fn ($id): bool => $id === 142))->andReturn($wrong);
        $this->expectNotificationAttemptLookup([$original]);
        $requester = Mockery::mock(Requester::class);
        $requester->shouldReceive('get')->twice()->with('/v1/payments/81', ['Authorization: Bearer synthetic-token'])
            ->andReturn($this->rejectedNotificationPayment());
        $this->file->shouldReceive('info');
        $this->file->shouldReceive('error')->never();

        $this->assertTerminalNotificationResponse(
            $this->notificationWithRealEvidence($requester),
            $data,
            200,
            'Notification ignored'
        );
    }

    private function expectNotificationAttemptLookup(array $orders): void
    {
        $expected = ['limit' => 2, 'meta_query' => [
            'relation' => 'OR', ['key' => '_mp_attempt_payment_' . hash('sha256', '81'), 'compare' => 'EXISTS'],
        ]];
        \WP_Mock::userFunction('wc_get_orders')->once()
            ->with(Mockery::on(static fn ($query): bool => $query === $expected))->andReturn($orders);
    }

    private function readOnlyNotificationOrder(int $id, bool $smartPix, ?string $reference): WC_Order
    {
        $metadata = ['is_production_mode' => 'no'];
        if ($reference !== null) {
            $metadata['_mp_attempt_payment_' . hash('sha256', '81')] = [
                'order_id' => (string) $id, 'reference' => $reference, 'currency' => 'BRL',
                'amount' => 100, 'collector' => '310', 'ratio' => 1,
            ];
        }
        $contract = [];
        if ($smartPix) {
            $row = Mockery::mock(\WC_Meta_Data::class);
            $row->id = 1;
            $row->value = OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1;
            $contract[] = $row;
        }
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn($id);
        $order->shouldReceive('get_meta')->andReturnUsing(static function (string $key, bool $single = true) use ($metadata, $contract) {
            if ($key === '_mp_payment_contract' && !$single) {
                return $contract;
            }
            return $single ? ($metadata[$key] ?? '') : [];
        });
        $order->shouldReceive('get_status', 'update_meta_data', 'add_meta_data', 'delete_meta_data',
            'save', 'save_meta_data', 'set_status', 'update_status', 'payment_complete', 'add_order_note')->never();
        return $order;
    }

    private function notificationWithRealEvidence(Requester $requester): WebhookNotification
    {
        \WP_Mock::userFunction('wc_create_refund')->never();
        if (function_exists('wcs_order_contains_renewal')) {
            \WP_Mock::userFunction('wcs_order_contains_renewal')->andReturn(false);
        }
        $requester->shouldReceive('post', 'put', 'delete')->never();
        $seller = Mockery::mock(Seller::class);
        $seller->shouldReceive('getCredentialsAccessTokenTest')->andReturn('synthetic-token');
        $translations = Mockery::mock(StoreTranslations::class);
        $translations->orderStatus = [];
        $translations->commonMessages = [];
        $logs = $this->notification->logs;
        $metadata = new OrderMetadata(new OrderMeta(), $logs);
        $status = new OrderStatus($translations, $metadata, $seller, $requester, $logs);

        return new WebhookNotification($this->notification->gateway, $logs, $status, $seller, Mockery::mock(Store::class), $requester);
    }

    private function rejectedNotificationPayment(): HttpResponse
    {
        return new HttpResponse(200, [], '', [
            'id' => '81', 'status' => 'approved', 'external_reference' => 'UNRELATED-999',
            'collector_id' => '310', 'currency_id' => 'BRL', 'transaction_amount' => 100,
            'transaction_amount_refunded' => 0, 'transaction_details' => ['total_paid_amount' => 100],
            'payment_method_id' => 'visa', 'payment_type_id' => 'credit_card',
        ]);
    }

    private function assertTerminalNotificationResponse(WebhookNotification $notification, array $data, int $expectedStatus, string $message): void
    {
        $response = null;
        $status = null;
        $terminated = new \Error('wp_send_json terminated the request');
        \WP_Mock::userFunction('wp_send_json')->once()
            ->andReturnUsing(static function ($payload, $statusCode) use (&$response, &$status, $terminated): void {
                $response = $payload;
                $status = $statusCode;
                throw $terminated;
            });

        try {
            $notification->handleSuccessfulRequest($data);
            $this->fail('The response must terminate notification processing.');
        } catch (\Error $error) {
            $this->assertSame($terminated, $error);
        }

        $this->assertSame($expectedStatus, $status);
        $this->assertSame(['status' => $expectedStatus, 'message' => $message], $response);
    }
}
