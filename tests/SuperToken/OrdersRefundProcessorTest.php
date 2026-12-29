<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\Api\Core\CoreRequestContext;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Api\Http\TransportException;
use MercadoPago\Woocommerce\Exceptions\RefundException;
use MercadoPago\Woocommerce\SuperToken\TransactionStateApplicator;
use MercadoPago\Woocommerce\Tests\Order\Support\FastPaymentsPostPaymentFixture;
use MercadoPago\Woocommerce\Tests\Order\Support\TransactionMetadataStore;
use Mockery;
use WC_Order_Refund;
use WP_Mock;

class OrdersRefundProcessorTest extends FastPaymentsPostPaymentFixture
{
    private const REJECTED_POST_PROCESSING = [
        'code' => 'CPP_OA_0000011',
        'original_message' => '422 unprocessable_entity: {"errors":[{"code":"unprocessable_entity","message":"Post processing rejected the operation."}]}',
    ];

    private array $posts = [];
    private array $operationsAtPost = [];
    private array $remoteRefunds = [];
    private string $receiptState = 'processed';
    private bool $loseResponse = false;
    private bool $confirm = true;

    private function nativeRefund(int $id, string $amount = '5.00', bool $settled = true): WC_Order_Refund
    {
        WP_Mock::onFilter('woocommerce_order_is_partially_refunded')->with(false, 75, $id)->reply(false);
        WP_Mock::onFilter('woocommerce_order_fully_refunded_status')->with('refunded', 75, $id)->reply('refunded');
        $metadata = [];
        $refund = Mockery::mock(WC_Order_Refund::class);
        $refund->shouldReceive('get_id')->andReturn($id);
        $refund->shouldReceive('get_parent_id')->andReturn(75);
        $refund->shouldReceive('get_currency')->andReturnUsing(function () { return $this->nativeCurrency; });
        $refund->shouldReceive('get_total')->andReturn('-' . $amount);
        $refund->shouldReceive('get_amount')->andReturn($amount);
        $refund->shouldReceive('get_items')->with(['line_item', 'fee', 'shipping'])->andReturn([]);
        $refund->shouldReceive('get_refunded_payment')->andReturn($settled);
        $refund->shouldReceive('save')->andReturn($id);
        $refund->shouldReceive('update_meta_data')->andReturnUsing(static function ($key, $value) use (&$metadata): void { $metadata[$key] = $value; });
        $refund->shouldReceive('get_meta')->andReturnUsing(static function ($key) use (&$metadata) { return $metadata[$key] ?? ''; });
        $this->nativeRefunds[] = $refund;
        return $refund;
    }

    private function target(): array
    {
        return ['origin' => 'orders', 'product' => 'fast_payments', 'order_reference' => 'PPORDTESTA', 'payment_reference' => 'PPPAYTESTA'];
    }

    private function wire(string $providerAmount = '5.00', string $providerTotal = '27.00', int $firstPostStatus = 200, array $firstPostData = []): void
    {
        $record = array_replace(TransactionMetadataStore::linked('PPORDTESTA'),
            ['external_reference' => 'STORE75', 'state' => 'confirmed', 'amount' => $providerTotal]);
        $record['payments'][0]['amount'] = $providerTotal;
        $this->attempts->save($this->order(), $record);
        $this->body['total_amount'] = $this->body['payments'][0]['amount'] = $providerTotal;
        $this->nativePaid = true;
        $this->nativeStatus = 'processing';
        $order = $this->order();
        $order->update_meta_data(TransactionStateApplicator::PAID_REFERENCE, 'PPPAYTESTA');
        $order->save();
        $this->http->shouldReceive('request')->andReturnUsing(function ($method, $path, $headers, $payload = null) use ($providerAmount, $firstPostStatus, $firstPostData) {
            $this->requests[] = [$method, $path, $headers, $payload];
            if ($method === 'GET') {
                if (strpos($path, '/notification/') !== false) return new HttpResponse(200, [], '', $this->notification);
                $body = $this->body;
                $body['payments'][0]['refunds'] = $this->remoteRefunds;
                return new HttpResponse(200, [], '', $body);
            }
            $this->assertSame('POST', $method);
            $this->assertSame('/plugins-platforms/v1/orders/PPORDTESTA/refund', $path);
            $decoded = json_decode($payload, true);
            $this->assertTrue(is_int($decoded['payments'][0]['amount']) || is_float($decoded['payments'][0]['amount']));
            $this->assertEquals(['payments' => [['id' => 'PPPAYTESTA', 'amount' => (float) $providerAmount]]], $decoded);
            $this->posts[] = $headers['x-idempotency-key'];
            $this->operationsAtPost[] = array_column($this->attempts->all($this->order())['PPORDTESTA']['operations'], null, 'operation_id');
            if (count($this->posts) === 1 && $firstPostStatus !== 200) {
                return new HttpResponse($firstPostStatus, [], '', $firstPostData);
            }
            $reference = 'REF' . count($this->posts);
            if ($this->receiptState === 'processed' && $this->confirm) {
                $this->remoteRefunds[] = ['transaction_id' => 'PPPAYTESTA', 'amount' => $providerAmount, 'status' => 'processed',
                    'references' => ['refund_order_id' => $reference, 'refund_payment_id' => (string) (100 + count($this->posts))]];
            }
            if ($this->loseResponse) throw new TransportException('timeout', 'Synthetic timeout');
            return new HttpResponse(200, [], '', ['pp_order_id' => 'PPORDTESTA', 'total_amount' => $providerAmount,
                'payments' => [['pp_payment_id' => 'PPPAYTESTA', 'amount' => $providerAmount, 'status' => $this->receiptState,
                    'reference' => ['refund_order_id' => $reference, 'refund_payment_id' => '']]]]);
        });
    }

