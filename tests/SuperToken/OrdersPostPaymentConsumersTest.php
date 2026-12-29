<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Gateways\BasicGateway;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Helpers\CurrentUser;
use MercadoPago\Woocommerce\Helpers\Nonce;
use MercadoPago\Woocommerce\Hooks\Order;
use MercadoPago\Woocommerce\Order\ApprovedPaymentEventMarker;
use MercadoPago\Woocommerce\Order\ApprovedPaymentsTracker;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\PaymentReconciliation;
use MercadoPago\Woocommerce\SuperToken\TransactionStateApplicator;
use MercadoPago\Woocommerce\Tests\Order\Support\FastPaymentsPostPaymentFixture;
use MercadoPago\Woocommerce\Translations\AdminTranslations;
use Mockery;
use ReflectionClass;
use ReflectionProperty;
use WP_Mock;

/** Exercises actual shared consumers with a real Orders processor; doubles stop at HTTP/CRUD. */
class OrdersPostPaymentConsumersTest extends FastPaymentsPostPaymentFixture
{
    private function reconciliation(): PaymentReconciliation
    {
        $service = new PaymentReconciliation($this->plugin->orderMetadata, $this->plugin->orderStatus,
            $this->plugin->helpers->requester, $this->plugin->logs);
        $service->setFastPaymentsPostPayment($this->processor);
        return $service;
    }

