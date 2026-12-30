<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\SuperToken\Adapters\OrdersTransactionUpdateAdapter;
use MercadoPago\Woocommerce\SuperToken\TransactionException;
use PHPUnit\Framework\TestCase;

class OrdersTransactionUpdateAdapterTest extends TestCase
{
    private function context(): array
    {
        return TransactionFixtures::context() + ['order_reference' => 'PPORDTESTA', 'payment_reference' => 'PPPAYTESTA'];
    }

    /** @dataProvider states */
    public function testMapsAuthoritativeStatesWithoutApplyingNativeEffects(string $status, string $detail, string $expected): void
    {
        $body = TransactionFixtures::response($status, $detail);
        if ($status === 'refunded' || $detail === 'partially_refunded') {
            $body['payments'][0]['refunds'] = [$this->refund($status === 'refunded' ? '27' : '5')];
        }
        $result = (new OrdersTransactionUpdateAdapter())->adapt(new HttpResponse(200, [], '', $body), $this->context());
        $this->assertSame($expected, $result->transaction()->state());
        $this->assertSame($status, $result->transaction()->toArray()['source_status']);
        $this->assertCount($status === 'refunded' || $detail === 'partially_refunded' ? 1 : 0, $result->refunds());
    }

    public static function states(): array
    {
        return [['processed', 'accredited', 'confirmed'], ['processed', 'partially_refunded', 'confirmed'],
            ['processing', 'in_process', 'processing'], ['created', 'created', 'processing'],
            ['failed', 'rejected_by_issuer', 'declined'], ['in_review', 'pending_review', 'under_review'],
            ['canceled', 'canceled', 'canceled'], ['expired', 'expired', 'expired'],
            ['refunded', 'refunded', 'refunded'], ['in_mediation', 'in_mediation', 'disputed'],
            ['charged_back', 'charged_back', 'charged_back'], ['action_required', 'pending_challenge', 'requires_action'],
            ['processed', 'waiting_capture', 'unknown'], ['new_status', 'new_detail', 'unknown']];
    }

    /** @dataProvider invalidSnapshots */
    public function testRejectsUnboundOrIncoherentSnapshots(string $field): void
    {
        $body = TransactionFixtures::response();
        switch ($field) {
            case 'order': $body['id'] = 'PPORDOTHER'; break;
            case 'payment': $body['payments'][0]['id'] = 'PPPAYOTHER'; break;
            case 'external_reference': $body['external_reference'] = 'OTHER75'; break;
            case 'site': $body['site_id'] = 'MLA'; break;
            case 'currency': $body['currency'] = 'ARS'; break;
            case 'total': $body['total_amount'] = '28'; break;
            case 'payment_total': $body['payments'][0]['amount'] = '28'; break;
            case 'method': $body['payments'][0]['payment_method']['type'] = 'bank_transfer'; break;
            case 'status': $body['payments'][0]['status'] = 'failed'; break;
            case 'missing_status': unset($body['status'], $body['payments'][0]['status']); break;
            case 'malformed_status': $body['status'] = $body['payments'][0]['status'] = ['processed']; break;
            case 'paid': $body['payments'][0]['paid_amount'] = '0'; break;
            case 'installments': $body['payments'][0]['payment_method']['installments'] = '3'; break;
            case 'multiple': $body['payments'][] = $body['payments'][0]; break;
        }
        $this->expectException(TransactionException::class);
        (new OrdersTransactionUpdateAdapter())->adapt(new HttpResponse(200, [], '', $body), $this->context());
    }

    public static function invalidSnapshots(): array
    {
        return array_map(static function ($field) { return [$field]; }, ['order', 'payment', 'external_reference', 'site',
            'currency', 'total', 'payment_total', 'method', 'status', 'missing_status', 'malformed_status', 'paid', 'installments', 'multiple']);
    }