    private function allowNativeImports(array $expectedAmounts): void
    {
        WP_Mock::userFunction('__')->andReturn('Payment refunded.');
        WP_Mock::userFunction('is_wp_error')->andReturn(false);
        WP_Mock::userFunction('remove_action')->andReturn(true);
        WP_Mock::expectActionAdded('woocommerce_create_refund', Mockery::type(\Closure::class), 0, 2);
        $index = 0;
        WP_Mock::userFunction('wc_create_refund')->times(count($expectedAmounts))->andReturnUsing(function ($args) use ($expectedAmounts, &$index) {
            $amount = number_format($args['amount'], 2, '.', '');
            $this->assertSame($expectedAmounts[$index], $amount);
            $this->assertFalse($args['refund_payment']);
            $this->assertFalse($args['restock_items']);
            $refund = $this->nativeRefund(600 + ++$index, $amount, false);
            foreach (\MercadoPago\Woocommerce\Tests\Order\Support\TransactionHookRegistry::$actions['woocommerce_create_refund'][0] as $callback) {
                $callback($refund, $args);
            }
            return $refund;
        });
    }

    private function dispatchUnconfirmedRefund(int $id, string $nativeAmount): void
    {
        $this->processor->refundContext()->capture($this->nativeRefund($id, $nativeAmount, false), ['refund_payment' => true]);
        try {
            $this->processor->refund($this->order(), (float) $nativeAmount, $this->target());
            $this->fail('Unconfirmed refund was reported as successful.');
        } catch (RefundException $failure) {
            $this->assertSame('unknown_error', $failure->getMessage());
        }
        // Native CRUD boundary after WooCommerce removes the failed provisional refund.
        $this->nativeRefunds = array_values(array_filter($this->nativeRefunds, static function ($refund) use ($id) { return $refund->get_id() !== $id; }));
    }

    /** @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPanelRefundAndReplayUseOnePostAndNotificationDoesNotCreateAnotherNativeRefund(): void
    {
        $this->wire();
        $native = $this->nativeRefund(501);
        $this->processor->refundContext()->capture($native, ['refund_payment' => true]);
        $this->plugin->fastPaymentsPostPayment = $this->processor;
        $handler = new \MercadoPago\Woocommerce\Refund\RefundHandler($this->plugin->helpers->requester, $this->order(), $this->plugin);
        $metrics = \Mockery::mock(\MercadoPago\Woocommerce\Libraries\Metrics\Datadog::class);
        $metrics->shouldReceive('sendEvent')->with('woo_refund_success', 'refund_success', 'origin_woocommerce', 'super_token')->once();
        $metrics->shouldReceive('sendEvent')->with('woo_refund_latency', \Mockery::type('int'), null, 'super_token')->once();
        $property = new \ReflectionProperty($handler, 'datadog');
        $property->setAccessible(true);
        $property->setValue($handler, $metrics);
        $this->assertSame('approved', $handler->processRefund(5)['status']);
        $this->assertSame('approved', $this->processor->refund($this->order(), 5, $this->target())['status']);
        $this->notification['payments_details'][0]['refunds']['REF1'] = $this->remoteRefunds[0] + ['notifying' => true];
        WP_Mock::userFunction('wc_create_refund')->never();
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status'], json_encode($this->metrics));
        $this->assertCount(1, $this->posts);
        $operations = $this->attempts->all($this->order())['PPORDTESTA']['operations'];
        $this->assertCount(1, $operations);
        $this->assertSame('wc_refund_501', $operations[0]['operation_id']);
        $this->assertSame('confirmed', $operations[0]['state']);
        $this->assertSame(['refund_order_id' => 'REF1', 'refund_payment_id' => '101'], $operations[0]['references']);
    }

    public function testEqualPartialRefundsHaveDifferentNativeIdentitiesAndKeys(): void
    {
        $this->wire();
        foreach ([501, 502] as $id) {
            $this->processor->refundContext()->capture($this->nativeRefund($id), ['refund_payment' => true]);
            $this->assertSame('approved', $this->processor->refund($this->order(), 5, $this->target())['status']);
        }
        $this->assertCount(2, array_unique($this->posts));
        $operations = $this->attempts->all($this->order())['PPORDTESTA']['operations'];
        $this->assertSame(['wc_refund_501', 'wc_refund_502'], array_column($operations, 'operation_id'));
        $this->assertSame(['5.00', '5.00'], array_column($operations, 'amount'));
    }

    /** @testWith ["processing"]
     *            ["failed"]
     *            ["unrecognized"]
     *            ["processed"]
     */
    public function testUnconfirmedRefundDoesNotReportSuccessAndNeverRepostsTheSameOperation(string $state): void
    {
        $this->wire();
        $this->receiptState = $state;
        $this->confirm = false;
        $this->processor->refundContext()->capture($this->nativeRefund(501), ['refund_payment' => true]);
        for ($i = 0; $i < 2; $i++) {
            try {
                $this->processor->refund($this->order(), 5, $this->target());
                $this->fail('Unconfirmed refund reported as approved.');
            } catch (RefundException $failure) {
                $this->assertSame('unknown_error', $failure->getMessage());
            }
        }
        $this->assertCount(1, $this->posts);
        $operation = $this->attempts->all($this->order())['PPORDTESTA']['operations'][0];
        $this->assertSame($state === 'failed' ? 'failed' : 'unknown', $operation['state']);
        $this->assertNotEmpty($this->scheduled);
    }

    public function testMissingNativeIdentityOrPermissionDoesNotCallTheApi(): void
    {
        $this->bind('confirmed');
        $this->http->shouldNotReceive('request');
        $this->expectException(RefundException::class);
        $this->processor->refund($this->order(), 5, $this->target());
    }

