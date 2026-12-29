<?php

use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use MercadoPago\Woocommerce\Libraries\Singleton\Singleton;
use MercadoPago\Woocommerce\Order\ApprovedPaymentEventMarker;
use MercadoPago\Woocommerce\Order\ApprovedPaymentsTracker;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\RefundReconciliationLock;
use MercadoPago\Woocommerce\Tests\Traits\WoocommerceMock;
use PHPUnit\Framework\TestCase;

class ApprovedPaymentsTrackerTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use WoocommerceMock;

    private const METRIC = 'mp_order_multiple_approved_payments';

    /** @var array<string, mixed> Single-value order meta (checkout_type). */
    private array $meta = [];

    /** @var array<int, array{0: int, 1: mixed}> `_mp_approved_payment` rows as [meta_id, value], like the meta table. */
    private array $rows = [];

    private int $nextId = 100;

    /** @var callable|null Runs once right before the next row is inserted (another notification overlaps). */
    private $beforeInsert = null;

    /** @var callable|null Runs once right after the next row is inserted, before its writer reads the rows. */
    private $afterInsert = null;

    private bool $storeSupportsMetaOnlyWrite = true;

    private $order;

    private $logs;

    private ApprovedPaymentsTracker $tracker;

    private MockInterface $datadogMock;

    private FakeApprovedPaymentEventMarker $marker;

    protected function setUp(): void
    {
        $this->woocommerceSetUp();

        $this->meta = ['checkout_type' => 'custom'];

        $orderMeta = Mockery::mock(OrderMeta::class);
        $orderMeta->shouldReceive('get')->andReturnUsing(fn ($order, $key) => $this->meta[$key] ?? null);
        $orderMeta->shouldReceive('getAllByInsertion')->andReturnUsing(function ($order, $key) {
            $rows = $this->rows;
            usort($rows, static fn ($a, $b) => $a[0] <=> $b[0]);

            return array_column($rows, 1);
        });
        $orderMeta->shouldReceive('addWithoutOrderSave')->andReturnUsing(function ($order, $key, $value) {
            if (!$this->storeSupportsMetaOnlyWrite) {
                return false;
            }
            $this->runOnce('beforeInsert');
            $this->rows[] = [++$this->nextId, $value];
            $this->runOnce('afterInsert');

            return true;
        });

        $this->logs = Mockery::mock(Logs::class);
        $this->logs->file = Mockery::mock('MercadoPago\Woocommerce\Libraries\Logs\Transports\File');
        $this->logs->file->shouldReceive('error')->byDefault();

        $this->order = Mockery::mock('WC_Order');
        $this->order->shouldReceive('get_id')->andReturn(1)->byDefault();
        $this->order->shouldReceive('read_meta_data')->byDefault();
        $this->order->shouldNotReceive('save');
        $this->order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-custom')->byDefault();

        $this->marker  = new FakeApprovedPaymentEventMarker();
        $orderMetadata = new OrderMetadata($orderMeta, $this->logs, Mockery::mock(RefundReconciliationLock::class));
        $this->tracker = new ApprovedPaymentsTracker($orderMetadata, $this->marker);

        $this->datadogMock = $this->mockDatadog();
    }

    protected function tearDown(): void
    {
        $this->clearDatadogMock();
        $this->woocommerceTearDown();
        parent::tearDown();
    }

    public function testFirstApprovedPaymentIsRecordedWithoutMetric(): void
    {
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));

        $this->assertSame([['id' => '111', 'type' => 'credit_card']], $this->entries());
    }

    /** @testWith [true]
     *            [false]
     */
    public function testOrdersAndPaymentsApprovalsAreCountedOnceInEitherOrder(bool $ordersFirst): void
    {
        $transaction = new \MercadoPago\Woocommerce\SuperToken\TransactionResult([
            'state' => 'confirmed', 'transaction_reference' => 'PPPAYTESTA', 'payment_type_id' => 'credit_card',
        ]);
        $this->datadogMock->shouldReceive('sendEvent')->once()->with(
            self::METRIC, 'approved', $ordersFirst ? 'credit_card_to_account_money' : 'account_money_to_credit_card', 'custom',
            ['payment_type' => $ordersFirst ? 'account_money' : 'credit_card',
                'previous_payment_type' => $ordersFirst ? 'credit_card' : 'account_money']
        );
        for ($replay = 0; $replay < 2; $replay++) {
            if ($ordersFirst) $this->tracker->recordTransactionApproval($this->order, $transaction);
            $this->tracker->record($this->order, $this->payment('111', 'approved', 'account_money'));
            if (!$ordersFirst) $this->tracker->recordTransactionApproval($this->order, $transaction);
        }
        $this->assertSame($ordersFirst ? ['PPPAYTESTA', '111'] : ['111', 'PPPAYTESTA'], array_column($this->entries(), 'id'));
    }

    /** @testWith ["processing", "PPPAYTESTA"]
     *            ["confirmed", "111"]
     */
    public function testOrdersTrackingIgnoresUnconfirmedOrIncompatibleReferences(string $state, string $reference): void
    {
        $this->datadogMock->shouldNotReceive('sendEvent');
        $this->tracker->recordTransactionApproval($this->order, new \MercadoPago\Woocommerce\SuperToken\TransactionResult([
            'state' => $state, 'transaction_reference' => $reference,
        ]));
        $this->assertSame([], $this->entries());
    }

    public function testSecondApprovedPaymentSendsMetricWithBothPaymentTypes(): void
    {
        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));

        $this->datadogMock->shouldReceive('sendEvent')->once()->with(
            self::METRIC,
            'approved',
            'credit_card_to_bank_transfer',
            'custom',
            ['payment_type' => 'bank_transfer', 'previous_payment_type' => 'credit_card']
        );

        $this->tracker->record($this->order, $this->payment('222', 'approved', 'bank_transfer'));

        $this->assertSame(['111', '222'], array_column($this->entries(), 'id'));
    }

    public function testMissingCheckoutTypeSendsTheOrderGatewayAsPaymentMethod(): void
    {
        unset($this->meta['checkout_type']);
        $this->order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-pix');
        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));

        $this->datadogMock->shouldReceive('sendEvent')->once()->with(
            self::METRIC,
            'approved',
            'credit_card_to_bank_transfer',
            'woo-mercado-pago-pix',
            ['payment_type' => 'bank_transfer', 'previous_payment_type' => 'credit_card']
        );

        $this->tracker->record($this->order, $this->payment('222', 'approved', 'bank_transfer'));
    }

    public function testMissingCheckoutTypeAndGatewaySendsNullPaymentMethod(): void
    {
        unset($this->meta['checkout_type']);
        $this->order->shouldReceive('get_payment_method')->andReturn('');
        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));

        $this->datadogMock->shouldReceive('sendEvent')->once()->with(
            self::METRIC,
            'approved',
            'credit_card_to_pix',
            null,
            ['payment_type' => 'pix', 'previous_payment_type' => 'credit_card']
        );

        $this->tracker->record($this->order, $this->payment('222', 'approved', 'pix'));
    }

    public function testRepeatedNotificationOfTheSamePaymentIsNotCountedTwice(): void
    {
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));
        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));

        $this->assertCount(1, $this->entries());
    }

    public function testNotApprovedPaymentsAreIgnored(): void
    {
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, $this->payment('111', 'pending', 'pix'));
        $this->tracker->record($this->order, $this->payment('222', 'rejected', 'credit_card'));

        $this->assertSame([], $this->entries());
    }

    public function testMerchantOrderCountsEachNewApprovedPaymentAndSkipsOtherStatuses(): void
    {
        $this->datadogMock->shouldReceive('sendEvent')->once()->with(
            self::METRIC,
            'approved',
            'credit_card_to_pix',
            'custom',
            ['payment_type' => 'pix', 'previous_payment_type' => 'credit_card']
        );

        $this->tracker->record($this->order, [
            'payments' => [
                ['id' => 111, 'status' => 'approved', 'payment_type_id' => 'credit_card'],
                ['id' => 222, 'status' => 'approved', 'payment_type_id' => 'pix'],
                ['id' => 333, 'status' => 'rejected', 'payment_type_id' => 'debit_card'],
            ],
        ]);

        $this->assertSame(['111', '222'], array_column($this->entries(), 'id'));
    }

    public function testCoreNotificationReadsPaymentsDetails(): void
    {
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, [
            'payments_details' => [
                ['id' => '111', 'status' => 'approved', 'payment_type_id' => 'account_money'],
                ['id' => '222', 'status' => 'pending', 'payment_type_id' => 'pix'],
            ],
        ]);

        $this->assertSame([['id' => '111', 'type' => 'account_money']], $this->entries());
    }

    /** @testWith [false]
     *            [true]
     */
    public function testMetricFailureDoesNotEscapeAndKeepsTheRecordedPayment(bool $orders): void
    {
        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));

        $this->datadogMock->shouldReceive('sendEvent')->once()->andThrow(new \RuntimeException('datadog unavailable'));

        if ($orders) {
            $transaction = new \MercadoPago\Woocommerce\SuperToken\TransactionResult([
                'state' => 'confirmed', 'transaction_reference' => 'PPPAYTESTA', 'payment_type_id' => 'credit_card',
            ]);
            $this->tracker->recordTransactionApproval($this->order, $transaction);
            $this->tracker->recordTransactionApproval($this->order, $transaction);
        } else {
            $this->tracker->record($this->order, $this->payment('222', 'approved', 'pix'));
        }

        $this->assertSame(['111', $orders ? 'PPPAYTESTA' : '222'], array_column($this->entries(), 'id'));
    }

    public function testCorruptedRowsAreIgnoredWithoutMetric(): void
    {
        $this->rows[] = [++$this->nextId, 'not-a-payment'];
        $this->rows[] = [++$this->nextId, ['id' => 111]];
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, $this->payment('222', 'approved', 'pix'));

        $this->assertSame([['id' => '222', 'type' => 'pix']], $this->entries());
    }

    public function testInvalidPayloadsAndIdsAreIgnoredAndMissingTypeReadsUnknown(): void
    {
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, null);
        $this->tracker->record($this->order, [
            'payments' => [
                ['id' => 'abc', 'status' => 'approved', 'payment_type_id' => 'credit_card'],
                ['id' => 333, 'status' => 'approved'],
                ['id' => '333', 'status' => 'approved', 'payment_type_id' => 'pix'],
            ],
        ]);

        $this->assertSame([['id' => '333', 'type' => 'unknown']], $this->entries());
    }

    public function testOrdersApprovalWithoutAPaymentTypeIsListedAsUnknown(): void
    {
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->recordTransactionApproval($this->order, new \MercadoPago\Woocommerce\SuperToken\TransactionResult([
            'state' => 'confirmed', 'transaction_reference' => 'PPPAYTESTA', 'payment_type_id' => '',
        ]));

        $this->assertSame([['id' => 'PPPAYTESTA', 'type' => 'unknown']], $this->entries());
    }

    public function testApprovedPaymentsWithoutAnIdAreIgnored(): void
    {
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, ['payments' => [
            ['status' => 'approved', 'payment_type_id' => 'credit_card'],
            ['id' => ['111'], 'status' => 'approved', 'payment_type_id' => 'credit_card'],
        ]]);

        $this->assertSame([], $this->entries());
    }

    public function testSmartPixTrackingFailureDoesNotEscape(): void
    {
        $this->order->shouldReceive('get_id')->andThrow(new \RuntimeException('Synthetic order failure'));
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->recordSmartPixApproval($this->order);

        $this->assertSame([], $this->entries());
    }

    public function testConfirmedSmartPixThenAConventionalPaymentIsSmartPixToItsType(): void
    {
        unset($this->meta['checkout_type']);
        $this->order->shouldReceive('get_payment_method')->andReturn('woo-mercado-pago-pix');

        $this->datadogMock->shouldReceive('sendEvent')->once()->with(
            self::METRIC,
            'approved',
            'smart_pix_to_bank_transfer',
            'woo-mercado-pago-pix',
            ['payment_type' => 'bank_transfer', 'previous_payment_type' => 'smart_pix']
        );

        $this->tracker->recordSmartPixApproval($this->order);
        $this->tracker->record($this->order, $this->payment('555', 'approved', 'bank_transfer'));

        $this->assertSame(['smart_pix', '555'], array_column($this->entries(), 'id'));
    }

    public function testConventionalPaymentWhileSmartPixIsPendingIsCountedWhenSmartPixConfirms(): void
    {
        // Review scenario (Tiago/Saleh): the conventional Pix approves first, Smart Pix confirms later.
        $this->datadogMock->shouldReceive('sendEvent')->once()->with(
            self::METRIC,
            'approved',
            'bank_transfer_to_smart_pix',
            'custom',
            ['payment_type' => 'smart_pix', 'previous_payment_type' => 'bank_transfer']
        );

        $this->tracker->record($this->order, $this->payment('555', 'approved', 'bank_transfer'));
        $this->tracker->recordSmartPixApproval($this->order);

        $this->assertSame(['555', 'smart_pix'], array_column($this->entries(), 'id'));
    }

    public function testConventionalPaymentWithoutAConfirmedSmartPixApprovalIsNotCounted(): void
    {
        // Review scenario (Kate): the merchant marks the order as paid while Smart Pix is still pending.
        // Only the confirmation flow lists smart_pix, so one confirmed approval sends nothing.
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, $this->payment('555', 'approved', 'bank_transfer'));

        $this->assertSame(['555'], array_column($this->entries(), 'id'));
    }

    public function testRepeatedSmartPixConfirmationIsNotCountedTwice(): void
    {
        $this->datadogMock->shouldReceive('sendEvent')->once();

        $this->tracker->record($this->order, $this->payment('555', 'approved', 'bank_transfer'));
        $this->tracker->recordSmartPixApproval($this->order);
        $this->tracker->recordSmartPixApproval($this->order);

        $this->assertSame(['555', 'smart_pix'], array_column($this->entries(), 'id'));
    }

    public function testWriteThatOverlapsAnotherFirstPaymentKeepsBothAndSendsOneEvent(): void
    {
        // Review scenario (Fernando/Kate): empty list; B records its payment while A is writing. With the old
        // single list, A's stale write replaced B's entry (one entry, no event). Rows are only added, so the
        // later writer reads both rows and the later payment is the extra one.
        $this->beforeInsert = function () {
            $this->tracker->record($this->order, $this->payment('222', 'approved', 'account_money'));
        };

        $this->datadogMock->shouldReceive('sendEvent')->once()->with(
            self::METRIC,
            'approved',
            'account_money_to_credit_card',
            'custom',
            ['payment_type' => 'credit_card', 'previous_payment_type' => 'account_money']
        );

        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));

        $this->assertSame(['222', '111'], array_column($this->entries(), 'id'));
    }

    public function testBothWritersReadingBothRowsStillSendOneEvent(): void
    {
        // B inserts after A's insert and before A's read: both writers read both rows and both see the extra
        // payment; the once-only marker lets only one of them count it.
        $this->afterInsert = function () {
            $this->tracker->record($this->order, $this->payment('222', 'approved', 'pix'));
        };

        $this->datadogMock->shouldReceive('sendEvent')->once()->with(
            self::METRIC,
            'approved',
            'credit_card_to_pix',
            'custom',
            ['payment_type' => 'pix', 'previous_payment_type' => 'credit_card']
        );

        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));

        $this->assertSame(['111', '222'], array_column($this->entries(), 'id'));
    }

    public function testTheSamePaymentDeliveredTwiceAtOnceIsListedOnceAndNotCounted(): void
    {
        $this->beforeInsert = function () {
            $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));
        };
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));

        $this->assertCount(2, $this->rows, 'both overlapping writers inserted a row');
        $this->assertSame([['id' => '111', 'type' => 'credit_card']], $this->entries());
    }

    public function testThreePaymentsOverlappingSendOneEventPerExtraPayment(): void
    {
        $this->beforeInsert = function () {
            $this->afterInsert = function () {
                $this->tracker->record($this->order, $this->payment('333', 'approved', 'ticket'));
            };
            $this->tracker->record($this->order, $this->payment('222', 'approved', 'pix'));
        };

        $sent = [];
        $this->datadogMock->shouldReceive('sendEvent')->andReturnUsing(function ($name, $value, $message) use (&$sent) {
            $sent[] = $message;
        });

        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));

        $this->assertSame(['222', '333', '111'], array_column($this->entries(), 'id'));
        sort($sent);
        $this->assertSame(['pix_to_credit_card', 'pix_to_ticket'], $sent);
    }

    public function testEventIsNotSentWhenTheOnceOnlyMarkerCannotBeClaimed(): void
    {
        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));
        $this->marker->available = false;
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, $this->payment('222', 'approved', 'pix'));

        $this->assertSame(['111', '222'], array_column($this->entries(), 'id'));
    }

    public function testAStoreThatCannotWriteTheRowAloneRecordsNothing(): void
    {
        // HPOS before WooCommerce 8.8: OrderMeta refuses rather than running a full order save.
        $this->storeSupportsMetaOnlyWrite = false;
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));
        $this->tracker->record($this->order, $this->payment('222', 'approved', 'pix'));

        $this->assertSame([], $this->entries());
    }

    public function testAWriteFailureIsLoggedAndNeitherThrowsNorCounts(): void
    {
        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));
        $this->beforeInsert = static function () {
            throw new \RuntimeException('database gone');
        };
        $this->logs->file->shouldReceive('error')->once()
            ->with(Mockery::pattern('/Failed to persist approved payment 222 for order 1/'), OrderMetadata::class);
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, $this->payment('222', 'approved', 'pix'));

        $this->assertSame(['111'], array_column($this->entries(), 'id'));
    }

    public function testNothingIsRecordedWithoutAnOrderId(): void
    {
        $this->order->shouldReceive('get_id')->andReturn(0);
        $this->datadogMock->shouldNotReceive('sendEvent');

        $this->tracker->record($this->order, $this->payment('111', 'approved', 'credit_card'));

        $this->assertSame([], $this->rows);
    }

    private function runOnce(string $hook): void
    {
        $callback = $this->{$hook};
        if ($callback !== null) {
            $this->{$hook} = null;
            $callback();
        }
    }

    /** @return array<string, string> */
    private function payment(string $id, string $status, string $type): array
    {
        return ['id' => $id, 'status' => $status, 'payment_type_id' => $type];
    }

    /** @return array<int, array{id: string, type: string}> first row of each payment id, in insertion order */
    private function entries(): array
    {
        $rows = $this->rows;
        usort($rows, static fn ($a, $b) => $a[0] <=> $b[0]);
        $entries = [];
        foreach (array_column($rows, 1) as $value) {
            if (is_array($value) && isset($value['id'], $value['type']) && !isset($entries[$value['id']])) {
                $entries[$value['id']] = ['id' => $value['id'], 'type' => $value['type']];
            }
        }

        return array_values($entries);
    }

    private function mockDatadog(): MockInterface
    {
        $mock = Mockery::mock(Datadog::class);

        $reflection = new \ReflectionProperty(Singleton::class, 'instances');
        $reflection->setAccessible(true);
        $current = $reflection->getValue(null);
        $current[Datadog::class] = $mock;
        $reflection->setValue(null, $current);

        return $mock;
    }

    private function clearDatadogMock(): void
    {
        $reflection = new \ReflectionProperty(Singleton::class, 'instances');
        $reflection->setAccessible(true);
        $current = $reflection->getValue(null);
        unset($current[Datadog::class]);
        $reflection->setValue(null, $current);
    }
}

/** In-memory stand-in for the unique options-table row: only the first claim per order and payment wins. */
class FakeApprovedPaymentEventMarker extends ApprovedPaymentEventMarker
{
    public bool $available = true;

    /** @var array<string, true> */
    private array $claimed = [];

    public function __construct()
    {
        parent::__construct(new \stdClass());
    }

    public function claim(int $orderId, string $paymentId): bool
    {
        $key = $orderId . ':' . $paymentId;
        if (!$this->available || isset($this->claimed[$key])) {
            return false;
        }
        $this->claimed[$key] = true;

        return true;
    }
}
