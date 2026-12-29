<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\FreshOrderReader;
use MercadoPago\Woocommerce\Order\PixOrderStatusLock;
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
use MercadoPago\Woocommerce\SuperToken\TransactionStateApplicator;
use MercadoPago\Woocommerce\Api\Http\HttpResponse as Response;
use PHPUnit\Framework\TestCase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery;
use WP_Mock;
use WC_Order;

class OrderStatusTest extends TestCase
{
    use \MercadoPago\Woocommerce\Tests\Traits\TransactionMetadataMock;
    use MockeryPHPUnitIntegration;
    use UsesPaymentEvidence;

    public function testLeavingMediationClearsTheFastPaymentsReference(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(75);
        $order->shouldReceive('get_meta')->with(TransactionStateApplicator::MEDIATION_REFERENCE)->andReturn('PPPAYTESTA');
        $order->shouldReceive('delete_meta_data')->once()->with(TransactionStateApplicator::MEDIATION_REFERENCE);
        $order->shouldReceive('save_meta_data')->once();
        $persisted = Mockery::mock(WC_Order::class);
        $persisted->shouldReceive('get_status')->andReturn('cancelled');
        $status = Mockery::mock(OrderStatus::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $status->shouldReceive('loadPersistedOrder')->once()->with(75)->andReturn($persisted);

        $status->clearFastPaymentsMediationMarker(75, 'on-hold', 'cancelled', $order);
    }

    public function testOrdersContextDoesNotConsultPaymentsOrPickTheLastLegacyNotification(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $order->shouldReceive('get_meta')->with('_mp_fast_payments_order_attempts', false)->andReturn(['prepared']);
        $this->orderMetadataMock->shouldReceive('getPaymentIds')->with($order)->andReturn([]);
        $this->requesterMock->shouldNotReceive('get');
        $this->assertSame([], $this->orderStatus->getLastNotification($order));
        $this->expectException(\Exception::class);
        $this->orderStatus->getAllPaymentsData($order);
    }

    public function testOpaquePaymentReferenceCannotReachThePaymentsNotificationEndpoint(): void
    {
        $this->requesterMock->shouldNotReceive('get');
        $this->expectException(\InvalidArgumentException::class);
        $this->orderStatus->getNotificationId('PPPAYTESTA', []);
    }

    public function testSmartTransferPendingGuidanceIsABuyerNoteAndIsNotRepeated(): void
    {
        $native = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($native);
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

    /** @dataProvider pendingGuidance */
    public function testPendingGuidanceRespectsExistingCustomerNotes(string $gateway, int $existing, string $message): void
    {
        Mockery::mock(WC_Order::class);
        $order = new \MercadoPago\Woocommerce\Tests\Order\Support\PaymentRaceOrder();
        $order->method = strpos($gateway, 'PixGateway') !== false ? 'woo-mercado-pago-pix' : 'woo-mercado-pago-ticket';
        $order->customerNotes = array_fill(0, $existing, 'existing customer note');
        $GLOBALS['wpdb']->prefix = 'wp_';
        WP_Mock::onFilter('woocommerce_mercadopago_pix_status_lock_enabled')->with(true)->reply(false);
        WP_Mock::userFunction('clean_post_cache')->with(75)->andReturn(null);
        WP_Mock::userFunction('wp_cache_delete')->andReturn(true);
        $this->storeTranslationsMock->orderStatus += ['pending_pix' => 'Awaiting Pix', 'pending_ticket' => 'Awaiting boleto'];
        $status = new OrderStatus($this->storeTranslationsMock, new OrderMetadata(new OrderMeta(), $this->logsMock),
            $this->sellerMock, $this->requesterMock, $this->logsMock);
        $this->requesterMock->shouldNotReceive('get', 'put', 'post');

        self::assertTrue($status->processStatus('pending', ['id' => '81'], $order, $gateway));

        self::assertSame($existing > 1 ? [] : [['Mercado Pago: ' . $message, 0], ['Mercado Pago: ' . $message, 1]], $order->notes);
        self::assertSame('pending', $order->status);
        self::assertSame(['pending'], $order->statusUpdates);
        self::assertSame(0, $order->completions);
        self::assertSame(0, $order->saves);
    }

    public static function pendingGuidance(): array
    {
        $cases = [];
        foreach (['Pix' => 'Awaiting Pix', 'Ticket' => 'Awaiting boleto'] as $type => $message) {
            foreach ([0, 1, 2] as $existing) {
                $cases[$type . '-' . $existing] = ['MercadoPago\\Woocommerce\\Gateways\\' . $type . 'Gateway', $existing, $message];
            }
        }
        return $cases;
    }

    /** @dataProvider paidOrderObservations */
    public function testLateUnpaidObservationPreservesPaidOrderAndNamesTheObservedPayments(string $paidStatus, string $incoming, bool $merchant): void
    {
        Mockery::mock(WC_Order::class);
        $order = new \MercadoPago\Woocommerce\Tests\Order\Support\PaymentRaceOrder();
        $order->status = $paidStatus;
        $data = $merchant ? ['id' => 71, 'ipn_type' => 'merchant_order', 'payments' => [['id' => 81], ['id' => 82]]]
            : ['id' => 81];
        $status = new OrderStatus($this->storeTranslationsMock, new OrderMetadata(new OrderMeta(), $this->logsMock),
            $this->sellerMock, $this->requesterMock, $this->logsMock);
        $this->requesterMock->shouldNotReceive('get', 'put', 'post');

        self::assertTrue($status->processStatus($incoming, $data, $order, 'woo-mercado-pago-custom'));

        $ids = $merchant ? '81,82' : '81';
        self::assertSame([["Mercado Pago: Validate Order 1 $ids Validate Order 2 $incoming", 0]], $order->notes);
        self::assertSame($paidStatus, $order->status);
        self::assertSame([], $order->statusUpdates);
        self::assertSame(0, $order->completions);
        self::assertSame(0, $order->saves);
        self::assertSame([], $order->metadata);
    }

    public static function paidOrderObservations(): array
    {
        $cases = [];
        foreach (['processing', 'completed'] as $paid) {
            foreach (['pending', 'in_process', 'rejected'] as $incoming) {
                foreach ([false, true] as $merchant) $cases[] = [$paid, $incoming, $merchant];
            }
        }
        return $cases;
    }
    private StoreTranslations $storeTranslationsMock;
    private OrderMetadata $orderMetadataMock;
    private Seller $sellerMock;
    private Requester $requesterMock;
    private Logs $logsMock;

    public function setUp(): void
    {
        WP_Mock::setUp();
        $this->installOwnershipDatabase();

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
        $this->orderMetadataMock->shouldReceive('getPreferenceIds')->andReturn([])->byDefault();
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
        $GLOBALS['wpdb'] = $this->previousDatabase;
        WP_Mock::tearDown();
    }

    public function testSmartPixApprovalAddsTheSameInternalAndBuyerNotesWithoutRepeatingPaymentCompletion(): void
    {
        $native = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($native);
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
        $this->mockLegacyTransactionMetadata($native);
        $native->shouldNotReceive('add_order_note', 'payment_complete', 'update_status');
        $this->expectException(\InvalidArgumentException::class);
        $this->orderStatus->addSmartPixStatusNotes($native, 'approved');
    }

    public function testProcessStatusSkipsLegacyEffectsForSmartPixOrdersContract(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock);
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
        $this->mockLegacyTransactionMetadata($orderMock);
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
        $this->mockLegacyTransactionMetadata($orderMock);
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
        $this->mockLegacyTransactionMetadata($orderMock);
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

    public function testQueuePaymentRefundReconciliationReportsASchedulingFailureWithoutApplyingEffects(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->once()->andReturn(7);
        $order->shouldReceive('read_meta_data', 'update_meta_data', 'save', 'payment_complete', 'update_status')->never();
        $this->requesterMock->shouldReceive('get', 'post', 'put', 'delete')->never();
        $args = [7, '12345', '101', 1];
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
                return false;
            },
        ]);
        $this->logsMock->file->shouldReceive('error')->once()
            ->with('Could not schedule refund reconciliation', OrderStatus::class);