    public function testPermissionIsCheckedBeforeNativeContextAndHttp(): void
    {
        WP_Mock::userFunction('current_user_can')->with('manage_woocommerce')->andReturn(false);
        $this->http->shouldNotReceive('request');
        $this->expectException(RefundException::class);
        $this->processor->refund($this->order(), 5, $this->target());
    }
    public function testExternalRefundCreatesOneMarkedNativeRefundAndReplayDoesNotRepeatIt(): void
    {
        $this->wire();
        $this->remoteRefunds = [['amount' => '5', 'status' => 'processed', 'references' => ['refund_order_id' => 'REFEXTERNAL']]];
        $this->body['status_detail'] = 'partially_refunded';
        $this->body['payments'][0]['status_detail'] = 'partially_refunded';
        $calls = 0;
        $observed = [];
        WP_Mock::userFunction('__')->andReturn('Payment refunded.');
        WP_Mock::userFunction('is_wp_error')->andReturn(false);
        WP_Mock::userFunction('remove_action')->andReturn(true);
        WP_Mock::expectActionAdded('woocommerce_create_refund', \Mockery::type(\Closure::class), 0, 2);
        WP_Mock::userFunction('wc_create_refund')->once()->andReturnUsing(function ($args) use (&$calls, &$observed) {
            $calls++;
            $this->assertFalse($args['refund_payment']);
            $this->assertFalse($args['restock_items']);
            $native = $this->nativeRefund(601);
            foreach (\MercadoPago\Woocommerce\Tests\Order\Support\TransactionHookRegistry::$actions['woocommerce_create_refund'][0] as $callback) {
                $callback($native, $args);
            }
            $observed = [$native->get_meta(TransactionStateApplicator::REFUND_ORIGIN), $native->get_meta(TransactionStateApplicator::REFUND_OPERATION)];
            return $native;
        });
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $result = $this->processor->notification('PPORDTESTA', $request);
        $this->assertSame('notification', $observed[0] ?? null, json_encode($this->metrics));
        $this->assertStringStartsWith('provider_', $observed[1]);
        $this->assertSame(200, $result['status'], json_encode($this->metrics));
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertSame(1, $calls);
        $this->assertSame([], $this->posts);
        $this->assertSame([], \MercadoPago\Woocommerce\Tests\Order\Support\TransactionHookRegistry::$actions['woocommerce_create_refund'][0]);
    }

