<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor;
use MercadoPago\Woocommerce\Api\Core\CoreRequestContext;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Order\CancellationObservationStore;
use MercadoPago\Woocommerce\Order\FreshOrderReader;
use MercadoPago\Woocommerce\Order\OrderCancellationTelemetry;
use MercadoPago\Woocommerce\Order\PaymentReconciliation;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\SuperToken\TransactionStateApplicator;
use MercadoPago\Woocommerce\Tests\Order\Support\FastPaymentsPostPaymentFixture;
use Mockery;
use WC_Order;
use WP_Mock;

class OrdersPostPaymentProcessorTest extends FastPaymentsPostPaymentFixture
{
    use \MercadoPago\Woocommerce\Tests\Mocks\DirectAccessTestTrait;

    private ?OrderCancellationTelemetry $cancellationTelemetry = null;
    private ?array $observedOrderReads = null;

    protected function order(int $id = 75): WC_Order
    {
        if ($this->observedOrderReads !== null) {
            $this->observedOrderReads[] = $id;
        }
        return parent::order($id);
    }

    /**
     * @testWith ["accredited", false, "paid_recovered", "full_payment_applied", true]
     *           ["in_process", false, "preserved", "orders_reconciliation_unresolved", false]
     *           ["in_process", false, "preserved", "orders_reconciliation_unresolved", false, true]
     *           ["accredited", true, "preserved", "order_already_paid", false]
     *           ["partially_refunded", false, "preserved", "approved_payment_found", true]
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testOrdersCancellationEvaluationUsesPersistedPaymentFacts(
        string $detail,
        bool $alreadyPaid,
        string $expectedValue,
        string $expectedReason,
        bool $shouldComplete,
        bool $hasRejectedLegacyPayment = false
    ): void {
        if (!defined('MP_PLATFORM_NAME')) {
            define('MP_PLATFORM_NAME', 'woocommerce');
        }
        WP_Mock::userFunction('site_url')->andReturn('https://store.example.test');
        WP_Mock::userFunction('wp_json_encode')->andReturnUsing('json_encode');
        WP_Mock::userFunction('wc_get_is_paid_statuses')->andReturn(['processing', 'completed']);
        $this->plugin->sellerConfig->shouldReceive('getConfiguredSiteId')->andReturn('MLB');

        $observations = Mockery::mock(CancellationObservationStore::class);
        $observations->shouldReceive('claimRecovery')->with(75)
            ->times($expectedValue === 'paid_recovered' ? 1 : 0)->andReturn(true);
        $reader = Mockery::mock(FreshOrderReader::class);
        $reader->shouldReceive('readCopy')->andReturnUsing(fn () => $this->order());
        $this->cancellationTelemetry = new OrderCancellationTelemetry(
            $this->plugin->storeConfig,
            $this->plugin->sellerConfig,
            $this->plugin->orderMetadata,
            $observations,
            $reader
        );
        $events = [];
        WP_Mock::userFunction('wp_remote_post')
            ->with(Mockery::pattern('#/mp_order_cancellation_evaluation$#'), Mockery::type('array'))
            ->once()->andReturnUsing(static function (string $url, array $request) use (&$events): array {
                $events[] = json_decode($request['body'], true);
                return [];
            });

        $this->bind();
        $this->body = array_replace($this->body, TransactionFixtures::response(
            $detail === 'in_process' ? 'processing' : 'processed',
            $detail
        ));
        if ($detail === 'partially_refunded') {
            $this->body['payments'][0]['refunds'] = [[
                'amount' => '5.00', 'status' => 'processed',
                'references' => ['refund_order_id' => 'REFPARTIAL'],
            ]];
            $refund = Mockery::mock(\WC_Order_Refund::class);
            $refund->shouldReceive('get_meta')->with(TransactionStateApplicator::REFUND_OPERATION)
                ->andReturn('provider_' . hash('sha256', 'PPORDTESTA|REFPARTIAL'));
            $refund->shouldReceive('get_meta')->with(TransactionStateApplicator::REFUND_ORIGIN)->andReturn('notification');
            $refund->shouldReceive('get_meta')->with(TransactionStateApplicator::REFUND_BALANCE)->andReturn('');
            $refund->shouldReceive('get_parent_id')->with('edit')->andReturn(75);
            $refund->shouldReceive('get_currency')->with('edit')->andReturn('BRL');
            $refund->shouldReceive('get_amount')->andReturn('5.00');
            $this->nativeRefunds[] = $refund;
        }
        if ($alreadyPaid) {
            $this->nativeStatus = 'processing';
            $this->nativePaid = true;
        }
        if ($hasRejectedLegacyPayment) {
            $this->store->seed('_Mercado_Pago_Payment_IDs', 'PPPAYTESTA, 123');
            $this->plugin->helpers->requester->shouldReceive('get')
                ->with('/v1/payments/123', ['Authorization: Bearer synthetic-credential-1234'])
                ->once()->andReturn(new HttpResponse(200, [], '', $this->legacyPayment()));
            $this->plugin->helpers->requester->shouldNotReceive('put');
        }
        $this->allowReads();
        $reconciliation = new PaymentReconciliation(
            $this->plugin->orderMetadata,
            $this->plugin->orderStatus,
            $this->plugin->helpers->requester,
            $this->plugin->logs,
            null,
            $this->cancellationTelemetry
        );
        $reconciliation->setFastPaymentsPostPayment($this->processor);
        $this->assertFalse($reconciliation->canCancelOrder($this->order(), 'STORE75', 'woo-mercado-pago-custom'));
        $this->assertSame($shouldComplete ? 1 : 0, $this->completions);
        $this->assertSame($shouldComplete || $alreadyPaid ? 'processing' : 'pending', $this->nativeStatus);
        $this->assertSame($expectedValue, $events[0]['value']);
        $this->assertSame($expectedReason, $events[0]['message']);
        $this->assertSame($this->nativeStatus, $events[0]['details']['wc_status_after']);
    }

    protected function completeNativePayment(WC_Order $order): void
    {
        if ($this->cancellationTelemetry !== null) {
            $order->shouldReceive('get_changes')->andReturn(['status' => 'processing']);
            $this->cancellationTelemetry->beforeOrderSave($order);
        }
        parent::completeNativePayment($order);
        if ($this->cancellationTelemetry !== null) {
            $this->cancellationTelemetry->afterOrderSave($order);
        }
    }

    /** @dataProvider directAccessFiles */
    public function testNewDomainFilesStopOnDirectAccess(string $file): void
    {
        $this->assertDirectAccessIsBlocked($file);
    }

    public static function directAccessFiles(): array
    {
        return array_map(static function ($file) { return ['src/' . $file . '.php']; }, [
            'SmartPix/Adapters/Persistence/SmartPixEffectOwnership', 'SuperToken/TransactionAmount',
            'Notification/CoreNotification', 'Order/TransactionEffectOwnership', 'SuperToken/OrdersPostPaymentProcessor', 'SuperToken/OrdersRefundProcessor',
            'SuperToken/OrdersTransactionReader', 'SuperToken/RefundResult', 'SuperToken/TransactionPostPaymentContext',
            'SuperToken/TransactionRefundContext', 'SuperToken/TransactionStateApplicator', 'SuperToken/TransactionUpdate',
            'SuperToken/Adapters/OrdersTransactionUpdateAdapter', 'SuperToken/Adapters/OrdersRefundResultAdapter',
        ]);
    }

    public function testNotificationReadsCoreThenOrdersAndApprovesExactlyOnceOnReplay(): void
    {
        $this->bind();
        $this->allowReads();
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame(1, $this->completions);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertCount(4, $this->requests);
        $this->assertCount(2, $this->notes);
        $this->assertSame('PPPAYTESTA', $this->order()->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        $this->assertSame('confirmed', $this->attempts->all($this->order())['PPORDTESTA']['state']);
    }

    public function testMismatchedFetchedNotificationIsRejectedBeforeOrderLookupOrEffects(): void
    {
        $this->notification['notification_id'] = 'PPORDOTHER';
        $this->allowReads();
        $this->observedOrderReads = [];
        $before = $this->store->rows;

        $result = $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID));

