<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\CancellationEvaluation;
use MercadoPago\Woocommerce\Order\OrderCancellationTelemetry;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\RefundReconciliationLock;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Libraries\Logs\Transports\File;
use MercadoPago\Woocommerce\Libraries\Logs\Transports\Remote;
use MercadoPago\Woocommerce\Api\Http\HttpResponse as Response;
use PHPUnit\Framework\TestCase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery;
use WP_Mock;
use WC_Order;

class OrderStatusTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function testSmartTransferPendingGuidanceIsABuyerNoteAndIsNotRepeated(): void
    {
        $native = Mockery::mock(WC_Order::class);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($native)->andReturn('orders_smart_pix_v1');
        $native->shouldReceive('get_status')->with('edit')->andReturn('pending');
        $native->shouldReceive('get_meta')->with('_mp_smart_pix_pending_note', true)->andReturn('', '17');
        $message = 'Pix via Open Finance: awaiting payment confirmation. Follow the payment status on the order page.';
        WP_Mock::userFunction('__', ['args' => [$message, 'woocommerce-mercadopago'], 'return' => 'Localized pending guidance']);
        $native->shouldReceive('add_order_note')->once()->with('Localized pending guidance', 1)->andReturn(17);
        $native->shouldReceive('update_meta_data')->once()->with('_mp_smart_pix_pending_note', '17');
        $native->shouldReceive('save_meta_data')->once();
        $native->shouldNotReceive('payment_complete', 'update_status');
        $this->orderStatus->addSmartPixPendingNote($native);
        $this->orderStatus->addSmartPixPendingNote($native);
        $this->assertTrue(true);
    }

    private OrderStatus $orderStatus;
    private StoreTranslations $storeTranslationsMock;
    private OrderMetadata $orderMetadataMock;
    private Seller $sellerMock;
    private Requester $requesterMock;
    private Logs $logsMock;

    public function setUp(): void
    {
        WP_Mock::setUp();

        $this->storeTranslationsMock = Mockery::mock(StoreTranslations::class);
        $this->storeTranslationsMock->orderStatus = [
            'payment_approved' => 'Payment Approved',
            'cho_approved' => 'Payment Approved',
            'cho_pending' => 'Payment Pending',
            'pending' => 'The customer has not made the payment yet.',
            'cho_default' => 'Default Message',
            'in_process' => 'In Process',
            'rejected' => 'Rejected',
            'refunded' => 'Refunded',
            'partial_refunded' => 'Partially Refunded: ',
            'cancelled' => 'Cancelled',
            'in_mediation' => 'In Mediation',
            'charged_back' => 'Charged Back',
            'validate_order_1' => 'Validate Order 1',
            'validate_order_2' => 'Validate Order 2'
        ];
        $this->storeTranslationsMock->commonMessages = [
            'cho_approved' => 'Payment Approved',
            'cho_pending' => 'Payment Pending',
            'cho_default' => 'Default Message'
        ];

        $this->orderMetadataMock = Mockery::mock(OrderMetadata::class);
        // Refund dedup — default: no refund applied yet, persist is a no-op.
        // Individual tests may override these to exercise the skip path.
        $this->orderMetadataMock->shouldReceive('getAppliedRefundIds')->byDefault()->andReturn([]);
        $this->orderMetadataMock->shouldReceive('addAppliedRefundId')->byDefault()->andReturnNull();
        // checkout_type segmentation for refund metrics — default null (legacy order).
        $this->orderMetadataMock->shouldReceive('getCheckoutType')->byDefault()->andReturnNull();
        // Payment contract — default empty (legacy order, not owned by Smart Pix).
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->byDefault()->andReturn('');
        $this->sellerMock = Mockery::mock(Seller::class);
        $this->requesterMock = Mockery::mock(Requester::class);

        $this->logsMock = Mockery::mock(Logs::class);
        $fileMock = Mockery::mock(File::class);
        $remoteMock = Mockery::mock(Remote::class);
        $fileMock->shouldIgnoreMissing();
        $remoteMock->shouldIgnoreMissing();
        $this->logsMock->file = $fileMock;
        $this->logsMock->remote = $remoteMock;

        $this->orderStatus = new OrderStatus(
            $this->storeTranslationsMock,
            $this->orderMetadataMock,
            $this->sellerMock,
            $this->requesterMock,
            $this->logsMock
        );
    }

    public function tearDown(): void
    {
        WP_Mock::tearDown();
    }

    public function testSmartPixApprovalAddsTheSameInternalAndBuyerNotesWithoutRepeatingPaymentCompletion(): void
    {
        $native = Mockery::mock(WC_Order::class);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($native)
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $notes = [];
        $native->shouldReceive('add_order_note')->twice()->andReturnUsing(static function (string $message, int $customer = 0) use (&$notes): int {
            $notes[] = [$message, $customer];
            return count($notes);
        });
        $native->shouldNotReceive('payment_complete', 'update_status', 'save');

        $this->orderStatus->addSmartPixStatusNotes($native, 'approved');
        $this->assertSame([['Mercado Pago: Payment Approved', 0], ['Mercado Pago: Payment Approved', 1]], $notes);
    }

    public function testSmartPixNoteWriterRejectsAnUnrelatedPaymentContract(): void
    {
        $native = Mockery::mock(WC_Order::class);
        $native->shouldNotReceive('add_order_note', 'payment_complete', 'update_status');
        $this->expectException(\InvalidArgumentException::class);
        $this->orderStatus->addSmartPixStatusNotes($native, 'approved');
    }

    public function testProcessStatusSkipsLegacyEffectsForSmartPixOrdersContract(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldNotReceive('payment_complete');
        $orderMock->shouldNotReceive('update_status');
        $orderMock->shouldNotReceive('add_order_note');
        $orderMock->shouldNotReceive('save');
        $this->orderMetadataMock->shouldReceive('getPaymentContract')
            ->once()
            ->with($orderMock)
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);

        $applied = $this->orderStatus->processStatus('approved', ['status' => 'approved'], $orderMock, 'WC_WooMercadoPago_Pix_Gateway');

        $this->assertFalse($applied);
    }

    /**
     * @dataProvider legacyStatusProvider
     */
    public function testProcessStatusSkipsEveryLegacyStatusForSmartPixOrdersContract(string $status): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldNotReceive('payment_complete');
        $orderMock->shouldNotReceive('update_status');
        $orderMock->shouldNotReceive('add_order_note');
        $orderMock->shouldNotReceive('save');
        WP_Mock::userFunction('wc_create_refund', ['times' => 0]);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')
            ->once()
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $this->orderMetadataMock->shouldNotReceive('addAppliedRefundId');

        $applied = $this->orderStatus->processStatus($status, ['status' => $status], $orderMock, 'WC_WooMercadoPago_Pix_Gateway');

        $this->assertFalse($applied);
    }

    public static function legacyStatusProvider(): array
    {
        return [
            'approved' => ['approved'],
            'pending' => ['pending'],
            'in process' => ['in_process'],
            'rejected' => ['rejected'],
            'refunded' => ['refunded'],
            'cancelled' => ['cancelled'],
            'in mediation' => ['in_mediation'],
            'charged back' => ['charged_back'],
            'unknown status' => ['unknown_status'],
        ];
    }

    /**
     * @dataProvider nonSmartPixContractProvider
     */
    public function testProcessStatusKeepsLegacyFlowForOrdersWithoutTheSmartPixContract($contract): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-custom');
        $orderMock->shouldReceive('update_status')->once();
        $orderMock->shouldReceive('add_order_note')->once();
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->once()->andReturn($contract);

        $applied = $this->orderStatus->processStatus('in_mediation', [], $orderMock, 'WC_WooMercadoPago_Custom_Gateway');

        $this->assertTrue($applied);
    }

    public static function nonSmartPixContractProvider(): array
    {
        return [
            'legacy empty contract' => [''],
            'null contract' => [null],
            'another contract' => ['payments_v1'],
            'different version' => ['orders_smart_pix_v2'],
            'padded value' => [' orders_smart_pix_v1'],
            'different case' => ['ORDERS_SMART_PIX_V1'],
        ];
    }

    public function testSmartPixSkipLogsOnlyAFixedReason(): void
    {
        $fileMock = Mockery::mock(File::class);
        $fileMock->shouldReceive('info')
            ->once()
            ->with('Legacy status flow skipped for a Smart Pix Orders contract', OrderStatus::class);
        $fileMock->shouldNotReceive('error');
        $fileMock->shouldNotReceive('warning');
        $this->logsMock->file = $fileMock;
        $orderMock = Mockery::mock(WC_Order::class);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);

        $applied = $this->orderStatus->processStatus('approved', ['id' => 'SYNTHETIC_PAYMENT', 'payer' => ['email' => 'buyer@example.test']], $orderMock, 'WC_WooMercadoPago_Pix_Gateway');

        $this->assertFalse($applied);
    }

    public function testGetOrderStatusMessageReturnsCorrectMessage(): void
    {
        $message = $this->orderStatus->getOrderStatusMessage('approved');
        $this->assertEquals('Payment Approved', $message);

        $message = $this->orderStatus->getOrderStatusMessage('unknown_status');
        $this->assertEquals('Default Message', $message);
    }

    /**
     * @dataProvider refundReconciliationQueueIdentifiersProvider
     */
    public function testQueuePaymentRefundReconciliationSchedulesTheInitialAttempt(string $paymentId, string $refundId): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->once()->andReturn(7);
        $order->shouldNotReceive('read_meta_data', 'update_meta_data', 'save');
        $this->requesterMock->shouldNotReceive('get', 'post');
        $args = [7, $paymentId, $refundId, 1];
        WP_Mock::userFunction('wp_next_scheduled', [
            'args' => ['mp_reconcile_payment_refund', static function (array $actualArgs) use ($args): bool {
                return $actualArgs === $args;
            }],
            'times' => 1,
            'return' => false,
        ]);
        $scheduled = null;
        WP_Mock::userFunction('wp_schedule_single_event', [
            'times' => 1,
            'return' => static function ($timestamp, $hook, $eventArgs) use (&$scheduled): bool {
                $scheduled = [$timestamp, $hook, $eventArgs];
                return true;
            },
        ]);
        $before = time();

        $this->orderStatus->queuePaymentRefundReconciliation($order, $paymentId, $refundId);

        $after = time();
        $this->assertIsArray($scheduled);
        $this->assertSame('mp_reconcile_payment_refund', $scheduled[1]);
        $this->assertSame($args, $scheduled[2]);
        $this->assertIsInt($scheduled[0]);
        $this->assertGreaterThanOrEqual($before + 60, $scheduled[0]);
        $this->assertLessThanOrEqual($after + 60, $scheduled[0]);
    }

    public function refundReconciliationQueueIdentifiersProvider(): array
    {
        return [
            'numeric identifiers' => ['12345', '101'],
            'leading zeroes are preserved' => ['0012345', '00101'],
        ];
    }

    /**
     * @dataProvider invalidRefundReconciliationQueueIdentifiersProvider
     */
    public function testQueuePaymentRefundReconciliationRejectsInvalidIdentifiers(string $paymentId, string $refundId): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->never()->andReturn(7);
        $order->shouldNotReceive('read_meta_data', 'update_meta_data', 'save');
        $this->requesterMock->shouldNotReceive('get', 'post');
        WP_Mock::userFunction('wp_next_scheduled', ['times' => 0]);
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 0]);

        $this->assertNull($this->orderStatus->queuePaymentRefundReconciliation($order, $paymentId, $refundId));
    }

    public function invalidRefundReconciliationQueueIdentifiersProvider(): array
    {
        return [
            'empty payment identifier' => ['', '101'],
            'alphabetic payment identifier' => ['payment', '101'],
            'mixed payment identifier' => ['123x', '101'],
            'scientific payment identifier' => ['1e3', '101'],
            'signed payment identifier' => ['+12345', '101'],
            'empty refund identifier' => ['12345', ''],
            'alphabetic refund identifier' => ['12345', 'refund'],
            'mixed refund identifier' => ['12345', '101x'],
            'scientific refund identifier' => ['12345', '1e3'],
            'signed refund identifier' => ['12345', '+101'],
        ];
    }

    /**
     * @dataProvider refundReconciliationQueueIdentifiersProvider
     */
    public function testQueuePaymentRefundReconciliationDoesNotDuplicateTheSameEvent(string $paymentId, string $refundId): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->once()->andReturn(7);
        $this->requesterMock->shouldNotReceive('get', 'post');
        $args = [7, $paymentId, $refundId, 1];
        WP_Mock::userFunction('wp_next_scheduled', [
            'args' => ['mp_reconcile_payment_refund', static function (array $actualArgs) use ($args): bool {
                return $actualArgs === $args;
            }],
            'times' => 1,
            'return' => time() + 60,
        ]);
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 0]);

        $this->assertNull($this->orderStatus->queuePaymentRefundReconciliation($order, $paymentId, $refundId));
    }

    public function testRetryPaymentRefundReconciliationRepairsTheExistingOrdersMetadata(): void
    {
        $values = [
            '_Mercado_Pago_Payment_IDs' => '12345',
            'is_production_mode' => null,
            OrderMetadata::APPLIED_REFUND_IDS => '["101","102"]',
            'Mercado Pago - Payment 12345' => '[Amount 100]/[Paid 100]/[Refund 9]',
        ];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->once()->andReturn(7);
        $order->shouldReceive('read_meta_data')->with(true)->atLeast()->once();
        $order->shouldReceive('get_meta')->andReturnUsing(static function (string $key, bool $single = true) use (&$values) {
            return $values[$key] ?? '';
        });
        $order->shouldReceive('update_meta_data')->once()
            ->with('Mercado Pago - Payment 12345', '[Amount 100]/[Paid 100]/[Refund 14]')
            ->andReturnUsing(static function (string $key, string $value) use (&$values): void {
                $values[$key] = $value;
            });
        $order->shouldReceive('save')->once();
        $order->shouldNotReceive('payment_complete', 'update_status', 'add_order_note', 'add_meta_data');
        WP_Mock::userFunction('wc_get_order', ['args' => [7], 'times' => 1, 'return' => $order]);
        WP_Mock::userFunction('wc_create_refund', ['times' => 0]);
        WP_Mock::userFunction('wp_next_scheduled', ['times' => 0]);
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 0]);

        $database = Mockery::mock(\stdClass::class);
        $database->options = 'wp_options';
        $database->prefix = 'wp_';
        $database->shouldReceive('insert')->once()
            ->with('wp_options', Mockery::type('array'), ['%s', '%s', '%s'])->andReturn(1);
        $database->shouldReceive('delete')->once()
            ->with('wp_options', Mockery::type('array'), ['%s', '%s'])->andReturn(1);
        $metadata = new OrderMetadata(new OrderMeta(), $this->logsMock, new RefundReconciliationLock($database));
        $status = new OrderStatus(
            $this->storeTranslationsMock,
            $metadata,
            $this->sellerMock,
            $this->requesterMock,
            $this->logsMock
        );
        $this->sellerMock->shouldReceive('getCredentialsAccessToken')->once()->andReturn('test-token');
        $paymentResponse = Mockery::mock(Response::class);
        $paymentResponse->shouldReceive('getStatus')->andReturn(200);
        $paymentResponse->shouldReceive('getData')->andReturn([
            'id' => 12345,
            'transaction_amount' => 100,
            'transaction_amount_refunded' => 14,
        ]);
        $refundsResponse = Mockery::mock(Response::class);
        $refundsResponse->shouldReceive('getStatus')->andReturn(200);
        $refundsResponse->shouldReceive('getData')->andReturn([
            ['id' => 101, 'payment_id' => 12345, 'amount' => 9, 'status' => 'approved'],
            ['id' => 102, 'payment_id' => 12345, 'amount' => 5, 'status' => 'approved'],
        ]);
        $headers = ['Authorization: Bearer test-token'];
        $this->requesterMock->shouldReceive('get')->once()
            ->with('/v1/payments/12345', $headers)->andReturn($paymentResponse);
        $this->requesterMock->shouldReceive('get')->once()
            ->with('/v1/payments/12345/refunds', $headers)->andReturn($refundsResponse);
        $this->requesterMock->shouldNotReceive('post');

        $this->assertNull($status->retryPaymentRefundReconciliation(7, '12345', '102', 3));

        $this->assertSame('[Amount 100]/[Paid 100]/[Refund 14]', $values['Mercado Pago - Payment 12345']);
        $this->assertSame('["101","102"]', $values[OrderMetadata::APPLIED_REFUND_IDS]);
    }

    public function testRetryPaymentRefundReconciliationDoesNothingWhenTheOrderDoesNotExist(): void
    {
        WP_Mock::userFunction('wc_get_order', ['args' => [7], 'times' => 1, 'return' => false]);
        WP_Mock::userFunction('wc_create_refund', ['times' => 0]);
        WP_Mock::userFunction('wp_next_scheduled', ['times' => 0]);
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 0]);
        $this->requesterMock->shouldNotReceive('get', 'post');
        $this->orderMetadataMock->shouldNotReceive('replaceRefundedAmountForPayment');

        $this->assertNull($this->orderStatus->retryPaymentRefundReconciliation(7, '12345', '101', 3));
    }

    private function expectRefundReconciliationSnapshot(WC_Order $order, float $total, array $refunds): void
    {
        $order->shouldReceive('read_meta_data')->with(true)->atLeast()->once();
        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($order)->atLeast()->once()->andReturn('12345');
        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($order)->once()->andReturn(null);
        $this->sellerMock->shouldReceive('getCredentialsAccessToken')->once()->andReturn('test-token');

        $paymentResponse = Mockery::mock(Response::class);
        $paymentResponse->shouldReceive('getStatus')->andReturn(200);
        $paymentResponse->shouldReceive('getData')->andReturn([
            'id' => 12345,
            'transaction_amount' => 100,
            'transaction_amount_refunded' => $total,
        ]);
        $refundsResponse = Mockery::mock(Response::class);
        $refundsResponse->shouldReceive('getStatus')->andReturn(200);
        $refundsResponse->shouldReceive('getData')->andReturn($refunds);
        $headers = ['Authorization: Bearer test-token'];
        $this->requesterMock->shouldReceive('get')
            ->once()->with('/v1/payments/12345', $headers)->andReturn($paymentResponse);
        $this->requesterMock->shouldReceive('get')
            ->once()->with('/v1/payments/12345/refunds', $headers)->andReturn($refundsResponse);
    }

    public function testReconcilePaymentRefundRepairsAppliedRefundOnly(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->expectRefundReconciliationSnapshot($order, 9.0, [
            ['id' => 101, 'payment_id' => 12345, 'amount' => 9, 'status' => 'approved'],
        ]);
        $this->orderMetadataMock->shouldReceive('getAppliedRefundIds')
            ->with($order)->andReturn(['101']);
        $this->orderMetadataMock->shouldReceive('replaceRefundedAmountForPayment')
            ->once()->with($order, '12345', 9.0, Mockery::type('array'))->andReturn(true);

        $this->assertTrue($this->orderStatus->reconcilePaymentRefund($order, '12345', '101'));
    }

    public function testReconcilePaymentRefundRejectsNonNumericIdentifiersBeforeRequest(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->requesterMock->shouldNotReceive('get');
        $this->assertFalse($this->orderStatus->reconcilePaymentRefund($order, 'not-a-payment', '101'));
        $this->assertFalse($this->orderStatus->reconcilePaymentRefund($order, '12345', 'not-a-refund'));
    }

    public function testReconcilePaymentRefundDoesNotPrecountPendingRefund(): void
    {
        WP_Mock::userFunction('wp_next_scheduled', ['times' => 1, 'return' => false]);
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 1, 'return' => true]);
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(7);
        $this->expectRefundReconciliationSnapshot($order, 14.0, [
            ['id' => 101, 'payment_id' => 12345, 'amount' => 9, 'status' => 'approved'],
            ['id' => 102, 'payment_id' => 12345, 'amount' => 5, 'status' => 'approved'],
        ]);
        $this->orderMetadataMock->shouldReceive('getAppliedRefundIds')
            ->with($order)->andReturn(['101']);
        $this->orderMetadataMock->shouldNotReceive('replaceRefundedAmountForPayment');

        $this->assertFalse($this->orderStatus->reconcilePaymentRefund($order, '12345', '101'));
    }

    public function testReconcilePaymentRefundRepairsAfterSecondRefundApplied(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->expectRefundReconciliationSnapshot($order, 14.0, [
            ['id' => 101, 'payment_id' => 12345, 'amount' => 9, 'status' => 'approved'],
            ['id' => 102, 'payment_id' => 12345, 'amount' => 5, 'status' => 'approved'],
        ]);
        $this->orderMetadataMock->shouldReceive('getAppliedRefundIds')
            ->with($order)->andReturn(['101', '102']);
        $this->orderMetadataMock->shouldReceive('replaceRefundedAmountForPayment')
            ->once()->with($order, '12345', 14.0, Mockery::type('array'))->andReturn(true);

        $this->assertTrue($this->orderStatus->reconcilePaymentRefund($order, '12345', '102'));
    }

    public function testAppliedSecondRefundRepairsPersistedNineToFourteen(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $stored = '[Amount 100]/[Paid 100]/[Refund 9]';
        $order->shouldReceive('get_id')->andReturn(7);
        $order->shouldReceive('read_meta_data')->with(true)->atLeast()->once();
        $order->shouldReceive('get_meta')->with('Mercado Pago - Payment 12345')
            ->andReturnUsing(function () use (&$stored): string {
                return $stored;
            });

        $orderMeta = Mockery::mock(OrderMeta::class);
        $orderMeta->shouldReceive('get')->with($order, OrderMetadata::APPLIED_REFUND_IDS, true)
            ->andReturn('["101","102"]');
        $orderMeta->shouldReceive('update')->once()
            ->with($order, 'Mercado Pago - Payment 12345', '[Amount 100]/[Paid 100]/[Refund 14]')
            ->andReturnUsing(function ($order, $key, $value) use (&$stored): void {
                $stored = $value;
            });
        $lock = Mockery::mock(RefundReconciliationLock::class);
        $token = ['name' => 'test-lock', 'value' => 'test-owner'];
        $lock->shouldReceive('acquire')->with(7, '12345')->twice()->andReturn($token);
        $lock->shouldReceive('release')->with($token)->twice()->andReturn(true);
        $metadata = Mockery::mock(OrderMetadata::class, [$orderMeta, $this->logsMock, $lock])->makePartial();
        $metadata->shouldReceive('getPaymentsIdMeta')->with($order)->andReturn('12345');
        $metadata->shouldReceive('getIsProductionModeData')->with($order)->andReturn(null);
        $status = new OrderStatus(
            $this->storeTranslationsMock,
            $metadata,
            $this->sellerMock,
            $this->requesterMock,
            $this->logsMock
        );

        $this->sellerMock->shouldReceive('getCredentialsAccessToken')->once()->andReturn('test-token');
        $paymentResponse = Mockery::mock(Response::class);
        $paymentResponse->shouldReceive('getStatus')->andReturn(200);
        $paymentResponse->shouldReceive('getData')->andReturn([
            'id' => 12345,
            'transaction_amount' => 100,
            'transaction_amount_refunded' => 14,
        ]);
        $refundsResponse = Mockery::mock(Response::class);
        $refundsResponse->shouldReceive('getStatus')->andReturn(200);
        $refundsResponse->shouldReceive('getData')->andReturn([
            ['id' => 101, 'payment_id' => 12345, 'amount' => 9, 'status' => 'approved'],
            ['id' => 102, 'payment_id' => 12345, 'amount' => 5, 'status' => 'approved'],
        ]);
        $headers = ['Authorization: Bearer test-token'];
        $this->requesterMock->shouldReceive('get')->twice()
            ->andReturn($paymentResponse, $refundsResponse);

        $this->assertTrue($status->reconcilePaymentRefund($order, '12345', '102'));
        $this->assertSame('[Amount 100]/[Paid 100]/[Refund 14]', $stored);
        // Redelivery with the same remote snapshot leaves the metadata unchanged.
        $this->requesterMock->shouldReceive('get')->twice()
            ->andReturn($paymentResponse, $refundsResponse);
        $this->sellerMock->shouldReceive('getCredentialsAccessToken')->once()->andReturn('test-token');
        $this->assertTrue($status->reconcilePaymentRefund($order, '12345', '102'));
        $this->assertSame('[Amount 100]/[Paid 100]/[Refund 14]', $stored);
    }

    public function testReconcilePaymentRefundRejectsIncompleteList(): void
    {
        WP_Mock::userFunction('wp_next_scheduled', ['times' => 1, 'return' => false]);
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 1, 'return' => true]);
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(7);
        $this->expectRefundReconciliationSnapshot($order, 14.0, [
            ['id' => 101, 'payment_id' => 12345, 'amount' => 9, 'status' => 'approved'],
        ]);
        $this->orderMetadataMock->shouldReceive('getAppliedRefundIds')
            ->with($order)->andReturn(['101']);
        $this->orderMetadataMock->shouldNotReceive('replaceRefundedAmountForPayment');

        $this->assertFalse($this->orderStatus->reconcilePaymentRefund($order, '12345', '101'));
    }

    public function testReconcilePaymentRefundRejectsWrongPaymentInList(): void
    {
        WP_Mock::userFunction('wp_next_scheduled', ['times' => 1, 'return' => false]);
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 1, 'return' => true]);
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(7);
        $this->expectRefundReconciliationSnapshot($order, 9.0, [
            ['id' => 101, 'payment_id' => 99999, 'amount' => 9, 'status' => 'approved'],
        ]);
        $this->orderMetadataMock->shouldReceive('getAppliedRefundIds')
            ->with($order)->andReturn(['101']);
        $this->orderMetadataMock->shouldNotReceive('replaceRefundedAmountForPayment');

        $this->assertFalse($this->orderStatus->reconcilePaymentRefund($order, '12345', '101'));
    }

    public function testMapMpStatusToWoocommerceStatusReturnsCorrectWoocommerceStatus(): void
    {
        $statusMappings = [
            'pending' => 'pending',
            'approved' => 'processing',
            'inprocess' => 'on-hold',
            'inmediation' => 'on-hold',
            'rejected' => 'failed',
            'cancelled' => 'cancelled',
            'refunded' => 'refunded',
            'chargedback' => 'refunded',
        ];

        foreach ($statusMappings as $mpStatus => $expectedWooStatus) {
            $result = $this->orderStatus->mapMpStatusToWoocommerceStatus($mpStatus);
            $this->assertEquals($expectedWooStatus, $result);
        }
    }

    public function testInMediationFlowAddsOrderNotesAndUpdatesStatus(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_status')->andReturn('pending');
        $orderMock->shouldReceive('update_status')->with('on-hold')->once();
        $orderMock->shouldReceive('add_order_note')->with('Mercado Pago: In Mediation')->once();

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('inMediationFlow');
        $method->setAccessible(true);

        $method->invoke($this->orderStatus, $orderMock);
    }

    public function testChargedBackFlowAddsOrderNotesAndUpdatesStatus(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_status')->andReturn('pending');
        $orderMock->shouldReceive('update_status')->with('refunded')->once();
        $orderMock->shouldReceive('add_order_note')->with('Mercado Pago: Charged Back')->once();

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('chargedBackFlow');
        $method->setAccessible(true);

        $method->invoke($this->orderStatus, $orderMock);
    }

    public function testRefundedFlowFullRefundUpdatesOrderStatus(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('update_status')->with('refunded', 'Mercado Pago: Refunded')->once();
        $this->orderMetadataMock->expects()->getPaymentsIdMeta($orderMock)->andReturn('123');
        $this->orderMetadataMock->expects()->getIsProductionModeData($orderMock)->andReturn('no');
        $this->sellerMock->expects()->getCredentialsAccessTokenTest()->andReturn('fixture-token');
        $response = Mockery::mock(Response::class);
        $response->shouldReceive('getStatus')->andReturn(200);
        $response->expects()->getData()->andReturn(['status' => 'refunded', 'status_detail' => 'refunded']);
        $this->requesterMock->expects()->get('/v1/payments/123', ['Authorization: Bearer fixture-token'])->andReturn($response);

        $data = [
            'notification_id' => 'notification_123',
            'transaction_amount' => 100.0,
            'total_refunded' => 100.0,
            'transaction_amount_refunded' => 100.0,
        ];

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('refundedFlow');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($this->orderStatus, $data, $orderMock));
    }

    public function testRefundedFlowPartialRefundCreatesRefundAndAddsNote(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $orderMock->shouldReceive('add_order_note')->with('Mercado Pago: Partially Refunded: 25.5');

        $paymentsData = [
            [
                'id' => 'payment_123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.5
            ]
        ];

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('payment_123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($paymentsData[0]);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/payment_123', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock);

        $data = [
            'notification_id' => 'notification_123',
            'transaction_amount' => 100.0,
            'total_refunded' => 25.5,
            'transaction_amount_refunded' => 25.5,
            'current_refund' => ['id' => 'refund_123'],
            'refunds_notifying' => [
                ['id' => 'refund_123', 'amount' => 25.5]
            ]
        ];

        WP_Mock::userFunction('wc_create_refund', [
            'times' => 1,
            'args' => [
                ['amount' => 25.5, 'reason' => 'Refunded', 'order_id' => 123]
            ],
            'return' => true
        ]);
        WP_Mock::userFunction('is_wp_error', ['return' => false]);

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('refundedFlow');
        $method->setAccessible(true);

        $method->invoke($this->orderStatus, $data, $orderMock);
    }

    /**
     * Dedup: when the notification's current_refund id is already in the applied-refunds
     * list, refundedFlow skips it — no wc_create_refund, no order note, no re-persist.
     */
    public function testRefundedFlowSkipsWhenRefundIdAlreadyApplied(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);

        // Refund already recorded at refund time (e.g. originated from the panel).
        $this->orderMetadataMock->shouldReceive('getAppliedRefundIds')
            ->with($orderMock)
            ->andReturn(['refund_123']);
        // Must not persist again nor create a WC refund / order note.
        $this->orderMetadataMock->shouldNotReceive('addAppliedRefundId');
        $orderMock->shouldNotReceive('add_order_note');

        $paymentsData = [
            [
                'id' => 'payment_123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.5
            ]
        ];

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('payment_123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($paymentsData[0]);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/payment_123', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock);

        $data = [
            'notification_id' => 'notification_123',
            'transaction_amount' => 100.0,
            'total_refunded' => 25.5,
            'transaction_amount_refunded' => 25.5,
            'current_refund' => ['id' => 'refund_123'],
            'refunds_notifying' => [
                ['id' => 'refund_123', 'amount' => 25.5]
            ]
        ];

        // wc_create_refund must NOT be called on the skip path.
        WP_Mock::userFunction('wc_create_refund', [
            'times' => 0,
            'return' => true
        ]);

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('refundedFlow');
        $method->setAccessible(true);

        $method->invoke($this->orderStatus, $data, $orderMock);
    }

    /**
     * Dedup: a first-time refund persists its id after creating the WC refund.
     */
    public function testRefundedFlowPersistsRefundIdAfterCreatingRefund(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        // The order note is emitted exactly once, only after a successful wc_create_refund.
        $orderMock->shouldReceive('add_order_note')->once()->with('Mercado Pago: Partially Refunded: 25.5');

        $paymentsData = [
            [
                'id' => 'payment_123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.5
            ]
        ];

        // No refund applied yet -> proceed and persist afterwards.
        $this->orderMetadataMock->shouldReceive('getAppliedRefundIds')
            ->with($orderMock)
            ->andReturn([]);
        $this->orderMetadataMock->shouldReceive('addAppliedRefundId')
            ->once()
            ->with($orderMock, 'refund_123');

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('payment_123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($paymentsData[0]);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/payment_123', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock);

        $data = [
            'notification_id' => 'notification_123',
            'transaction_amount' => 100.0,
            'total_refunded' => 25.5,
            'transaction_amount_refunded' => 25.5,
            'current_refund' => ['id' => 'refund_123'],
            'refunds_notifying' => [
                ['id' => 'refund_123', 'amount' => 25.5]
            ]
        ];

        WP_Mock::userFunction('wc_create_refund', [
            'times' => 1,
            'args' => [
                ['amount' => 25.5, 'reason' => 'Refunded', 'order_id' => 123]
            ],
            'return' => true
        ]);
        WP_Mock::userFunction('is_wp_error', [
            'return' => false,
        ]);

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('refundedFlow');
        $method->setAccessible(true);

        $method->invoke($this->orderStatus, $data, $orderMock);
    }

    /**
     * When wc_create_refund returns a WP_Error, the refund_id must NOT be persisted — the
     * next notification must still be able to retry refund creation. The "Partially Refunded"
     * order note must NOT be emitted either, since no refund was actually created. The failure
     * is also reported (mp_refund_error) and signalled to the caller (returns false).
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRefundedFlowDoesNotPersistRefundIdWhenWcCreateRefundFails(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        // No refund object created -> no "Partially Refunded" note may be added.
        $orderMock->shouldNotReceive('add_order_note');

        $paymentsData = [
            [
                'id' => 'payment_123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.5
            ]
        ];

        $this->orderMetadataMock->shouldReceive('getAppliedRefundIds')
            ->with($orderMock)
            ->andReturn([]);

        // addAppliedRefundId must NOT be called when WC refund creation fails.
        $this->orderMetadataMock->shouldNotReceive('addAppliedRefundId');

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('payment_123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($paymentsData[0]);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/payment_123', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock);

        $data = [
            'notification_id' => 'notification_123',
            'transaction_amount' => 100.0,
            'total_refunded' => 25.5,
            'transaction_amount_refunded' => 25.5,
            'current_refund' => ['id' => 'refund_123'],
            'refunds_notifying' => [
                ['id' => 'refund_123', 'amount' => 25.5]
            ]
        ];

        // Simulate wc_create_refund returning a WP_Error (e.g. insufficient stock/permissions).
        // We use a Mockery double exposing get_error_message() and override is_wp_error to
        // return true, since WP_Error is not defined in the base test bootstrap.
        $wpError = Mockery::mock();
        $wpError->shouldReceive('get_error_message')->andReturn('Refund creation failed');
        WP_Mock::userFunction('wc_create_refund', [
            'times' => 1,
            'return' => $wpError,
        ]);
        WP_Mock::userFunction('is_wp_error', [
            'return' => true,
        ]);

        // The failure path emits an mp_refund_error metric; stub the Datadog singleton.
        $datadogMock = Mockery::mock('alias:MercadoPago\Woocommerce\Libraries\Metrics\Datadog');
        $datadogMock->shouldReceive('getInstance')->andReturnSelf();
        $datadogMock->shouldReceive('sendEvent')->once()
            ->with('mp_refund_error', 'wc_create_refund_failed', 'Refund creation failed', null);

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('refundedFlow');
        $method->setAccessible(true);

        // refundedFlow must signal failure (false) so the caller does not report success.
        $this->assertFalse($method->invoke($this->orderStatus, $data, $orderMock));
    }

    public function testValidateOrderNoteUsesTheSecondTranslationKey(): void
    {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('add_order_note')->once()
            ->with('Mercado Pago: Validate Order 1 123 Validate Order 2 rejected');

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('validateOrderNoteType');
        $method->setAccessible(true);

        $method->invoke($this->orderStatus, ['id' => 123], $order, 'rejected');
    }

    public function testProcessStatusRecordsApprovedPaymentsWhateverTheAggregatedStatus(): void
    {
        // IPN merchant order below its total: aggregated pending while one payment is already approved.
        $data = ['id' => 9, 'payments' => [['id' => 222, 'status' => 'approved', 'payment_type_id' => 'account_money']]];
        $order = Mockery::mock('WC_Order')->shouldIgnoreMissing();
        $order->shouldReceive('get_status')->andReturn('processing');
        $order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-basic');
        $order->shouldNotReceive('payment_complete');

        $steps = [];
        $order->shouldReceive('add_order_note')->andReturnUsing(function () use (&$steps) {
            $steps[] = 'status';
        });
        $tracker = $this->injectTracker();
        $tracker->shouldReceive('record')->once()->with($order, $data)->andReturnUsing(function () use (&$steps) {
            $steps[] = 'record';
        });

        $this->orderStatus->processStatus('pending', $data, $order, 'WC_WooMercadoPago_Basic_Gateway');

        // Review (Tiago): the telemetry runs after the status flow, never before it.
        $this->assertSame('record', end($steps));
    }

    /**
     * @testWith ["pending", true]
     *           ["processing", false]
     */
    public function testCancellationNotificationReportsTheExistingStatusDecision(string $status, bool $allowed): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(75);
        $order->shouldReceive('get_status')->andReturn($status);
        $order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-basic');
        $order->shouldReceive('update_status')->times((int) $allowed)->with('cancelled', 'Mercado Pago: Cancelled');
        $order->shouldReceive('add_order_note')->times((int) !$allowed)
            ->with('Mercado Pago: Validate Order 1 201 Validate Order 2 cancelled');
        $data = ['id' => '201', 'status' => 'cancelled'];
        $evaluation = new CancellationEvaluation($order, 'webhook', null);
        $telemetry = Mockery::mock(OrderCancellationTelemetry::class);
        $telemetry->shouldReceive('begin')->once()->with($order, 'webhook')->andReturn($evaluation);
        $telemetry->shouldReceive('markNotificationDecision')->once()->with($order, $allowed)
            ->andReturnUsing(static function () use ($evaluation, $allowed): void {
                $evaluation->notificationAllowed = $allowed;
            });
        $telemetry->shouldReceive('finish')->once()->with($evaluation, $allowed);
        $telemetry->shouldReceive('observePayments')->once()->with($order, $data);

        $orderStatus = new OrderStatus(
            $this->storeTranslationsMock,
            $this->orderMetadataMock,
            $this->sellerMock,
            $this->requesterMock,
            $this->logsMock,
            null,
            null,
            null,
            $telemetry
        );

        $this->assertTrue($orderStatus->processStatus('cancelled', $data, $order, 'WC_WooMercadoPago_Basic_Gateway', 'webhook'));
    }

    public function testProcessStatusDoesNotRecordWhenTheStatusFlowFails(): void
    {
        $data = ['id' => 9, 'status' => 'approved'];
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-basic');
        $order->shouldReceive('get_status')->andThrow(new \RuntimeException('order gone'));

        $tracker = $this->injectTracker();
        $tracker->shouldNotReceive('record');

        $this->expectException(\RuntimeException::class);

        $this->orderStatus->processStatus('approved', $data, $order, 'WC_WooMercadoPago_Basic_Gateway');
    }

    public function testProcessStatusDoesNotRecordForSmartPixOrders(): void
    {
        $order = Mockery::mock('WC_Order');
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($order)
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);

        $tracker = $this->injectTracker();
        $tracker->shouldNotReceive('record');

        $this->assertFalse($this->orderStatus->processStatus('approved', ['id' => 1, 'status' => 'approved'], $order, 'x'));
    }

    public function testRecordApprovedPaymentsOnSmartPixOrderListsThePaymentWhateverTheSmartPixState(): void
    {
        $data = ['id' => 333, 'status' => 'approved'];
        $order = Mockery::mock('WC_Order');
        $order->shouldNotReceive('is_paid');

        $tracker = $this->injectTracker();
        $tracker->shouldReceive('record')->once()->with($order, $data);

        $this->orderStatus->recordApprovedPaymentsOnSmartPixOrder($order, $data);
    }

    public function testSmartPixApprovalNotesNoLongerListTheApproval(): void
    {
        // The approval enters only through recordConfirmedSmartPixApproval(), fed by the applicator.
        $order = Mockery::mock(WC_Order::class);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($order)
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $order->shouldReceive('add_order_note')->twice();

        $tracker = $this->injectTracker();
        $tracker->shouldNotReceive('recordSmartPixApproval');

        $this->orderStatus->addSmartPixStatusNotes($order, 'approved');
    }

    public function testConfirmedSmartPixApprovalIsListedForTheMetric(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($order)
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $order->shouldNotReceive('add_order_note');
        WP_Mock::userFunction('wc_get_order', ['args' => [321], 'times' => 1, 'return' => $order]);

        $tracker = $this->injectTracker();
        $tracker->shouldReceive('recordSmartPixApproval')->once()->with($order);

        $this->orderStatus->recordConfirmedSmartPixApproval(321);
    }

    public function testConfirmedSmartPixApprovalIgnoresUnknownOrNonSmartPixOrders(): void
    {
        $legacy = Mockery::mock(WC_Order::class);
        WP_Mock::userFunction('wc_get_order', ['args' => [322], 'times' => 1, 'return' => $legacy]);
        WP_Mock::userFunction('wc_get_order', ['args' => [323], 'times' => 1, 'return' => false]);

        $tracker = $this->injectTracker();
        $tracker->shouldNotReceive('recordSmartPixApproval');

        $this->orderStatus->recordConfirmedSmartPixApproval(322);
        $this->orderStatus->recordConfirmedSmartPixApproval(323);
        $this->orderStatus->recordConfirmedSmartPixApproval(0);
    }

    public function testSmartPixFailureOrCancellationIsNotListedForTheMetric(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($order)
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $order->shouldReceive('add_order_note')->twice();

        $tracker = $this->injectTracker();
        $tracker->shouldNotReceive('recordSmartPixApproval');

        $this->orderStatus->addSmartPixStatusNotes($order, 'failed');
        $this->orderStatus->addSmartPixStatusNotes($order, 'cancelled');
    }

    private function injectTracker()
    {
        $tracker = Mockery::mock(\MercadoPago\Woocommerce\Order\ApprovedPaymentsTracker::class);

        $property = (new \ReflectionClass($this->orderStatus))->getProperty('approvedPayments');
        $property->setAccessible(true);
        $property->setValue($this->orderStatus, $tracker);

        return $tracker;
    }

    /**
     * @dataProvider currencyRatioFallbackProvider
     */
    public function testRefundedFlowPartialRefundWithInvalidCurrencyRatioFallsBackToOne($currencyRatioValue): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn($currencyRatioValue);
        $orderMock->shouldReceive('add_order_note')->with('Mercado Pago: Partially Refunded: 25.5');

        $paymentsData = [
            [
                'id' => 'payment_123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.5
            ]
        ];

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('payment_123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($paymentsData[0]);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/payment_123', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock);

        $data = [
            'notification_id' => 'notification_123',
            'transaction_amount' => 100.0,
            'total_refunded' => 25.5,
            'transaction_amount_refunded' => 25.5,
            'current_refund' => ['id' => 'refund_123'],
            'refunds_notifying' => [
                ['id' => 'refund_123', 'amount' => 25.5]
            ]
        ];

        WP_Mock::userFunction('wc_create_refund', [
            'times' => 1,
            'args' => [
                ['amount' => 25.5, 'reason' => 'Refunded', 'order_id' => 123]
            ],
            'return' => true
        ]);
        WP_Mock::userFunction('is_wp_error', ['return' => false]);

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('refundedFlow');
        $method->setAccessible(true);

        $method->invoke($this->orderStatus, $data, $orderMock);
    }

    public static function currencyRatioFallbackProvider(): array
    {
        return [
            'null value' => [null],
            'empty string' => [''],
            'zero integer' => [0],
            'zero float' => [0.0],
            'zero string' => ['0'],
            'false value' => [false],
        ];
    }

    public function testRefundedFlowMultipleRefundsFindsCorrectOne(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $orderMock->shouldReceive('add_order_note')->with('Mercado Pago: Partially Refunded: 50.75');

        $paymentsData = [
            [
                'id' => 'payment_123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 50.75
            ]
        ];

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('payment_123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($paymentsData[0]);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/payment_123', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock);

        $data = [
            'notification_id' => 'notification_123',
            'transaction_amount' => 100.0,
            'total_refunded' => 50.75,
            'transaction_amount_refunded' => 50.75,
            'current_refund' => ['id' => 'refund_456'],
            'refunds_notifying' => [
                ['id' => 'refund_123', 'amount' => 25.5],
                ['id' => 'refund_456', 'amount' => 50.75],
                ['id' => 'refund_789', 'amount' => 10.0]
            ]
        ];

        WP_Mock::userFunction('wc_create_refund', [
            'times' => 1,
            'args' => [
                ['amount' => 50.75, 'reason' => 'Refunded', 'order_id' => 123]
            ],
            'return' => true
        ]);
        WP_Mock::userFunction('is_wp_error', ['return' => false]);

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('refundedFlow');
        $method->setAccessible(true);

        $method->invoke($this->orderStatus, $data, $orderMock);
    }

    public function testGetRefundedStatusDetailBasedOnPaymentStatus(): void
    {
        $paymentsData1 = [
            [
                'status' => 'refunded',
                'status_detail' => 'refunded',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 100.0
            ]
        ];
        $result1 = $this->orderStatus->getRefundedStatusDetail($paymentsData1);
        $this->assertEquals(['title' => 'refunded', 'description' => 'refunded'], $result1);

        $paymentsData2 = [
            [
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 0
            ]
        ];
        $result2 = $this->orderStatus->getRefundedStatusDetail($paymentsData2);
        $this->assertEquals(['title' => 'approved', 'description' => 'partially_refunded'], $result2);

        $paymentsData3 = [
            [
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 50.0
            ]
        ];
        $result3 = $this->orderStatus->getRefundedStatusDetail($paymentsData3);
        $this->assertEquals(['title' => 'approved', 'description' => 'partially_refunded'], $result3);
    }

    public function testGetRefundedStatusDetailVariousPaymentStatuses(): void
    {
        $paymentsDataWithApproved = [
            ['id' => '123', 'status' => 'approved', 'status_detail' => 'accredited'],
            ['id' => '456', 'status' => 'refunded', 'status_detail' => 'refunded']
        ];

        $result = $this->orderStatus->getRefundedStatusDetail($paymentsDataWithApproved);
        $expected = ['title' => 'approved', 'description' => 'partially_refunded'];
        $this->assertEquals($expected, $result);

        $paymentsDataWithPartiallyRefunded = [
            ['id' => '123', 'status' => 'approved', 'status_detail' => 'partially_refunded'],
            ['id' => '456', 'status' => 'refunded', 'status_detail' => 'refunded']
        ];

        $result = $this->orderStatus->getRefundedStatusDetail($paymentsDataWithPartiallyRefunded);
        $expected = ['title' => 'approved', 'description' => 'partially_refunded'];
        $this->assertEquals($expected, $result);

        $paymentsDataWithoutApproved = [
            ['id' => '123', 'status' => 'refunded', 'status_detail' => 'refunded'],
            ['id' => '456', 'status' => 'refunded', 'status_detail' => 'by_admin']
        ];

        $result = $this->orderStatus->getRefundedStatusDetail($paymentsDataWithoutApproved);
        $expected = ['title' => 'refunded', 'description' => 'refunded'];
        $this->assertEquals($expected, $result);

        $emptyPaymentsData = [];
        $result = $this->orderStatus->getRefundedStatusDetail($emptyPaymentsData);
        $expected = ['title' => 'refunded', 'description' => 'refunded'];
        $this->assertEquals($expected, $result);
    }

    public function testGetPaymentsDataSuccessfulResponse(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('123,456');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMocks = [];
        $expectedData = [];
        $paymentIds = ['123', '456'];
        $statuses = ['approved', 'refunded'];
        $statusDetails = ['partially_refunded', 'refunded'];

        foreach ($paymentIds as $index => $paymentId) {
            $responseMocks[$index] = Mockery::mock(Response::class);
            $responseMocks[$index]->shouldReceive('getStatus')->andReturn(200);

            $data = [
                'id' => $paymentId,
                'status' => $statuses[$index],
                'status_detail' => $statusDetails[$index]
            ];

            $responseMocks[$index]->shouldReceive('getData')->andReturn($data);
            $expectedData[] = $data;

            $this->requesterMock->shouldReceive('get')
                ->with("/v1/payments/$paymentId", ['Authorization: Bearer access_token_123'])
                ->andReturn($responseMocks[$index]);
        }

        $result = $this->orderStatus->getAllPaymentsData($orderMock);
        $this->assertEquals($expectedData, $result);
    }

    public function testGetPaymentsDataApiError(): void
    {
        $this->expectException(\Exception::class);

        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(400);
        $responseMock->shouldReceive('getData')->andReturn(['error' => 'Invalid request']);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/123', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock);

        $this->orderStatus->getAllPaymentsData($orderMock);
    }

    public function testGetPaymentsDataEmptyPaymentIds(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $result = $this->orderStatus->getAllPaymentsData($orderMock);
        $this->assertEquals([], $result);
    }

    public function testGetPaymentsDataHandlesWhitespace(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn(' 123 , 456 , ');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock1 = Mockery::mock(Response::class);
        $responseMock1->shouldReceive('getStatus')->andReturn(200);
        $responseMock1->shouldReceive('getData')->andReturn(['id' => '123', 'status' => 'approved']);

        $responseMock2 = Mockery::mock(Response::class);
        $responseMock2->shouldReceive('getStatus')->andReturn(200);
        $responseMock2->shouldReceive('getData')->andReturn(['id' => '456', 'status' => 'refunded']);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/123', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock1);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/456', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock2);

        $result = $this->orderStatus->getAllPaymentsData($orderMock);

        $expected = [
            ['id' => '123', 'status' => 'approved'],
            ['id' => '456', 'status' => 'refunded']
        ];

        $this->assertEquals($expected, $result);
    }


    public function testGetRefundedStatusDetailMerchantOrderOneRefund(): void
    {
        $paymentsData = [
            [
                'id' => '123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 0.0
            ],
            [
                'id' => '456',
                'status' => 'refunded',
                'status_detail' => 'refunded',
                'transaction_amount' => 50.0,
                'transaction_amount_refunded' => 50.0
            ]
        ];

        $result = $this->orderStatus->getRefundedStatusDetail($paymentsData);
        $expected = ['title' => 'approved', 'description' => 'partially_refunded'];
        $this->assertEquals($expected, $result);
    }

    public function testGetRefundedStatusDetailMerchantOrderMultiplePartialRefunds(): void
    {
        $paymentsData = [
            [
                'id' => '123',
                'status' => 'approved',
                'status_detail' => 'partially_refunded',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.0
            ],
            [
                'id' => '456',
                'status' => 'approved',
                'status_detail' => 'partially_refunded',
                'transaction_amount' => 50.0,
                'transaction_amount_refunded' => 30.0
            ]
        ];

        $result = $this->orderStatus->getRefundedStatusDetail($paymentsData);
        $expected = ['title' => 'approved', 'description' => 'partially_refunded'];
        $this->assertEquals($expected, $result);
    }

    public function testGetRefundedStatusDetailMerchantOrderMixedRefundStatuses(): void
    {
        $paymentsData = [
            [
                'id' => '123',
                'status' => 'approved',
                'status_detail' => 'partially_refunded',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.0
            ],
            [
                'id' => '456',
                'status' => 'refunded',
                'status_detail' => 'refunded',
                'transaction_amount' => 50.0,
                'transaction_amount_refunded' => 50.0
            ]
        ];

        $result = $this->orderStatus->getRefundedStatusDetail($paymentsData);
        $expected = ['title' => 'approved', 'description' => 'partially_refunded'];
        $this->assertEquals($expected, $result);
    }

    public function testGetRefundedStatusDetailMerchantOrderFullRefund(): void
    {
        $paymentsData = [
            ['id' => '123', 'status' => 'refunded', 'status_detail' => 'refunded'],
            ['id' => '456', 'status' => 'refunded', 'status_detail' => 'by_admin']
        ];

        $result = $this->orderStatus->getRefundedStatusDetail($paymentsData);
        $expected = ['title' => 'refunded', 'description' => 'refunded'];
        $this->assertEquals($expected, $result);
    }

    public function testRefundedFlowApiError(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);

        $data = [
            'notification_id' => 'notification_123',
            'transaction_type' => 'merchant_order'
        ];

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(400);
        $responseMock->shouldReceive('getData')->andReturn(['error' => 'Invalid request']);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/123', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock);

        $fileMock = $this->logsMock->file;
        $fileMock->shouldReceive('error')
            ->with('Mercado Pago: Error processing refund validation: {"error":"Invalid request"}', 'MercadoPago\Woocommerce\Order\OrderStatus')
            ->once();

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('refundedFlow');
        $method->setAccessible(true);

        $method->invoke($this->orderStatus, $data, $orderMock);
    }

    public function testCalculateTotalRefundedWithMultiplePayments(): void
    {
        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('calculateTotalRefunded');
        $method->setAccessible(true);

        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);

        $paymentsData = [
            ['transaction_amount_refunded' => 25.50],
            ['transaction_amount_refunded' => 10.25],
            ['transaction_amount_refunded' => 5.00]
        ];
        $result = $method->invoke($this->orderStatus, $paymentsData, $orderMock);
        $this->assertEquals(40.75, $result);

        $paymentsDataNoRefunds = [
            ['transaction_amount_refunded' => 0],
            ['transaction_amount_refunded' => 0]
        ];
        $result = $method->invoke($this->orderStatus, $paymentsDataNoRefunds, $orderMock);
        $this->assertEquals(0.0, $result);

        $result = $method->invoke($this->orderStatus, [], $orderMock);
        $this->assertEquals(0.0, $result);

        $paymentsDataMissingField = [
            ['transaction_amount_refunded' => 15.00],
            ['id' => 'payment_2']
        ];
        $result = $method->invoke($this->orderStatus, $paymentsDataMissingField, $orderMock);
        $this->assertEquals(15.00, $result);
    }

    public function testRefundAlreadyProcessedLogic(): void
    {
        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('refundAlreadyProcessed');
        $method->setAccessible(true);

        $orderMock1 = Mockery::mock(WC_Order::class);
        $orderMock1->shouldReceive('get_total_refunded')->andReturn(50.0);
        $orderMock1->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $paymentsData = [
            ['transaction_amount_refunded' => 25.0],
            ['transaction_amount_refunded' => 20.0]
        ];
        $result = $method->invoke($this->orderStatus, $orderMock1, $paymentsData);
        $this->assertTrue($result, 'Should return true when MP refunded (45.0) <= WC refunded (50.0)');

        $orderMock2 = Mockery::mock(WC_Order::class);
        $orderMock2->shouldReceive('get_total_refunded')->andReturn(45.0);
        $orderMock2->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $result = $method->invoke($this->orderStatus, $orderMock2, $paymentsData);
        $this->assertTrue($result, 'Should return true when MP refunded (45.0) = WC refunded (45.0)');

        $orderMock3 = Mockery::mock(WC_Order::class);
        $orderMock3->shouldReceive('get_total_refunded')->andReturn(40.0);
        $orderMock3->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $result = $method->invoke($this->orderStatus, $orderMock3, $paymentsData);
        $this->assertFalse($result, 'Should return false when MP refunded (45.0) > WC refunded (40.0)');

        $orderMock4 = Mockery::mock(WC_Order::class);
        $orderMock4->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock4->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $paymentsDataNoRefunds = [
            ['transaction_amount_refunded' => 0],
            ['transaction_amount_refunded' => 0]
        ];
        $result = $method->invoke($this->orderStatus, $orderMock4, $paymentsDataNoRefunds);
        $this->assertTrue($result, 'Should return true when no refunds exist');

        $orderMock5 = Mockery::mock(WC_Order::class);
        $orderMock5->shouldReceive('get_total_refunded')->andReturn(10.0);
        $orderMock5->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $paymentsDataHighRefund = [
            ['transaction_amount_refunded' => 35.0],
            ['transaction_amount_refunded' => 25.0]
        ];
        $result = $method->invoke($this->orderStatus, $orderMock5, $paymentsDataHighRefund);
        $this->assertFalse($result, 'Should return false when MP refunded (60.0) > WC refunded (10.0)');
    }

    public function testGetUnprocessedRefundAmountCalculations(): void
    {
        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('getUnprocessedRefundAmount');
        $method->setAccessible(true);

        $orderMock1 = Mockery::mock(WC_Order::class);
        $orderMock1->shouldReceive('get_total_refunded')->andReturn(25.0);
        $orderMock1->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $paymentsData = [
            ['transaction_amount_refunded' => 30.0],
            ['transaction_amount_refunded' => 20.0]
        ];
        $result = $method->invoke($this->orderStatus, $orderMock1, $paymentsData);
        $this->assertEquals(25.0, $result);

        $orderMock2 = Mockery::mock(WC_Order::class);
        $orderMock2->shouldReceive('get_total_refunded')->andReturn(60.0);
        $orderMock2->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $result = $method->invoke($this->orderStatus, $orderMock2, $paymentsData);
        $this->assertEquals(0.0, $result);

        $orderMock3 = Mockery::mock(WC_Order::class);
        $orderMock3->shouldReceive('get_total_refunded')->andReturn(50.0);
        $orderMock3->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $result = $method->invoke($this->orderStatus, $orderMock3, $paymentsData);
        $this->assertEquals(0.0, $result);

        $orderMock4 = Mockery::mock(WC_Order::class);
        $orderMock4->shouldReceive('get_total_refunded')->andReturn(10.25);
        $orderMock4->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $paymentsDataDecimals = [
            ['transaction_amount_refunded' => 15.75],
            ['transaction_amount_refunded' => 8.50]
        ];
        $result = $method->invoke($this->orderStatus, $orderMock4, $paymentsDataDecimals);
        $this->assertEquals(14.0, $result);
    }

    public function testGetAllPaymentsDataErrorHandling(): void
    {
        $orderMock1 = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock1)
            ->andReturn('');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock1)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_test');

        $result = $this->orderStatus->getAllPaymentsData($orderMock1);
        $this->assertEquals([], $result);

        $this->expectException(\Exception::class);

        $orderMock2 = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock2)
            ->andReturn('INVALID_PAYMENT');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock2)
            ->andReturn('no');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(404);
        $responseMock->shouldReceive('getData')->andReturn(['error' => 'Payment not found']);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/INVALID_PAYMENT', ['Authorization: Bearer access_token_test'])
            ->andReturn($responseMock);

        $this->orderStatus->getAllPaymentsData($orderMock2);
    }

    public function testGetLastNotificationMerchantOrderHandling(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('PAY_123,PAY_456');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_test');

        $paymentResponse = Mockery::mock(Response::class);
        $paymentResponse->shouldReceive('getStatus')->andReturn(200);
        $paymentResponse->shouldReceive('getData')->andReturn([
            'notification_url' => 'https://api.mercadopago.com/merchant-order-notification/12345',
            'order' => ['id' => 'ORDER_789']
        ]);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/PAY_456', ['Authorization: Bearer access_token_test'])
            ->andReturn($paymentResponse);

        $notificationData = [
            'id' => 'M-ORDER_789',
            'type' => 'merchant_order',
            'status' => 'approved'
        ];
        $notificationResponse = Mockery::mock(Response::class);
        $notificationResponse->shouldReceive('getStatus')->andReturn(200);
        $notificationResponse->shouldReceive('getData')->andReturn($notificationData);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/asgard/notification/M-ORDER_789', ['Authorization: Bearer access_token_test'])
            ->andReturn($notificationResponse);

        $result = $this->orderStatus->getLastNotification($orderMock);
        $this->assertEquals([$notificationData], $result);
        $this->assertCount(1, $result);
    }

    public function testGetLastNotificationErrorHandling(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('PAY_INVALID');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_test');

        $paymentResponse = Mockery::mock(Response::class);
        $paymentResponse->shouldReceive('getStatus')->andReturn(200);
        $paymentResponse->shouldReceive('getData')->andReturn([
            'notification_url' => '',
            'order' => ['id' => 'ORDER_123']
        ]);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/PAY_INVALID', ['Authorization: Bearer access_token_test'])
            ->andReturn($paymentResponse);

        $fileMock = $this->logsMock->file;
        $fileMock->shouldReceive('error')
            ->with('Mercado Pago: Error getting last notification: Notification URL not found for payment ID: PAY_INVALID', 'MercadoPago\Woocommerce\Order\OrderStatus')
            ->once();

        $result = $this->orderStatus->getLastNotification($orderMock);
        $this->assertEquals([], $result);
    }

    public function testGetLastNotificationApiError(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('PAY_API_ERROR');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_test');

        $paymentResponse = Mockery::mock(Response::class);
        $paymentResponse->shouldReceive('getStatus')->andReturn(404);
        $paymentResponse->shouldReceive('getData')->andReturn(['error' => 'Payment not found']);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/PAY_API_ERROR', ['Authorization: Bearer access_token_test'])
            ->andReturn($paymentResponse);

        $fileMock = $this->logsMock->file;
        $fileMock->shouldReceive('error')
            ->with('Mercado Pago: Error getting last notification: {"error":"Payment not found"}', 'MercadoPago\Woocommerce\Order\OrderStatus')
            ->once();

        $result = $this->orderStatus->getLastNotification($orderMock);
        $this->assertEquals([], $result);
    }

    public function testGetLastNotificationReturnsEmptyWhenPaymentIdsIsEmpty(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('');

        $this->requesterMock->shouldNotReceive('get');

        $result = $this->orderStatus->getLastNotification($orderMock);
        $this->assertEquals([], $result);
    }

    public function testGetLastNotificationReturnsEmptyWhenPaymentIdsContainsOnlyCommasAndSpaces(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn(' , , ');

        $this->requesterMock->shouldNotReceive('get');

        $result = $this->orderStatus->getLastNotification($orderMock);
        $this->assertEquals([], $result);
    }

    public function testGetNotificationIdThrowsWhenPaymentIdIsEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('paymentId is required');

        $this->orderStatus->getNotificationId('', ['Authorization: Bearer token']);
    }

    /**
     * Test processStatus executes without errors for valid statuses
     */
    public function testProcessStatusExecutesForValidStatuses(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $data = ['id' => '123'];
        $usedGateway = 'test_gateway';

        $orderMock->shouldReceive('get_status')->andReturn('pending');
        $orderMock->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-basic');
        $orderMock->shouldReceive('add_order_note');
        $orderMock->shouldReceive('update_status');
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('needs_processing')->andReturn(true);
        $orderMock->shouldReceive('payment_complete');

        $this->orderMetadataMock->shouldReceive('updateOrderCustomFieldsAfterSync');
        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')->andReturn('');
        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')->andReturn('no');
        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')->andReturn('test_token');
        $this->requesterMock->shouldReceive('get')->andReturn(
            Mockery::mock('MercadoPago\Woocommerce\IO\ApiResponse')
                ->shouldReceive('getStatus')->andReturn(200)
                ->shouldReceive('getData')->andReturn([])
                ->getMock()
        );

        \WP_Mock::onFilter('woocommerce_payment_complete_order_status')
            ->with('processing', 123, $orderMock)
            ->reply('processing');

        $validStatuses = [
            'approved',
            'pending',
            'in_process',
            'rejected',
            'refunded',
            'cancelled',
            'in_mediation',
            'charged_back'
        ];

        foreach ($validStatuses as $status) {
            $this->assertTrue($this->orderStatus->processStatus($status, $data, $orderMock, $usedGateway), $status);
        }
    }

    /**
     * Data provider for getAccessTokenForOrder
     */
    public function accessTokenForOrderProvider(): array
    {
        return [
            'production_mode_yes' => ['yes', 'access_token_prod', 'prod'],
            'production_mode_no' => ['no', 'access_token_test', 'test'],
            'production_mode_null_fallback' => [null, 'access_token_default', 'fallback'],
        ];
    }

    /**
     * Test getAccessTokenForOrder using is_production_mode
     *
     * @dataProvider accessTokenForOrderProvider
     */
    public function testGetAccessTokenForOrder(?string $isProductionMode, string $expectedToken, string $case): void
    {
        $orderMock = Mockery::mock(WC_Order::class);

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn($isProductionMode);

        if ($case === 'prod') {
            $this->sellerMock->shouldReceive('getCredentialsAccessTokenProd')
                ->andReturn($expectedToken);
        } elseif ($case === 'test') {
            $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
                ->andReturn($expectedToken);
        } else {
            $this->sellerMock->shouldReceive('getCredentialsAccessToken')
                ->andReturn($expectedToken);
        }

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('getAccessTokenForOrder');
        $method->setAccessible(true);

        $result = $method->invoke($this->orderStatus, $orderMock);

        $this->assertEquals($expectedToken, $result);
    }

    /**
     * Data provider for calculateTotalRefunded with different currency ratios
     */
    public function calculateTotalRefundedCurrencyRatioProvider(): array
    {
        return [
            'ratio_1.0_no_conversion' => [1.0, 150.0, 'Should return 150.0 with ratio 1.0'],
            'ratio_2.0_divide_by_2' => [2.0, 75.0, 'Should return 75.0 with ratio 2.0'],
            'ratio_0.5_multiply_by_2' => [0.5, 300.0, 'Should return 300.0 with ratio 0.5'],
            'ratio_3.5_divide_by_3.5' => [3.5, 42.857142857142854, 'Should return 42.857... with ratio 3.5'],
            'ratio_null_defaults_to_1.0' => [null, 150.0, 'Should return 150.0 with null ratio (defaults to 1.0)'],
        ];
    }

    /**
     * Test calculateTotalRefunded with different currency ratios
     *
     * @dataProvider calculateTotalRefundedCurrencyRatioProvider
     */
    public function testCalculateTotalRefundedWithDifferentCurrencyRatios($currencyRatio, float $expectedResult, string $message): void
    {
        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('calculateTotalRefunded');
        $method->setAccessible(true);

        $paymentsData = [
            ['transaction_amount_refunded' => 100.0],
            ['transaction_amount_refunded' => 50.0]
        ];

        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn($currencyRatio);

        $result = $method->invoke($this->orderStatus, $paymentsData, $orderMock);
        $this->assertEquals($expectedResult, $result, $message);
    }

    /**
     * Test calculateTotalRefunded with valid currency ratios
     */
    public function testCalculateTotalRefundedWithValidRatio(): void
    {
        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('calculateTotalRefunded');
        $method->setAccessible(true);

        $paymentsData = [
            ['transaction_amount_refunded' => 100.0],
            ['transaction_amount_refunded' => 50.0]
        ];

        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(5.25);

        $result = $method->invoke($this->orderStatus, $paymentsData, $orderMock);

        $this->assertEquals(28.57, round($result, 2), 'Valid ratio 5.25 should return approximately 150.0/5.25 ≈ 28.57');
    }

    /**
     * Test calculateTotalRefunded with invalid currency ratios that should default to 1.0
     */
    public function testCalculateTotalRefundedWithInvalidRatio(): void
    {
        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('calculateTotalRefunded');
        $method->setAccessible(true);

        $paymentsData = [
            ['transaction_amount_refunded' => 100.0],
            ['transaction_amount_refunded' => 50.0]
        ];

        $invalidCases = [
            ['value' => '', 'description' => 'Empty string should default to ratio 1.0'],
            ['value' => 0, 'description' => 'Zero value should default to ratio 1.0'],
            ['value' => '0', 'description' => 'Zero string should default to ratio 1.0'],
            ['value' => 'abc', 'description' => 'Non-numeric string should default to ratio 1.0'],
            ['value' => [], 'description' => 'Array should default to ratio 1.0'],
            ['value' => (object)['ratio' => 5.0], 'description' => 'Object should default to ratio 1.0'],
            ['value' => null, 'description' => 'Null should default to ratio 1.0'],
            ['value' => false, 'description' => 'False should default to ratio 1.0']
        ];

        foreach ($invalidCases as $case) {
            $orderMock = Mockery::mock(WC_Order::class);
            $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn($case['value']);
            $result = $method->invoke($this->orderStatus, $paymentsData, $orderMock);
            $this->assertEquals(150.0, $result, $case['description']);
        }
    }

    /**
     * Data provider for refundedFlow with different currency ratios
     */
    public function refundedFlowCurrencyRatioProvider(): array
    {
        return [
            'ratio_2.0_mp_amount_50' => [
                'currency_ratio' => 2.0,
                'mp_refund_amount' => 50.0,
                'expected_wc_amount' => 25.0,
                'description' => 'Should convert 50.0 MP to 25.0 WC with ratio 2.0'
            ],
            'ratio_0.5_mp_amount_25' => [
                'currency_ratio' => 0.5,
                'mp_refund_amount' => 25.0,
                'expected_wc_amount' => 50.0,
                'description' => 'Should convert 25.0 MP to 50.0 WC with ratio 0.5'
            ],
            'ratio_1.0_mp_amount_100' => [
                'currency_ratio' => 1.0,
                'mp_refund_amount' => 100.0,
                'expected_wc_amount' => 100.0,
                'description' => 'Should convert 100.0 MP to 100.0 WC with ratio 1.0'
            ],
            'ratio_3.0_mp_amount_90' => [
                'currency_ratio' => 3.0,
                'mp_refund_amount' => 90.0,
                'expected_wc_amount' => 30.0,
                'description' => 'Should convert 90.0 MP to 30.0 WC with ratio 3.0'
            ],
        ];
    }

    /**
     * Test refundedFlow with different currency ratios for specific refund amounts
     *
     * @dataProvider refundedFlowCurrencyRatioProvider
     */
    public function testRefundedFlowWithDifferentCurrencyRatios(
        float $currencyRatio,
        float $mpRefundAmount,
        float $expectedWcAmount,
        string $description
    ): void {
        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn($currencyRatio);
        $orderMock->shouldReceive('add_order_note');

        $paymentsData = [
            [
                'id' => 'payment_123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.0
            ]
        ];

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('payment_123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($paymentsData[0]);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/payment_123', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock);

        $data = [
            'notification_id' => 'notification_123',
            'current_refund' => ['id' => 'refund_123'],
            'refunds_notifying' => [
                ['id' => 'refund_123', 'amount' => $mpRefundAmount] // Amount in MP currency
            ]
        ];

        WP_Mock::userFunction('wc_create_refund', [
            'times' => 1,
            'args' => [
                ['amount' => $expectedWcAmount, 'reason' => 'Refunded', 'order_id' => 123]
            ],
            'return' => true
        ]);
        WP_Mock::userFunction('is_wp_error', ['return' => false]);

        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('refundedFlow');
        $method->setAccessible(true);

        $method->invoke($this->orderStatus, $data, $orderMock);
        $this->assertTrue(true, $description);
    }

    /**
     * Data provider for getUnprocessedRefundAmount with different currency ratios
     */
    public function getUnprocessedRefundAmountCurrencyRatioProvider(): array
    {
        return [
            'ratio_2.0_wc_refunded_25' => [
                'currency_ratio' => 2.0,
                'wc_refunded' => 25.0,
                'expected_unprocessed' => 50.0,
                'description' => 'MP total: 150.0, converted: 75.0, unprocessed: 50.0 with ratio 2.0'
            ],
            'ratio_0.5_wc_refunded_100' => [
                'currency_ratio' => 0.5,
                'wc_refunded' => 100.0,
                'expected_unprocessed' => 200.0,
                'description' => 'MP total: 150.0, converted: 300.0, unprocessed: 200.0 with ratio 0.5'
            ],
            'ratio_1.0_wc_refunded_50' => [
                'currency_ratio' => 1.0,
                'wc_refunded' => 50.0,
                'expected_unprocessed' => 100.0,
                'description' => 'MP total: 150.0, converted: 150.0, unprocessed: 100.0 with ratio 1.0'
            ],
            'ratio_3.0_wc_refunded_10' => [
                'currency_ratio' => 3.0,
                'wc_refunded' => 10.0,
                'expected_unprocessed' => 40.0,
                'description' => 'MP total: 150.0, converted: 50.0, unprocessed: 40.0 with ratio 3.0'
            ],
        ];
    }

    /**
     * Test getUnprocessedRefundAmount with different currency ratios
     *
     * @dataProvider getUnprocessedRefundAmountCurrencyRatioProvider
     */
    public function testGetUnprocessedRefundAmountWithDifferentRatios(
        float $currencyRatio,
        float $wcRefunded,
        float $expectedUnprocessed,
        string $description
    ): void {
        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('getUnprocessedRefundAmount');
        $method->setAccessible(true);

        $paymentsData = [
            ['transaction_amount_refunded' => 100.0],
            ['transaction_amount_refunded' => 50.0]
        ];

        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_total_refunded')->andReturn($wcRefunded);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn($currencyRatio);

        $result = $method->invoke($this->orderStatus, $orderMock, $paymentsData);
        $this->assertEquals($expectedUnprocessed, $result, $description);
    }

    /**
     * Data provider for refundAlreadyProcessed with different currency ratios
     */
    public function refundAlreadyProcessedCurrencyRatioProvider(): array
    {
        return [
            'ratio_2.0_wc_greater_than_mp' => [
                'currency_ratio' => 2.0,
                'wc_refunded' => 80.0,
                'expected_result' => true,
                'description' => 'Should return true when WC refunded (80.0) > MP converted (75.0)'
            ],
            'ratio_0.5_wc_less_than_mp' => [
                'currency_ratio' => 0.5,
                'wc_refunded' => 250.0,
                'expected_result' => false,
                'description' => 'Should return false when WC refunded (250.0) < MP converted (300.0)'
            ],
            'ratio_1.0_wc_equals_mp' => [
                'currency_ratio' => 1.0,
                'wc_refunded' => 150.0,
                'expected_result' => true,
                'description' => 'Should return true when WC refunded (150.0) = MP converted (150.0)'
            ],
            'ratio_3.0_wc_greater_than_mp' => [
                'currency_ratio' => 3.0,
                'wc_refunded' => 60.0,
                'expected_result' => true,
                'description' => 'Should return true when WC refunded (60.0) > MP converted (50.0)'
            ],
            'ratio_0.25_wc_less_than_mp' => [
                'currency_ratio' => 0.25,
                'wc_refunded' => 500.0,
                'expected_result' => false,
                'description' => 'Should return false when WC refunded (500.0) < MP converted (600.0)'
            ],
        ];
    }

    /**
     * Test refundAlreadyProcessed with different currency ratios
     *
     * @dataProvider refundAlreadyProcessedCurrencyRatioProvider
     */
    public function testRefundAlreadyProcessedWithDifferentRatios(
        float $currencyRatio,
        float $wcRefunded,
        bool $expectedResult,
        string $description
    ): void {
        $reflection = new \ReflectionClass($this->orderStatus);
        $method = $reflection->getMethod('refundAlreadyProcessed');
        $method->setAccessible(true);

        $paymentsData = [
            ['transaction_amount_refunded' => 100.0],
            ['transaction_amount_refunded' => 50.0]
        ];

        $orderMock = Mockery::mock(WC_Order::class);
        $orderMock->shouldReceive('get_total_refunded')->andReturn($wcRefunded);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn($currencyRatio);

        $result = $method->invoke($this->orderStatus, $orderMock, $paymentsData);
        $this->assertEquals($expectedResult, $result, $description);
    }
}