    private function hooks(): Order
    {
        // As in Hooks/OrderTest, compose only the dependencies read by the selected entrypoint.
        $hooks = (new ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        foreach (['orderMetadata' => $this->plugin->orderMetadata, 'orderStatus' => $this->plugin->orderStatus,
            'paymentReconciliation' => $this->reconciliation(), 'logs' => $this->plugin->logs] as $name => $value) {
            $property = new ReflectionProperty($hooks, $name);
            $property->setAccessible(true);
            $property->setValue($hooks, $value);
        }
        $hooks->setFastPaymentsPostPayment($this->processor);
        $this->plugin->orderStatus->setTransactionLock($this->lock);
        return $hooks;
    }

    private function runAdminSync(Order $hooks): void
    {
        $nonce = Mockery::mock(Nonce::class);
        $nonce->shouldReceive('validateNonce')->once();
        $currentUser = Mockery::mock(CurrentUser::class);
        $currentUser->shouldReceive('validateUserNeededPermissions')->once();
        $translations = Mockery::mock(AdminTranslations::class);
        $translations->statusSync = [
            'response_success' => 'Sync success', 'response_pending' => 'Sync pending',
            'response_error' => 'Sync error.', 'response_retry' => 'Try again.',
        ];
        foreach (['nonce' => $nonce, 'currentUser' => $currentUser, 'adminTranslations' => $translations] as $name => $value) {
            $property = new ReflectionProperty($hooks, $name);
            $property->setAccessible(true);
            $property->setValue($hooks, $value);
        }
        WP_Mock::userFunction('sanitize_post')->andReturnUsing(static fn ($value) => $value);
        WP_Mock::userFunction('map_deep')->andReturnUsing(static fn ($data, $fn) => array_map($fn, $data));
        WP_Mock::userFunction('sanitize_text_field')->andReturnUsing(static fn ($value) => (string) $value);
        $oldPost = $_POST;
        $_POST = ['nonce' => 'n', 'order_id' => '75'];
        try {
            $hooks->paymentStatusSync();
        } finally {
            $_POST = $oldPost;
        }
    }

    public function testAdminSyncRoutesOrdersWithoutPaymentsFallbackAndKeepsNativeEffectsIdempotent(): void
    {
        $this->bind();
        $this->allowReads();
        $this->plugin->helpers->requester->shouldNotReceive('get', 'put');
        $hooks = $this->hooks();
        WP_Mock::userFunction('wp_send_json_success')->once()->with('Sync success');
        WP_Mock::userFunction('wp_send_json_error')->never();
        $this->runAdminSync($hooks);
        $hooks->syncOrderStatus($this->order());
        $this->assertSame(1, $this->completions);
        $this->assertSame('processing', $this->nativeStatus);
        $method = new \ReflectionMethod($hooks, 'paymentsForDisplay');
        $method->setAccessible(true);
        $this->assertSame('PPPAYTESTA', $method->invoke($hooks, $this->order())[0]['id']);
    }

    /** @testWith [true, "Sync pending", 503]
     *            [false, "Sync error. Try again.", 500]
     */
    public function testBusyOrdersSyncReportsPendingOnlyWhenRetryIsScheduled(bool $scheduleSucceeds, string $message, int $code): void
    {
        $this->bind();
        $this->busy = true;
        $this->scheduleSucceeds = $scheduleSucceeds;
        $this->http->shouldNotReceive('request');
        WP_Mock::userFunction('wp_send_json_success')->never();
        WP_Mock::userFunction('wp_send_json_error')->once()->with($message, $code);

        $this->runAdminSync($this->hooks());

        $this->assertCount($scheduleSucceeds ? 1 : 0, $this->scheduled);
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertSame(0, $this->completions);
    }

    public function testBusyLegacyApprovalSyncReportsAFailureInsteadOfSuccess(): void
    {
        // A Payments-only Custom order still takes the shared postpayment lock for an approval.
        $this->store->seed('_Mercado_Pago_Payment_IDs', '123');
        $this->busy = true;
        $this->http->shouldNotReceive('request');
        $approved = $this->legacyPayment('approved');
        $response = new HttpResponse(200, [], '', $approved);
        $this->plugin->helpers->requester->shouldReceive('get')->with('/v1/payments/123', Mockery::type('array'))->andReturn($response);
        $this->plugin->helpers->requester->shouldReceive('get')->with('/v1/asgard/notification/P-123', Mockery::type('array'))->andReturn($response);
        WP_Mock::userFunction('wp_send_json_success')->never();
        WP_Mock::userFunction('wp_send_json_error')->once()->with('Sync error. Try again.', 500);

        $this->runAdminSync($this->hooks());

        $this->assertSame('pending', $this->nativeStatus);
        $this->assertSame(0, $this->completions);
    }

    public function testMixedAdminSyncProcessesPaymentsAndStillReportsThePendingOrdersRead(): void
    {
        $this->bind();
        $this->store->seed('_Mercado_Pago_Payment_IDs', 'PPPAYTESTA, 123');
        $this->http->shouldReceive('request')->once()->andReturn(new HttpResponse(503, [], '', []));
        WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('STORE');
        $legacyResponse = new HttpResponse(200, [], '', $this->legacyPayment());
        $this->plugin->helpers->requester->shouldReceive('get')->once()->with('/v1/payments/123', Mockery::type('array'))
            ->andReturn($legacyResponse);
        $this->plugin->helpers->requester->shouldReceive('get')->once()->with('/v1/asgard/notification/P-123', Mockery::type('array'))
            ->andReturn($legacyResponse);
        WP_Mock::userFunction('wp_send_json_success')->never();
        WP_Mock::userFunction('wp_send_json_error')->once()->with('Sync pending', 503);

        $this->runAdminSync($this->hooks());

        $this->assertSame('failed', $this->nativeStatus);
        $this->assertCount(1, $this->scheduled);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @testWith [200]
     *           [404]
     */
    public function testRepeatedAdminSyncRecordsAnExtraPaymentsApprovalWithoutChangingTheOrdersReceipt(int $notificationStatus): void
    {
        if (!defined('MP_PLATFORM_NAME')) {
            define('MP_PLATFORM_NAME', 'woocommerce');
        }
        WP_Mock::expectFilterAdded('woocommerce_orders_table_datastore_should_save_after_meta_change',
            WP_Mock\Functions::type('callable'), PHP_INT_MAX);
        WP_Mock::userFunction('remove_filter')->andReturn(true);
        $tracker = new ApprovedPaymentsTracker($this->plugin->orderMetadata, new ApprovedPaymentEventMarker($this->database->create()));
        $property = new ReflectionProperty($this->plugin->orderStatus, 'approvedPayments');
        $property->setAccessible(true);
        $property->setValue($this->plugin->orderStatus, $tracker);
        $this->bind();
        $this->allowReads();
        $hooks = $this->hooks();
        $this->assertTrue($this->processor->synchronize($this->order()));
        $this->assertSame(['PPPAYTESTA'], array_column($this->plugin->orderMetadata->getApprovedPayments($this->order()), 'id'));
        $this->store->seed('_Mercado_Pago_Payment_IDs', 'PPPAYTESTA, 123');
        $notes = $this->notes;

        WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('STORE');
        $payment = $this->legacyPayment('approved');
        $this->plugin->helpers->requester->shouldReceive('get')->twice()
            ->with('/v1/payments/123', Mockery::type('array'))->andReturn(new HttpResponse(200, [], '', $payment));
        $this->plugin->helpers->requester->shouldReceive('get')->twice()
            ->with('/v1/asgard/notification/P-123', Mockery::type('array'))->andReturn(new HttpResponse($notificationStatus, [], '', $payment));
        WP_Mock::userFunction('site_url')->andReturn('https://store.example.test');
        WP_Mock::userFunction('wp_json_encode')->andReturnUsing('json_encode');
        $events = [];
        WP_Mock::userFunction('wp_remote_post')->andReturnUsing(static function (string $url, array $args) use (&$events): array {
            $events[] = [$url, json_decode($args['body'], true)['value']];
            return [];
        });

        WP_Mock::userFunction('wp_send_json_success')->twice()->with('Sync success');
        WP_Mock::userFunction('wp_send_json_error')->never();
        $this->runAdminSync($hooks);
        $this->runAdminSync($hooks);

        $order = $this->order();
        $this->assertSame(['PPPAYTESTA', '123'], array_column($this->plugin->orderMetadata->getApprovedPayments($order), 'id'));
        $this->assertSame([
            ['https://api.mercadopago.com/ppcore/prod/monitor/v1/event/datadog/smb/mp_order_multiple_approved_payments', 'approved'],
        ], $events);
        $this->assertSame('PPPAYTESTA', $order->get_meta(TransactionStateApplicator::PAID_REFERENCE));
        $this->assertSame('5678', $order->get_meta('Mercado Pago - PPPAYTESTA - card_last_four_digits'));
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertSame(1, $this->completions);
        $this->assertSame($notes, $this->notes);
    }

    /** @testWith [true, false]
     *            [false, false]
     *            [true, true]
     */
    public function testLateLegacyCancellationPreservesAProcessingOrdersAttemptUntilApproval(bool $stale, bool $onlyRecoveryContext): void
    {
        $initial = $this->order();
        if ($onlyRecoveryContext) {
            $this->store->seed('_mp_fast_payments_recovery_contexts', [
                'order_reference' => 'PPORDTESTA', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
            ]);
        } else {
            $this->bind('processing');
        }
        $paymentIds = $onlyRecoveryContext ? '123' : 'PPPAYTESTA, 123';
        $order = $this->order();
        $order->update_meta_data('_Mercado_Pago_Payment_IDs', $paymentIds);
        $order->save();
        $this->plugin->orderStatus->setTransactionLock($this->lock);
        $this->allowReads();

        $applied = $this->plugin->orderStatus->processStatus('cancelled', ['id' => '123'], $stale ? $initial : $this->order(), 'woo-mercado-pago-custom');
        $this->assertFalse($applied);
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertSame($paymentIds, $this->order()->get_meta('_Mercado_Pago_Payment_IDs'));

        $this->assertTrue($this->processor->synchronize($this->order()));
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertSame(1, $this->completions);
    }

    /** @testWith ["woo-mercado-pago-custom"]
     *            ["woo-mercado-pago-basic"]
     */
    public function testLateLegacyApprovalDoesNotCompleteAnOrderAlreadyPaidThroughOrders(string $gateway): void
    {
        $stale = $this->store->order();
        $stale->shouldReceive('get_payment_method')->andReturn($gateway);
        $stale->shouldReceive('get_status')->andReturn('pending');
        $stale->shouldReceive('add_order_note')->andReturn(1);
        $stale->shouldReceive('needs_processing')->andReturn(true);
        $stale->shouldNotReceive('payment_complete');
        $stale->shouldNotReceive('update_status');
        WP_Mock::onFilter('woocommerce_payment_complete_order_status')->with('processing', 75, $stale)->reply('processing');
        $this->bind();
        $this->allowReads();
        $this->assertTrue($this->processor->synchronize($this->order()));
        $this->plugin->orderStatus->setTransactionLock($this->lock);

        $applied = $this->plugin->orderStatus->processStatus('approved', [
            'id' => '123', 'status' => 'approved', 'status_detail' => 'accredited', 'payment_type_id' => 'credit_card',
        ], $stale, $gateway === BasicGateway::ID ? BasicGateway::class : CustomGateway::class);

        $this->assertFalse($applied);
        $this->assertSame(1, $this->completions);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertSame('PPPAYTESTA', $this->order()->get_meta(TransactionStateApplicator::PAID_REFERENCE));
    }

    /** @dataProvider lateLegacyStatusProvider */
    public function testLateLegacyStatusDoesNotDowngradeAnOrderPaidThroughOrders(string $gateway, string $status, string $detail): void
    {
        // Loaded before the Orders association, resumed after Orders confirmed the payment.
        $stale = $this->store->order();
        $stale->shouldReceive('get_payment_method')->andReturn($gateway);
        $stale->shouldReceive('get_status')->andReturn('pending');
        $stale->shouldReceive('add_order_note')->andReturn(1);
        $stale->shouldNotReceive('payment_complete', 'update_status');
        $this->bind();
        $this->allowReads();
        $this->assertTrue($this->processor->synchronize($this->order()));
        $this->plugin->orderStatus->setTransactionLock($this->lock);
        $paidRows = $this->store->rows;

        $applied = $this->plugin->orderStatus->processStatus($status, [
            'id' => '123', 'status' => $status, 'status_detail' => $detail, 'payment_type_id' => 'credit_card',
        ], $stale, $gateway === BasicGateway::ID ? BasicGateway::class : CustomGateway::class);

        $this->assertFalse($applied);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertSame(1, $this->completions);
        // Payment reference and receipt data stay exactly as Orders left them.
        $this->assertSame($paidRows, $this->store->rows);
        $this->assertSame('PPPAYTESTA', $this->order()->get_meta(TransactionStateApplicator::PAID_REFERENCE));
    }

    /** @testWith ["rejected", "cc_rejected_other_reason", "failed"]
     *            ["in_mediation", "in_process", "on-hold"]
     *            ["charged_back", "settled", "refunded"]
     */
    public function testPaymentsOnlyStatusStillAppliesUnderTheLock(string $status, string $detail, string $expected): void
    {
        $this->plugin->orderStatus->setTransactionLock($this->lock);
        $notification = ['id' => '123', 'status' => $status, 'status_detail' => $detail, 'payment_type_id' => 'credit_card'];

        // The status now waits for the shared lock instead of writing a stale copy.
        $this->busy = true;
        try {
            $this->plugin->orderStatus->processStatus($status, $notification, $this->order(), CustomGateway::class);
            $this->fail('A busy lock must not apply the status.');
        } catch (\MercadoPago\Woocommerce\Exceptions\TransactionLockBusyException $busy) {
            $this->assertSame('pending', $this->nativeStatus);
        }

        $this->busy = false;
        $this->plugin->orderStatus->processStatus($status, $notification, $this->order(), CustomGateway::class);

        $this->assertSame($expected, $this->nativeStatus);
        $this->assertSame(0, $this->completions);
    }

    public static function lateLegacyStatusProvider(): array
    {
        $cases = [];
        foreach ([CustomGateway::ID, BasicGateway::ID] as $gateway) {
            foreach ([['rejected', 'cc_rejected_other_reason'], ['in_process', 'pending_contingency'], ['pending', 'pending_waiting_payment'],
                ['in_mediation', 'in_process'], ['charged_back', 'settled']] as [$status, $detail]) {
                $cases["$gateway $status"] = [$gateway, $status, $detail];
            }
        }
        return $cases;
    }

    /** @testWith ["failed", "rejected_by_issuer", true]
     *            ["processing", "in_process", false]
     *            ["processed", "accredited", false]
     */
    public function testAutomaticCancellationUsesAuthoritativeOrdersState(string $status, string $detail, bool $expected): void
    {
        $this->bind();
        $this->body = array_replace($this->body, TransactionFixtures::response($status, $detail));
        $this->allowReads();
        $this->plugin->helpers->requester->shouldNotReceive('get', 'put');
        $this->assertSame($expected, $this->reconciliation()->canCancelOrder($this->order(), 'STORE75', 'woo-mercado-pago-custom'));
    }

    /** @testWith [false]
     *            [true]
     */
    public function testMixedSyncUsesOnlyRealNumericPaymentsData(bool $missingNotification): void
    {
        $this->bind();
        $this->store->seed('_Mercado_Pago_Payment_IDs', 'PPPAYTESTA, 123');
        $this->body = array_replace($this->body, TransactionFixtures::response('failed', 'rejected_by_issuer'));
        $this->allowReads();
        WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('STORE');
        $payment = $this->legacyPayment();
        $this->plugin->helpers->requester->shouldReceive('get')->andReturnUsing(function ($path) use ($payment, $missingNotification) {
            $this->assertContains($path, ['/v1/payments/123', '/v1/asgard/notification/P-123']);
            return new HttpResponse($missingNotification && strpos($path, '/notification/') !== false ? 404 : 200, [], '', $payment);
        });
        $errors = [];
        $file = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class)->shouldIgnoreMissing();
        $file->shouldReceive('error')->andReturnUsing(static function ($message) use (&$errors): void { $errors[] = $message; });
        $this->plugin->logs->file = $file;
        $this->hooks()->syncOrderStatus($this->order());
        $this->assertSame('failed', $this->nativeStatus, json_encode($errors));
        $this->assertSame(0, $this->completions);
    }

    public function testLegacyStatusCannotChangeAnOrderAlreadyPaidByAnOrdersResource(): void
    {
        $this->bind();
        $this->allowReads();
        $this->hooks()->syncOrderStatus($this->order());
        $this->assertFalse($this->plugin->orderStatus->processStatus('rejected', [], $this->order(), 'woo-mercado-pago-custom'));
        $this->assertSame('processing', $this->nativeStatus);
    }
    /** @runInSeparateProcess
     * @preserveGlobalState disabled
     * @testWith ["verified", 0]
     *           ["both approved", 400]
     *           ["different owner", 400]
     *           ["read unavailable", 503]
     */
    public function testMixedRefundRequiresAnExclusiveVerifiedProvider(string $scenario, int $errorCode): void
    {
        $this->bind();
        $this->store->seed('_Mercado_Pago_Payment_IDs', 'PPPAYTESTA, 123');
        $this->plugin->fastPaymentsPostPayment = $this->processor;
        $orders = $scenario === 'both approved'
            ? TransactionFixtures::response('processed', 'accredited')
            : TransactionFixtures::response('failed', 'rejected_by_issuer');
        $this->body = array_replace($this->body, $orders);
        $this->allowReads();
        $payment = $this->legacyPayment('approved');
        if ($scenario === 'different owner') {
            $this->database->rows['_mp_payment_owner_123'] = '76';
        }
        $response = new HttpResponse($scenario === 'read unavailable' ? 503 : 200, [], '', $payment);
        $this->plugin->helpers->requester->shouldReceive('get')->once()
            ->with('/v1/payments/123', Mockery::type('array'))->andReturn($response);
        $order = $this->order();
        $order->shouldReceive('get_total_refunded')->andReturn(5.0);
        if ($errorCode !== 0) {
            $this->plugin->helpers->requester->shouldNotReceive('post');
            $this->expectException(\MercadoPago\Woocommerce\Exceptions\RefundException::class);
            $this->expectExceptionCode($errorCode);
        } else {
            $this->plugin->helpers->requester->shouldReceive('post')->once()
                ->with('/ppcore/prod/transaction/v1/payments/123/refund', Mockery::type('array'), Mockery::type('array'))
                ->andReturn(new HttpResponse(200, [], '', []));
        }
        $handler = new \MercadoPago\Woocommerce\Refund\RefundHandler($this->plugin->helpers->requester, $order, $this->plugin);
        $metrics = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Metrics\Datadog::class);
        $metrics->shouldReceive('sendEvent')->andReturnNull();
        $property = new ReflectionProperty($handler, 'datadog');
        $property->setAccessible(true);
        $property->setValue($handler, $metrics);
        $this->assertSame('approved', $handler->processRefund(5)['status']);
    }
    /** @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testUnresolvedResourceFailsRefundBeforeAnyLegacyPost(): void
    {
        $this->bind();
        $this->plugin->fastPaymentsPostPayment = $this->processor;
        $this->body = array_replace($this->body, TransactionFixtures::response('processing', 'in_process'));
        $this->allowReads();
        $this->plugin->helpers->requester->shouldNotReceive('post');
        $handler = new \MercadoPago\Woocommerce\Refund\RefundHandler($this->plugin->helpers->requester, $this->order(), $this->plugin);
        $metrics = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Metrics\Datadog::class);
        $metrics->shouldReceive('sendEvent')->andReturnNull();
        $property = new ReflectionProperty($handler, 'datadog');
        $property->setAccessible(true);
        $property->setValue($handler, $metrics);
        $this->expectException(\MercadoPago\Woocommerce\Exceptions\RefundException::class);
        $this->expectExceptionCode(400);
        $handler->processRefund(5);
    }
}