        $this->assertSame(['status' => 500, 'message' => 'Notification processing failed.'], $result);
        $this->assertSame([['GET', '/plugins-platforms/v1/notification/order/PPORDTESTA']],
            array_map(static function (array $request): array { return array_slice($request, 0, 2); }, $this->requests));
        $this->assertSame([], $this->observedOrderReads);
        $this->lock->shouldNotHaveReceived('acquire');
        $this->assertSame($before, $this->store->rows);
        $this->assertSame([], $this->database->queries);
        $this->assertSame([], $this->database->rows);
        $this->assertSame(0, $this->completions);
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertFalse($this->nativePaid);
        $this->assertSame([], $this->nativeRefunds);
        $this->assertSame([], $this->notes);
        $this->assertSame([], $this->scheduled);
    }

    public function testOwnershipStartSqlFailurePreventsTheNativeEffect(): void
    {
        $this->bind();
        $this->allowReads();
        $failed = false;
        $this->database->beforeQuery = static function (string $sql, array $args, $database) use (&$failed): void {
            if (strpos($sql, 'UPDATE ') === 0 && (json_decode($args[0], true)['state'] ?? null) === 'executing') {
                $failed = true;
                $database->failWrites = true;
            }
        };

        $result = $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID));

        $this->assertTrue($failed, 'The real ownership start must attempt its SQL transition.');
        $this->assertSame(['status' => 500, 'message' => 'Notification processing failed.'], $result);
        $this->assertSame(0, $this->completions);
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertFalse($this->nativePaid);
        $this->assertSame('', $this->order()->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        $this->assertSame([], $this->notes);
        $this->assertSame([], $this->nativeRefunds);
        $this->assertCount(1, $this->database->rows);
        $ownership = json_decode(array_values($this->database->rows)[0], true);
        $this->assertSame('reserved', $ownership['state']);
        $this->assertSame('complete_payment', $ownership['effect']);
        $this->assertSame(['GET', 'GET'], array_column($this->requests, 0));
        $this->assertCount(1, $this->scheduled);
        $this->assertSame([75, 'PPORDTESTA', 1], $this->scheduled[0][2]);
    }

    public function testOwnershipCompletionSqlFailureIsUncertainAndReplayDoesNotRepeatThePersistedEffect(): void
    {
        $this->bind();
        $this->allowReads();
        $failed = false;
        $this->database->beforeQuery = static function (string $sql, array $args, $database) use (&$failed): void {
            $database->failWrites = false;
            if (!$failed && strpos($sql, 'UPDATE ') === 0 && (json_decode($args[0], true)['state'] ?? null) === 'completed') {
                $failed = true;
                $database->failWrites = true;
            }
        };
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);

        $this->assertSame(['status' => 500, 'message' => 'Notification processing failed.'],
            $this->processor->notification('PPORDTESTA', $request));

        $this->assertTrue($failed, 'The real ownership completion must attempt its SQL transition.');
        $this->assertSame(1, $this->completions);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertTrue($this->nativePaid);
        $this->assertSame('PPPAYTESTA', $this->order()->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        $this->assertCount(1, $this->database->rows);
        $ownership = json_decode(array_values($this->database->rows)[0], true);
        $this->assertSame('uncertain', $ownership['state']);
        $this->assertSame('complete_payment', $ownership['effect']);
        $before = $this->database->rows;
        $queries = $this->database->queries;
        $this->database->beforeQuery = null;
        $this->database->failWrites = false;

        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);

        $this->assertSame(1, $this->completions);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertSame('PPPAYTESTA', $this->order()->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        $this->assertSame($before, $this->database->rows);
        $this->assertSame($queries, $this->database->queries);
        $this->assertSame(['GET', 'GET', 'GET', 'GET'], array_column($this->requests, 0));
        $this->assertCount(1, $this->scheduled);
        $this->assertSame([75, 'PPORDTESTA', 1], $this->scheduled[0][2]);
    }

    public function testAuthenticatedOrdersApprovalAndLatePaymentsApprovalRemainObservableWithoutRepeatingEffects(): void
    {
        $tracker = \Mockery::mock(\MercadoPago\Woocommerce\Order\ApprovedPaymentsTracker::class);
        $tracker->shouldReceive('recordTransactionApproval')->twice()->withArgs(function ($order, $transaction) {
            return $order->get_id() === 75 && $transaction->state() === 'confirmed'
                && $transaction->transactionReference() === 'PPPAYTESTA';
        });
        $payment = ['id' => '123', 'status' => 'approved', 'payment_type_id' => 'credit_card'];
        $tracker->shouldReceive('record')->once()->with(\Mockery::type(\WC_Order::class), $payment);
        $property = new \ReflectionProperty($this->plugin->orderStatus, 'approvedPayments');
        $property->setAccessible(true);
        $property->setValue($this->plugin->orderStatus, $tracker);
        $this->plugin->orderStatus->setTransactionLock($this->lock);
        $this->bind();
        $this->allowReads();
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertFalse($this->plugin->orderStatus->processStatus('approved', $payment, $this->order(), 'custom'));
        $this->assertSame(1, $this->completions);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertCount(2, $this->notes);
    }

    public function testApprovalWaitsForReopeningBeforeReservingNativeCompletion(): void
    {
        $this->nativeStatus = 'cancelled';
        $this->bind();
        $this->allowReads();
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);

        $this->assertSame(500, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame('cancelled', $this->nativeStatus);
        $this->assertSame('confirmed', $this->attempts->all($this->order())['PPORDTESTA']['state']);
        $this->assertSame('', $this->order()->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        $this->assertSame([], $this->database->rows);
        $this->assertSame(0, $this->completions);
        $this->assertCount(1, $this->scheduled);

        $this->nativeStatus = 'pending';
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertSame('PPPAYTESTA', $this->order()->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        $this->assertSame(1, $this->completions);
    }

    public function testNotificationRecoversAMissingAssociationAfterALostOrRejectedCreationResponse(): void
    {
        $this->allowReads();
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status']);
        $record = $this->attempts->all($this->order())['PPORDTESTA'];
        $this->assertNull($record['idempotency_key'], 'An unknown original create key must not be fabricated.');
        $this->assertSame('PPPAYTESTA', $record['payments'][0]['reference']);
        $this->assertSame(1, $this->completions);
        $this->assertSame('PPORDTESTA', $this->order()->get_meta('_Mercado_Pago_Order_IDs'));
    }

    /** @dataProvider settledAmountProvider */
    public function testNotificationSettlesAnUnlinkedOrderWithTheAmountsTheProviderReports(
        string $native,
        string $total,
        string $orderPaid,
        string $paid,
        ?int $installments
    ): void {
        $this->nativeTotal = $native;
        $this->body['total_amount'] = $this->body['payments'][0]['amount'] = $total;
        $this->body['total_paid_amount'] = $orderPaid;
        $this->body['payments'][0]['paid_amount'] = $paid;
        $this->body['payments'][0]['payment_method']['installments'] = $installments;
        $this->allowReads();

        $result = $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID));

        $this->assertSame(200, $result['status'], json_encode($this->metrics));
        $this->assertSame(1, $this->completions);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertSame($native, $this->attempts->all($this->order())['PPORDTESTA']['amount']);
    }

    public static function settledAmountProvider(): array
    {
        $expanded = '10.9000000000000003552713678800500929355621337890625';
        return [
            'amount expanded by the store' => ['10.90', $expanded, $expanded, '10.9', 1],
            'installments rounded down' => ['79.62', '79.62', '79.62', '79.6', 5],
            'installments rounded up' => ['323.91', '323.91', '323.91', '324', 18],
            'installments with interest' => ['93.95', '93.95', '115.6', '115.57', 13],
            'taxes on Argentine balance' => ['1210.69', '1210.69', '1217.95', '1210.69', null],
        ];
    }

    /** @testWith ["platform"]
     *            ["product"]
     *            ["store"]
     *            ["currency"]
     *            ["amount"]
     *            ["metadata"]
     */
    public function testUnprovenRecoveryIsRetriedWithoutBindingOrFinancialEffects(string $field): void
    {
        if ($field === 'platform') $this->notification['platform_id'] = 'OTHER';
        if ($field === 'product') $this->body['product_id'] = 'OTHER';
        if ($field === 'store') $this->body['store']['url'] = 'https://other-store.example.test';
        if ($field === 'currency') $this->body['currency'] = 'ARS';
        if ($field === 'amount') $this->body['total_amount'] = '28';
        if ($field === 'metadata') $this->body['metadata'] = [];
        $this->allowReads();
        $result = $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID));
        $this->assertSame(['status' => 500, 'message' => 'Notification processing failed.'], $result);
        $this->assertSame([], $this->attempts->all($this->order()));
        $this->assertSame(0, $this->completions);
        $this->assertCount(1, $this->scheduled);
    }

    public function testAnOrdersSnapshotWithoutStatusIsRetriedInsteadOfAcknowledged(): void
    {
        $this->bind('confirmed');
        unset($this->body['status'], $this->body['payments'][0]['status']);
        $this->allowReads();

        $result = $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID));

        $this->assertSame(['status' => 500, 'message' => 'Notification processing failed.'], $result);
        $this->assertSame('confirmed', $this->attempts->all($this->order())['PPORDTESTA']['state']);
        $this->assertSame(0, $this->completions);
        $this->assertCount(1, $this->scheduled);
        // A controlled rejection, not a PHP warning about the missing key.
        $failures = array_values(array_filter($this->metrics, static function (array $event): bool {
            return $event[1] === 'notification_failed';
        }));
        $this->assertSame(\MercadoPago\Woocommerce\SuperToken\TransactionException::class, $failures[0][4]['failure_type']);
    }

    public function testBusyWorkerRequestsRedeliveryBeforeTheFinancialReadOrEffects(): void
    {
        $this->busy = true;
        $this->allowReads();
        $this->assertSame(500, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status']);
        $this->assertCount(1, $this->requests);
        $this->assertSame(0, $this->completions);
        $this->assertCount(1, $this->scheduled);
    }

    public function testAnOldDeclineCannotDowngradeAnAlreadyConfirmedAssociationOrNativeOrder(): void
    {
        $this->bind('confirmed');
        $this->nativeStatus = 'processing';
        $this->nativePaid = true;
        $this->body = TransactionFixtures::response('failed', 'rejected_by_issuer');
        $this->allowReads();
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status']);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertSame('confirmed', $this->attempts->all($this->order())['PPORDTESTA']['state']);
        $this->assertSame([], $this->notes);
    }
    public function testSynchronizationUsesDirectOrderWhenNotificationHasNotBeenCreatedYet(): void
    {
        $this->bind();
        $this->http->shouldReceive('request')->with('GET', '/plugins-platforms/v1/notification/order/PPORDTESTA', \Mockery::type('array'), null)
            ->once()->andReturn(new \MercadoPago\Woocommerce\Api\Http\HttpResponse(404, [], '', []));
        $this->http->shouldReceive('request')->with('GET', '/plugins-platforms/v1/orders/PPORDTESTA', \Mockery::type('array'))
            ->once()->andReturn(new \MercadoPago\Woocommerce\Api\Http\HttpResponse(200, [], '', $this->body));
        $this->assertTrue($this->processor->synchronize($this->order()));
        $this->assertSame(1, $this->completions);
    }

    /** @testWith ["failed", "rejected_by_issuer", "failed"]
     *            ["canceled", "canceled", "cancelled"]
     *            ["expired", "expired", "cancelled"]
     *            ["in_review", "pending_review", "on-hold"]
     *            ["processing", "in_process", "pending"]
     */
    public function testNonapprovedObservationsDoNotCompleteTheOrder(string $status, string $detail, string $native): void
    {
        $this->bind();
        $this->body = array_replace($this->body, TransactionFixtures::response($status, $detail));
        $this->allowReads();
        $this->assertTrue($this->processor->synchronize($this->order()));
        $this->assertSame($native, $this->nativeStatus);
        $this->assertSame(0, $this->completions);
        $this->assertSame(in_array($native, ['failed', 'cancelled'], true), $this->processor->canCancel($this->order()));
    }

    public function testAdministrativePaymentViewUsesDomainDataWithoutPaymentsHttp(): void
    {
        $this->bind();
        $this->allowReads();
        $rows = $this->processor->paymentData($this->order());
        $this->assertSame([['id' => 'PPPAYTESTA', 'payment_type_id' => 'credit_card', 'status' => 'approved', 'status_detail' => 'accredited']], $rows);
        $this->assertSame($rows, $this->processor->paymentData($this->order()));
        $this->assertCount(1, $this->requests, 'Display cache should not repeat the GET.');
    }

    public function testRefundSelectionIgnoresAClosedOrdersAttemptAndSelectsTheAuthenticatedLegacyPayment(): void
    {
        $this->bind();
        $this->store->seed('_Mercado_Pago_Payment_IDs', '123,PPPAYTESTA');
        $this->body = array_replace($this->body, TransactionFixtures::response('failed', 'rejected_by_issuer'));
        $this->allowReads();
        $response = new HttpResponse(200, [], '', $this->legacyPayment('approved'));
        $this->plugin->helpers->requester->shouldReceive('get')->once()
            ->with('/v1/payments/123', Mockery::type('array'))->andReturn($response);
        $target = $this->processor->refundTarget($this->order());
        $this->assertSame('payments', $target['origin']);
        $this->assertSame(['123'], $target['references']);
        $this->assertSame([123], array_column($target['payments'], 'id'));
    }

    public function testRefundSelectionDoesNotSendOpaqueReferencesToPayments(): void
    {
        $this->bind('confirmed');
        $this->allowReads();
        $this->assertSame('orders', $this->processor->refundTarget($this->order())['origin']);
        $this->assertCount(1, $this->requests);
    }

    public function testRefundSelectionUsesTheAmountAndRateOfEachHistoricalAttempt(): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = '80.00';
        $this->store->seed('_currency_ratio', '0.25');
        $old = array_replace($this->bind('declined'), ['currency_ratio' => 0.5, 'native_currency' => 'USD']);
        $this->attempts->save($this->order(), $old);
        $current = array_replace($old, [
            'attempt_id' => 'PPORDNEXT', 'order_reference' => 'PPORDNEXT', 'state' => 'confirmed',
            'amount' => '32.00', 'currency_ratio' => 0.4,
            'payments' => [['reference' => 'PPPAYNEXT', 'amount' => '32.00', 'currency' => 'BRL']],
        ]);
        $this->attempts->save($this->order(), $current);

        $oldBody = array_replace($this->body, TransactionFixtures::response('failed', 'rejected_by_issuer'));
        $approved = $this->body;
        $approved['id'] = 'PPORDNEXT';
        $approved['total_amount'] = $approved['total_paid_amount'] = '32.00';
        $approved['payments'][0]['id'] = 'PPPAYNEXT';
        $approved['payments'][0]['amount'] = $approved['payments'][0]['paid_amount'] = '32.00';
        foreach (['PPORDTESTA' => $oldBody, 'PPORDNEXT' => $approved] as $reference => $body) {
            $this->http->shouldReceive('request')->once()
                ->with('GET', '/plugins-platforms/v1/orders/' . $reference, \Mockery::type('array'))
                ->andReturn(new \MercadoPago\Woocommerce\Api\Http\HttpResponse(200, [], '', $body));
        }

        $this->assertSame('PPORDNEXT', $this->processor->refundTarget($this->order())['order_reference']);
    }

    public function testCoreCustomGatewayEntryDelegatesOnlyOnceWithoutLegacyParsing(): void
    {
        $this->bind();
        $this->allowReads();
        $notification = new class(\Mockery::mock(\MercadoPago\Woocommerce\Gateways\CustomGateway::class), $this->plugin->logs,
            $this->plugin->orderStatus, $this->plugin->sellerConfig, $this->plugin->storeConfig,
            \Mockery::mock(\MercadoPago\Woocommerce\Api\Core\NotificationsClient::class), null, $this->processor)
            extends \MercadoPago\Woocommerce\Notification\CoreNotification {
                public array $response = [];
                protected function getInput(?int $maxBytes = null): string { return '{"notification_id":"PPORDTESTA"}'; }
                public function setResponse(int $status, string $message): void { $this->response = [$status, $message]; }
            };
        $notification->handleReceivedNotification(['source_news' => 'webhooks']);
        $this->assertSame([200, 'Notification processed.'], $notification->response);
        $this->assertCount(2, $this->requests);
        $this->assertSame(1, $this->completions);
    }
    /** @testWith [false, false]
     *            [true, false]
     *            [false, true]
     */
    public function testRecoveryRetainsTheExistingCurrencyConversionRule(bool $alreadyLinked, bool $hasStoredRate): void
    {
        $this->nativeCurrency = 'USD';
        if ($hasStoredRate) {
            $this->store->seed('_currency_ratio', '5');
        }
        if ($alreadyLinked) {
            $record = \MercadoPago\Woocommerce\Tests\Order\Support\TransactionMetadataStore::linked('PPORDTESTA');
            $record['external_reference'] = 'STORE75';
            $record['amount'] = $record['payments'][0]['amount'] = '135.00';
            $this->attempts->save($this->order(), $record);
        }
        $gateways = \Mockery::mock(\WC_Payment_Gateways::class);
        $gateways->shouldReceive('payment_gateways')->andReturn(['woo-mercado-pago-custom' => \Mockery::mock(\MercadoPago\Woocommerce\Gateways\CustomGateway::class)]);
        $this->plugin->woocommerce->shouldReceive('payment_gateways')->andReturn($gateways);
        $this->plugin->helpers->currency->shouldReceive('getCurrencyCode')->andReturn('BRL');
        $this->plugin->helpers->currency->shouldReceive('getRatio')->times($hasStoredRate ? 0 : 1)->andReturn($hasStoredRate ? 5.2 : 5.0);
        $this->body['total_amount'] = $this->body['payments'][0]['amount'] = '135';
        $this->body['total_paid_amount'] = $this->body['payments'][0]['paid_amount'] = '135';
        $this->allowReads();
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status'], json_encode($this->metrics));
        $this->assertSame('5', $this->order()->get_meta('_currency_ratio'));
        $this->assertSame('135.00', $this->attempts->all($this->order())['PPORDTESTA']['amount']);
    }

    /** @testWith [true]
     *            [false]
     */
    public function testRecoveryReadsTheAttemptAmountSavedWithItsReferenceAfterTheOrderIsEdited(bool $savedContext): void
    {
        // A declined R$ 27 attempt left only a recovery reference; the merchant then edited the order to R$ 32.
        $this->store->seed(\MercadoPago\Woocommerce\Order\TransactionReferences::RECOVERY_ORDER_IDS_META_KEY, 'PPORDTESTA');
        if ($savedContext) {
            $this->store->seed('_mp_fast_payments_recovery_contexts', [
                'order_reference' => 'PPORDTESTA', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
            ]);
        }
        $this->nativeTotal = '32.00';
        $this->body = array_replace($this->body, TransactionFixtures::response('failed', 'rejected_by_issuer'));
        $this->allowReads();

        $this->processor->synchronizeWithStatus($this->order());

        $attempts = $this->attempts->all($this->order());
        if ($savedContext) {
            $this->assertSame('declined', $attempts['PPORDTESTA']['state']);
            $this->assertSame('27.00', $attempts['PPORDTESTA']['amount']);
            // The hint and its context are consumed, so a later refund is no longer blocked by them.
            $this->assertSame([], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryOrderIds($this->order()));
            $this->assertSame([], $this->order()->get_meta('_mp_fast_payments_recovery_contexts', false));
        } else {
            // An older hint without context keeps the current rule: the edited total cannot prove the read.
            $this->assertSame([], $attempts);
            $this->assertSame(['PPORDTESTA'], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryOrderIds($this->order()));
        }
        $this->assertSame(0, $this->completions);
    }

    /** @testWith [true, false]
     *            [false, false]
     *            [false, true]
     */
    public function testRecoveryDiscoversTheSavedContextEvenBeforeCron(bool $runCron, bool $approved): void
    {
        // Cron accepted the read, so checkout saved only the context; the merchant then edited R$ 27 to R$ 32.
        $this->store->seed('_mp_fast_payments_recovery_contexts', [
            'order_reference' => 'PPORDTESTA', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
        ]);
        $this->nativeTotal = '32.00';
        if (!$approved) {
            $this->body = array_replace($this->body, TransactionFixtures::response('failed', 'rejected_by_issuer'));
        }
        $this->allowReads();

        if ($runCron) {
            $this->processor->reconcile(75, 'PPORDTESTA', 1);
        } else {
            $this->assertTrue($this->processor->handles($this->order()));
            $this->assertSame($approved ? OrdersPostPaymentProcessor::SYNC_PENDING : OrdersPostPaymentProcessor::SYNC_COMPLETED,
                $this->processor->synchronizeWithStatus($this->order()));
        }

        $attempts = $this->attempts->all($this->order());
        $this->assertSame($approved ? 'confirmed' : 'declined', $attempts['PPORDTESTA']['state']);
        $this->assertSame('27.00', $attempts['PPORDTESTA']['amount']);
        $this->assertSame([], $this->order()->get_meta('_mp_fast_payments_recovery_contexts', false));
        $this->assertSame(0, $this->completions);
        if ($approved) {
            $this->assertSame('pending', $this->nativeStatus);
            $this->assertSame('', $this->order()->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        }
    }

    /** @testWith [true, true]
     *            [true, false]
     *            [false, true]
     */
    public function testRefundSelectionSeesAnApprovedChargeWithItsSavedContext(bool $savedContext, bool $runCron): void
    {
        // Charge B (R$ 32) is linked and paid; charge A (R$ 27, approved) waits for the scheduled read.
        $this->nativeTotal = '32.00';
        $this->nativeStatus = 'processing';
        $this->nativePaid = true;
        $this->attempts->save($this->order(), array_replace(\MercadoPago\Woocommerce\Tests\Order\Support\TransactionMetadataStore::linked('PPORDNEXT'), [
            'external_reference' => 'STORE75', 'state' => 'confirmed', 'order_reference' => 'PPORDNEXT', 'amount' => '32.00',
            'payments' => [['reference' => 'PPPAYNEXT', 'amount' => '32.00', 'currency' => 'BRL']],
        ]));
        if ($savedContext) {
            $this->store->seed('_mp_fast_payments_recovery_contexts', [
                'order_reference' => 'PPORDTESTA', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
            ]);
        }
        $chargeB = $this->body;
        $chargeB['id'] = 'PPORDNEXT';
        $chargeB['total_amount'] = $chargeB['total_paid_amount'] = '32.00';
        $chargeB['payments'][0]['id'] = 'PPPAYNEXT';
        $chargeB['payments'][0]['amount'] = $chargeB['payments'][0]['paid_amount'] = '32.00';
        $this->http->shouldReceive('request')->andReturnUsing(function ($method, $path) use ($chargeB) {
            $this->assertSame('GET', $method);
            $body = $path === '/plugins-platforms/v1/orders/PPORDNEXT' ? $chargeB
                : (strpos($path, '/notification/') !== false ? $this->notification : $this->body);
            return new \MercadoPago\Woocommerce\Api\Http\HttpResponse(200, [], '', $body);
        });

        if ($runCron) {
            $this->processor->reconcile(75, 'PPORDTESTA', 1);
        }

        if ($savedContext) {
            $attempts = $this->attempts->all($this->order());
            $this->assertSame($runCron ? 'confirmed' : null, $attempts['PPORDTESTA']['state'] ?? null);
            $this->expectException(\MercadoPago\Woocommerce\SuperToken\TransactionException::class);
            $this->expectExceptionMessage('Fast Payments transaction could not be completed.');
            try {
                $this->processor->refundTarget($this->order());
            } catch (\MercadoPago\Woocommerce\SuperToken\TransactionException $ambiguous) {
                $this->assertSame('ambiguous_transaction', $ambiguous->category());
                $this->assertSame($attempts, $this->attempts->all($this->order()));
                throw $ambiguous;
            }
        }
        // Without the context, the edited total hides charge A and the selector offers only B.
        $this->assertArrayNotHasKey('PPORDTESTA', $this->attempts->all($this->order()));
        $this->assertSame('PPORDNEXT', $this->processor->refundTarget($this->order())['order_reference']);
    }

    public function testRefundSelectionRequiresLinkingItsOnlyApprovedCharge(): void
    {
        $this->store->seed('_mp_fast_payments_recovery_contexts', [
            'order_reference' => 'PPORDTESTA', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
        ]);
        $this->allowReads();

        $this->expectException(\MercadoPago\Woocommerce\SuperToken\TransactionException::class);
        try {
            $this->processor->refundTarget($this->order());
        } catch (\MercadoPago\Woocommerce\SuperToken\TransactionException $failure) {
            $this->assertSame('unresolved_transaction', $failure->category());
            $this->assertCount(1, $this->requests);
            $this->assertSame([], $this->attempts->all($this->order()));
            $this->assertSame(0, $this->completions);
            throw $failure;
        }
    }

    public function testManualSyncRecoversThePersistedCheckoutReferenceWithoutASecondPost(): void
    {
        $this->store->seed(\MercadoPago\Woocommerce\Order\TransactionReferences::RECOVERY_ORDER_IDS_META_KEY, 'PPORDTESTA');
        $this->allowReads();

        $this->assertTrue($this->processor->handles($this->order()));
        $this->assertSame(OrdersPostPaymentProcessor::SYNC_COMPLETED, $this->processor->synchronizeWithStatus($this->order()));
        $this->assertSame('confirmed', $this->attempts->all($this->order())['PPORDTESTA']['state']);
        $this->assertSame([], \MercadoPago\Woocommerce\Order\TransactionReferences::recoveryOrderIds($this->order()));
        $this->assertSame(1, $this->completions);
        $this->assertCount(2, $this->requests);
    }

    /** Order Pay saves the method chosen for the new payment before the gateway runs. */
    private function acceptChargeThenChoosePix(): void
    {
        $this->store->seed(TransactionReferences::RECOVERY_CONTEXTS_META_KEY, [
            'order_reference' => 'PPORDTESTA', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
        ]);
        $this->store->seed(TransactionReferences::UNSETTLED_CHARGES_META_KEY, [
            'order_reference' => 'PPORDTESTA', 'payment_method_title' => 'Synthetic card',
        ]);
        $this->nativeMethod = 'woo-mercado-pago-pix';
        $this->nativeMethodTitle = 'Synthetic Pix';
    }

    public function testAnOrderWithoutAnUnsettledChargeTakesANewPaymentWithoutReads(): void
    {
        $this->bind();
        $this->http->shouldNotReceive('request');
        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_SETTLED, $this->processor->settleAcceptedCharges($this->order()));
    }

    public function testAnApprovedChargePaysTheOrderInsteadOfTheNewPayment(): void
    {
        $this->acceptChargeThenChoosePix();
        $this->allowReads();

        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_PAID, $this->processor->settleAcceptedCharges($this->order()));
        $this->assertSame(1, $this->completions);
        $this->assertSame([], TransactionReferences::unsettledCharges($this->order()));
        // The order belongs to the charge that paid it, not to the method chosen for the retry.
        $this->assertSame([CustomGateway::ID, 'Synthetic card'], [$this->nativeMethod, $this->nativeMethodTitle]);
    }

    public function testADeclinedChargeReleasesTheOrderForTheChosenMethod(): void
    {
        $this->acceptChargeThenChoosePix();
        $this->body = array_replace($this->body, TransactionFixtures::response('failed', 'rejected_by_issuer'));
        $this->allowReads();

        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_SETTLED, $this->processor->settleAcceptedCharges($this->order()));
        $this->assertSame([], TransactionReferences::unsettledCharges($this->order()));
        $this->assertSame(['woo-mercado-pago-pix', 'Synthetic Pix'], [$this->nativeMethod, $this->nativeMethodTitle]);
        $this->assertSame(0, $this->completions);

        $reads = count($this->requests);
        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_SETTLED, $this->processor->settleAcceptedCharges($this->order()));
        $this->assertCount($reads, $this->requests);
    }

    /** @testWith ["processing"]
     *            ["edited_total"]
     *            ["busy"]
     */
    public function testAChargeWithoutAFinalResultHoldsEveryNewPayment(string $case): void
    {
        $this->acceptChargeThenChoosePix();
        if ($case === 'processing') {
            $this->body = array_replace($this->body, TransactionFixtures::response('processing', 'processing'));
        } elseif ($case === 'edited_total') {
            // The charge is approved, but the merchant edited the order: it cannot be applied nor charged again.
            $this->nativeTotal = '32.00';
        }
        $this->busy = $case === 'busy';
        $this->allowReads();

        // A read that links the charge must not release the order on the following retry.
        foreach ([1, 2] as $retry) {
            $this->nativeMethod = 'woo-mercado-pago-pix';
            $this->assertSame(OrdersPostPaymentProcessor::CHARGES_UNSETTLED, $this->processor->settleAcceptedCharges($this->order()));
        }
        $this->assertSame(['PPORDTESTA' => 'Synthetic card'], TransactionReferences::unsettledCharges($this->order()));
        $this->assertSame(CustomGateway::ID, $this->nativeMethod);
        $this->assertSame(0, $this->completions);
        $this->assertNotSame([], $this->scheduled);
    }

    /** The mark is written separately, so a failed write can leave only the recovery reference. */
    private function dropTheMark(): void
    {
        $this->store->rows = array_filter($this->store->rows, static function (array $row): bool {
            return $row['key'] !== TransactionReferences::UNSETTLED_CHARGES_META_KEY;
        });
        $gateway = Mockery::mock(CustomGateway::class);
        $gateway->shouldReceive('get_title')->andReturn('Synthetic card');
        $gateways = Mockery::mock();
        $gateways->shouldReceive('payment_gateways')->andReturn([CustomGateway::ID => $gateway]);
        $this->plugin->woocommerce->shouldReceive('payment_gateways')->andReturn($gateways);
    }

    /** @testWith [false, false]
     *            [true, false]
     *            [false, true]
     */
    public function testARecoveryReferenceHoldsTheOrderWithoutItsMark(bool $readByCronFirst, bool $markNeverSaved): void
    {
        $this->acceptChargeThenChoosePix();
        $this->dropTheMark();
        $this->store->discardKeys = $markNeverSaved ? [TransactionReferences::UNSETTLED_CHARGES_META_KEY] : [];
        $this->body = array_replace($this->body, TransactionFixtures::response('processing', 'processing'));
        $this->allowReads();
        if ($readByCronFirst) {
            // Cron links the charge and consumes its reference before the buyer tries again.
            $this->nativeMethod = CustomGateway::ID;
            $this->nativeMethodTitle = 'Synthetic card';
            $this->processor->reconcile(75, 'PPORDTESTA', 1);
        }

        foreach ([1, 2] as $retry) {
            $this->nativeMethod = 'woo-mercado-pago-pix';
            $this->nativeMethodTitle = 'Synthetic Pix';
            $this->assertSame(OrdersPostPaymentProcessor::CHARGES_UNSETTLED, $this->processor->settleAcceptedCharges($this->order()));
            $this->assertSame([CustomGateway::ID, 'Synthetic card'], [$this->nativeMethod, $this->nativeMethodTitle]);
        }

        $this->nativeMethod = 'woo-mercado-pago-pix';
        $this->body = array_replace($this->body, TransactionFixtures::response('failed', 'rejected_by_issuer'));
        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_SETTLED, $this->processor->settleAcceptedCharges($this->order()));
        $this->assertSame('woo-mercado-pago-pix', $this->nativeMethod);
        $this->assertSame([], TransactionReferences::unsettledCharges($this->order()));
        $this->assertSame([], TransactionReferences::recoveryOrderIds($this->order()));
    }

    /** @testWith [true]
     *            [false]
     */
    public function testAChargeAcceptedDuringTheReadHoldsTheOrderAfterTheFirstOneIsDeclined(bool $marked): void
    {
        $this->acceptChargeThenChoosePix();
        $this->body = array_replace($this->body, TransactionFixtures::response('failed', 'rejected_by_issuer'));
        $this->http->shouldReceive('request')->twice()->andReturnUsing(function ($method, $path) use ($marked): HttpResponse {
            $this->assertSame('GET', $method);
            if (strpos($path, '/notification/') !== false) {
                return new HttpResponse(200, [], '', $this->notification);
            }
            // Another checkout of the same order records its accepted charge meanwhile.
            $this->store->rows[900] = ['id' => 900, 'key' => TransactionReferences::RECOVERY_CONTEXTS_META_KEY, 'value' => [
                'order_reference' => 'PPORDNEXT', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
            ]];
            if ($marked) {
                $this->store->rows[901] = ['id' => 901, 'key' => TransactionReferences::UNSETTLED_CHARGES_META_KEY,
                    'value' => ['order_reference' => 'PPORDNEXT', 'payment_method_title' => 'Synthetic card']];
            }
            return new HttpResponse(200, [], '', $this->body);
        });

        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_UNSETTLED, $this->processor->settleAcceptedCharges($this->order()));
        $this->assertSame($marked ? ['PPORDNEXT'] : [], array_keys(TransactionReferences::unsettledCharges($this->order())));
        $this->assertSame(['PPORDNEXT'], TransactionReferences::recoveryOrderIds($this->order()));
        // The refusal of the first charge cannot fail an order that waits for the second one.
        $this->assertSame('pending', $this->nativeStatus);
    }

    /** @testWith ["canceled"]
     *            ["expired"]
     */
    public function testAChargeThatCancelsTheOrderDoesNotReleaseANewPayment(string $status): void
    {
        $this->acceptChargeThenChoosePix();
        $this->body = array_replace($this->body, TransactionFixtures::response($status, $status));
        $this->allowReads();

        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_CLOSED_ORDER, $this->processor->settleAcceptedCharges($this->order()));
        $this->assertSame('cancelled', $this->nativeStatus);
        $this->assertSame([], TransactionReferences::unsettledCharges($this->order()));
    }

    /** @testWith ["failed", "rejected_by_issuer"]
     *            ["expired", "expired"]
     */
    public function testALateRefusalDoesNotCloseAnOrderThatWaitsForAnotherAcceptedCharge(string $status, string $detail): void
    {
        $this->bind();
        $this->store->seed(TransactionReferences::RECOVERY_CONTEXTS_META_KEY, [
            'order_reference' => 'PPORDNEXT', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
        ]);
        $this->body = array_replace($this->body, TransactionFixtures::response($status, $detail));
        $this->allowReads();
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);

        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame('pending', $this->nativeStatus);
    }

    public function testAStoredRefusalReleasesTheOrderWithoutReadingItAgain(): void
    {
        $this->acceptChargeThenChoosePix();
        $this->bind('declined');
        $this->http->shouldNotReceive('request');

        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_SETTLED, $this->processor->settleAcceptedCharges($this->order()));
        $this->assertSame('woo-mercado-pago-pix', $this->nativeMethod);
        $this->assertSame([], TransactionReferences::unsettledCharges($this->order()));
    }

    public function testADeclinedChargeRemovesOnlyItsOwnRecord(): void
    {
        $this->acceptChargeThenChoosePix();
        $this->store->seed(TransactionReferences::RECOVERY_CONTEXTS_META_KEY, [
            'order_reference' => 'PPORDNEXT', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
        ]);
        $this->store->seed(TransactionReferences::UNSETTLED_CHARGES_META_KEY, [
            'order_reference' => 'PPORDNEXT', 'payment_method_title' => 'Synthetic card',
        ]);
        $declined = array_replace($this->body, TransactionFixtures::response('failed', 'rejected_by_issuer'));
        $open = array_replace($this->body, TransactionFixtures::response('processing', 'processing'), ['id' => 'PPORDNEXT']);
        $open['payments'][0]['id'] = 'PPPAYNEXT';
        $this->http->shouldReceive('request')->andReturnUsing(function ($method, $path) use ($declined, $open): HttpResponse {
            $this->assertSame('GET', $method);
            $next = strpos($path, 'PPORDNEXT') !== false;
            if (strpos($path, '/notification/') !== false) {
                return new HttpResponse(200, [], '', array_replace($this->notification, ['notification_id' => $next ? 'PPORDNEXT' : 'PPORDTESTA',
                    'payments_details' => [['id' => $next ? 'PPPAYNEXT' : 'PPPAYTESTA', 'refunds' => []]]]));
            }
            return new HttpResponse(200, [], '', $next ? $open : $declined);
        });

        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_UNSETTLED, $this->processor->settleAcceptedCharges($this->order()));
        $this->assertSame(['PPORDNEXT'], array_keys(TransactionReferences::unsettledCharges($this->order())));
        $this->assertSame(CustomGateway::ID, $this->nativeMethod);
    }

    /** @testWith ["approved", "success", 0]
     *            ["processing", "fail", 0]
     *            ["declined", "charged", 1]
     *            ["canceled", "fail", 0]
     *            ["expired", "fail", 0]
     */
    public function testEveryMercadoPagoMethodReadsTheAcceptedChargeBeforeANewOne(string $state, string $result, int $charges): void
    {
        $this->acceptChargeThenChoosePix();
        if ($state !== 'approved') {
            $this->body = array_replace($this->body, $state === 'declined'
                ? TransactionFixtures::response('failed', 'rejected_by_issuer') : TransactionFixtures::response($state, $state));
        }
        $this->allowReads();
        $this->plugin->fastPaymentsPostPayment = $this->processor;
        $this->plugin->orderMetadata = Mockery::mock($this->plugin->orderMetadata)->makePartial();
        // A retry that takes no payment leaves no trace of the chosen method on the order.
        $this->plugin->orderMetadata->shouldReceive('setIsProductionModeData', 'setUsedGatewayData', 'endSmartPixAttempt')->times($charges);
        $this->plugin->helpers->cart->shouldReceive('calculateSubtotalWithDiscount', 'calculateSubtotalWithCommission')->andReturn(0);
        $this->plugin->storeConfig->shouldReceive('getProductionMode')->andReturn('yes');
        $gateway = Mockery::mock(\MercadoPago\Woocommerce\Gateways\AbstractGateway::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $gateway->mercadopago = $this->plugin;
        $gateway->settings = [];
        $gateway->discount = $gateway->commission = 0;
        $gateway->shouldReceive('isMissingCredentials')->andReturn(false);
        $gateway->shouldReceive('setCheckoutSessionDataOnSessionHelperByOrderId');
        $gateway->shouldReceive('proccessPaymentInternal')->times($charges)->andReturn(['result' => 'charged']);
        $gateway->shouldReceive('processReturnFail')->times($result === 'fail' ? 1 : 0)
            ->with(Mockery::type(\MercadoPago\Woocommerce\SuperToken\TransactionException::class),
                $state === 'processing' ? 'cho_payment_processing_check_status' : 'cho_order_cancelled', Mockery::any(), [], true)
            ->andReturn(['result' => 'fail']);

        $response = $gateway->process_payment(75);

        $this->assertSame($result, $response['result']);
        $this->assertSame($state === 'approved' ? 'https://store.example.test/received' : null, $response['redirect'] ?? null);
    }

    public function testAnUnreadableOrderHoldsTheNewPayment(): void
    {
        $this->acceptChargeThenChoosePix();
        $order = $this->order();
        $order->shouldReceive('save')->andThrow(new \RuntimeException('Synthetic write failure'));
        $this->http->shouldNotReceive('request');

        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_UNSETTLED, $this->processor->settleAcceptedCharges($order));
    }

    public function testReconciliationUsesBoundedRetriesAndNeverIssuesAFinancialPost(): void
    {
        $this->bind();
        $this->busy = true;
        $this->http->shouldNotReceive('request');
        $this->processor->reconcile(75, 'PPORDTESTA', 1);
        $this->assertSame([75, 'PPORDTESTA', 2], $this->scheduled[0][2]);
        $this->processor->reconcile(75, 'PPORDTESTA', 10);
        $this->processor->reconcile(75, 'not-an-order', 1);
        $this->assertCount(1, $this->scheduled);
    }

    /** @testWith [1, 2, 120]
     *            [9, 10, 3600]
     *            [10, null, null]
     */
    public function testPendingReconciliationPreservesItsCounterAndBackoff(int $attempt, ?int $next, ?int $delay): void
    {
        $this->bind();
        $this->body = array_replace($this->body, TransactionFixtures::response('processing', 'processing'));
        $this->allowReads();
        $started = time();
        $this->processor->reconcile(75, 'PPORDTESTA', $attempt);
        if ($next === null) {
            $this->assertSame([], $this->scheduled);
        } else {
            $this->assertCount(1, $this->scheduled);
            $this->assertSame([75, 'PPORDTESTA', $next], $this->scheduled[0][2]);
            $this->assertGreaterThanOrEqual($started + $delay, $this->scheduled[0][0]);
            $this->assertLessThanOrEqual(time() + $delay, $this->scheduled[0][0]);
        }
        $this->assertSame(0, $this->completions);
    }

    public function testInitialPendingNotificationStartsReconciliationAndTerminalResponseStopsIt(): void
    {
        $this->bind();
        $this->body = array_replace($this->body, TransactionFixtures::response('processing', 'processing'));
        $this->allowReads();
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $started = time();
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame([75, 'PPORDTESTA', 1], $this->scheduled[0][2]);
        $this->assertGreaterThanOrEqual($started + 60, $this->scheduled[0][0]);
        $this->assertLessThanOrEqual(time() + 60, $this->scheduled[0][0]);
        $this->body = array_replace($this->body, TransactionFixtures::response());
        $this->processor->reconcile(75, 'PPORDTESTA', 1);
        $this->assertCount(1, $this->scheduled);
        $this->assertSame(1, $this->completions);
    }

    /** @testWith ["processing", true]
     *            ["processing", false]
     *            ["unknown", true]
     *            ["unknown", false]
     */
    public function testConfirmedChargeKeepsReadingAnOutstandingRefundWithBoundedAttempts(string $state, bool $knownAlias): void
    {
        $record = $this->bind('confirmed');
        $this->nativePaid = true;
        $this->nativeStatus = 'processing';
        $order = $this->order();
        $order->update_meta_data(TransactionStateApplicator::PAID_REFERENCE, 'PPPAYTESTA');
        $order->save();
        $record['operations'] = [['operation_id' => 'wc_refund_501', 'amount' => '5.00', 'currency' => 'BRL',
            'state' => $state, 'references' => $knownAlias ? ['refund_order_id' => 'REF1'] : [],
            'native_amount' => '5.00', 'native_currency' => 'BRL']];
        $this->attempts->save($this->order(), $record);
        $this->allowReads();
        \WP_Mock::userFunction('wc_create_refund')->never();
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status']);
        $this->assertSame([75, 'PPORDTESTA', 1], $this->scheduled[0][2]);
        foreach ([[1, 2], [9, 10], [10, null]] as [$current, $next]) {
            $this->scheduled = [];
            $this->processor->reconcile(75, 'PPORDTESTA', $current);
            $this->assertCount($next === null ? 0 : 1, $this->scheduled);
            if ($next !== null) $this->assertSame([75, 'PPORDTESTA', $next], $this->scheduled[0][2]);
        }
        $this->assertSame($record['operations'], $this->attempts->all($this->order())['PPORDTESTA']['operations']);
        $this->assertSame(0, $this->completions);
        $this->assertSame([], $this->nativeRefunds);
    }

    public function testInvalidIdentifierIsRejectedBeforeHttp(): void
    {
        $this->http->shouldNotReceive('request');
        $this->assertSame(400, $this->processor->notification('123', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status']);
        $this->expectException(\MercadoPago\Woocommerce\SuperToken\TransactionException::class);
        $this->processor->snapshot($this->order(), '123');
    }
    public function testMediationCanReturnToPaidWithoutAnotherPaymentCompletion(): void
    {
        $this->bind();
        $this->allowReads();
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->body = array_replace($this->body, TransactionFixtures::response('in_mediation', 'in_mediation'));
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        $this->assertSame('on-hold', $this->nativeStatus);
        $this->assertSame('PPPAYTESTA', $this->order()->get_meta(TransactionStateApplicator::MEDIATION_REFERENCE));
        $this->body = array_replace($this->body, TransactionFixtures::response());
        \WP_Mock::onFilter('woocommerce_payment_complete_order_status')
            ->with('processing', 75, \WP_Mock\Functions::type(get_class($this->order())))->reply('processing');
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        $this->assertSame('processing', $this->nativeStatus);
        $this->body = array_replace($this->body, TransactionFixtures::response('in_mediation', 'in_mediation'));
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        $this->assertSame('on-hold', $this->nativeStatus);
        $notes = $this->notes;
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame($notes, $this->notes, 'Replaying the same mediation must not repeat the native transition.');
        $this->assertSame(1, $this->completions);
    }

    /** @testWith [false]
     *            [true]
     */
    public function testMediationReleaseRetriesWhenThePaidStatusWasNotPersisted(bool $writeResult): void
    {
        $this->bind();
        $this->allowReads();
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $approved = $this->body;
        $this->body = array_replace($approved, TransactionFixtures::response('in_mediation', 'in_mediation'));
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame('on-hold', $this->nativeStatus);
        $originalReceipt = $this->order();
        $originalInstallments = $this->plugin->orderMetadata->getInstallmentsMeta($originalReceipt);
        $originalAmount = $this->plugin->orderMetadata->getTotalPaidAmountMeta($originalReceipt);

        WP_Mock::onFilter('woocommerce_payment_complete_order_status')
            ->with('processing', 75, WP_Mock\Functions::type(get_class($this->order())))->reply('processing');
        $this->body = $approved;
        $this->failedStatusWriteResult = $writeResult;
        $this->assertSame(500, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame('on-hold', $this->nativeStatus);
        $this->assertSame('PPPAYTESTA', $this->order()->get_meta(TransactionStateApplicator::MEDIATION_REFERENCE));
        $this->assertCount(1, $this->scheduled);
        $this->assertSame([75, 'PPORDTESTA', 1], $this->scheduled[0][2]);

        $this->scheduled = [];
        $this->assertSame(OrdersPostPaymentProcessor::SYNC_PENDING, $this->processor->synchronizeWithStatus($this->order()));
        $this->assertCount(1, $this->scheduled);
        $this->assertSame([75, 'PPORDTESTA', 1], $this->scheduled[0][2]);

        $this->scheduled = [];
        $this->processor->reconcile(75, 'PPORDTESTA', 1);
        $this->assertCount(1, $this->scheduled);
        $this->assertSame([75, 'PPORDTESTA', 2], $this->scheduled[0][2]);

        $this->scheduled = [];
        $this->failedStatusWriteResult = null;
        $this->processor->reconcile(75, 'PPORDTESTA', 2);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame([], $this->scheduled);
        $this->assertSame(1, $this->completions);
        $receipt = $this->order();
        $this->assertSame('PPPAYTESTA', $receipt->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        $this->assertSame($originalInstallments, $this->plugin->orderMetadata->getInstallmentsMeta($receipt));
        $this->assertSame($originalAmount, $this->plugin->orderMetadata->getTotalPaidAmountMeta($receipt));
    }

    /** @testWith ["cancelled"]
     *            ["refunded"]
     *            ["on-hold"]
     */
    public function testRepeatedApprovalPreservesTheMerchantsLocalStatus(string $status): void
    {
        $this->bind();
        $this->allowReads();
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->order()->update_status($status);
        $notes = $this->notes;
        WP_Mock::onFilter('woocommerce_payment_complete_order_status')
            ->with('processing', 75, WP_Mock\Functions::type(get_class($this->order())))->reply('processing');

        $result = $this->processor->synchronizeWithStatus($this->order());
        $this->assertSame($status, $this->nativeStatus);
        $this->assertSame(OrdersPostPaymentProcessor::SYNC_COMPLETED, $result);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame($status, $this->nativeStatus);
        $this->assertSame(1, $this->completions);
        $this->assertSame($notes, $this->notes);
    }

    public function testLateApprovalCannotOverwriteTheReceiptOfAnOrderInMediation(): void
    {
        $this->bind();
        $this->allowReads(['PPORDTESTA', 'PPORDOTHER']);
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $approved = $this->body;
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $receipt = $this->order();
        $this->assertSame(3, $this->plugin->orderMetadata->getInstallmentsMeta($receipt));
        $this->assertSame('30.00', $this->plugin->orderMetadata->getTotalPaidAmountMeta($receipt));

        $this->body = array_replace($approved, TransactionFixtures::response('in_mediation', 'in_mediation'));
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame('on-hold', $this->nativeStatus);

        $this->body = $approved;
        $this->body['id'] = $this->notification['notification_id'] = 'PPORDOTHER';
        $this->body['payments'][0]['id'] = $this->notification['payments_details'][0]['id'] = 'PPPAYOTHER';
        $this->body['total_paid_amount'] = $this->body['payments'][0]['paid_amount'] = '33.00';
        $this->body['payments'][0]['payment_method']['installments'] = 6;
        $this->assertSame(500, $this->processor->notification('PPORDOTHER', $request)['status']);

        $receipt = $this->order();
        $this->assertSame('confirmed', $this->attempts->all($receipt)['PPORDOTHER']['state']);
        $this->assertSame('on-hold', $this->nativeStatus);
        $this->assertSame('PPPAYTESTA', $receipt->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        $this->assertSame(3, $this->plugin->orderMetadata->getInstallmentsMeta($receipt));
        $this->assertSame('30.00', $this->plugin->orderMetadata->getTotalPaidAmountMeta($receipt));
        $this->assertSame(1, $this->completions);
    }

    /** @testWith ["in_mediation", false]
     *            ["in_mediation", true]
     *            ["charged_back", false]
     *            ["charged_back", true]
     */
    public function testFirstPostpaymentWithoutAppliedApprovalRemainsUnresolvedAcrossDeliverySyncAndCron(string $state, bool $bound): void
    {
        if ($bound) $this->bind();
        $this->body = array_replace($this->body, TransactionFixtures::response($state, $state));
        $this->body['total_paid_amount'] = $this->body['payments'][0]['paid_amount'] = '27';
        $this->allowReads();
        \WP_Mock::userFunction('wc_create_refund')->never();
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        for ($delivery = 0; $delivery < 2; $delivery++) {
            $this->assertSame(['status' => 500, 'message' => 'Notification processing failed.'],
                $this->processor->notification('PPORDTESTA', $request));
        }
        $record = $this->attempts->all($this->order())['PPORDTESTA'];
        $this->assertSame($state === 'in_mediation' ? 'disputed' : 'charged_back', $record['state']);
        $this->assertSame('PPPAYTESTA', $record['payments'][0]['reference']);
        $this->assertNotEmpty($this->scheduled);
        $this->assertSame([75, 'PPORDTESTA', 1], $this->scheduled[0][2]);
        $this->assertFalse($this->processor->synchronize($this->order()));
        $this->scheduled = [];
        $this->processor->reconcile(75, 'PPORDTESTA', 1);
        $this->assertCount(1, $this->scheduled);
        $this->assertSame([75, 'PPORDTESTA', 2], $this->scheduled[0][2]);
        $this->scheduled = [];
        $this->processor->reconcile(75, 'PPORDTESTA', 10);
        $this->assertSame([], $this->scheduled);
        foreach ($this->metrics as $event) {
            $this->assertSame('unresolved_transaction', $event[4]['failure_reason']);
        }
        $this->assertSame('', $this->order()->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertSame(0, $this->completions);
        $this->assertSame([], $this->notes);
        $this->assertSame([], $this->nativeRefunds);
    }

    /** @testWith ["in_mediation", "on-hold", true]
     *            ["charged_back", "refunded", true]
     *            ["in_mediation", "processing", false]
     *            ["charged_back", "processing", false]
     */
    public function testPostpaymentPreservesTheAppliedPaidReference(string $state, string $expectedStatus, bool $sameReference): void
    {
        $this->bind();
        $this->allowReads();
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $paidReference = $sameReference ? 'PPPAYTESTA' : 'PPPAYOTHER';
        if (!$sameReference) {
            $order = $this->order();
            $order->update_meta_data(TransactionStateApplicator::PAID_REFERENCE, $paidReference);
            $order->save();
        }
        $this->body = array_replace($this->body, TransactionFixtures::response($state, $state));
        for ($delivery = 0; $delivery < 2; $delivery++) {
            $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        }
        $this->assertSame($expectedStatus, $this->nativeStatus);
        $this->assertSame($paidReference, $this->order()->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        $this->assertSame(1, $this->completions);
        $this->assertSame([], $this->scheduled);
        $this->assertSame([], $this->nativeRefunds);
    }

    /** @testWith ["oversized", 413]
     *            ["late_oversized", 413]
     *            ["credentials", 500]
     *            ["missing_service", 500]
     */
    public function testCoreOrdersFailuresRemainControlledBeforeEffects(string $case, int $expected): void
    {
        $this->http->shouldNotReceive('request');
        $seller = $this->plugin->sellerConfig;
        if ($case === 'credentials') {
            $seller = \Mockery::mock(\MercadoPago\Woocommerce\Configs\Seller::class);
            $seller->shouldReceive('getCredentialsAccessToken')->andThrow(new \RuntimeException('Synthetic config failure'));
        }
        $receiver = new class(\Mockery::mock(\MercadoPago\Woocommerce\Gateways\CustomGateway::class), $this->plugin->logs,
            $this->plugin->orderStatus, $seller, $this->plugin->storeConfig,
            \Mockery::mock(\MercadoPago\Woocommerce\Api\Core\NotificationsClient::class), null,
            $case === 'missing_service' ? null : $this->processor) extends \MercadoPago\Woocommerce\Notification\CoreNotification {
                public string $raw = '{"notification_id":"PPORDTESTA"}';
                public array $response = [];
                protected function getInput(?int $maxBytes = null): string { return $maxBytes === null ? $this->raw : substr($this->raw, 0, $maxBytes); }
                public function setResponse(int $status, string $message): void { $this->response = [$status, $message]; }
            };
        if ($case === 'late_oversized') $receiver->raw = '{"padding":"' . str_repeat('x', 300000) . '","notification_id":"PPORDTESTA"}';
        if ($case === 'oversized') $receiver->raw = '{"notification_id":"PPORDTESTA","padding":"' . str_repeat('x', 300000) . '"}';
        $previous = $GLOBALS['mercadopago'] ?? null;
        $GLOBALS['mercadopago'] = $this->plugin;
        try {
            $receiver->handleReceivedNotification([]);
        } finally {
            $GLOBALS['mercadopago'] = $previous;
        }
        $this->assertSame($expected, $receiver->response[0]);
        $this->assertSame(0, $this->completions);
    }
}