    /** @dataProvider settledTotalsProvider */
    public function testAcceptsEachPaidTotalThatCoversThePurchase(string $amount, string $total, string $paid, ?int $installments, string $charged): void
    {
        $raw = TransactionFixtures::response();
        $raw['total_amount'] = $raw['payments'][0]['amount'] = $amount;
        $raw['total_paid_amount'] = $total;
        $raw['payments'][0]['paid_amount'] = $paid;
        $raw['payments'][0]['payment_method']['installments'] = $installments;
        $context = array_replace($this->context(), ['amount' => $amount]);
        $data = (new OrdersTransactionUpdateAdapter())->adapt(new HttpResponse(200, [], '', $raw), $context)->transaction()->toArray();
        $this->assertSame('confirmed', $data['state']);
        $this->assertSame($amount, $data['amount']);
        $this->assertSame($charged, $data['charged_amount']);
    }

    public static function settledTotalsProvider(): array
    {
        // Amounts returned by Orders in production or sandbox on 2026-12-30.
        return [
            'installments rounded down' => ['79.62', '79.62', '79.6', 5, '79.62'],
            'installments rounded up' => ['323.91', '323.91', '324', 18, '323.91'],
            'installments with interest' => ['93.95', '115.6', '115.57', 13, '115.60'],
            'taxes on Argentine balance' => ['1210.69', '1217.95', '1210.69', null, '1217.95'],
        ];
    }

    public function testRejectsAShortPaymentBeyondTheInstallmentRounding(): void
    {
        $raw = TransactionFixtures::response();
        $raw['total_paid_amount'] = '27.00';
        $raw['payments'][0]['paid_amount'] = '26.98';
        $this->expectException(TransactionException::class);
        (new OrdersTransactionUpdateAdapter())->adapt(new HttpResponse(200, [], '', $raw), $this->context());
    }

    public function testReadsOnlyNotifyingRefundsEvenWhenTheRootAggregateIsNull(): void
    {
        $notification = ['notification_id' => 'PPORDTESTA', 'transaction_type' => 'pp_order', 'external_reference' => 'STORE75',
            'refunds_notifying' => null, 'payments_details' => [['id' => 'PPPAYTESTA', 'refunds' => [
                'REFONE' => ['amount' => 5, 'status' => 'processed', 'notifying' => true,
                    'references' => ['refund_order_id' => 'REFONE', 'refund_payment_id' => '']],
                'REFTWO' => ['amount' => 5, 'status' => 'processed', 'notifying' => false],
            ]]]];
        $body = TransactionFixtures::response();
        $body['payments'][0]['refunds'] = [$this->refund()];
        $update = (new OrdersTransactionUpdateAdapter())->adapt(new HttpResponse(200, [], '', $body), $this->context(), $notification);
        $this->assertCount(1, $update->refunds());
        $this->assertSame(['reference' => 'REFONE', 'amount' => '5.00', 'currency' => 'BRL', 'state' => 'confirmed',
            'references' => ['refund_order_id' => 'REFONE']], $update->refunds()[0]->toArray());
    }

    public function testQueriesCanReconcileRefundsFromTheAuthoritativeHistory(): void
    {
        $body = TransactionFixtures::response('processed', 'partially_refunded');
        $body['payments'][0]['refunds'] = [['transaction_id' => 'PPPAYTESTA', 'amount' => '5', 'status' => 'processed',
            'references' => ['refund_order_id' => 'REFONE']]];
        $result = (new OrdersTransactionUpdateAdapter())->adapt(new HttpResponse(200, [], '', $body), $this->context());
        $this->assertSame('REFONE', $result->refunds()[0]->toArray()['reference']);
        $this->assertSame('confirmed', $result->transaction()->state());
    }
    private function refund(string $amount = '5'): array
    {
        return ['transaction_id' => 'PPPAYTESTA', 'amount' => $amount, 'status' => 'processed',
            'references' => ['refund_order_id' => 'REFONE']];
    }

