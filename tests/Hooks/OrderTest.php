<?php

namespace MercadoPago\Woocommerce\Tests\Hooks;

use Exception;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Helpers\Cron;
use MercadoPago\Woocommerce\Helpers\CurrentUser;
use MercadoPago\Woocommerce\Helpers\Nonce;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Hooks\Endpoints;
use MercadoPago\Woocommerce\Hooks\Order;
use MercadoPago\Woocommerce\Hooks\Scripts;
use MercadoPago\Woocommerce\Hooks\Template;
use MercadoPago\Woocommerce\Order\OrderCancellationTelemetry;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\PaymentReconciliation;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Translations\AdminTranslations;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use MercadoPago\Woocommerce\Helpers\Url;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Libraries\Logs\Transports\File;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use MercadoPago\Woocommerce\Tests\Traits\WoocommerceMock;
use PHPUnit\Framework\TestCase;
use Mockery;
use WP_Mock;
use WC_Order;
use WC_Order_Refund;

class OrderTest extends TestCase
{
    use WoocommerceMock;
    use \MercadoPago\Woocommerce\Tests\Traits\TransactionMetadataMock;
    use \MercadoPago\Woocommerce\Tests\Order\UsesPaymentEvidence;

    public function testPendingCronSelectsSmartTransferOrdersWithoutLegacyPaymentIdsAndRoutesToOrders(): void
    {
        WP_Mock::expectActionAdded(Order::RETURNED_PREFERENCE_HOOK, [$this->order, 'syncReturnedPreference'], 10, 2);
        WP_Mock::expectActionAdded('mercadopago_sync_pending_status_order_action', [$this->order, 'syncPendingStatusOrders']);
        $native = Mockery::mock(WC_Order::class);
        $native->shouldReceive('get_id')->andReturn(51);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($native)->andReturn('orders_smart_pix_v1');
        $sync = Mockery::mock(\MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderSync::class);
        $sync->shouldReceive('synchronize')->once()->with($native);
        $this->setPrivateProperty('smartPixOrderSync', $sync);
        $this->orderStatusMock->shouldNotReceive('getLastNotification', 'getAllPaymentsData');
        $metric = Mockery::mock(Datadog::class);
        $metric->shouldReceive('sendEvent')->once();
        $this->setPrivateProperty('datadog', $metric);
        WP_Mock::userFunction('wc_get_orders', ['times' => 1, 'args' => [Mockery::on(function ($query): bool {
            $this->assertSame('pending', $query['status']);
            $sources = $query['meta_query'][2];
            $this->assertSame('OR', $sources['relation']);
            $this->assertSame('_Mercado_Pago_Payment_IDs', $sources[0]['key']);
            $this->assertCount(3, $sources);
            $this->assertSame('AND', $sources[1]['relation']);
            $this->assertSame(['key' => '_mp_payment_contract', 'value' => 'orders_smart_pix_v1', 'compare' => '='], $sources[1][0]);
            $this->assertSame(['key' => '_mp_pp_order_id', 'value' => '', 'compare' => '!='], $sources[1][1]);
            return true;
        })], 'return' => [$native]]);
        $this->order->registerSyncPendingStatusOrdersAction();
        $this->order->syncPendingStatusOrders();
    }

    /**
     * Runs the pending-orders cron over one order whose synchronization throws $failure.
     */
    private function runPendingCronWithFailure(\Throwable $failure): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(55);
        $this->orderMetadataMock->shouldReceive('getSyncCronErrorCount')->with($order)->andReturn(0);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($order)->andReturn('orders_smart_pix_v1');
        $sync = Mockery::mock(\MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderSync::class);
        $sync->shouldReceive('synchronize')->once()->with($order)->andThrow($failure);
        $this->setPrivateProperty('smartPixOrderSync', $sync);
        $metric = Mockery::mock(Datadog::class);
        $metric->shouldReceive('sendEvent')->once();
        $this->setPrivateProperty('datadog', $metric);
        WP_Mock::userFunction('wc_get_orders', ['times' => 1, 'return' => [$order]]);