    public function testARefundForAnotherPaidResourceCannotChangeTheNativeOrder(): void
    {
        $this->wire();
        $order = $this->order();
        $order->update_meta_data(TransactionStateApplicator::PAID_REFERENCE, 'PPPAYOTHER');
        $order->save();
        $this->remoteRefunds = [['amount' => '5', 'status' => 'processed', 'references' => ['refund_order_id' => 'REFOTHER']]];
        WP_Mock::userFunction('wc_create_refund')->never();
        $this->assertSame(500, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status']);
        $this->assertSame([], $this->nativeRefunds);
        $this->assertSame('processing', $this->nativeStatus);
    }

    public function refundRejectionProvider(): array
    {
        return [
            'authentication' => [401, [], 'failed'],
            'authorization' => [403, [], 'failed'],
            'invalid request' => [400, ['code' => 'CPP_OA_0000016'], 'failed'],
            'order absent' => [404, ['code' => 'CPP_OA_0000009'], 'failed'],
            'post-processing rejected' => [422, self::REJECTED_POST_PROCESSING, 'failed'],
            '400 without code' => [400, [], 'unknown'],
            '404 without code' => [404, [], 'unknown'],
            '400 with mismatched code' => [400, ['code' => 'CPP_OA_0000009'], 'unknown'],
            '404 with mismatched code' => [404, ['code' => 'CPP_OA_0000016'], 'unknown'],
            '400 with different code' => [400, ['code' => 'CPP_OA_0000012'], 'unknown'],
            'conflict' => [409, [], 'unknown'],
            '422 without details' => [422, ['code' => 'CPP_OA_0000011'], 'unknown'],
            '422 with mismatched code' => [422, ['code' => 'CPP_OA_0000010'] + self::REJECTED_POST_PROCESSING, 'unknown'],
            'refund operation pending' => [422, [
                'code' => 'CPP_OA_0000011',
                'original_message' => '409 conflict: {"errors":[{"code":"refund_operation_pending","message":"The refund could not be completed because the payment is still being processed. Try again shortly."}]}',
            ], 'unknown'],
            'unexpected nested code in a 422' => [422, [
                'code' => 'CPP_OA_0000011',
                'original_message' => '422 unprocessable_entity: {"errors":[{"code":"refund_operation_pending"}]}',
            ], 'unknown'],
            'malformed details' => [422, [
                'code' => 'CPP_OA_0000011',
                'original_message' => '422 unprocessable_entity: {"errors":[{"code":"unprocessable_entity"}',
            ], 'unknown'],
            'mixed nested errors' => [422, [
                'code' => 'CPP_OA_0000011',
                'original_message' => '422 unprocessable_entity: {"errors":[{"code":"unprocessable_entity"},{"code":"refund_operation_pending"}]}',
            ], 'unknown'],
            'idempotency lock' => [423, ['code' => 'CPP_OA_0000014'], 'unknown'],
            'idempotency lock retry' => [423, ['code' => 'CPP_OA_0000015'], 'unknown'],
            'server error' => [503, [], 'unknown'],
            'server error with rejection body' => [503, self::REJECTED_POST_PROCESSING, 'unknown'],
        ];
    }

    /** @dataProvider refundRejectionProvider */
    public function testRejectedPostAllowsANewRefundOnlyWhenNonExecutionIsCertain(int $httpStatus, array $data, string $expectedState): void
    {
        $this->wire('5.00', '27.00', $httpStatus, $data);
        $this->dispatchUnconfirmedRefund(501, '5.00');
        $operation = $this->attempts->all($this->order())['PPORDTESTA']['operations'][0];
        $this->assertSame($expectedState, $operation['state']);
        $this->assertSame([], $operation['references']);
        $this->assertSame([], $this->remoteRefunds);

        $this->dispatchUnconfirmedRefund(501, '5.00');
        $this->assertCount(1, $this->posts, 'A replay never dispatches the same refund again.');
        if ($expectedState === 'unknown') {
            $this->dispatchUnconfirmedRefund(502, '5.00');
            $this->assertCount(1, $this->posts, 'An unresolved dispatch protects the remaining balance.');
            return;
        }

        $this->processor->refundContext()->capture($this->nativeRefund(502), ['refund_payment' => true]);
        $this->assertSame('approved', $this->processor->refund($this->order(), 5, $this->target())['status']);
        $this->assertCount(2, array_unique($this->posts));
        $operations = $this->attempts->all($this->order())['PPORDTESTA']['operations'];
        $this->assertSame(['wc_refund_501', 'wc_refund_502'], array_column($operations, 'operation_id'));
        $this->assertSame(['failed', 'confirmed'], array_column($operations, 'state'));
    }

    public function externalRefundAfterRejectionProvider(): array
    {
        return [
            'invalid request then partial' => [400, ['code' => 'CPP_OA_0000016'], '5.00', 'processing'],
            'order absent then full' => [404, ['code' => 'CPP_OA_0000009'], '27.00', 'refunded'],
            'post-processing rejected then partial' => [422, self::REJECTED_POST_PROCESSING, '5.00', 'processing'],
            'post-processing rejected then full' => [422, self::REJECTED_POST_PROCESSING, '27.00', 'refunded'],
        ];
    }

    /** @dataProvider externalRefundAfterRejectionProvider */
    public function testExternalRefundFromNotifiedHistoryIsImportedOnceAfterDefinitiveRejection(int $httpStatus, array $data, string $amount, string $status): void
    {
        $this->wire('5.00', '27.00', $httpStatus, $data);
        $this->dispatchUnconfirmedRefund(501, '5.00');
        $this->remoteRefunds = [['amount' => $amount, 'status' => 'processed', 'references' => ['refund_order_id' => 'REFEXTERNAL']]];
        if ($status === 'refunded') {
            $this->body['status'] = $this->body['payments'][0]['status'] = 'refunded';
        }
        $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = $status === 'refunded' ? 'refunded' : 'partially_refunded';
        $this->allowNativeImports([$amount]);

        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertCount(1, $this->nativeRefunds);
        $this->assertSame('notification', $this->nativeRefunds[0]->get_meta(TransactionStateApplicator::REFUND_ORIGIN));
        $this->assertSame($status, $this->nativeStatus);
        $this->assertCount(1, $this->posts);
    }

    public function testTransportTimeoutDoesNotDispatchAnotherRefundOnReplay(): void
    {
        $this->wire();
        $this->loseResponse = true;
        $this->processor->refundContext()->capture($this->nativeRefund(501), ['refund_payment' => true]);
        for ($i = 0; $i < 2; $i++) {
            try {
                $this->processor->refund($this->order(), 5, $this->target());
                $this->fail('Lost receipt must remain unresolved.');
            } catch (RefundException $failure) {
                $this->assertSame('unknown_error', $failure->getMessage());
            }
        }
        $this->assertCount(1, $this->posts);
        $this->assertSame('unknown', $this->attempts->all($this->order())['PPORDTESTA']['operations'][0]['state']);
    }
    public function testPanelConfirmationPreservesTheOriginalNativeAmountAcrossCurrencyRounding(): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = '54.00';
        $this->wire();
        $this->store->seed('_currency_ratio', '0.5');
        $native = $this->nativeRefund(501, '5.01');
        $native->update_meta_data(TransactionStateApplicator::REFUND_OPERATION, 'wc_refund_501');
        $native->update_meta_data(TransactionStateApplicator::REFUND_ORIGIN, 'panel');
        $record = $this->attempts->all($this->order())['PPORDTESTA'];
        $record['operations'] = [['operation_id' => 'wc_refund_501', 'amount' => '2.51', 'currency' => 'BRL', 'state' => 'confirmed',
            'references' => ['refund_order_id' => 'REFROUNDED']]];
        $this->attempts->save($this->order(), $record);
        $this->remoteRefunds = [['amount' => '2.51', 'status' => 'processed', 'references' => ['refund_order_id' => 'REFROUNDED']]];
        WP_Mock::userFunction('wc_create_refund')->never();
        $result = $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID));
        $this->assertSame(200, $result['status'], json_encode($this->metrics));
        $this->assertCount(1, $this->nativeRefunds);
        $this->assertSame('5.01', $native->get_amount());
        $this->assertSame([], $this->posts);
    }

    /** @testWith ["54.00", "0.5", "2.51", ["24.49"], [48.99]]
     *            ["67.50", "0.4", "2.00", ["25.00"], [62.49]]
     *            ["54.00", "0.5", "2.51", ["5.00", "19.49"], [10, 38.99]]
     */
    public function testFullProviderRefundClosesOnlyTheLastMissingNativeBalanceAndSurvivesReorderedReplay(
        string $nativeTotal, string $ratio, string $panelAmount, array $externalAmounts, array $expectedImports): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = $nativeTotal;
        $this->wire();
        $this->store->seed('_currency_ratio', $ratio);
        $panel = $this->nativeRefund(501, '5.01');
        $panel->update_meta_data(TransactionStateApplicator::REFUND_OPERATION, 'wc_refund_501');
        $panel->update_meta_data(TransactionStateApplicator::REFUND_ORIGIN, 'panel');
        $record = $this->attempts->all($this->order())['PPORDTESTA'];
        $record['operations'] = [['operation_id' => 'wc_refund_501', 'amount' => $panelAmount, 'currency' => 'BRL', 'state' => 'confirmed',
            'references' => ['refund_order_id' => 'REFPANEL']]];
        $this->attempts->save($this->order(), $record);
        foreach ($externalAmounts as $index => $amount) {
            $this->remoteRefunds[] = ['amount' => $amount, 'status' => 'processed', 'references' => ['refund_order_id' => 'REFEXTERNAL' . $index]];
        }
        // The last history entry already exists locally; it must not absorb the balance.
        $this->remoteRefunds[] = ['amount' => $panelAmount, 'status' => 'processed', 'references' => ['refund_order_id' => 'REFPANEL']];
        $this->remoteRefunds[] = ['amount' => '1.00', 'status' => 'failed', 'references' => ['refund_order_id' => 'REFFAILED']];
        $this->body['status'] = $this->body['payments'][0]['status'] = 'refunded';
        $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = 'refunded';
        $imports = [];
        WP_Mock::expectActionAdded('woocommerce_create_refund', \Mockery::type(\Closure::class), 0, 2);
        WP_Mock::userFunction('__')->andReturn('Payment refunded.');
        WP_Mock::userFunction('is_wp_error')->andReturn(false);
        WP_Mock::userFunction('remove_action')->andReturn(true);
        WP_Mock::userFunction('wc_create_refund')->times(count($externalAmounts))->andReturnUsing(function ($args) use (&$imports) {
            $imports[] = $args['amount'];
            $this->assertFalse($args['refund_payment']);
            $this->assertFalse($args['restock_items']);
            $refund = $this->nativeRefund(600 + count($imports), number_format($args['amount'], 2, '.', ''));
            foreach (\MercadoPago\Woocommerce\Tests\Order\Support\TransactionHookRegistry::$actions['woocommerce_create_refund'][0] as $callback) {
                $callback($refund, $args);
            }
            return $refund;
        });
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        $this->assertEquals($expectedImports, $imports);
        $this->assertSame('5.01', $panel->get_amount());
        $this->assertSame('yes', end($this->nativeRefunds)->get_meta(TransactionStateApplicator::REFUND_BALANCE));
        $this->assertSame((float) $nativeTotal, array_sum(array_map(static function ($refund) { return (float) $refund->get_amount(); }, $this->nativeRefunds)));
        $this->remoteRefunds = array_reverse($this->remoteRefunds);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        $this->assertCount(count($externalAmounts) + 1, $this->nativeRefunds);
        $this->assertSame([], $this->posts);
        $this->assertSame('refunded', $this->nativeStatus, 'The authenticated full refund must reconcile stale native status.');
    }

    public function testFullRefundWithAnUnreconciledNativeBalanceIsNotAcknowledged(): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = '54.00';
        $this->wire();
        $this->store->seed('_currency_ratio', '0.5');
        // An earlier individually rounded import left a cent pending.
        $native = $this->nativeRefund(601, '48.98');
        $native->update_meta_data(TransactionStateApplicator::REFUND_OPERATION, 'provider_' . hash('sha256', 'PPORDTESTA|REFEXTERNAL'));
        $native->update_meta_data(TransactionStateApplicator::REFUND_ORIGIN, 'notification');
        $this->remoteRefunds = [['amount' => '24.49', 'status' => 'processed', 'references' => ['refund_order_id' => 'REFEXTERNAL']],
            ['amount' => '2.51', 'status' => 'processed', 'references' => ['refund_order_id' => 'REFPANEL']]];
        $panel = $this->nativeRefund(501, '5.01');
        $panel->update_meta_data(TransactionStateApplicator::REFUND_OPERATION, 'wc_refund_501');
        $panel->update_meta_data(TransactionStateApplicator::REFUND_ORIGIN, 'panel');
        $record = $this->attempts->all($this->order())['PPORDTESTA'];
        $record['operations'] = [['operation_id' => 'wc_refund_501', 'amount' => '2.51', 'currency' => 'BRL', 'state' => 'confirmed',
            'references' => ['refund_order_id' => 'REFPANEL']]];
        $this->attempts->save($this->order(), $record);
        $this->body['status'] = $this->body['payments'][0]['status'] = 'refunded';
        $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = 'refunded';
        WP_Mock::userFunction('wc_create_refund')->never();
        $this->assertSame(500, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status']);
        $this->assertSame('unresolved_refund', $this->metrics[count($this->metrics) - 1][4]['failure_reason']);
    }

    /** @testWith ["processed"]
     *            ["failed"]
     */
    public function testDelayedRefundKeepsItsOriginalAmountAndStopsCronAfterATerminalObservation(string $terminal): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = '54.00';
        $this->wire('2.51');
        $this->store->seed('_currency_ratio', '0.5');
        $this->receiptState = 'processing';
        $this->dispatchUnconfirmedRefund(501, '5.01');
        $this->assertSame('5.01', $this->operationsAtPost[0]['wc_refund_501']['native_amount']);
        $this->assertSame('USD', $this->operationsAtPost[0]['wc_refund_501']['native_currency']);
        $this->remoteRefunds = [['amount' => '2.51', 'status' => $terminal, 'references' => ['refund_order_id' => 'REF1']]];
        if ($terminal === 'processed') {
            $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = 'partially_refunded';
            $this->allowNativeImports(['5.01']);
        } else {
            WP_Mock::userFunction('wc_create_refund')->never();
        }
        $this->scheduled = [];
        $this->processor->reconcile(75, 'PPORDTESTA', 1);
        $this->assertSame([], $this->scheduled, json_encode($this->metrics));
        $operation = $this->attempts->all($this->order())['PPORDTESTA']['operations'][0];
        $this->assertSame($terminal === 'processed' ? 'confirmed' : 'failed', $operation['state']);
        $this->assertSame('5.01', $operation['native_amount']);
        $this->assertSame('USD', $operation['native_currency']);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status']);
        $this->assertTrue($this->processor->synchronize($this->order()));
        $this->assertCount($terminal === 'processed' ? 1 : 0, $this->nativeRefunds);
        if ($terminal === 'processed') {
            $this->assertSame('5.01', $this->nativeRefunds[0]->get_amount());
            $this->assertFalse($this->nativeRefunds[0]->get_refunded_payment('edit'));
            $this->assertSame('notification', $this->nativeRefunds[0]->get_meta(TransactionStateApplicator::REFUND_ORIGIN));
        }
        $this->assertCount(1, $this->posts);
        $this->assertSame([], $this->scheduled);
    }

    /** @testWith ["54.00", "0.5", "27.00", "2.51", "24.49", "48.99", false, false]
     *            ["54.00", "0.5", "27.00", "2.51", "24.49", "48.99", true, true]
     *            ["90.02", "0.3", "27.01", "1.50", "25.51", "85.01", false, true]
     *            ["90.02", "0.3", "27.01", "1.50", "25.51", "85.01", true, false]
     */
    public function testPanelFinalBalanceUsesTheProviderRemainderAndPreservesNativeMoneyOnReplay(
        string $nativeTotal, string $ratio, string $providerTotal, string $firstProvider,
        string $remainingProvider, string $remainingNative, bool $delayed, bool $legacyPartial): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = $nativeTotal;
        $this->wire($remainingProvider, $providerTotal);
        $this->store->seed('_currency_ratio', $ratio);
        $first = $this->nativeRefund(501, '5.01');
        $first->update_meta_data(TransactionStateApplicator::REFUND_OPERATION, 'wc_refund_501');
        $first->update_meta_data(TransactionStateApplicator::REFUND_ORIGIN, 'panel');
        $record = $this->attempts->all($this->order())['PPORDTESTA'];
        $record['operations'] = [['operation_id' => 'wc_refund_501', 'amount' => $firstProvider, 'currency' => 'BRL',
            'state' => 'confirmed', 'references' => ['refund_order_id' => 'REFPARTIAL']]];
        if (!$legacyPartial) $record['operations'][0] += ['native_amount' => '5.01', 'native_currency' => 'USD'];
        $this->attempts->save($this->order(), $record);
        $this->remoteRefunds = [['amount' => $firstProvider, 'status' => 'processed', 'references' => ['refund_order_id' => 'REFPARTIAL']]];
        $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = 'partially_refunded';
        if ($delayed) {
            $this->receiptState = 'processing';
            $this->dispatchUnconfirmedRefund(502, $remainingNative);
            $this->remoteRefunds[] = ['amount' => $remainingProvider, 'status' => 'processed', 'references' => ['refund_order_id' => 'REF1']];
            $this->allowNativeImports([$remainingNative]);
        } else {
            $this->processor->refundContext()->capture($this->nativeRefund(502, $remainingNative), ['refund_payment' => true]);
            $this->assertSame('approved', $this->processor->refund($this->order(), (float) $remainingNative, $this->target())['status']);
            WP_Mock::userFunction('wc_create_refund')->never();
        }
        $atDispatch = $this->operationsAtPost[0]['wc_refund_502'];
        $this->assertSame($remainingProvider, $atDispatch['amount']);
        $this->assertSame($remainingNative, $atDispatch['native_amount']);
        $this->assertSame('USD', $atDispatch['native_currency']);
        $this->body['status'] = $this->body['status_detail'] = 'refunded';
        $this->body['payments'][0]['status'] = $this->body['payments'][0]['status_detail'] = 'refunded';
        if (!$delayed) $this->assertSame('approved', $this->processor->refund($this->order(), (float) $remainingNative, $this->target())['status']);
        $this->scheduled = [];
        $this->processor->reconcile(75, 'PPORDTESTA', 1);
        $this->assertSame([], $this->scheduled, json_encode($this->metrics));
        $this->remoteRefunds = array_reverse($this->remoteRefunds);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status'], json_encode($this->metrics));
        $this->assertSame('5.01', $first->get_amount());
        $this->assertEqualsCanonicalizing(['5.01', $remainingNative], array_map(static function ($refund) { return $refund->get_amount(); }, $this->nativeRefunds));
        $this->assertCount(1, $this->posts);
        $this->assertSame('confirmed', array_column($this->attempts->all($this->order())['PPORDTESTA']['operations'], null, 'operation_id')['wc_refund_502']['state']);
    }

    /** @testWith [true]
     *            [false]
     */
    public function testFullHistoryImportsOriginalPanelMoneyBeforeAllocatingTheExternalBalance(bool $externalFirst): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = '54.00';
        $this->wire('2.51');
        $this->store->seed('_currency_ratio', '0.5');
        $this->receiptState = 'processing';
        $this->dispatchUnconfirmedRefund(501, '5.01');
        $record = $this->attempts->all($this->order())['PPORDTESTA'];
        $record['operations'][] = [
            'operation_id' => 'provider_' . hash('sha256', 'PPORDTESTA|REFEXTERNAL'),
            'amount' => '24.49', 'currency' => 'BRL', 'state' => 'processing',
            'references' => ['refund_order_id' => 'REFEXTERNAL'],
        ];
        $this->attempts->save($this->order(), $record);
        $this->remoteRefunds = [
            ['amount' => '24.49', 'status' => 'processed', 'references' => ['refund_order_id' => 'REFEXTERNAL']],
            ['amount' => '2.51', 'status' => 'processed', 'references' => ['refund_order_id' => 'REF1']],
        ];
        if (!$externalFirst) {
            $this->remoteRefunds = array_reverse($this->remoteRefunds);
        }
        $this->body['status'] = $this->body['status_detail'] = 'refunded';
        $this->body['payments'][0]['status'] = $this->body['payments'][0]['status_detail'] = 'refunded';
        $this->allowNativeImports(['5.01', '48.99']);
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        $this->remoteRefunds = array_reverse($this->remoteRefunds);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        $this->assertCount(2, $this->nativeRefunds);
        $this->assertCount(1, $this->posts);
        $this->assertSame('yes', $this->nativeRefunds[1]->get_meta(TransactionStateApplicator::REFUND_BALANCE));
        $this->assertSame('', $this->nativeRefunds[0]->get_meta(TransactionStateApplicator::REFUND_BALANCE));
    }

    /** @testWith [true]
     *            [false]
     */
    public function testUncorrelatedRefundDoesNotGuessTheNativeOriginalFromAnEqualAmount(bool $lostAlias): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = '54.00';
        $this->wire('2.51');
        $this->store->seed('_currency_ratio', '0.5');
        $this->receiptState = 'processing';
        $this->loseResponse = $lostAlias;
        $this->dispatchUnconfirmedRefund(501, '5.01');
        $references = $lostAlias ? ['refund_order_id' => 'REFUNKNOWN'] : ['refund_payment_id' => 'REFPAYUNKNOWN'];
        $this->remoteRefunds = [['amount' => '2.51', 'status' => 'processed', 'references' => $references]];
        $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = 'partially_refunded';
        WP_Mock::userFunction('wc_create_refund')->never();
        $this->assertSame(500, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status']);
        $this->assertSame('ambiguous_refund', $this->metrics[count($this->metrics) - 1][4]['failure_reason']);
        $this->assertCount(1, $this->attempts->all($this->order())['PPORDTESTA']['operations']);
        $this->assertSame([], $this->nativeRefunds);
        $this->assertCount(1, $this->posts);
    }

    public function testASeparateRefundWithTheSameAmountDoesNotConsumeThePendingPanelIdentity(): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = '54.00';
        $this->wire('2.51');
        $this->store->seed('_currency_ratio', '0.5');
        $this->receiptState = 'processing';
        $this->dispatchUnconfirmedRefund(501, '5.01');
        $this->remoteRefunds = [['amount' => '2.51', 'status' => 'processed', 'references' => ['refund_order_id' => 'REFOTHER']]];
        $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = 'partially_refunded';
        $this->allowNativeImports(['5.02', '5.01']);
        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $this->scheduled = [];
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        $this->assertNotEmpty($this->scheduled);
        $this->assertSame('unknown', array_column($this->attempts->all($this->order())['PPORDTESTA']['operations'], null, 'operation_id')['wc_refund_501']['state']);
        $this->remoteRefunds[] = ['amount' => '2.51', 'status' => 'processed', 'references' => ['refund_order_id' => 'REF1']];
        $this->scheduled = [];
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        $this->assertSame([], $this->scheduled);
        $this->assertSame(['5.02', '5.01'], array_map(static function ($refund) { return $refund->get_amount(); }, $this->nativeRefunds));
        $this->assertCount(1, $this->posts);
    }

    /** @testWith [true]
     *            [false]
     */
    public function testHistoryReconcilesAnExactPanelReferenceBeforeAnExternalRefund(bool $externalFirst): void
    {
        $this->wire();
        $this->receiptState = 'processing';
        $this->dispatchUnconfirmedRefund(501, '5.00');
        $external = ['amount' => '7.00', 'status' => 'processed', 'references' => ['refund_payment_id' => 'LEGACYEXTERNAL']];
        $panel = ['amount' => '5.00', 'status' => 'processed', 'references' => ['refund_order_id' => 'REF1']];
        $this->remoteRefunds = $externalFirst ? [$external, $panel] : [$panel, $external];
        $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = 'partially_refunded';
        $this->allowNativeImports(['5.00', '7.00']);

        $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status'], json_encode($this->metrics));
        $this->assertSame(200, $this->processor->notification('PPORDTESTA', $request)['status']);
        $this->assertCount(2, $this->nativeRefunds);
        $this->assertCount(1, $this->posts);
        $this->assertSame('processing', $this->nativeStatus);
    }

    /** @testWith ["10.00", "24.00", "3.00"]
     *            ["54.00", "2.51", "24.49"]
     */
    public function testPartialOrUnreconciledRequestsAreNotClippedToTheProviderBalance(string $requested, string $externalRefund, string $remaining): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = '54.00';
        $this->wire($remaining);
        $this->store->seed('_currency_ratio', '0.5');
        $this->remoteRefunds = [['amount' => $externalRefund, 'status' => 'processed', 'references' => ['refund_order_id' => 'REFEXTERNAL']]];
        $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = 'partially_refunded';
        $this->processor->refundContext()->capture($this->nativeRefund(501, $requested, false), ['refund_payment' => true]);
        try {
            $this->processor->refund($this->order(), (float) $requested, $this->target());
            $this->fail('Unproven balance adjustment was dispatched.');
        } catch (RefundException $failure) {
            $this->assertSame('invalid_amount', $this->metrics[count($this->metrics) - 1][1]);
        }
        $this->assertSame([], $this->posts);
        $this->assertSame([], $this->attempts->all($this->order())['PPORDTESTA']['operations']);
    }

    public function testADeletedLegacyPanelRefundCannotInventTheOriginalNativeCent(): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = '54.00';
        $this->wire('2.51');
        $this->store->seed('_currency_ratio', '0.5');
        $record = $this->attempts->all($this->order())['PPORDTESTA'];
        $record['operations'] = [['operation_id' => 'wc_refund_501', 'amount' => '2.51', 'currency' => 'BRL', 'state' => 'unknown',
            'references' => ['refund_order_id' => 'REF1']]];
        $this->attempts->save($this->order(), $record);
        $this->remoteRefunds = [['amount' => '2.51', 'status' => 'processed', 'references' => ['refund_order_id' => 'REF1']]];
        $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = 'partially_refunded';
        WP_Mock::userFunction('wc_create_refund')->never();
        $this->assertSame(500, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status']);
        $this->assertSame('unresolved_refund', $this->metrics[count($this->metrics) - 1][4]['failure_reason']);
        $this->assertSame([], $this->nativeRefunds);
        $this->assertSame([], $this->posts);
    }

    public function testDelayedRefundDoesNotImportTheOriginalInAnotherNativeCurrency(): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = '54.00';
        $this->wire('2.51');
        $this->store->seed('_currency_ratio', '0.5');
        $this->receiptState = 'processing';
        $this->dispatchUnconfirmedRefund(501, '5.01');
        $this->nativeCurrency = 'EUR';
        $this->remoteRefunds = [['amount' => '2.51', 'status' => 'processed', 'references' => ['refund_order_id' => 'REF1']]];
        $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = 'partially_refunded';
        WP_Mock::userFunction('wc_create_refund')->never();
        $this->assertSame(500, $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status']);
        $this->assertSame('invalid_refund_context', $this->metrics[count($this->metrics) - 1][4]['failure_reason']);
        $this->assertSame([], $this->nativeRefunds);
        $this->assertCount(1, $this->posts);
    }

    public function testANativeCreditWithoutProviderCounterpartKeepsTheStandardConversion(): void
    {
        $this->nativeCurrency = 'USD';
        $this->nativeTotal = '54.00';
        $this->wire('24.50');
        $this->store->seed('_currency_ratio', '0.5');
        $this->nativeRefund(501, '5.01', false); // A prior manual credit, outside the provider history.
        $this->processor->refundContext()->capture($this->nativeRefund(502, '48.99', false), ['refund_payment' => true]);
        $this->assertSame('approved', $this->processor->refund($this->order(), 48.99, $this->target())['status']);
        $this->assertSame('24.50', $this->operationsAtPost[0]['wc_refund_502']['amount']);
        $this->assertSame('48.99', $this->operationsAtPost[0]['wc_refund_502']['native_amount']);
        $this->assertCount(1, $this->posts);
    }

    /** @dataProvider unsafeRefundContexts */
    public function testUnprovenRefundContextDoesNotDispatchOrChangeTheExistingAttempt(string $case, string $reason, int $reads): void
    {
        $this->wire();
        $target = $this->target();
        if ($case === 'busy') $this->busy = true;
        if ($case === 'different_payment') $target['payment_reference'] = 'PPPAYOTHER';
        if ($case === 'not_confirmed') {
            $this->body['status'] = $this->body['payments'][0]['status'] = 'processing';
            $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = 'in_process';
        }
        if ($case === 'pending_history' || $case === 'unknown_history') {
            $this->remoteRefunds = [[
                'amount' => '5', 'status' => $case === 'pending_history' ? 'processing' : 'new_status',
                'references' => ['refund_order_id' => 'REFOTHER'],
            ]];
        }
        if (in_array($case, ['native_amount_mismatch', 'native_currency_mismatch', 'legacy_amount_mismatch'], true)) {
            $record = $this->attempts->all($this->order())['PPORDTESTA'];
            $operation = ['operation_id' => 'wc_refund_501', 'amount' => '5.00', 'currency' => 'BRL',
                'state' => 'processing', 'references' => ['refund_order_id' => 'REFONE']];
            if ($case === 'legacy_amount_mismatch') {
                $operation['amount'] = '6.00';
            } else {
                $operation['native_amount'] = $case === 'native_amount_mismatch' ? '6.00' : '5.00';
                $operation['native_currency'] = $case === 'native_currency_mismatch' ? 'ARS' : 'BRL';
            }
            $record['operations'] = [$operation];
            $this->attempts->save($this->order(), $record);
        }
        $native = $this->nativeRefund(501, '5.00', false);
        $this->processor->refundContext()->capture($native, ['refund_payment' => true]);
        $before = $this->store->rows;
        $saves = $this->store->saves;

        try {
            $this->processor->refund($this->order(), 5.0, $target);
            $this->fail('Unproven refund facts must not authorize a POST.');
        } catch (RefundException $failure) {
            $this->assertSame('unknown_error', $failure->getMessage());
            $this->assertSame(['reason' => $reason], $failure->getLoggingContext()['context']);
        }

        $native->shouldNotHaveReceived('update_meta_data');
        $this->assertCount($reads, $this->requests);
        foreach ($this->requests as $request) $this->assertSame('GET', $request[0]);
        $this->assertSame([], $this->posts);
        $this->assertSame([], $this->operationsAtPost);
        $this->assertSame($before, $this->store->rows);
        $this->assertSame($saves, $this->store->saves);
        $this->assertSame(0, $this->completions);
        $this->assertSame('processing', $this->nativeStatus);
        $this->assertSame([$native], $this->nativeRefunds);
    }

    public static function unsafeRefundContexts(): array
    {
        return [
            ['busy', 'busy', 0],
            ['different_payment', 'invalid_linkage', 0],
            ['not_confirmed', 'invalid_amount', 1],
            ['pending_history', 'unresolved_refund', 1],
            ['unknown_history', 'unresolved_refund', 1],
            ['native_amount_mismatch', 'invalid_refund_context', 1],
            ['native_currency_mismatch', 'invalid_refund_context', 1],
            ['legacy_amount_mismatch', 'invalid_refund_context', 1],
        ];
    }

}