        $this->orderStatus->queuePaymentRefundReconciliation($order, '12345', '101');

        $this->assertIsArray($scheduled);
        $this->assertIsInt($scheduled[0]);
        $this->assertSame('mp_reconcile_payment_refund', $scheduled[1]);
        $this->assertSame($args, $scheduled[2]);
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
        $order->shouldReceive('get_id')->andReturn(7);
        $order->shouldReceive('read_meta_data')->with(true)->atLeast()->once();
        $order->shouldReceive('get_meta')->andReturnUsing(static function (string $key, bool $single = true) use (&$values) {
            return $values[$key] ?? '';
        });
        $values['_mp_attempt_payment_' . hash('sha256', '12345')] = [
            'order_id' => '7', 'reference' => 'WC-7', 'amount' => 100, 'currency' => 'BRL', 'collector' => '310',
        ];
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
        $paymentResponse->shouldReceive('getData')->andReturn($this->providerPayment([
            'id' => 12345,
            'transaction_amount' => 100,
            'transaction_amount_refunded' => 14,
        ], 7));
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

    private function knownPaymentIds(WC_Order $order, string $csv, int $orderId = 123): void
    {
        $this->withAttemptStorage($order);
        $order->shouldReceive('get_id')->byDefault()->andReturn($orderId);
        $order->shouldReceive('get_meta')->with('_Mercado_Pago_Payment_IDs', false)->andReturn($csv);
        $order->shouldReceive('get_meta')->with('PAYMENT_ID: DATE', true)->andReturn('');
        $storage = new OrderMetadata(new OrderMeta(), $this->logsMock);
        $ids = $storage->getPaymentIds($order);
        $this->recordAttempts($order, $ids, 'payment', 'WC-' . $orderId);
        $this->orderMetadataMock->shouldReceive('getPaymentIds')->with($order)->andReturn($ids);
    }

    private function providerPayment(array $payment, int $orderId = 123): array
    {
        return $payment + [
            'id' => '123',
            'status' => 'approved',
            'external_reference' => 'WC-' . $orderId,
            'currency_id' => 'BRL',
            'collector_id' => 310,
            'transaction_amount' => 100.0,
            'transaction_amount_refunded' => 0.0,
            'transaction_details' => ['total_paid_amount' => 100.0],
            'payment_method_id' => 'visa',
            'payment_type_id' => 'credit_card',
        ];
    }

    private function expectRefundReconciliationSnapshot(WC_Order $order, float $total, array $refunds, string $lookupToken = 'test-token'): void
    {
        $this->knownPaymentIds($order, '12345', 7);
        $order->shouldReceive('read_meta_data')->with(true)->atLeast()->once();
        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($order)->atLeast()->once()->andReturn('12345');
        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($order)->once()->andReturn(null);
        $this->sellerMock->shouldReceive('getCredentialsAccessToken')->once()->andReturn('test-token');

        $paymentResponse = Mockery::mock(Response::class);
        $paymentResponse->shouldReceive('getStatus')->andReturn(200);
        $paymentResponse->shouldReceive('getData')->andReturn($this->providerPayment([
            'id' => 12345,
            'transaction_amount' => 100,
            'transaction_amount_refunded' => $total,
        ], 7));
        $refundsResponse = Mockery::mock(Response::class);
        $refundsResponse->shouldReceive('getStatus')->andReturn(200);
        $refundsResponse->shouldReceive('getData')->andReturn($refunds);
        $headers = ['Authorization: Bearer ' . $lookupToken];
        $this->requesterMock->shouldReceive('get')
            ->once()->with('/v1/payments/12345', $headers)->andReturn($paymentResponse);
        $this->requesterMock->shouldReceive('get')
            ->once()->with('/v1/payments/12345/refunds', $headers)->andReturn($refundsResponse);
    }

    public function testReconcilePaymentRefundRepairsAppliedRefundOnly(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $this->expectRefundReconciliationSnapshot($order, 9.0, [
            ['id' => 101, 'payment_id' => 12345, 'amount' => 9, 'status' => 'approved'],
        ]);
        $this->orderMetadataMock->shouldReceive('getAppliedRefundIds')
            ->with($order)->andReturn(['101']);
        $this->orderMetadataMock->shouldReceive('replaceRefundedAmountForPayment')
            ->once()->with($order, '12345', 9.0, Mockery::type('array'))->andReturn(true);

        $this->assertTrue($this->orderStatus->reconcilePaymentRefund($order, '12345', '101'));
    }

    /** @dataProvider originalChargeCredentials */
    public function testRefundReconciliationReadsBothResourcesWithOriginalCredential(bool $testMode, bool $subscription, string $token): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->expectRefundReconciliationSnapshot($order, 9.0, [
            ['id' => 101, 'payment_id' => 12345, 'amount' => 9, 'status' => 'approved'],
        ], $token);
        \MercadoPago\Woocommerce\Order\PaymentAttempt::record($order, 'payment', '12345', [
            'reference' => 'WC-7', 'amount' => 100, 'currency' => 'BRL', 'collector' => '310',
            'test_mode' => $testMode, 'subscription' => $subscription,
        ]);
        if ($subscription) {
            WP_Mock::userFunction('get_option')->with('woocommerce_woo-mercado-pago-custom_settings', [])->andReturn([
                'subscriptions_access_token_prod' => 'subscription-production-310',
                'subscriptions_access_token_test' => 'subscription-test-310',
            ]);
        } else {
            $this->sellerMock->shouldReceive('getCredentialsAccessTokenProd')->andReturn('production-310');
            $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')->andReturn('sandbox-310');
        }
        $this->orderMetadataMock->shouldReceive('getAppliedRefundIds')->with($order)->andReturn(['101']);
        $this->orderMetadataMock->shouldReceive('replaceRefundedAmountForPayment')->once()
            ->with($order, '12345', 9.0, Mockery::type('array'))->andReturn(true);