    /** @testWith ["missing"]
     *            ["different_amount"]
     *            ["different_payment"]
     *            ["duplicate_alias"]
     *            ["excess_total"]
     */
    public function testRejectsRefundsThatTheAuthoritativeHistoryCannotConfirm(string $case): void
    {
        $body = TransactionFixtures::response();
        $body['payments'][0]['refunds'] = [$this->refund()];
        $notification = ['notification_id' => 'PPORDTESTA', 'transaction_type' => 'pp_order', 'external_reference' => 'STORE75',
            'payments_details' => [['id' => 'PPPAYTESTA', 'refunds' => ['REFONE' => $this->refund() + ['notifying' => true]]]]];
        if ($case === 'missing') $body['payments'][0]['refunds'] = [];
        if ($case === 'different_amount') $body['payments'][0]['refunds'][0]['amount'] = '6';
        if ($case === 'different_payment') $body['payments'][0]['refunds'][0]['transaction_id'] = 'PPPAYOTHER';
        if ($case === 'duplicate_alias') $body['payments'][0]['refunds'][] = $this->refund();
        if ($case === 'excess_total') $body['payments'][0]['refunds'][0]['amount'] = '28';
        $this->expectException(TransactionException::class);
        (new OrdersTransactionUpdateAdapter())->adapt(new HttpResponse(200, [], '', $body), $this->context(), $notification);
    }

    /** @dataProvider malformedNotifications */
    public function testRejectsMalformedOrUncorrelatedNotificationEnvelopes(array $changes): void
    {
        $notification = array_replace($this->notification(), $changes);

        $this->assertRejectedRefundUpdate(TransactionFixtures::response(), $notification, 'invalid_notification');
    }

    public static function malformedNotifications(): array
    {
        return [
            'different order' => [['notification_id' => 'PPORDOTHER']],
            'different transaction type' => [['transaction_type' => 'payment']],
            'different external reference' => [['external_reference' => 'STORE76']],
            'missing payment details' => [['payments_details' => null]],
            'non-array payment details' => [['payments_details' => 'PRIVATE_SENTINEL']],
            'multiple payments' => [['payments_details' => [['id' => 'PPPAYTESTA'], ['id' => 'PPPAYOTHER']]]],
            'non-array payment' => [['payments_details' => ['PRIVATE_SENTINEL']]],
            'different payment' => [['payments_details' => [['id' => 'PPPAYOTHER']]]],
        ];
    }

    /** @testWith ["history_list"]
     *            ["history_element"]
     *            ["notification_list"]
     *            ["notification_element"]
     *            ["duplicate_notification_alias"]
     */
    public function testRejectsMalformedRefundCollectionsAndRepeatedNotifyingIdentity(string $case): void
    {
        $body = TransactionFixtures::response();
        $body['payments'][0]['refunds'] = [$this->refund()];
        $notification = $this->notification();
        $notifying = $this->refund() + ['notifying' => true];
        $notification['payments_details'][0]['refunds'] = ['REFONE' => $notifying];
        if ($case === 'history_list') $body['payments'][0]['refunds'] = 'PRIVATE_SENTINEL';
        if ($case === 'history_element') $body['payments'][0]['refunds'] = [false];
        if ($case === 'notification_list') $notification['payments_details'][0]['refunds'] = false;
        if ($case === 'notification_element') $notification['payments_details'][0]['refunds'] = ['REFONE' => false];
        if ($case === 'duplicate_notification_alias') $notification['payments_details'][0]['refunds']['ANOTHERKEY'] = $notifying;

        $this->assertRejectedRefundUpdate($body, $notification, 'invalid_refund_response');
    }

    /** @testWith ["processing", "in_process", "5", "invalid_refund_response"]
     *            ["refunded", "refunded", "5", "invalid_refund_response"]
     *            ["processed", "partially_refunded", null, "unresolved_refund"]
     */
    public function testRefundHistoryMustAgreeWithTheObservedFinancialState(string $status, string $detail, ?string $amount, string $category): void
    {
        $body = TransactionFixtures::response($status, $detail);
        $body['payments'][0]['refunds'] = $amount === null ? [] : [$this->refund($amount)];

        $this->assertRejectedRefundUpdate($body, null, $category);
    }