        $this->order->syncPendingStatusOrders();
    }

    public function testCronDoesNotCountBusyLockAsASyncFailure(): void
    {
        $this->orderMetadataMock->shouldReceive('incrementSyncCronErrorCount')->never();

        $this->runPendingCronWithFailure(new \MercadoPago\Woocommerce\Exceptions\OrderStatusLockException('busy'));
        $this->addToAssertionCount(1);
    }

    public function testCronCountsAPersistentCompletionFailureTowardTheErrorCap(): void
    {
        $this->orderMetadataMock->shouldReceive('incrementSyncCronErrorCount')->once();

        $this->runPendingCronWithFailure(new \MercadoPago\Woocommerce\Exceptions\PixCompletionException('failed'));
        $this->addToAssertionCount(1);
    }

    public function testCronCountsAnUnavailableOrLostLockTowardTheErrorCap(): void
    {
        $this->orderMetadataMock->shouldReceive('incrementSyncCronErrorCount')->once();

        $this->runPendingCronWithFailure(new \MercadoPago\Woocommerce\Exceptions\OrderStatusLockException('unavailable'));
        $this->addToAssertionCount(1);
    }

    private Order $order;

    private OrderStatus $orderStatusMock;

    private OrderMetadata $orderMetadataMock;

    private PaymentReconciliation $paymentReconciliationMock;

    private Store $storeMock;

    private AdminTranslations $adminTranslationsMock;

    private Url $urlMock;

    private Logs $logsMock;

    private array $statusSyncTranslations;

    private static \ReflectionClass $orderReflection;

    public static function setUpBeforeClass(): void
    {
        self::$orderReflection = new \ReflectionClass(Order::class);
    }

    public function setUp(): void
    {
        $this->statusSyncTranslations = [
            'metabox_title'              => 'Payment Status',
            'card_title'                 => 'Card Title',
            'link_description_success'   => 'Success Link',
            'link_description_pending'   => 'Pending Link',
            'link_description_failure'   => 'Failure Link',
            'sync_button_success'        => 'Sync Success',
            'sync_button_pending'        => 'Sync Pending',
            'sync_button_failure'        => 'Sync Failure',
            'alert_title_accredited'     => 'Payment Approved',
            'description_accredited'     => 'Payment was approved',
            'alert_title_generic'        => 'Generic Alert',
            'description_generic'        => 'Generic Description',
        ];

        $this->orderStatusMock = Mockery::mock(OrderStatus::class);
        $this->orderStatusMock->shouldReceive('forOrderSync')->andReturnSelf()->byDefault();
        $this->orderStatusMock->shouldReceive('isProcessingStatusInCurrentRequest')->andReturn(false)->byDefault();
        $this->orderStatusMock->shouldReceive('verifyNotification')->byDefault();

        $this->orderMetadataMock = Mockery::mock(OrderMetadata::class);
        $this->orderMetadataMock->shouldIgnoreMissing();

        $this->paymentReconciliationMock = Mockery::mock(PaymentReconciliation::class);
        $this->storeMock = Mockery::mock(Store::class);

        $this->adminTranslationsMock = Mockery::mock(AdminTranslations::class);
        $this->adminTranslationsMock->statusSync = $this->statusSyncTranslations;
        $this->adminTranslationsMock->links = ['reasons_refusals' => 'https://www.mercadopago.com/reasons'];

        $this->urlMock = Mockery::mock(Url::class);
        $this->urlMock->shouldReceive('getImageAsset')->andReturn('icon.png')->byDefault();

        $this->logsMock = Mockery::mock(Logs::class);
        $fileMock = Mockery::mock(File::class);
        $fileMock->shouldIgnoreMissing();
        $this->logsMock->file = $fileMock;

        $this->order = self::$orderReflection->newInstanceWithoutConstructor();

        $this->setPrivateProperty('orderStatus', $this->orderStatusMock);
        $this->setPrivateProperty('orderMetadata', $this->orderMetadataMock);
        $this->setPrivateProperty('paymentReconciliation', $this->paymentReconciliationMock);
        $this->setPrivateProperty('store', $this->storeMock);
        $this->setPrivateProperty('adminTranslations', $this->adminTranslationsMock);
        $this->setPrivateProperty('url', $this->urlMock);
        $this->setPrivateProperty('logs', $this->logsMock);
    }

    public function testUnpaidCancellationKeepsOriginalFalseDecisionWithoutReconciliation(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->paymentReconciliationMock->shouldNotReceive('canCancelOrder');

        $this->assertFalse($this->order->reconcileUnpaidOrderCancellation(false, $order));
    }

    public function testConfirmedCardRefundsGetDistinctNotesAndIgnoreRedelivery(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_payment_method')->twice()->andReturn('woo-mercado-pago-custom');
        WP_Mock::userFunction('wc_get_order', ['args' => [31], 'times' => 2, 'return' => $order]);
        $message = 'Mercado Pago: refund #%1$d confirmed for %2$s.';
        WP_Mock::userFunction('__', ['args' => [$message, 'woocommerce-mercadopago'], 'times' => 2, 'return' => $message]);
        $marker = '_mp_confirmed_refund_note_id';

        foreach ([33 => '1', 34 => '2'] as $refundId => $amount) {
            $refund = Mockery::mock(WC_Order_Refund::class);
            $refund->shouldReceive('get_refunded_payment')->twice()->andReturn(true);
            $refund->shouldReceive('get_meta')->with($marker)->twice()->andReturn('', $refundId + 100);
            $refund->shouldReceive('get_parent_id')->once()->andReturn(31);
            $refund->shouldReceive('get_amount')->once()->andReturn($amount);
            $refund->shouldReceive('get_currency')->once()->andReturn('BRL');
            WP_Mock::userFunction('wc_get_order', ['args' => [$refundId], 'times' => 2, 'return' => $refund]);
            $price = 'R$ ' . $amount . ',00';
            WP_Mock::userFunction('wc_price', ['args' => [$amount, ['currency' => 'BRL']], 'times' => 1, 'return' => $price]);
            WP_Mock::userFunction('wp_strip_all_tags', ['args' => [$price], 'times' => 1, 'return' => $price]);
            $order->shouldReceive('add_order_note')->once()
                ->with(sprintf($message, $refundId, $price))
                ->andReturn($refundId + 100);
            $refund->shouldReceive('update_meta_data')->with($marker, $refundId + 100)->once();
            $refund->shouldReceive('save_meta_data')->once();

            $this->order->addConfirmedCardRefundNote($refundId, ['refund_payment' => true]);
            $this->order->addConfirmedCardRefundNote($refundId, ['refund_payment' => false]);
            $this->order->addConfirmedCardRefundNote($refundId, ['refund_payment' => true]);
        }
        $this->addToAssertionCount(1);
    }

    public function testPendingRefundDoesNotRecordANote(): void
    {
        $refund = Mockery::mock(WC_Order_Refund::class);
        $refund->shouldReceive('get_refunded_payment')->once()->andReturn(false);
        $refund->shouldNotReceive('get_parent_id');
        WP_Mock::userFunction('wc_get_order', ['args' => [33], 'times' => 1, 'return' => $refund]);

        $this->order->addConfirmedCardRefundNote(33, ['refund_payment' => true]);
        $this->addToAssertionCount(1);
    }

    public function testRegistersCancellationTelemetryAtNativeSaveBoundaries(): void
    {
        $telemetry = Mockery::mock(OrderCancellationTelemetry::class);
        $endpoints = Mockery::mock(Endpoints::class);
        $endpoints->shouldReceive('registerAjaxEndpoint')->once();
        $hook = new \WP_Mock\Matcher\AnyInstance(Order::class);
        WP_Mock::expectActionAdded('add_meta_boxes_shop_order', [$hook, 'addStatusSyncMetabox']);
        WP_Mock::expectActionAdded('add_meta_boxes_woocommerce_page_wc-orders', [$hook, 'addStatusSyncMetabox']);
        WP_Mock::expectActionAdded(Order::RETURNED_PREFERENCE_HOOK, [$hook, 'syncReturnedPreference'], 10, 2);
        WP_Mock::expectActionAdded('mercadopago_sync_pending_status_order_action', [$hook, 'syncPendingStatusOrders']);
        // The full hook suite has a namespaced filter recorder. WP Mock owns filters in this test alone.
        if (!function_exists('MercadoPago\\Woocommerce\\Hooks\\add_filter')) {
            WP_Mock::expectFilterAdded('woocommerce_cancel_unpaid_order', [$hook, 'reconcileUnpaidOrderCancellation'], 10, 2);
            WP_Mock::expectFilterAdded('woocommerce_order_get_payment_method_title', [$hook, 'paymentMethodTitle'], 10, 2);
            WP_Mock::expectFilterAdded('woocommerce_gateway_title', [$hook, 'adminPaymentMethodTitle'], 20, 2);
        }
        WP_Mock::expectActionAdded('woocommerce_before_order_object_save', [$this->orderMetadataMock, 'prepareSmartPixOrderIdCustomField']);
        WP_Mock::expectActionAdded('woocommerce_order_status_changed', [$this->orderStatusMock, 'clearPixMediationMarker'], 10, 4);
        WP_Mock::expectActionAdded('woocommerce_order_status_changed', [$this->orderStatusMock, 'clearFastPaymentsMediationMarker'], 10, 4);
        WP_Mock::expectActionAdded('woocommerce_refund_created', [$hook, 'addConfirmedCardRefundNote'], 10, 2);
        WP_Mock::expectActionAdded('woocommerce_before_order_object_save', [$telemetry, 'beforeOrderSave'], PHP_INT_MAX);
        WP_Mock::expectActionAdded('woocommerce_update_order', Mockery::type('Closure'), PHP_INT_MIN, 2);
        WP_Mock::expectActionAdded('woocommerce_after_order_object_save', [$telemetry, 'afterOrderSave'], PHP_INT_MIN);
        WP_Mock::expectActionAdded('woocommerce_cancel_unpaid_orders', [$telemetry, 'clearCronCandidates'], PHP_INT_MAX, 0);
        WP_Mock::expectActionAdded('woocommerce_delete_order', [$telemetry, 'deleteOrder']);
        WP_Mock::expectActionAdded('wp_scheduled_delete', [$telemetry, 'cleanupExpiredObservations'], 10, 0);
        WP_Mock::expectActionAdded(OrderCancellationTelemetry::CLEANUP_HOOK, [$telemetry, 'cleanupExpiredObservations'], 10, 0);

        new Order(
            Mockery::mock(Template::class),
            $this->orderMetadataMock,
            $this->orderStatusMock,
            $this->paymentReconciliationMock,
            $this->adminTranslationsMock,
            Mockery::mock(StoreTranslations::class),
            $this->storeMock,
            Mockery::mock(Seller::class),
            Mockery::mock(Scripts::class),
            $this->urlMock,
            Mockery::mock(Nonce::class),
            $endpoints,
            Mockery::mock(Cron::class),
            Mockery::mock(CurrentUser::class),
            Mockery::mock(Requester::class),
            $this->logsMock,
            null,
            null,
            $telemetry
        );
    }

    public function testSmartPixMetaboxUsesOrdersWithoutLegacyPaymentIds(): void
    {
        $native = Mockery::mock(WC_Order::class);
        $sync = Mockery::mock(\MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderSync::class);
        $this->setPrivateProperty('smartPixOrderSync', $sync);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($native)
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $this->orderStatusMock->shouldNotReceive('getAllPaymentsData', 'getLastNotification', 'processStatus');
        $sync->shouldReceive('paymentData')->with($native)->andReturn([[
            'id' => 'PPPAYSYNTHETIC001', 'payment_type_id' => 'bank_transfer',
            'status' => 'pending', 'status_detail' => 'pending_waiting_payment',
        ]]);

        $data = $this->invokeGetMetaboxData($native);

        $this->assertSame('#f73', $data['border_left_color']);
        $this->assertSame('Sync Pending', $data['sync_button_text']);
    }

    public function testSmartPixSyncNeverFallsBackToLegacyApis(): void
    {
        $native = Mockery::mock(WC_Order::class);
        $sync = Mockery::mock(\MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderSync::class);
        $this->setPrivateProperty('smartPixOrderSync', $sync);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($native)
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $this->orderStatusMock->shouldNotReceive('getAllPaymentsData', 'getLastNotification', 'processStatus');
        $sync->shouldReceive('synchronize')->with($native)->once()->andThrow(new \RuntimeException('Smart Pix synchronization could not be confirmed.'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Smart Pix synchronization could not be confirmed.');
        $this->order->syncOrderStatus($native);
    }

    public function testSmartPixOrderTitleUsesTheTranslatedSmartTransferName(): void
    {
        $native = Mockery::mock(WC_Order::class);
        $native->shouldReceive('get_payment_method')->with('edit')->andReturn(\MercadoPago\Woocommerce\Gateways\PixGateway::ID);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($native)
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $translations = Mockery::mock(\MercadoPago\Woocommerce\Translations\StoreTranslations::class);
        $translations->orderStatus = ['smart_transfer' => 'Translated Smart Transfer'];
        $this->setPrivateProperty('storeTranslations', $translations);

        $this->assertSame('Translated Smart Transfer', $this->order->paymentMethodTitle('Pix', $native));
    }

    public function testConventionalPixKeepsItsConfiguredTitle(): void
    {
        $native = Mockery::mock(WC_Order::class);
        $native->shouldReceive('get_payment_method')->with('edit')->andReturn(\MercadoPago\Woocommerce\Gateways\PixGateway::ID);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($native)->andReturn('');
        $this->assertSame('Pix', $this->order->paymentMethodTitle('Pix', $native));
    }

    public function testUnpaidCancellationDoesNotChangeNonMercadoPagoOrder(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->orderMetadataMock->shouldReceive('getUsedGatewayData')->with($order)->andReturn('');
        $order->shouldReceive('get_payment_method')->andReturn('cod');
        $this->paymentReconciliationMock->shouldNotReceive('canCancelOrder');

        $this->assertTrue($this->order->reconcileUnpaidOrderCancellation(true, $order));
    }

    public function testUnpaidCancellationUsesConfiguredLegacyExternalReference(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->orderMetadataMock->shouldReceive('getUsedGatewayData')
            ->with($order)
            ->andReturn('woo-mercado-pago-basic');
        $order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-basic');
        $order->shouldReceive('get_id')->andReturn(75);
        $this->storeMock->shouldReceive('getStoreId')->once()->andReturn('STORE-');
        $this->paymentReconciliationMock->shouldReceive('canCancelOrder')
            ->once()
            ->with($order, 'STORE-75', 'woo-mercado-pago-basic')
            ->andReturn(false);

        $this->assertFalse($this->order->reconcileUnpaidOrderCancellation(true, $order));
    }

    public function testUnpaidCancellationContinuesWhenReconciliationProvesNoPayment(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->orderMetadataMock->shouldReceive('getUsedGatewayData')
            ->with($order)
            ->andReturn('woo-mercado-pago-pix');
        $order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-pix');
        $order->shouldReceive('get_id')->andReturn(76);
        $this->storeMock->shouldReceive('getStoreId')->once()->andReturn('WC-');
        $this->paymentReconciliationMock->shouldReceive('canCancelOrder')
            ->once()
            ->with($order, 'WC-76', 'woo-mercado-pago-pix')
            ->andReturn(true);

        $this->assertTrue($this->order->reconcileUnpaidOrderCancellation(true, $order));
    }

    public function tearDown(): void
    {
        $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
        WP_Mock::tearDown();
        Mockery::close();
    }

    /**
     * getMetaboxData — early return scenarios
     */

    public function testGetMetaboxDataReturnsEmptyWhenLastPaymentIsFalse(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderStatusMock->shouldReceive('getAllPaymentsData')
            ->with($orderMock)
            ->andReturn([]);

        $result = $this->invokeGetMetaboxData($orderMock);

        $this->assertSame([], $result);
    }

    public function testGetMetaboxDataReturnsEmptyWhenExceptionIsThrown(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderStatusMock->shouldReceive('getAllPaymentsData')
            ->with($orderMock)
            ->andThrow(new Exception('API error'));

        $result = $this->invokeGetMetaboxData($orderMock);

        $this->assertSame([], $result);
    }

    /**
     * getMetaboxData — status mapping via dataProvider
     */

    /**
     * @dataProvider metaboxStatusProvider
     */
    public function testGetMetaboxDataReturnsCorrectDataForPaymentStatus(
        string $status,
        string $statusDetail,
        string $expectedColor,
        string $expectedButtonText
    ): void {
        $orderMock = Mockery::mock(WC_Order::class);
        $paymentData = [
            'status' => $status,
            'status_detail' => $statusDetail,
            'payment_type_id' => 'credit_card',
        ];

        $this->orderStatusMock->shouldReceive('getAllPaymentsData')
            ->with($orderMock)
            ->andReturn([$paymentData]);

        $result = $this->invokeGetMetaboxData($orderMock);

        $this->assertSame('Card Title', $result['card_title']);
        $this->assertSame($expectedColor, $result['border_left_color']);
        $this->assertSame($expectedButtonText, $result['sync_button_text']);
    }

    public static function metaboxStatusProvider(): array
    {
        return [
            'approved'     => ['approved',     'accredited',              '#00A650', 'Sync Success'],
            'partial refund' => ['approved', 'partially_refunded', '#00A650', 'Sync Success'],
            'authorized'   => ['authorized',   'accredited',              '#00A650', 'Sync Success'],
            'pending'      => ['pending',      'pending_waiting_payment', '#f73',    'Sync Pending'],
            'in_process'   => ['in_process',   'pending_review_manual',   '#f73',    'Sync Pending'],
            'rejected'     => ['rejected',     'cc_rejected_other_reason','#F23D4F', 'Sync Failure'],
            'refunded'     => ['refunded',     'refunded',                '#F23D4F', 'Sync Failure'],
            'charged_back' => ['charged_back', 'charged_back',            '#F23D4F', 'Sync Failure'],
        ];
    }

    /**
     * getLastPaymentInfo
     */

    public function testGetLastPaymentInfoReturnsFalseWhenNoPayments(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderStatusMock->shouldReceive('getAllPaymentsData')
            ->with($orderMock)
            ->andReturn([]);

        $result = $this->invokeGetLastPaymentInfo($orderMock);

        $this->assertFalse($result);
    }

    public function testGetLastPaymentInfoReturnsFalseOnException(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderStatusMock->shouldReceive('getAllPaymentsData')
            ->with($orderMock)
            ->andThrow(new Exception('API error'));

        $result = $this->invokeGetLastPaymentInfo($orderMock);

        $this->assertFalse($result);
    }

    public function testGetLastPaymentInfoPrefersVerifiedApproval(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $payments = [
            ['status' => 'approved', 'status_detail' => 'accredited', 'payment_type_id' => 'credit_card'],
            ['status' => 'pending', 'status_detail' => 'pending_waiting', 'payment_type_id' => 'ticket'],
        ];

        $this->orderStatusMock->shouldReceive('getAllPaymentsData')
            ->with($orderMock)
            ->andReturn($payments);

        $result = $this->invokeGetLastPaymentInfo($orderMock);

        $this->assertSame('approved', $result['status']);
        $this->assertSame('credit_card', $result['payment_type_id']);
    }

    public function testGetLastPaymentInfoChangesStatusDetailForSingleRefundedByAdmin(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $payments = [
            ['status' => 'refunded', 'status_detail' => 'by_admin', 'payment_type_id' => 'credit_card'],
        ];

        $this->orderStatusMock->shouldReceive('getAllPaymentsData')
            ->with($orderMock)
            ->andReturn($payments);

        $result = $this->invokeGetLastPaymentInfo($orderMock);

        $this->assertSame('refunded', $result['status_detail']);
    }

    /**
     * hasMultiplePayments / hasRefundedPayments
     */

    public function testHasMultiplePaymentsReturnsTrueForMultiple(): void
    {
        $result = $this->invokePrivateMethod('hasMultiplePayments', [
            [['id' => 1], ['id' => 2]]
        ]);
        $this->assertTrue($result);
    }

    public function testHasMultiplePaymentsReturnsFalseForSingle(): void
    {
        $result = $this->invokePrivateMethod('hasMultiplePayments', [
            [['id' => 1]]
        ]);
        $this->assertFalse($result);
    }

    public function testHasRefundedPaymentsReturnsTrueForRefunded(): void
    {
        $result = $this->invokePrivateMethod('hasRefundedPayments', [
            [
                ['status' => 'approved', 'status_detail' => 'accredited'],
                ['status' => 'refunded', 'status_detail' => 'refunded'],
            ]
        ]);
        $this->assertTrue($result);
    }

    public function testHasRefundedPaymentsReturnsTrueForPartiallyRefunded(): void
    {
        $result = $this->invokePrivateMethod('hasRefundedPayments', [
            [
                ['status' => 'approved', 'status_detail' => 'partially_refunded'],
            ]
        ]);
        $this->assertTrue($result);
    }

    public function testHasRefundedPaymentsReturnsFalseWhenNoRefunds(): void
    {
        $result = $this->invokePrivateMethod('hasRefundedPayments', [
            [
                ['status' => 'approved', 'status_detail' => 'accredited'],
            ]
        ]);
        $this->assertFalse($result);
    }

    /**
     * isRefundMetadataUpToDate
     */

    public function testIsRefundMetadataUpToDateReturnsTrueWhenMatches(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $paymentsData = [
            ['id' => '123', 'transaction_amount_refunded' => 25.5],
        ];

        $this->orderMetadataMock->shouldReceive('hasMetadataField')
            ->with($orderMock, 'Mercado Pago - Payment 123', '[Refund')
            ->andReturn(true);
        $this->orderMetadataMock->shouldReceive('getMetadataFieldValue')
            ->with($orderMock, 'Mercado Pago - Payment 123', 'Refund')
            ->andReturn('25.5');

        $result = $this->invokePrivateMethod('isRefundMetadataUpToDate', [$orderMock, $paymentsData]);
        $this->assertTrue($result);
    }

    public function testIsRefundMetadataUpToDateReturnsFalseWhenFieldMissing(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $paymentsData = [
            ['id' => '123', 'transaction_amount_refunded' => 25.5],
        ];

        $this->orderMetadataMock->shouldReceive('hasMetadataField')
            ->with($orderMock, 'Mercado Pago - Payment 123', '[Refund')
            ->andReturn(false);

        $result = $this->invokePrivateMethod('isRefundMetadataUpToDate', [$orderMock, $paymentsData]);
        $this->assertFalse($result);
    }

    public function testIsRefundMetadataUpToDateReturnsFalseWhenTheRefundValueIsEmpty(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $paymentsData = [
            ['id' => '123', 'transaction_amount_refunded' => 0],
        ];

        $this->orderMetadataMock->shouldReceive('hasMetadataField')
            ->with($orderMock, 'Mercado Pago - Payment 123', '[Refund')
            ->andReturn(true);
        $this->orderMetadataMock->shouldReceive('getMetadataFieldValue')
            ->with($orderMock, 'Mercado Pago - Payment 123', 'Refund')
            ->andReturn('');

        $this->assertFalse($this->invokePrivateMethod('isRefundMetadataUpToDate', [$orderMock, $paymentsData]));
    }

    public function testIsRefundMetadataUpToDateReturnsFalseWhenAmountsDiffer(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $paymentsData = [
            ['id' => '123', 'transaction_amount_refunded' => 50.0],
        ];

        $this->orderMetadataMock->shouldReceive('hasMetadataField')
            ->with($orderMock, 'Mercado Pago - Payment 123', '[Refund')
            ->andReturn(true);
        $this->orderMetadataMock->shouldReceive('getMetadataFieldValue')
            ->with($orderMock, 'Mercado Pago - Payment 123', 'Refund')
            ->andReturn('25.5');

        $result = $this->invokePrivateMethod('isRefundMetadataUpToDate', [$orderMock, $paymentsData]);
        $this->assertFalse($result);
    }

    public function testIsRefundMetadataUpToDateReturnsFalseOnException(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $paymentsData = [
            ['id' => '123', 'transaction_amount_refunded' => 25.5],
        ];

        $this->orderMetadataMock->shouldReceive('hasMetadataField')
            ->andThrow(new Exception('DB error'));

        $result = $this->invokePrivateMethod('isRefundMetadataUpToDate', [$orderMock, $paymentsData]);
        $this->assertFalse($result);
    }

    /**
     * updateMetadataIfStatusChanged
     */

    public function testUpdateMetadataSkipsWhenCompletedAndApproved(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_status')->andReturn('completed');

        $this->orderMetadataMock->shouldNotReceive('updateOrderCustomFieldsAfterSync');

        $this->invokePrivateMethod('updateMetadataIfStatusChanged', [$orderMock, 'approved', $this->orderStatusMock]);
    }

    public function testUpdateMetadataUpdatesOnStatusChange(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_status')->andReturn('pending');
        $orderMock->shouldReceive('get_meta')->andReturn('')->byDefault();

        $this->orderStatusMock->shouldReceive('mapMpStatusToWoocommerceStatus')
            ->with('approved')
            ->andReturn('processing');

        $this->orderStatusMock->shouldReceive('getAllPaymentsData')
            ->with($orderMock)
            ->andReturn([['id' => '123']]);

        $this->orderMetadataMock->shouldReceive('updateOrderCustomFieldsAfterSync')
            ->once()
            ->with($orderMock, [['id' => '123']]);

        $this->invokePrivateMethod('updateMetadataIfStatusChanged', [$orderMock, 'approved', $this->orderStatusMock]);
    }

    public function testUpdateMetadataHandlesException(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_status')->andThrow(new Exception('error'));

        $this->invokePrivateMethod('updateMetadataIfStatusChanged', [$orderMock, 'approved', $this->orderStatusMock]);
        $this->assertTrue(true, 'Exception must not propagate');
    }

    /**
     * sendEventOnAction / sendEventOnSelect
     */

    public function testSendEventOnActionDelegatesToDatadog(): void
    {
        $datadogMock = Mockery::mock(Datadog::class);
        $datadogMock->shouldReceive('sendEvent')
            ->once()
            ->with('order_sync_status_action', 'success', null);
        $this->setPrivateProperty('datadog', $datadogMock);

        $this->invokePrivateMethod('sendEventOnAction', ['success']);
    }

    public function testSendEventOnActionPassesErrorMessage(): void
    {
        $datadogMock = Mockery::mock(Datadog::class);
        $datadogMock->shouldReceive('sendEvent')
            ->once()
            ->with('order_sync_status_action', 'error', 'some error');
        $this->setPrivateProperty('datadog', $datadogMock);

        $this->invokePrivateMethod('sendEventOnAction', ['error', 'some error']);
    }

    public function testSendEventOnSelectDelegatesToDatadog(): void
    {
        $datadogMock = Mockery::mock(Datadog::class);
        $datadogMock->shouldReceive('sendEvent')
            ->once()
            ->with('order_toggle_cron', 'hourly');
        $this->setPrivateProperty('datadog', $datadogMock);

        $this->invokePrivateMethod('sendEventOnSelect', ['hourly']);
    }

    /**
     * syncOrderStatus
     */

    public function testSyncOrderStatusCallsProcessStatusWithNotificationData(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_status')->andReturn('pending')->byDefault();
        $orderMock->shouldReceive('get_meta')->andReturn('')->byDefault();

        $reads = Mockery::mock(OrderStatus::class);
        $reads->shouldNotReceive('processStatus');
        $reads->shouldReceive('verifyNotification')->once()->with($orderMock, ['status' => 'approved', 'id' => '123']);
        $this->orderStatusMock->shouldReceive('forOrderSync')->once()->andReturn($reads);
        $this->orderStatusMock->shouldNotReceive('getLastNotification', 'getAllPaymentsData');
        $reads->shouldReceive('getLastNotification')->once()
            ->with($orderMock)
            ->andReturn([['status' => 'approved', 'id' => '123']]);

        $this->orderStatusMock->shouldReceive('mapMpStatusToWoocommerceStatus')->andReturn('processing')->byDefault();
        $reads->shouldReceive('getAllPaymentsData')->once()->andReturn([]);

        $this->orderMetadataMock->shouldReceive('getUsedGatewayData')->andReturn('woo-mercado-pago-custom');
        $this->orderMetadataMock->shouldReceive('updateOrderCustomFieldsAfterSync')->byDefault();

        $this->orderStatusMock->shouldReceive('processStatus')
            ->once()
            ->with('approved', Mockery::type('array'), $orderMock, 'woo-mercado-pago-custom')->andReturn(true);

        $this->order->syncOrderStatus($orderMock);
    }

    public function testSyncWithTruncatedRejectedAttemptsDoesNotUpdateTheOrder(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(42);
        $requester = Mockery::mock(Requester::class);
        $sync = $this->statusUsingEvidence($this->orderMetadataMock, $requester, $this->logsMock);
        $this->orderStatusMock->shouldReceive('forOrderSync')->andReturn($sync);
        $sync->shouldReceive('getLastNotification')->andReturn([]);
        $sync->shouldReceive('getAccessTokenForOrder')->andReturn('test');
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->andReturn('');
        $this->orderMetadataMock->shouldReceive('getPreferenceIds')->andReturn([]);
        $this->orderMetadataMock->shouldReceive('getPaymentIds')->andReturn(range(1, 51));
        $this->withAttemptStorage($order);
        $this->recordAttempts($order, range(1, 51), 'payment', 'WC-42');
        $order->shouldNotReceive('update_status', 'save');
        $this->orderMetadataMock->shouldNotReceive('updateOrderCustomFieldsAfterSync');
        foreach (range(1, 50) as $id) {
            $requester->shouldReceive('get')->once()->with('/v1/payments/' . $id, ['Authorization: Bearer test'])
                ->andReturn(new \MercadoPago\Woocommerce\Api\Http\HttpResponse(200, [], '', [
                    'id' => $id, 'external_reference' => 'WC-42', 'currency_id' => 'BRL',
                    'collector_id' => '310', 'status' => 'rejected',
                ]));
        }
        $this->installOwnershipDatabase();
        try {
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('Payment evidence mismatch');
            $this->order->syncOrderStatus($order);
        } finally {
            $GLOBALS['wpdb'] = $this->previousDatabase;
        }
    }

    public function testSyncOrderStatusReportsMissingEvidence(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderStatusMock->shouldReceive('getLastNotification')
            ->with($orderMock)
            ->andReturn([]);

        $this->orderStatusMock->shouldReceive('getAllPaymentsData')
            ->with($orderMock, true)
            ->andReturn([]);

        $this->orderStatusMock->shouldNotReceive('processStatus');

        $this->expectException(\DomainException::class);
        $this->order->syncOrderStatus($orderMock);
    }

    public function testSyncOrderStatusFallsBackToPaymentApiWhenKvsMisses(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_status')->andReturn('pending')->byDefault();
        $orderMock->shouldReceive('get_meta')->andReturn('')->byDefault();

        $reads = Mockery::mock(OrderStatus::class);
        $reads->shouldNotReceive('processStatus');
        $this->orderStatusMock->shouldReceive('forOrderSync')->once()->andReturn($reads);
        $this->orderStatusMock->shouldNotReceive('getLastNotification', 'getAllPaymentsData');
        $reads->shouldReceive('getLastNotification')->once()
            ->with($orderMock)
            ->andReturn([]);

        $reads->shouldReceive('getAllPaymentsData')->once()
            ->with($orderMock, true)
            ->andReturn([
                ['status' => 'refunded', 'id' => '100', 'status_detail' => 'refunded'],
                ['status' => 'approved', 'id' => '123', 'status_detail' => 'accredited'],
            ]);

        $this->orderStatusMock->shouldReceive('mapMpStatusToWoocommerceStatus')->andReturn('processing')->byDefault();

        $this->orderMetadataMock->shouldReceive('getUsedGatewayData')->andReturn('woo-mercado-pago-basic');
        $this->orderMetadataMock->shouldReceive('updateOrderCustomFieldsAfterSync')->byDefault();

        $this->orderStatusMock->shouldReceive('processStatus')
            ->once()
            ->with('approved', Mockery::type('array'), $orderMock, 'woo-mercado-pago-basic')->andReturn(true);

        $this->order->syncOrderStatus($orderMock);
    }

    /** @testWith [true]
     *            [false]
     */
    public function testNotificationMismatchFallsBackToVerifiedEvidenceAndRequiresAppliedStatus(bool $applied): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $order->shouldReceive('get_status')->andReturn('completed');
        $notice = ['id' => '111', 'status' => 'pending'];
        $payment = ['id' => '222', 'status' => 'approved', 'status_detail' => 'accredited'];
        $this->orderStatusMock->shouldReceive('getLastNotification')->once()->with($order)->andReturn([$notice]);
        $this->orderStatusMock->shouldReceive('verifyNotification')->once()->with($order, $notice)
            ->andThrow(new \DomainException('Stale notice'));
        $this->orderStatusMock->shouldReceive('getAllPaymentsData')->once()->with($order, true)->andReturn([$payment]);
        $this->orderMetadataMock->shouldReceive('getUsedGatewayData')->with($order)->andReturn('gateway');
        $this->orderStatusMock->shouldReceive('processStatus')->once()
            ->with('approved', $payment, $order, 'gateway')->andReturn($applied);
        if (!$applied) {
            $this->expectException(\DomainException::class);
            $this->expectExceptionMessage('Payment status was not applied');
        }
        $this->order->syncOrderStatus($order);
        $this->addToAssertionCount(1);
    }

    /** @testWith [""]
     *            ["25.5"]
     */
    public function testVerifiedPartialRefundSyncRepairsOnlyMissingRefundMetadata(string $stored): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $order->shouldReceive('get_status')->andReturn('processing');
        $notice = ['status' => 'approved', 'status_detail' => 'partially_refunded', 'id' => '321'];
        $payments = [['id' => '321', 'transaction_amount_refunded' => 25.5]];
        $this->orderStatusMock->shouldReceive('getLastNotification')->once()->with($order)->andReturn([$notice]);
        $this->orderStatusMock->shouldReceive('verifyNotification')->once()->with($order, $notice)->andReturn(true);
        $this->orderStatusMock->shouldReceive('getAllPaymentsData')->once()->with($order)->andReturn($payments);
        $this->orderStatusMock->shouldReceive('mapMpStatusToWoocommerceStatus')->with('refunded')->andReturn('refunded');
        $this->orderMetadataMock->shouldReceive('hasMetadataField')->with($order, 'Mercado Pago - Payment 321', '[Refund')->andReturn(true);
        $this->orderMetadataMock->shouldReceive('getMetadataFieldValue')->with($order, 'Mercado Pago - Payment 321', 'Refund')->andReturn($stored);
        $this->orderMetadataMock->shouldReceive('updateOrderCustomFieldsAfterSync')->times((int) ($stored === ''))->with($order, $payments);
        $this->orderMetadataMock->shouldReceive('getUsedGatewayData')->with($order)->andReturn('gateway');
        $this->orderStatusMock->shouldReceive('processStatus')->once()
            ->with('refunded', array_replace($notice, ['status' => 'refunded']), $order, 'gateway')->andReturn(true);
        $this->order->syncOrderStatus($order);
        $this->addToAssertionCount(1);
    }

    public function testSyncOrderStatusFallbackSkipsRefundWithoutNotification(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderStatusMock->shouldReceive('getLastNotification')
            ->with($orderMock)
            ->andReturn([]);

        $this->orderStatusMock->shouldReceive('getAllPaymentsData')
            ->with($orderMock, true)
            ->andReturn([['status' => 'refunded', 'id' => '456', 'status_detail' => 'refunded']]);

        $this->orderStatusMock->shouldNotReceive('processStatus');

        $this->expectExceptionMessage('Refund synchronization requires a verified notification');
        $this->order->syncOrderStatus($orderMock);
    }

    public function testSyncOrderStatusHandlesException(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderStatusMock->shouldReceive('getLastNotification')
            ->with($orderMock)
            ->andThrow(new Exception('API error'));

        $this->orderStatusMock->shouldNotReceive('processStatus');

        $this->expectExceptionMessage('API error');
        $this->order->syncOrderStatus($orderMock);
    }

    /**
     * selectSyncPendingStatusOrdersCron
     */

    public function testSelectSyncPendingStatusOrdersCronRegistersWhenNotNo(): void
    {
        $cronMock = Mockery::mock(\MercadoPago\Woocommerce\Helpers\Cron::class);
        $cronMock->shouldReceive('registerScheduledEvent')
            ->once()
            ->with('hourly', 'mercadopago_sync_pending_status_order_action');
        $this->setPrivateProperty('cron', $cronMock);

        $datadogMock = Mockery::mock(Datadog::class);
        $datadogMock->shouldReceive('sendEvent')->once();
        $this->setPrivateProperty('datadog', $datadogMock);

        $this->order->selectSyncPendingStatusOrdersCron('hourly');
    }

    public function testSelectSyncPendingStatusOrdersCronUnregistersWhenNo(): void
    {
        $cronMock = Mockery::mock(\MercadoPago\Woocommerce\Helpers\Cron::class);
        $cronMock->shouldReceive('unregisterScheduledEvent')
            ->once()
            ->with('mercadopago_sync_pending_status_order_action');
        $this->setPrivateProperty('cron', $cronMock);

        $datadogMock = Mockery::mock(Datadog::class);
        $datadogMock->shouldReceive('sendEvent')->once();
        $this->setPrivateProperty('datadog', $datadogMock);

        $this->order->selectSyncPendingStatusOrdersCron('no');
    }

    /**
     * registerMetaBox
     */

    public function testRegisterMetaBoxAddsActionsForBothOrderScreens(): void
    {
        $callback = function () {
        };

        WP_Mock::expectActionAdded('add_meta_boxes_shop_order', $callback);
        WP_Mock::expectActionAdded('add_meta_boxes_woocommerce_page_wc-orders', $callback);

        $this->order->registerMetaBox($callback);
    }

    public function testRegisteredMetaboxRendersTheSuppliedOrderData(): void
    {
        $template = Mockery::mock(Template::class);
        $name = 'admin/order/payment-status-metabox-content.php';
        $args = ['status' => 'pending'];
        $template->shouldReceive('getWoocommerceTemplate')->once()->with($name, $args);
        $this->setPrivateProperty('template', $template);
        WP_Mock::userFunction('add_meta_box')->once()
            ->with('mp_payment_status_sync', 'Payment Status', Mockery::type('Closure'))
            ->andReturnUsing(static function ($id, $title, $render) {
                $render();
            });

        $this->order->addMetaBox('mp_payment_status_sync', 'Payment Status', $name, $args);
    }

    public function testMissingOrderSkipsTheSyncPanelBeforeLookingUpPaymentData(): void
    {
        $this->orderMetadataMock->shouldNotReceive('getUsedGatewayData');
        WP_Mock::userFunction('add_meta_box')->never();
        $this->order->addStatusSyncMetabox(null);
    }

    /**
     * Hook registration methods
     */

    public function testRegisterOrderDetailsAfterOrderTableAddsAction(): void
    {
        $callback = function () {
        };
        WP_Mock::expectActionAdded('woocommerce_order_details_after_order_table', $callback);

        $this->order->registerOrderDetailsAfterOrderTable($callback);
    }

    public function testRegisterEmailBeforeOrderTableAddsAction(): void
    {
        $callback = function () {
        };
        WP_Mock::expectActionAdded('woocommerce_email_before_order_table', $callback);

        $this->order->registerEmailBeforeOrderTable($callback);
    }

    public function testRegisterAdminOrderTotalsAfterTotalAddsAction(): void
    {
        $callback = function () {
        };
        WP_Mock::expectActionAdded('woocommerce_admin_order_totals_after_total', $callback);

        $this->order->registerAdminOrderTotalsAfterTotal($callback);
    }

    /**
     * addOrderNote
     */

    public function testAddOrderNoteDelegatesToWcOrder(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('add_order_note')
            ->once()
            ->with('Test note', 0, false);

        $this->order->addOrderNote($orderMock, 'Test note');
    }

    public function testAddOrderNotePassesCustomerNoteAndUser(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('add_order_note')
            ->once()
            ->with('Customer note', 1, true);

        $this->order->addOrderNote($orderMock, 'Customer note', 1, true);
    }

    /**
     * setTicketMetadata
     */

    public function testSetTicketMetadataSavesExternalResourceUrl(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $data = ['transaction_details' => ['external_resource_url' => 'https://example.com/ticket']];

        $this->orderMetadataMock->shouldReceive('setTicketTransactionDetailsData')
            ->once()
            ->with($orderMock, 'https://example.com/ticket');
        $orderMock->shouldReceive('save')->once();

        $this->order->setTicketMetadata($orderMock, $data);
    }

    /**
     * setPixMetadata
     */

    public function testSetPixMetadataSavesAllPixFields(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $gatewayMock = Mockery::mock(\MercadoPago\Woocommerce\Gateways\PixGateway::class);

        $data = [
            'transaction_amount' => 100.50,
            'point_of_interaction' => [
                'transaction_data' => [
                    'qr_code_base64' => 'base64string',
                    'qr_code' => '00020101021226',
                ],
            ],
        ];

        $this->orderMetadataMock->shouldReceive('setTransactionAmountData')->once()->with($orderMock, 100.50);
        $this->orderMetadataMock->shouldReceive('setPixQrBase64Data')->once()->with($orderMock, 'base64string');
        $this->orderMetadataMock->shouldReceive('setPixQrCodeData')->once()->with($orderMock, '00020101021226');
        $gatewayMock->shouldReceive('getCheckoutExpirationDate')->once()->andReturn('2026-04-01');
        $this->orderMetadataMock->shouldReceive('setPixExpirationDateData')->once()->with($orderMock, '2026-04-01');
        $this->orderMetadataMock->shouldReceive('setPixOnData')->once()->with($orderMock, 1);
        $orderMock->shouldReceive('save')->once();

        $this->order->setPixMetadata($gatewayMock, $orderMock, $data);
    }

    /**
     * Helpers
     */

    private function invokeGetMetaboxData(WC_Order $order): array
    {
        $reflection = new \ReflectionMethod(Order::class, 'getMetaboxData');
        $reflection->setAccessible(true);
        return $reflection->invoke($this->order, $order);
    }

    private function invokeGetLastPaymentInfo(WC_Order $order)
    {
        $reflection = new \ReflectionMethod(Order::class, 'getLastPaymentInfo');
        $reflection->setAccessible(true);
        return $reflection->invoke($this->order, $order);
    }

    private function invokePrivateMethod(string $method, array $args)
    {
        $reflection = new \ReflectionMethod(Order::class, $method);
        $reflection->setAccessible(true);
        return $reflection->invoke($this->order, ...$args);
    }

    private function setPrivateProperty(string $property, $value): void
    {
        $reflection = new \ReflectionProperty(Order::class, $property);
        $reflection->setAccessible(true);
        $reflection->setValue($this->order, $value);
    }

    private function syncNotification(): array
    {
        $this->orderMetadataMock->shouldReceive('getUsedGatewayData')->andReturn('gateway');

        return [['status' => 'approved', 'id' => 100]];
    }

    public function testSyncOrderStatusPropagatesPixContentionInsteadOfSwallowingIt(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $this->orderStatusMock->shouldReceive('getLastNotification')->with($order)->andReturn($this->syncNotification());
        $this->orderStatusMock->shouldReceive('processStatus')->andThrow(new \MercadoPago\Woocommerce\Exceptions\OrderStatusLockException('busy'));

        $this->expectException(\MercadoPago\Woocommerce\Exceptions\OrderStatusLockException::class);
        $this->order->syncOrderStatus($order);
    }

    public function testSyncOrderStatusPropagatesPixCompletionFailure(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $this->orderStatusMock->shouldReceive('getLastNotification')->with($order)->andReturn($this->syncNotification());
        $this->orderStatusMock->shouldReceive('processStatus')->andThrow(new \MercadoPago\Woocommerce\Exceptions\PixCompletionException('failed'));

        $this->expectException(\MercadoPago\Woocommerce\Exceptions\PixCompletionException::class);
        $this->order->syncOrderStatus($order);
    }

    public function testSyncOrderStatusReportsAFailureWhenTransactionEffectsAreBusy(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $order->shouldReceive('get_id')->andReturn(84);
        $this->orderStatusMock->shouldReceive('getLastNotification')->with($order)->andReturn($this->syncNotification());
        $this->orderStatusMock->shouldReceive('processStatus')->once()
            ->andThrow(new \MercadoPago\Woocommerce\Exceptions\TransactionLockBusyException());

        $this->assertSame(
            \MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor::SYNC_FAILED,
            $this->order->syncOrderStatus($order)
        );
    }

    public function testPaymentStatusSyncAsksToRetryWhenTransactionEffectsAreBusy(): void
    {
        global $mercadopago;
        $previous = $mercadopago ?? null;
        $retry = Mockery::mock(\MercadoPago\Woocommerce\Order\PixStatusRetry::class);
        $retry->shouldNotReceive('enqueue');
        $mercadopago = (object) ['pixStatusRetry' => $retry];

        $nonce = Mockery::mock(\MercadoPago\Woocommerce\Helpers\Nonce::class);
        $nonce->shouldReceive('validateNonce')->once();
        $currentUser = Mockery::mock(\MercadoPago\Woocommerce\Helpers\CurrentUser::class);
        $currentUser->shouldReceive('validateUserNeededPermissions')->once();
        $this->setPrivateProperty('nonce', $nonce);
        $this->setPrivateProperty('currentUser', $currentUser);

        $this->adminTranslationsMock->statusSync['response_error'] = 'Sync error';
        $this->adminTranslationsMock->statusSync['response_retry'] = 'Try again later.';
        $_POST = ['nonce' => 'n', 'order_id' => '84'];
        \WP_Mock::userFunction('sanitize_post')->andReturnUsing(static fn ($post) => $post);
        \WP_Mock::userFunction('map_deep')->andReturnUsing(static fn ($data, $callback) => is_array($data) ? array_map($callback, $data) : $callback($data));
        \WP_Mock::userFunction('sanitize_text_field')->andReturnUsing(static fn ($value) => (string) $value);

        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $order->shouldReceive('get_id')->andReturn(84);
        \WP_Mock::userFunction('wc_get_order')->with('84')->andReturn($order);
        $this->orderStatusMock->shouldReceive('getLastNotification')->andReturn($this->syncNotification());
        $this->orderStatusMock->shouldReceive('processStatus')
            ->andThrow(new \MercadoPago\Woocommerce\Exceptions\TransactionLockBusyException());

        // Nothing was applied: the admin must not see the success message.
        \WP_Mock::userFunction('wp_send_json_success')->never();
        \WP_Mock::userFunction('wp_send_json_error')->once()->with('Sync error Try again later.', 500);

        try {
            $this->order->paymentStatusSync();
        } finally {
            $mercadopago = $previous;
            $_POST = [];
        }
    }

    public function testCronDoesNotCountBusyTransactionEffectsAsASyncFailure(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $order->shouldReceive('get_id')->andReturn(55);
        $this->orderMetadataMock->shouldReceive('getSyncCronErrorCount')->with($order)->andReturn(0);
        $this->orderMetadataMock->shouldReceive('incrementSyncCronErrorCount')->never();
        $this->orderStatusMock->shouldReceive('getLastNotification')->with($order)->andReturn($this->syncNotification());
        $this->orderStatusMock->shouldReceive('processStatus')->once()
            ->andThrow(new \MercadoPago\Woocommerce\Exceptions\TransactionLockBusyException());
        $metric = Mockery::mock(Datadog::class);
        $metric->shouldReceive('sendEvent')->byDefault();
        $this->setPrivateProperty('datadog', $metric);
        WP_Mock::userFunction('wc_get_orders', ['times' => 1, 'return' => [$order]]);

        $this->order->syncPendingStatusOrders();
        $this->addToAssertionCount(1);
    }

    public function testPaymentStatusSyncRegistersARetryAndReportsARecoverableError(): void
    {
        global $mercadopago;
        $previous = $mercadopago ?? null;
        $retry = Mockery::mock(\MercadoPago\Woocommerce\Order\PixStatusRetry::class);
        $mercadopago = (object) ['pixStatusRetry' => $retry];

        $nonce = Mockery::mock(\MercadoPago\Woocommerce\Helpers\Nonce::class);
        $nonce->shouldReceive('validateNonce')->once();
        $currentUser = Mockery::mock(\MercadoPago\Woocommerce\Helpers\CurrentUser::class);
        $currentUser->shouldReceive('validateUserNeededPermissions')->once();
        $this->setPrivateProperty('nonce', $nonce);
        $this->setPrivateProperty('currentUser', $currentUser);

        $this->adminTranslationsMock->statusSync['response_error'] = 'Sync error';
        $_POST = ['nonce' => 'n', 'order_id' => '84'];
        \WP_Mock::userFunction('sanitize_post')->andReturnUsing(static fn ($post) => $post);
        \WP_Mock::userFunction('map_deep')->andReturnUsing(static fn ($data, $callback) => is_array($data) ? array_map($callback, $data) : $callback($data));
        \WP_Mock::userFunction('sanitize_text_field')->andReturnUsing(static fn ($value) => (string) $value);

        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $order->shouldReceive('get_id')->andReturn(84);
        \WP_Mock::userFunction('wc_get_order')->with('84')->andReturn($order);
        $this->orderStatusMock->shouldReceive('getLastNotification')->andReturn($this->syncNotification());
        $this->orderStatusMock->shouldReceive('processStatus')->andThrow(new \MercadoPago\Woocommerce\Exceptions\OrderStatusLockException('busy'));

        $retry->shouldReceive('enqueue')->once()->with(84, 'sync', '84')->andReturn(3)->ordered();
        \WP_Mock::userFunction('wp_send_json_error')->once()->with(Mockery::type('string'), 503)->ordered();

        try {
            $this->order->paymentStatusSync();
        } finally {
            $mercadopago = $previous;
            $_POST = [];
        }
    }

    /** @dataProvider returnedPreferences */
    public function testReturnedPreferenceWorkerReloadsAndChecksTheOrder(string $gateway, bool $needsPayment, bool $expectSync): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('needs_payment')->andReturn($needsPayment);
        $order->shouldReceive('get_payment_method')->andReturn($gateway);
        WP_Mock::userFunction('wc_get_order')->once()->with(52)->andReturn($order);
        $worker = Mockery::mock(Order::class)->makePartial();
        $worker->shouldReceive('syncOrderStatus')->times($expectSync ? 1 : 0)->with($order);
        $worker->syncReturnedPreference(52);
        $this->addToAssertionCount(1);
    }

    public static function returnedPreferences(): array
    {
        return [
            'Pro' => ['woo-mercado-pago-basic', true, true],
            'Credits' => ['woo-mercado-pago-credits', true, true],
            'paid meanwhile' => ['woo-mercado-pago-basic', false, false],
            'changed payment method' => ['woo-mercado-pago-pix', true, false],
        ];
    }

    public function testCronRetriesPreviouslyCappedOrdersAndClearsErrorsOnRecovery(): void
    {
        $delayed = Mockery::mock(WC_Order::class);
        $due = Mockery::mock(WC_Order::class);
        $delayed->shouldReceive('get_id')->andReturn(11);
        $due->shouldReceive('get_id')->andReturn(12);
        $busy = Mockery::mock(WC_Order::class);
        $busy->shouldReceive('get_id')->andReturn(13);
        $this->orderStatusMock->shouldReceive('isProcessingStatusInCurrentRequest')->once()->with(13)->andReturn(true);
        $this->orderStatusMock->shouldNotReceive('getLastNotification');
        $this->orderMetadataMock->shouldNotReceive('getSyncCronErrorCount')->with($busy);
        $this->orderMetadataMock->shouldNotReceive('incrementSyncCronErrorCount');
        $this->orderMetadataMock->shouldNotReceive('clearSyncCronErrors')->with($busy);
        WP_Mock::userFunction('wc_get_orders')->once()->andReturn([$busy, $delayed, $due]);
        $this->orderMetadataMock->shouldReceive('getSyncCronErrorCount')->twice()->andReturn(3);
        $this->orderMetadataMock->shouldReceive('syncRetryDelayed')->once()->with($delayed)->andReturn(true);
        $this->orderMetadataMock->shouldReceive('syncRetryDelayed')->once()->with($due)->andReturn(false);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($due)->andReturn('orders_smart_pix_v1');
        $sync = Mockery::mock(\MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderSync::class);
        $sync->shouldReceive('synchronize')->once()->with($due);
        $this->setPrivateProperty('smartPixOrderSync', $sync);
        $this->orderMetadataMock->shouldReceive('clearSyncCronErrors')->once()->with($due);
        $metric = Mockery::mock(Datadog::class);
        $metric->shouldReceive('sendEvent')->once();
        $this->setPrivateProperty('datadog', $metric);
        $this->order->syncPendingStatusOrders();
        $this->addToAssertionCount(1);
    }



    /** @dataProvider statusPanelCases */
    public function testOrderScreenUsesOneVerifiedReadForAnEligibleGateway(string $method, bool $hasPayment, bool $showsPanel): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(47);
        $this->storeMock->shouldReceive('getAvailablePaymentGateways')->andReturn([\MercadoPago\Woocommerce\Gateways\CustomGateway::class]);
        $this->orderMetadataMock->shouldReceive('getUsedGatewayData')->with($order)->andReturn($method);
        $eligible = $method === \MercadoPago\Woocommerce\Gateways\CustomGateway::ID;
        $this->orderStatusMock->shouldReceive('getAllPaymentsData')->times((int) $eligible)->with($order)
            ->andReturn($hasPayment ? [['id' => '1', 'status' => 'approved', 'status_detail' => 'accredited', 'payment_type_id' => 'credit_card']] : []);
        $scripts = Mockery::mock(Scripts::class);
        $nonce = Mockery::mock(Nonce::class);
        $this->setPrivateProperty('scripts', $scripts);
        $this->setPrivateProperty('nonce', $nonce);
        $this->urlMock->shouldReceive('getJsAsset')->andReturn('script.js');
        $this->urlMock->shouldReceive('getCssAsset')->andReturn('style.css');
        $nonce->shouldReceive('generateNonce')->with('MP_ORDER_NONCE')->times((int) $showsPanel)->andReturn('test-nonce');
        $scripts->shouldReceive('registerStoreScript')->times((int) $showsPanel)
            ->with('mp_payment_status_sync', 'script.js', ['order_id' => 47, 'nonce' => 'test-nonce']);
        $scripts->shouldReceive('registerStoreStyle')->times((int) $showsPanel)->with('mp_payment_status_sync', 'style.css');
        WP_Mock::userFunction('add_meta_box')->times((int) $showsPanel)->with('mp_payment_status_sync', 'Payment Status', Mockery::type('Closure'));
        $this->order->addStatusSyncMetabox($order);
        $this->addToAssertionCount(1);
    }

    public static function statusPanelCases(): array
    {
        return [
            'verified Mercado Pago payment' => [\MercadoPago\Woocommerce\Gateways\CustomGateway::ID, true, true],
            'awaiting verified payment' => [\MercadoPago\Woocommerce\Gateways\CustomGateway::ID, false, false],
            'bank transfer outside Mercado Pago' => ['bacs', true, false],
        ];
    }

    /** @testWith [true]
     *            [false]
     */
    public function testStatusSyncCompletesMissingPaymentFieldsAndPreservesCompleteMetadata(bool $complete): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $order->shouldReceive('get_status')->andReturn('processing');
        $order->shouldReceive('get_meta')->with('Mercado Pago - Payment 123')->andReturn('existing entry');
        $payments = [['id' => '123']];
        $this->orderStatusMock->shouldReceive('getAllPaymentsData')->with($order)->andReturn($payments);
        $this->orderStatusMock->shouldReceive('getLastNotification')->andReturn([['status' => 'approved']]);
        $this->orderStatusMock->shouldReceive('mapMpStatusToWoocommerceStatus')->with('approved')->andReturn('processing');
        $this->orderStatusMock->shouldReceive('processStatus')->once()->andReturn(true);
        $this->orderMetadataMock->shouldReceive('hasMetadataField')->with($order, 'Mercado Pago - Payment 123', Mockery::type('string'))
            ->andReturnUsing(static function ($order, $key, $field) use ($complete) {
                return $field !== '[Refund' || $complete;
            });
        $this->orderMetadataMock->shouldReceive('getUsedGatewayData')->andReturn('custom');
        $this->orderMetadataMock->shouldReceive('updateOrderCustomFieldsAfterSync')->times((int) !$complete)->with($order, $payments);
        $this->order->syncOrderStatus($order);
        $this->addToAssertionCount(1);
    }

    /** @dataProvider preferenceWorkerOutcomes */
    public function testReturnedPreferenceRetriesProviderOutagesButNotAnEmptyPreference(bool $outage, int $retry, bool $reschedule): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('needs_payment')->andReturn(true);
        $order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-basic');
        WP_Mock::userFunction('wc_get_order')->once()->with(52)->andReturn($order);
        $this->orderStatusMock->shouldReceive('getLastNotification')->with($order)->andReturn([]);
        $read = $this->orderStatusMock->shouldReceive('getAllPaymentsData')->once()->with($order, true);
        if ($outage) {
            $read->andThrow(new \RuntimeException('Provider unavailable'));
        } else {
            $read->andReturn([]);
        }
        $start = time();
        WP_Mock::userFunction('wp_schedule_single_event')->times((int) $reschedule)->with(
            Mockery::on(static function ($at) use ($start) {
                return $at >= $start + 3600 && $at <= time() + 3600;
            }),
            Order::RETURNED_PREFERENCE_HOOK,
            [52, $retry + 1]
        );
        $this->orderStatusMock->shouldNotReceive('processStatus');
        $this->order->syncReturnedPreference(52, $retry);
        $this->addToAssertionCount(1);
    }

    public static function preferenceWorkerOutcomes(): array
    {
        return [
            'initial outage' => [true, 0, true],
            'second outage' => [true, 1, true],
            'last retry' => [true, 2, false],
            'unpaid preference' => [false, 0, false],
        ];
    }
}