        $this->assertTrue($this->orderStatus->reconcilePaymentRefund($order, '12345', '101'));
    }

    public static function originalChargeCredentials(): array
    {
        return [
            'one-time production charge' => [false, false, 'production-310'],
            'one-time sandbox charge' => [true, false, 'sandbox-310'],
            'production renewal' => [false, true, 'subscription-production-310'],
            'sandbox renewal' => [true, true, 'subscription-test-310'],
        ];
    }

    public function testReconcilePaymentRefundRejectsNonNumericIdentifiersBeforeRequest(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $this->requesterMock->shouldNotReceive('get');
        $this->assertFalse($this->orderStatus->reconcilePaymentRefund($order, 'not-a-payment', '101'));
        $this->assertFalse($this->orderStatus->reconcilePaymentRefund($order, '12345', 'not-a-refund'));
    }

    public function testNinthFailedRefundReconciliationSchedulesTheTenthAttemptWithCappedDelay(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->knownPaymentIds($order, '12345', 7);
        $order->shouldReceive('read_meta_data')->once()->with(true);
        $order->shouldReceive('payment_complete', 'update_status', 'add_order_note', 'save')->never();
        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')->once()->with($order)->andReturn('12345');
        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')->once()->with($order)->andReturn(null);
        $this->orderMetadataMock->shouldReceive('replaceRefundedAmountForPayment')->never();
        $this->sellerMock->shouldReceive('getCredentialsAccessToken')->once()->andReturn('test-token');
        $this->requesterMock->shouldReceive('get')->once()
            ->with('/v1/payments/12345', ['Authorization: Bearer test-token'])
            ->andThrow(new \RuntimeException('Provider unavailable'));
        $this->requesterMock->shouldReceive('post', 'put', 'delete')->never();
        WP_Mock::userFunction('wc_create_refund', ['times' => 0]);
        $lookups = [];
        WP_Mock::userFunction('wp_next_scheduled', [
            'times' => 1,
            'return' => static function (...$args) use (&$lookups) {
                $lookups[] = $args;
                return false;
            },
        ]);
        $scheduled = [];
        WP_Mock::userFunction('wp_schedule_single_event', [
            'times' => 1,
            'return' => static function (...$args) use (&$scheduled) {
                $scheduled[] = $args;
                return true;
            },
        ]);
        $this->logsMock->file->shouldReceive('error')->once()
            ->with('Refund reconciliation deferred: ' . \MercadoPago\Woocommerce\Exceptions\PaymentEvidenceUnavailableException::class, OrderStatus::class);
        $this->logsMock->file->shouldReceive('error')->never()
            ->with('Refund reconciliation retries exhausted', OrderStatus::class);

        $before = time();
        $result = $this->orderStatus->reconcilePaymentRefund($order, '12345', '101', 9);
        $after = time();

        $this->assertFalse($result);
        $expected = ['mp_reconcile_payment_refund', [7, '12345', '101', 10]];
        $this->assertSame([$expected], $lookups);
        $this->assertCount(1, $scheduled);
        $this->assertSame($expected, array_slice($scheduled[0], 1));
        $this->assertIsInt($scheduled[0][0]);
        $this->assertGreaterThanOrEqual($before + 3600, $scheduled[0][0]);
        $this->assertLessThanOrEqual($after + 3600, $scheduled[0][0]);
    }

    public function testTenthFailedRefundReconciliationDoesNotScheduleAnEleventhAttempt(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->knownPaymentIds($order, '12345', 7);
        $order->shouldReceive('read_meta_data')->once()->with(true);
        $order->shouldReceive('payment_complete', 'update_status', 'add_order_note', 'save')->never();
        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')->once()->with($order)->andReturn('12345');
        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')->once()->with($order)->andReturn(null);
        $this->orderMetadataMock->shouldReceive('replaceRefundedAmountForPayment')->never();
        $this->sellerMock->shouldReceive('getCredentialsAccessToken')->once()->andReturn('test-token');
        $this->requesterMock->shouldReceive('get')->once()
            ->with('/v1/payments/12345', ['Authorization: Bearer test-token'])
            ->andThrow(new \RuntimeException('Provider unavailable'));
        $this->requesterMock->shouldReceive('post', 'put', 'delete')->never();
        $events = [];
        foreach (['wc_create_refund', 'wp_next_scheduled', 'wp_schedule_single_event'] as $function) {
            WP_Mock::userFunction($function, [
                'times' => 0,
                'return' => static function (...$args) use (&$events, $function) {
                    $events[] = [$function, $args];
                    return false;
                },
            ]);
        }
        $this->logsMock->file->shouldReceive('error')->once()
            ->with('Refund reconciliation deferred: ' . \MercadoPago\Woocommerce\Exceptions\PaymentEvidenceUnavailableException::class, OrderStatus::class);
        $this->logsMock->file->shouldReceive('error')->once()
            ->with('Refund reconciliation retries exhausted', OrderStatus::class);

        $this->assertFalse($this->orderStatus->reconcilePaymentRefund($order, '12345', '101', 10));
        $this->assertSame([], $events);
    }

    public function testReconcilePaymentRefundDoesNotPrecountPendingRefund(): void
    {
        WP_Mock::userFunction('wp_next_scheduled', ['times' => 1, 'return' => false]);
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 1, 'return' => true]);
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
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
        $this->mockLegacyTransactionMetadata($order);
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
        $this->mockLegacyTransactionMetadata($order);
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
        $this->knownPaymentIds($order, '12345', 7);
        $metadata->shouldReceive('getPreferenceIds')->andReturn([]);
        $metadata->shouldReceive('getPaymentIds')->andReturn(['12345']);
        $metadata->shouldReceive('getPaymentContract')->andReturn('');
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
        $paymentResponse->shouldReceive('getData')->andReturn($this->providerPayment([
            'id' => 12345,
            'transaction_amount' => 100,
            'transaction_amount_refunded' => 14,
        ], 7));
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
        $this->mockLegacyTransactionMetadata($order);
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
        $this->mockLegacyTransactionMetadata($order);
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
        $this->mockLegacyTransactionMetadata($orderMock);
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
        $this->mockLegacyTransactionMetadata($orderMock);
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
        $this->mockLegacyTransactionMetadata($orderMock);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('update_status')->with('refunded', 'Mercado Pago: Refunded')->once();
        $this->knownPaymentIds($orderMock, '123');
        $this->orderMetadataMock->expects()->getIsProductionModeData($orderMock)->andReturn('no');
        $this->sellerMock->expects()->getCredentialsAccessTokenTest()->andReturn('fixture-token');
        $response = Mockery::mock(Response::class);
        $response->shouldReceive('getStatus')->andReturn(200);
        $response->expects()->getData()->andReturn($this->providerPayment(['status' => 'refunded', 'status_detail' => 'refunded']));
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

    /** @testWith [false]
     *            [true]
     */
    public function testOrdersRefundStatusRespectsWooCommerceFilters(bool $keepPartial): void
    {
        $order = Mockery::mock(WC_Order::class);
        $refund = Mockery::mock(\WC_Order_Refund::class);
        $refund->shouldReceive('get_id')->andReturn(501);
        $refund->shouldReceive('get_meta')->with(\MercadoPago\Woocommerce\SuperToken\TransactionRefundContext::LINE_ITEMS_REQUESTED_META)->andReturn('');
        $refund->shouldReceive('get_items')->with(['line_item', 'fee', 'shipping'])->andReturn([]);
        $order->shouldReceive('get_id')->andReturn(75);
        $order->shouldReceive('has_status')->with('refunded')->andReturn(false);
        \WP_Mock::onFilter('woocommerce_order_is_partially_refunded')->with(false, 75, 501)->reply($keepPartial);
        if ($keepPartial) {
            $order->shouldNotReceive('update_status');
        } else {
            \WP_Mock::onFilter('woocommerce_order_fully_refunded_status')->with('refunded', 75, 501)->reply('custom-refunded');
            $order->shouldReceive('has_status')->with('custom-refunded')->andReturn(false, true);
            $order->shouldReceive('update_status')->with('custom-refunded')->once();
        }
        $this->orderStatus->reconcileTransactionRefundStatus($order, $refund);
        $this->orderStatus->reconcileTransactionRefundStatus($order, $refund);
    }

    public function testOrdersRefundStatusPreservesThePartialStateForItemsRemaining(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(75);
        $order->shouldReceive('has_status')->with('refunded')->andReturn(false);
        $order->shouldReceive('has_free_item')->andReturn(true);
        $order->shouldReceive('get_remaining_refund_items')->andReturn(1);
        $order->shouldNotReceive('update_status');
        $refund = Mockery::mock(\WC_Order_Refund::class);
        $refund->shouldReceive('get_id')->andReturn(501);
        $refund->shouldReceive('get_meta')->with(\MercadoPago\Woocommerce\SuperToken\TransactionRefundContext::LINE_ITEMS_REQUESTED_META)->andReturn('');
        $refund->shouldReceive('get_items')->with(['line_item', 'fee', 'shipping'])->andReturn([Mockery::mock(\WC_Order_Item_Product::class)]);
        \WP_Mock::onFilter('woocommerce_order_is_partially_refunded')->with(true, 75, 501)->reply(true);

        $this->orderStatus->reconcileTransactionRefundStatus($order, $refund);
    }

    public function testOrdersRefundStatusKeepsAnAmountOnlyPanelRefundPartialWhenWooCommerceDid(): void
    {
        // The panel sent zeroed line rows: WooCommerce saved none, but judged the refund partial.
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(75);
        $order->shouldReceive('has_status')->with('refunded')->andReturn(false);
        $order->shouldReceive('has_free_item')->andReturn(true);
        $order->shouldReceive('get_remaining_refund_items')->andReturn(1);
        $order->shouldNotReceive('update_status');
        $refund = Mockery::mock(\WC_Order_Refund::class);
        $refund->shouldReceive('get_id')->andReturn(502);
        $refund->shouldReceive('get_meta')->with(\MercadoPago\Woocommerce\SuperToken\TransactionRefundContext::LINE_ITEMS_REQUESTED_META)->andReturn('yes');
        $refund->shouldReceive('get_items')->with(['line_item', 'fee', 'shipping'])->andReturn([]);
        \WP_Mock::onFilter('woocommerce_order_is_partially_refunded')->with(true, 75, 502)->reply(true);

        $this->orderStatus->reconcileTransactionRefundStatus($order, $refund);
        $this->addToAssertionCount(1);
    }

    public function testRefundedFlowPartialRefundCreatesRefundAndAddsNote(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $orderMock->shouldReceive('add_order_note')->with('Mercado Pago: Partially Refunded: 25.5');

        $paymentsData = [
            [
                'id' => '123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.5
            ]
        ];

        $this->knownPaymentIds($orderMock, '123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($this->providerPayment($paymentsData[0]));

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/123', ['Authorization: Bearer access_token_123'])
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
        $this->mockLegacyTransactionMetadata($orderMock);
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
                'id' => '123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.5
            ]
        ];

        $this->knownPaymentIds($orderMock, '123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($this->providerPayment($paymentsData[0]));

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/123', ['Authorization: Bearer access_token_123'])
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
        $this->mockLegacyTransactionMetadata($orderMock);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        // The order note is emitted exactly once, only after a successful wc_create_refund.
        $orderMock->shouldReceive('add_order_note')->once()->with('Mercado Pago: Partially Refunded: 25.5');

        $paymentsData = [
            [
                'id' => '123',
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

        $this->knownPaymentIds($orderMock, '123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($this->providerPayment($paymentsData[0]));

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/123', ['Authorization: Bearer access_token_123'])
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
        $this->mockLegacyTransactionMetadata($orderMock);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        // No refund object created -> no "Partially Refunded" note may be added.
        $orderMock->shouldNotReceive('add_order_note');

        $paymentsData = [
            [
                'id' => '123',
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

        $this->knownPaymentIds($orderMock, '123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($this->providerPayment($paymentsData[0]));

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/123', ['Authorization: Bearer access_token_123'])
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

    private function arrangeConventionalApproval(\WC_Order $order): void
    {
        $lock = Mockery::mock(PixOrderStatusLock::class);
        $lock->shouldReceive('isHeld')->once()->with(123)->andReturn(false);
        $token = ['name' => 'fixture', 'connection_id' => 5];
        $lock->shouldReceive('acquire')->once()->with(123)->andReturn($token);
        $lock->shouldReceive('assertOwned')->atLeast()->once()->with($token);
        $lock->shouldReceive('release')->once()->with($token)->andReturn(true);
        $reader = Mockery::mock(FreshOrderReader::class);
        $reader->shouldReceive('refresh')->once()->with($order);
        $this->orderStatus = new OrderStatus(
            $this->storeTranslationsMock,
            $this->orderMetadataMock,
            $this->sellerMock,
            $this->requesterMock,
            $this->logsMock,
            $lock,
            $reader
        );
    }

    public function testProcessStatusDoesNotRecordWhenTheStatusFlowFails(): void
    {
        WP_Mock::onFilter('woocommerce_mercadopago_pix_status_lock_enabled')->with(true)->reply(true);
        $data = ['id' => 9, 'status' => 'approved'];
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-basic');
        $order->shouldReceive('get_status')->andThrow(new \RuntimeException('order gone'));

        $order->shouldReceive('get_id')->andReturn(123);
        $this->arrangeConventionalApproval($order);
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
        $this->mockLegacyTransactionMetadata($orderMock);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn($currencyRatioValue);
        $orderMock->shouldReceive('add_order_note')->with('Mercado Pago: Partially Refunded: 25.5');

        $paymentsData = [
            [
                'id' => '123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.5
            ]
        ];

        $this->knownPaymentIds($orderMock, '123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($this->providerPayment($paymentsData[0]));

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/123', ['Authorization: Bearer access_token_123'])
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
        $this->mockLegacyTransactionMetadata($orderMock);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $orderMock->shouldReceive('add_order_note')->with('Mercado Pago: Partially Refunded: 50.75');

        $paymentsData = [
            [
                'id' => '123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 50.75
            ]
        ];

        $this->knownPaymentIds($orderMock, '123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($this->providerPayment($paymentsData[0]));

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/123', ['Authorization: Bearer access_token_123'])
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
            ['id' => '123', 'status' => 'refunded', 'status_detail' => 'partially_refunded'],
            ['id' => '456', 'status' => 'rejected', 'status_detail' => 'rejected']
        ];

        $result = $this->orderStatus->getRefundedStatusDetail($paymentsDataWithPartiallyRefunded, true);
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
        $this->mockLegacyTransactionMetadata($orderMock);

        $this->knownPaymentIds($orderMock, '123,456');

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

            $responseMocks[$index]->shouldReceive('getData')->andReturn($this->providerPayment($data));
            $expectedData[] = $this->providerPayment($data);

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
        $this->mockLegacyTransactionMetadata($orderMock);

        $this->knownPaymentIds($orderMock, '123');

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
        $this->mockLegacyTransactionMetadata($orderMock);

        $this->knownPaymentIds($orderMock, '');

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
        $this->mockLegacyTransactionMetadata($orderMock);

        $this->knownPaymentIds($orderMock, ' 123 , 456 , ');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock1 = Mockery::mock(Response::class);
        $responseMock1->shouldReceive('getStatus')->andReturn(200);
        $responseMock1->shouldReceive('getData')->andReturn($this->providerPayment(['id' => '123', 'status' => 'approved']));

        $responseMock2 = Mockery::mock(Response::class);
        $responseMock2->shouldReceive('getStatus')->andReturn(200);
        $responseMock2->shouldReceive('getData')->andReturn($this->providerPayment(['id' => '456', 'status' => 'refunded']));

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/123', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock1);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/456', ['Authorization: Bearer access_token_123'])
            ->andReturn($responseMock2);

        $result = $this->orderStatus->getAllPaymentsData($orderMock);

        $expected = [
            $this->providerPayment(['id' => '123', 'status' => 'approved']),
            $this->providerPayment(['id' => '456', 'status' => 'refunded'])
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
        $this->mockLegacyTransactionMetadata($orderMock);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);

        $data = [
            'notification_id' => 'notification_123',
            'transaction_type' => 'merchant_order'
        ];

        $this->knownPaymentIds($orderMock, '123');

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
            ->with('Mercado Pago: Error processing refund validation: Payment evidence unavailable', 'MercadoPago\Woocommerce\Order\OrderStatus')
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
        $this->mockLegacyTransactionMetadata($orderMock);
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
        $this->mockLegacyTransactionMetadata($orderMock1);
        $orderMock1->shouldReceive('get_total_refunded')->andReturn(50.0);
        $orderMock1->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $paymentsData = [
            ['transaction_amount_refunded' => 25.0],
            ['transaction_amount_refunded' => 20.0]
        ];
        $result = $method->invoke($this->orderStatus, $orderMock1, $paymentsData);
        $this->assertTrue($result, 'Should return true when MP refunded (45.0) <= WC refunded (50.0)');

        $orderMock2 = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock2);
        $orderMock2->shouldReceive('get_total_refunded')->andReturn(45.0);
        $orderMock2->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $result = $method->invoke($this->orderStatus, $orderMock2, $paymentsData);
        $this->assertTrue($result, 'Should return true when MP refunded (45.0) = WC refunded (45.0)');

        $orderMock3 = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock3);
        $orderMock3->shouldReceive('get_total_refunded')->andReturn(40.0);
        $orderMock3->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $result = $method->invoke($this->orderStatus, $orderMock3, $paymentsData);
        $this->assertFalse($result, 'Should return false when MP refunded (45.0) > WC refunded (40.0)');

        $orderMock4 = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock4);
        $orderMock4->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock4->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $paymentsDataNoRefunds = [
            ['transaction_amount_refunded' => 0],
            ['transaction_amount_refunded' => 0]
        ];
        $result = $method->invoke($this->orderStatus, $orderMock4, $paymentsDataNoRefunds);
        $this->assertTrue($result, 'Should return true when no refunds exist');

        $orderMock5 = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock5);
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
        $this->mockLegacyTransactionMetadata($orderMock1);
        $orderMock1->shouldReceive('get_total_refunded')->andReturn(25.0);
        $orderMock1->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $paymentsData = [
            ['transaction_amount_refunded' => 30.0],
            ['transaction_amount_refunded' => 20.0]
        ];
        $result = $method->invoke($this->orderStatus, $orderMock1, $paymentsData);
        $this->assertEquals(25.0, $result);

        $orderMock2 = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock2);
        $orderMock2->shouldReceive('get_total_refunded')->andReturn(60.0);
        $orderMock2->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $result = $method->invoke($this->orderStatus, $orderMock2, $paymentsData);
        $this->assertEquals(0.0, $result);

        $orderMock3 = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock3);
        $orderMock3->shouldReceive('get_total_refunded')->andReturn(50.0);
        $orderMock3->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(1.0);
        $result = $method->invoke($this->orderStatus, $orderMock3, $paymentsData);
        $this->assertEquals(0.0, $result);

        $orderMock4 = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock4);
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
        $this->mockLegacyTransactionMetadata($orderMock1);

        $this->knownPaymentIds($orderMock1, '');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock1)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_test');

        $result = $this->orderStatus->getAllPaymentsData($orderMock1);
        $this->assertEquals([], $result);

        $orderMock2 = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock2);

        $this->knownPaymentIds($orderMock2, 'INVALID_PAYMENT');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock2)
            ->andReturn('no');

        $this->requesterMock->shouldNotReceive('get');
        $this->assertSame([], $this->orderStatus->getAllPaymentsData($orderMock2));
    }

    public function testSmartPixShadowVerificationReadsConventionalEvidenceWithoutChangingTheOrder(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->knownPaymentIds($order, '123');
        $this->orderMetadataMock->shouldReceive('getPaymentContract')->with($order)->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')->with($order)->andReturn('no');
        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')->andReturn('test-token');
        $payment = $this->providerPayment([]);
        $this->requesterMock->shouldReceive('get')->once()->with('/v1/payments/123', ['Authorization: Bearer test-token'])
            ->andReturn(new Response(200, [], '', $payment));
        $order->shouldNotReceive('payment_complete', 'update_status');
        $this->orderStatus->verifyNotification($order, $payment, true);
        $this->addToAssertionCount(1);
    }

    public function testRepeatedPixPollsShareOnlyTheVerifiedPendingWindow(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-pix');
        $order->shouldReceive('is_paid')->andReturn(false);
        $this->knownPaymentIds($order, '123,456');
        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')->with($order)->andReturn('no');
        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')->andReturn('test-token');
        $headers = ['Authorization: Bearer test-token'];
        $pending = $this->providerPayment(['status' => 'pending', 'payment_method_id' => 'pix', 'payment_type_id' => 'bank_transfer']);
        $second = array_replace($pending, ['id' => '456']);
        $approved = array_replace($second, ['status' => 'approved']);
        $this->requesterMock->shouldReceive('get')->twice()->with('/v1/payments/123', $headers)
            ->andReturn(new Response(200, [], '', $pending));
        $this->requesterMock->shouldReceive('get')->twice()->with('/v1/payments/456', $headers)
            ->andReturn(new Response(200, [], '', $second), new Response(200, [], '', $approved));
        $marker = false;
        WP_Mock::userFunction('get_transient')->times(3)->with('_mp_pix_pending_poll_123')
            ->andReturnUsing(static function () use (&$marker) { return $marker; });
        WP_Mock::userFunction('set_transient')->once()
            ->with('_mp_pix_pending_poll_123', Mockery::type('string'), 15)
            ->andReturnUsing(static function ($key, $value) use (&$marker) { $marker = $value; return true; });

        $this->assertSame($pending, $this->orderStatus->pollPixStatusPayment($order));
        $this->assertSame(['status' => 'pending'], $this->orderStatus->pollPixStatusPayment($order));
        $marker = false;
        $this->assertSame($approved, $this->orderStatus->pollPixStatusPayment($order));
    }

    public function testSinglePixAttemptReadsLiveStatusOnEveryPoll(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-pix');
        $this->knownPaymentIds($order, '123');
        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')->with($order)->andReturn('no');
        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')->andReturn('test-token');
        $payment = $this->providerPayment(['status' => 'pending', 'payment_method_id' => 'pix', 'payment_type_id' => 'bank_transfer']);
        $approved = array_replace($payment, ['status' => 'approved']);
        $this->requesterMock->shouldReceive('get')->twice()->with('/v1/payments/123', ['Authorization: Bearer test-token'])
            ->andReturn(new Response(200, [], '', $payment), new Response(200, [], '', $approved));
        WP_Mock::userFunction('get_transient')->never();
        WP_Mock::userFunction('set_transient')->never();
        $this->assertSame($payment, $this->orderStatus->pollPixStatusPayment($order));
        $this->assertSame($approved, $this->orderStatus->pollPixStatusPayment($order));
    }

    public function testOrderSyncUsesOneProviderReadForNotificationVerificationAndFallback(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $this->knownPaymentIds($order, '123');
        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')->with($order)->andReturn('123');
        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')->with($order)->andReturn('no');
        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')->andReturn('test-token');
        $headers = ['Authorization: Bearer test-token'];
        $payment = $this->providerPayment(['notification_url' => 'https://example.org/payment-notification']);
        $notice = ['id' => '123', 'status' => 'approved', 'external_reference' => 'WC-123'];
        $freshPayment = array_replace($payment, ['status' => 'charged_back']);
        $this->requesterMock->shouldReceive('get')->twice()->with('/v1/payments/123', $headers)
            ->andReturn(new Response(200, [], '', $payment), new Response(200, [], '', $freshPayment));
        $this->requesterMock->shouldReceive('get')->once()->with('/v1/asgard/notification/P-123', $headers)
            ->andReturn(new Response(200, [], '', $notice));

        $sync = $this->orderStatus->forOrderSync();
        [$notification] = $sync->getLastNotification($order);
        $sync->verifyNotification($order, $notification);
        $this->assertSame([$payment], $sync->getAllPaymentsData($order));
        $this->assertSame([$freshPayment], $this->orderStatus->forOrderSync()->getAllPaymentsData($order));
    }

    public function testOrderSyncSeparatesCredentialsAndRetriesAnOutageOnTheNextSync(): void
    {
        $path = '/v1/payments/123';
        $headersA = ['Authorization: Bearer A'];
        $headersB = ['Authorization: Bearer B'];
        $this->requesterMock->shouldReceive('get')->once()->with($path, $headersA)
            ->andThrow(new \RuntimeException('Unavailable'));
        $this->requesterMock->shouldReceive('get')->once()->with($path, $headersB)
            ->andReturn(new Response(200, [], '', ['status' => 'pending']));
        $scope = new \MercadoPago\Woocommerce\Order\OrderSyncReads($this->requesterMock);
        for ($i = 0; $i < 2; $i++) {
            try {
                $scope->get($path, $headersA);
                $this->fail('Expected the provider outage');
            } catch (\RuntimeException $error) {
                $this->assertSame('Unavailable', $error->getMessage());
            }
        }
        $this->assertSame(['status' => 'pending'], $scope->get($path, $headersB)->getData());
        $this->requesterMock->shouldReceive('get')->once()->with($path, $headersA)
            ->andReturn(new Response(200, [], '', ['status' => 'approved']));
        $retry = new \MercadoPago\Woocommerce\Order\OrderSyncReads($this->requesterMock);
        $this->assertSame(['status' => 'approved'], $retry->get($path, $headersA)->getData());
    }

    public function testGetLastNotificationMerchantOrderHandling(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('123,456');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_test');

        $paymentResponse = Mockery::mock(Response::class);
        $paymentResponse->shouldReceive('getStatus')->andReturn(200);
        $paymentResponse->shouldReceive('getData')->andReturn([
            'notification_url' => 'https://api.mercadopago.com/merchant-order-notification/12345',
            'order' => ['id' => '789']
        ]);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/456', ['Authorization: Bearer access_token_test'])
            ->andReturn($paymentResponse);

        $notificationData = [
            'id' => 'M-789',
            'type' => 'merchant_order',
            'status' => 'approved'
        ];
        $notificationResponse = Mockery::mock(Response::class);
        $notificationResponse->shouldReceive('getStatus')->andReturn(200);
        $notificationResponse->shouldReceive('getData')->andReturn($notificationData);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/asgard/notification/M-789', ['Authorization: Bearer access_token_test'])
            ->andReturn($notificationResponse);

        $result = $this->orderStatus->getLastNotification($orderMock);
        $this->assertEquals([$notificationData], $result);
        $this->assertCount(1, $result);
    }

    public function testGetLastNotificationErrorHandling(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('457');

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
            ->with('/v1/payments/457', ['Authorization: Bearer access_token_test'])
            ->andReturn($paymentResponse);

        $fileMock = $this->logsMock->file;
        $fileMock->shouldReceive('error')
            ->with('Mercado Pago: Error getting last notification: Notification URL not found for payment ID: 457', 'MercadoPago\Woocommerce\Order\OrderStatus')
            ->once();

        $result = $this->orderStatus->getLastNotification($orderMock);
        $this->assertEquals([], $result);
    }

    public function testGetLastNotificationApiError(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock);

        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')
            ->with($orderMock)
            ->andReturn('458');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_test');

        $paymentResponse = Mockery::mock(Response::class);
        $paymentResponse->shouldReceive('getStatus')->andReturn(404);
        $paymentResponse->shouldReceive('getData')->andReturn(['error' => 'Payment not found']);

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/458', ['Authorization: Bearer access_token_test'])
            ->andReturn($paymentResponse);

        $fileMock = $this->logsMock->file;
        $fileMock->shouldReceive('error')
            ->with('Mercado Pago: Error getting last notification: Provider notification evidence unavailable', 'MercadoPago\Woocommerce\Order\OrderStatus')
            ->once();

        $result = $this->orderStatus->getLastNotification($orderMock);
        $this->assertEquals([], $result);
    }

    /** @dataProvider notificationLookupFailures */
    public function testSyncKeepsProviderFallbackAvailableWhenNotificationLookupFails(bool $invalidMerchant): void
    {
        $order = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($order);
        $this->knownPaymentIds($order, '123');
        $this->orderMetadataMock->shouldReceive('getPaymentsIdMeta')->with($order)->andReturn('123');
        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')->with($order)->andReturn('no');
        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')->andReturn('test-token');
        $headers = ['Authorization: Bearer test-token'];
        $payment = $invalidMerchant
            ? ['notification_url' => 'https://example.org/merchant-order-notification', 'order' => ['id' => 'invalid']]
            : ['notification_url' => 'https://example.org/payment-notification'];
        $payment = $this->providerPayment($payment + ['status' => 'pending']);
        $this->requesterMock->shouldReceive('get')->once()->with('/v1/payments/123', $headers)
            ->andReturn(new Response(200, [], '', $payment));
        $this->requesterMock->shouldReceive('get')->times((int) !$invalidMerchant)->with('/v1/asgard/notification/P-123', $headers)
            ->andReturn(new Response(503));
        $sync = $this->orderStatus->forOrderSync();
        $this->assertSame([], $sync->getLastNotification($order));
        $this->assertSame([$payment], $sync->getAllPaymentsData($order));
    }

    public static function notificationLookupFailures(): array
    {
        return ['unavailable notification' => [false], 'invalid merchant order identifier' => [true]];
    }

    public function testGetLastNotificationReturnsEmptyWhenPaymentIdsIsEmpty(): void
    {
        $orderMock = Mockery::mock(WC_Order::class);
        $this->mockLegacyTransactionMetadata($orderMock);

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
        $this->mockLegacyTransactionMetadata($orderMock);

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
        WP_Mock::onFilter('woocommerce_mercadopago_pix_status_lock_enabled')->with(true)->reply(true);
        $orderMock = Mockery::mock(WC_Order::class);
        $this->arrangeConventionalApproval($orderMock);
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
        $this->mockLegacyTransactionMetadata($orderMock);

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
        $this->mockLegacyTransactionMetadata($orderMock);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn($currencyRatio);

        $result = $method->invoke($this->orderStatus, $paymentsData, $orderMock);
        $this->assertEqualsWithDelta($expectedResult, $result, 0.000000001, $message);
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
        $this->mockLegacyTransactionMetadata($orderMock);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(5.25);

        $result = $method->invoke($this->orderStatus, $paymentsData, $orderMock);

        $this->assertEquals(28.57, round($result, 2), 'Valid ratio 5.25 should return approximately 150.0/5.25 ≈ 28.57');
    }

    public function testRefundsUseEachPaymentOriginalExchangeRate(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_meta')->with('_currency_ratio')->andReturn(4.0);
        $payments = [
            ['transaction_amount_refunded' => 40, '_mp_attempt_ratio' => 2.0],
            ['transaction_amount_refunded' => 40, '_mp_attempt_ratio' => 1.0],
        ];
        $method = new \ReflectionMethod(OrderStatus::class, 'calculateTotalRefunded');
        $method->setAccessible(true);

        $this->assertSame(60.0, $method->invoke($this->orderStatus, $payments, $order));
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
            $this->mockLegacyTransactionMetadata($orderMock);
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
        $this->mockLegacyTransactionMetadata($orderMock);
        $orderMock->shouldReceive('get_total')->andReturn(100.0);
        $orderMock->shouldReceive('get_id')->andReturn(123);
        $orderMock->shouldReceive('get_total_refunded')->andReturn(0.0);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn($currencyRatio);
        $orderMock->shouldReceive('add_order_note');

        $paymentsData = [
            [
                'id' => '123',
                'status' => 'approved',
                'status_detail' => 'accredited',
                'transaction_amount' => 100.0,
                'transaction_amount_refunded' => 25.0
            ]
        ];

        $this->knownPaymentIds($orderMock, '123');

        $this->orderMetadataMock->shouldReceive('getIsProductionModeData')
            ->with($orderMock)
            ->andReturn('no');

        $this->sellerMock->shouldReceive('getCredentialsAccessTokenTest')
            ->andReturn('access_token_123');

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('getStatus')->andReturn(200);
        $responseMock->shouldReceive('getData')->andReturn($this->providerPayment($paymentsData[0]));

        $this->requesterMock->shouldReceive('get')
            ->with('/v1/payments/123', ['Authorization: Bearer access_token_123'])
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
        $this->mockLegacyTransactionMetadata($orderMock);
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
        $this->mockLegacyTransactionMetadata($orderMock);
        $orderMock->shouldReceive('get_total_refunded')->andReturn($wcRefunded);
        $orderMock->shouldReceive('get_meta')->with('_currency_ratio')->andReturn($currencyRatio);

        $result = $method->invoke($this->orderStatus, $orderMock, $paymentsData);
        $this->assertEquals($expectedResult, $result, $description);
    }

    /** @dataProvider refundNotificationAmounts */
    public function testRefundNotificationRequiresApprovedProviderRefundAtCurrencyPrecision(string $currency, $reported, bool $valid): void
    {
        $order = Mockery::mock(WC_Order::class);
        $status = Mockery::mock(OrderStatus::class)->makePartial();
        $status->shouldReceive('verifiedPayments')->once()->with($order, false, ['41'], true, true)->andReturn([[
            'id' => '41', 'external_reference' => 'WC-38', 'status' => 'approved', 'currency_id' => $currency,
            'transaction_amount_refunded' => 12, 'refunds' => [
                ['id' => '2', 'payment_id' => '41', 'status' => 'pending', 'amount' => 50],
                ['id' => '3', 'payment_id' => '41', 'status' => 'approved', 'amount' => 12.0],
            ],
        ]]);
        $notification = ['id' => '41', 'external_reference' => 'WC-38', 'status' => 'approved',
            'refunds_notifying' => [['id' => '3', 'amount' => $reported]]];
        if (!$valid) {
            $this->expectException(\DomainException::class);
        }
        $status->verifyNotification($order, $notification);
        $this->addToAssertionCount(1);
    }

    public static function refundNotificationAmounts(): array
    {
        return [
            'numeric string' => ['BRL', '12.00', true],
            'missing settlement currency' => ['', '12.00', false],
            'provider calculation noise' => ['BRL', 12.000000000000002, true],
            'one cent difference' => ['BRL', 12.01, false],
            'non monetary amount' => ['BRL', 'unknown', false],
            'zero amount' => ['BRL', 0, false],
            'zero decimal' => ['CLP', 12.00000001, true],
            'one peso difference' => ['CLP', 13, false],
        ];
    }

    /** @testWith [10]
     *            [11]
     */
    public function testNotificationReadLimitPrecedesProviderAccess(int $count): void
    {
        $order = Mockery::mock(WC_Order::class);
        $status = Mockery::mock(OrderStatus::class)->makePartial();
        $payments = [];
        foreach (range(1, $count) as $id) {
            $payments[] = ['id' => (string) $id, 'status' => 'pending', 'external_reference' => 'WC-38'];
        }
        if ($count === 10) {
            $status->shouldReceive('verifiedPayments')->once()->andReturn($payments);
        } else {
            $status->shouldNotReceive('verifiedPayments');
            $this->expectExceptionMessage('Too many notification payments');
        }
        $status->verifyNotification($order, ['payments' => $payments, 'status' => 'pending', 'external_reference' => 'WC-38']);
    }

    /** @dataProvider invalidNotificationIds */
    public function testInvalidPaymentIdsAreRejectedBeforeProviderLookup($id): void
    {
        $order = Mockery::mock(WC_Order::class);
        $status = Mockery::mock(OrderStatus::class)->makePartial();
        $status->shouldNotReceive('verifiedPayments');
        $this->expectException(\DomainException::class);
        $status->verifyNotification($order, ['payments_details' => [['id' => 41], ['id' => $id]]]);
    }

    public static function invalidNotificationIds(): array
    {
        return [
            'array' => [[41]], 'object' => [(object) ['id' => 41]], 'absent' => [null],
            'boolean' => [true], 'fraction' => [4.1], 'negative' => [-1], 'whitespace' => [' 41'],
            'scientific notation' => ['4e1'], 'duplicate numeric string' => ['41'],
        ];
    }

    public function testIntegerNotificationIdMatchesProviderStringId(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $status = Mockery::mock(OrderStatus::class)->makePartial();
        $status->shouldReceive('verifiedPayments')->once()->with($order, false, ['41'], false, true)
            ->andReturn([['id' => '41', 'status' => 'approved', 'external_reference' => 'WC-38']]);
        $status->verifyNotification($order, ['payments' => (object) ['first' => (object) ['id' => 41]],
            'status' => 'approved', 'external_reference' => 'WC-38']);
        $this->addToAssertionCount(1);
    }

    /** @dataProvider malformedRefundIdentifiers */
    public function testRefundNotificationRejectsMalformedIdentifiers($providerPaymentId, $providerRefundId, $reportedId): void
    {
        $order = Mockery::mock(WC_Order::class);
        $status = Mockery::mock(OrderStatus::class)->makePartial();
        $status->shouldReceive('verifiedPayments')->once()->andReturn([[
            'id' => '41', 'status' => 'approved', 'currency_id' => 'BRL', 'external_reference' => 'WC-38',
            'transaction_amount_refunded' => 12, 'refunds' => [
                ['payment_id' => $providerPaymentId, 'id' => $providerRefundId, 'amount' => 12, 'status' => 'approved'],
            ],
        ]]);
        $this->expectException(\DomainException::class);
        $status->verifyNotification($order, ['id' => 41, 'external_reference' => 'WC-38',
            'refunds_notifying' => [['id' => $reportedId, 'amount' => 12]]]);
    }

    public static function malformedRefundIdentifiers(): array
    {
        return [
            'provider payment' => [(object) [], 3, 3],
            'provider refund' => [41, [3], 3],
            'reported refund' => [41, 3, [3]],
        ];
    }

    /** @dataProvider inconsistentNotifications */
    public function testNotificationOnlyAppliesConfirmedProviderTransitions(array $notice, array $payments): void
    {
        $order = Mockery::mock(WC_Order::class);
        $status = Mockery::mock(OrderStatus::class)->makePartial();
        $status->shouldReceive('verifiedPayments')->andReturn($payments);
        $this->expectException(\DomainException::class);
        $status->verifyNotification($order, $notice + ['external_reference' => 'WC-38']);
    }

    public static function inconsistentNotifications(): array
    {
        $pending = ['id' => '41', 'external_reference' => 'WC-38', 'status' => 'pending'];
        $approved = ['id' => '42', 'external_reference' => 'WC-38', 'status' => 'approved'];
        return [
            'empty notification' => [['payments' => []], []],
            'empty payment object' => [['payments' => (object) []], []],
            'repeated notification member' => [['payments' => [['id' => '41'], ['id' => '41']]], [$pending]],
            'missing verified member' => [['id' => '41', 'status' => 'approved'], []],
            'incorrect external reference' => [['id' => '41'], [array_replace($pending, ['external_reference' => 'WC-39'])]],
            'stale pending after another settlement' => [['id' => '41', 'status' => 'pending'], [$pending, $approved]],
            'unconfirmed chargeback' => [['status' => 'charged_back', 'payments' => [['id' => '41']]], [$pending]],
            'unconfirmed aggregate approval' => [['status' => 'approved', 'payments' => [['id' => '41']]], [$pending]],
            'provider reports no refund balance' => [['id'=>'41','refunds_notifying'=>[['id'=>'5','amount'=>12]]], [$pending]],
        ];
    }



    /** @dataProvider refundSignals */
    public function testIdentifiesRefundNotificationsAcrossProviderShapes(array $notice, bool $isRefund): void
    {
        self::assertSame($isRefund, OrderStatus::isRefundEvidence($notice));
    }

    public static function refundSignals(): array
    {
        return [
            'new approval after a refunded attempt' => [['status' => 'approved', 'payments' => [
                ['status' => 'refunded'], ['status' => 'approved'],
            ]], false],
            'explicit refund with another approval' => [['status' => 'approved', 'refunds_notifying' => [['id' => 5]],
                'payments' => [['status' => 'approved'], ['status' => 'refunded']]], true],
            'chargeback takes precedence' => [['status' => 'charged_back', 'status_detail' => 'partially_refunded'], false],
            'mediation takes precedence' => [['status' => 'in_mediation', 'refunds_notifying' => [['id' => 1]]], false],
            'merchant order with refunded member' => [['payments' => [['status' => 'pending'], ['status' => 'refunded']]], true],
            'refunded portion on a member' => [['payments_details' => [['amount_refunded' => 3]]], true],
            'payment with provider refund list' => [['refunds' => [['id' => 1]]], true],
            'approved without a refund' => [['payments' => [['status' => 'approved', 'transaction_amount_refunded' => '0.00']]], false],
        ];
    }

    /** @dataProvider merchantOrderApprovalsAfterARefundedAttempt */
    public function testMerchantOrderApprovalAfterARefundedAttemptIsVerifiedAsApproval(string $approvalRead, bool $expectedRefund): void
    {
        $order = Mockery::mock(WC_Order::class);
        $status = Mockery::mock(OrderStatus::class)->makePartial();
        $refunded = ['id' => '1', 'status' => 'refunded', 'external_reference' => 'WC-38',
            'transaction_amount_refunded' => 20, 'currency_id' => 'BRL'];
        $approved = ['id' => '2', 'status' => 'approved', 'external_reference' => 'WC-38',
            'transaction_amount_refunded' => 0, 'currency_id' => 'BRL'];
        $read = $status->shouldReceive('verifiedPayments')->once()->with($order, false, ['1', '2'], false, true);
        if ($approvalRead === 'settled') {
            $read->andReturn([$refunded, $approved]);
            $status->shouldNotReceive('verifiedPayments')->with($order, false, ['1', '2'], true, true);
        } elseif ($approvalRead === 'unsettled') {
            // The reader drops an approval whose attempt does not settle the order.
            $read->andThrow(new \DomainException('Payment evidence mismatch'));
            $status->shouldReceive('verifiedPayments')->once()->with($order, false, ['1', '2'], true, true)
                ->andReturn([$refunded, $approved]);
        } else {
            $read->andThrow(new \MercadoPago\Woocommerce\Exceptions\PaymentEvidenceUnavailableException('Payment evidence unavailable'));
            $this->expectException(\MercadoPago\Woocommerce\Exceptions\PaymentEvidenceUnavailableException::class);
        }
        $notice = ['external_reference' => 'WC-38', 'status' => 'closed', 'payments' => [
            ['id' => 1, 'status' => 'refunded', 'amount_refunded' => 20],
            ['id' => 2, 'status' => 'approved', 'amount_refunded' => 0],
        ]];

        self::assertSame($expectedRefund, $status->verifyNotification($order, $notice));
    }

    public static function merchantOrderApprovalsAfterARefundedAttempt(): array
    {
        return [
            'new approval settles the order' => ['settled', false],
            'approval does not settle, earlier refund applies' => ['unsettled', true],
            'provider outage is not reclassified as a refund' => ['unavailable', false],
        ];
    }

    /** @dataProvider refundNotificationsWithoutACurrentApproval */
    public function testRefundNotificationsWithoutACurrentApprovalUseOneRefundRead(array $notice): void
    {
        $order = Mockery::mock(WC_Order::class);
        $status = Mockery::mock(OrderStatus::class)->makePartial();
        $payments = [['id' => '1', 'status' => 'refunded', 'external_reference' => 'WC-38',
            'transaction_amount_refunded' => 20, 'currency_id' => 'BRL']];
        if (count($notice['payments'] ?? []) > 1) {
            $payments[] = ['id' => '2', 'status' => 'approved', 'external_reference' => 'WC-38', 'transaction_amount_refunded' => 0];
        }
        $status->shouldReceive('verifiedPayments')->once()->with($order, false, Mockery::any(), true, true)->andReturn($payments);

        self::assertTrue($status->verifyNotification($order, $notice + ['external_reference' => 'WC-38']));
    }

    public static function refundNotificationsWithoutACurrentApproval(): array
    {
        return [
            'single refunded payment' => [['id' => 1, 'status' => 'refunded']],
            'merchant order with only a refunded member' => [['status' => 'closed', 'payments' => [['id' => 1, 'status' => 'refunded']]]],
            'explicit refund beside an approval' => [['status' => 'closed', 'refunds_notifying' => [],
                'status_detail' => 'partially_refunded', 'payments' => [
                    ['id' => 1, 'status' => 'refunded'], ['id' => 2, 'status' => 'approved'],
                ]]],
        ];
    }
}