    public function testOneNotificationCannotJoinTheAliasesOfTwoDifferentAuthoritativeRefunds(): void
    {
        $body = TransactionFixtures::response();
        $first = $this->refund();
        $first['references']['refund_payment_id'] = '123';
        $second = $this->refund('6');
        $second['references'] = ['refund_order_id' => 'REFTWO', 'refund_payment_id' => '456'];
        $body['payments'][0]['refunds'] = [$first, $second];
        $notification = $this->notification();
        $notification['payments_details'][0]['refunds'] = ['REFONE' => array_replace($first, [
            'notifying' => true, 'references' => ['refund_order_id' => 'REFONE', 'refund_payment_id' => '456'],
        ])];

        $this->assertRejectedRefundUpdate($body, $notification, 'ambiguous_refund');
    }

    public function testAConfirmedIdentityDoesNotAuthorizeAConflictingSecondaryAlias(): void
    {
        $body = TransactionFixtures::response();
        $body['payments'][0]['refunds'] = [$this->refund()];
        $body['payments'][0]['refunds'][0]['references']['refund_payment_id'] = '123';
        $notification = $this->notification();
        $notification['payments_details'][0]['refunds'] = ['REFONE' => array_replace($this->refund(), [
            'notifying' => true, 'references' => ['refund_order_id' => 'REFONE', 'refund_payment_id' => '456'],
        ])];

        $this->assertRejectedRefundUpdate($body, $notification, 'invalid_refund_response');
    }

    public function testUnconfirmedNewRefundDoesNotHideAnOlderConfirmedRefundFromHistory(): void
    {
        $body = TransactionFixtures::response();
        $body['payments'][0]['refunds'] = [$this->refund()];
        $notification = $this->notification();
        $notification['payments_details'][0]['refunds'] = ['REFPENDING' => [
            'status' => 'processing', 'amount' => '6', 'notifying' => true,
            'references' => ['refund_order_id' => 'REFPENDING'],
        ]];

        $update = (new OrdersTransactionUpdateAdapter())->adapt(new HttpResponse(200, [], '', $body), $this->context(), $notification);

        $this->assertSame('confirmed', $update->transaction()->state());
        $this->assertCount(2, $update->refunds());
        $this->assertSame([
            'reference' => 'REFPENDING', 'amount' => '6.00', 'currency' => 'BRL', 'state' => 'processing',
            'references' => ['refund_order_id' => 'REFPENDING'],
        ], $update->refunds()[0]->toArray());
        $this->assertSame([
            'reference' => 'REFONE', 'amount' => '5.00', 'currency' => 'BRL', 'state' => 'confirmed',
            'references' => ['refund_order_id' => 'REFONE'],
        ], $update->refunds()[1]->toArray());
    }

    public function testNonapprovedSnapshotDoesNotInventMissingPaymentOrCardFacts(): void
    {
        $body = TransactionFixtures::response('processing', 'in_process');
        unset($body['total_paid_amount'], $body['payments'][0]['paid_amount'], $body['payments'][0]['payment_method']['installments']);
        $body['payments'][0]['payment_method']['last_four_digits'] = 'PRIVATE_SENTINEL';

        $update = (new OrdersTransactionUpdateAdapter())->adapt(new HttpResponse(200, [], '', $body), $this->context());
        $result = $update->transaction()->toArray();

        $this->assertSame('processing', $result['state']);
        $this->assertSame('27.00', $result['amount']);
        $this->assertNull($result['charged_amount']);
        $this->assertNull($result['installments']);
        $this->assertNull($result['last_four_digits']);
        $this->assertSame([], $update->refunds());
    }

    private function notification(): array
    {
        return ['notification_id' => 'PPORDTESTA', 'transaction_type' => 'pp_order', 'external_reference' => 'STORE75',
            'payments_details' => [['id' => 'PPPAYTESTA', 'refunds' => []]]];
    }

    private function assertRejectedRefundUpdate(array $body, ?array $notification, string $category): void
    {
        try {
            (new OrdersTransactionUpdateAdapter())->adapt(new HttpResponse(200, [], '', $body), $this->context(), $notification);
            $this->fail('Unproven facts must not produce a transaction update.');
        } catch (TransactionException $failure) {
            $this->assertSame($category, $failure->category());
            $this->assertSame(0, $failure->getCode());
            $this->assertSame('Fast Payments transaction could not be completed.', $failure->getMessage());
        }
    }

}
