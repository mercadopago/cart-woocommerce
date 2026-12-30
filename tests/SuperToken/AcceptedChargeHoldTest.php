<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\Api\Core\CoreRequestContext;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Order\PaymentReconciliation;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor;
use MercadoPago\Woocommerce\SuperToken\TransactionStateApplicator;
use MercadoPago\Woocommerce\Tests\Order\Support\FastPaymentsPostPaymentFixture;
use MercadoPago\Woocommerce\Tests\Order\Support\TransactionMetadataStore;

/** An accepted charge without a final result holds its order against every other writer of the order. */
class AcceptedChargeHoldTest extends FastPaymentsPostPaymentFixture
{
    private function hold(bool $reopened = false, bool $withContext = false): void
    {
        $this->store->seed(TransactionReferences::UNSETTLED_CHARGES_META_KEY, [
            'order_reference' => 'PPORDTESTA', 'payment_method_title' => 'Synthetic card', 'reopened' => $reopened,
        ]);
        if ($withContext) {
            $this->store->seed(TransactionReferences::RECOVERY_CONTEXTS_META_KEY, [
                'order_reference' => 'PPORDTESTA', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
            ]);
        }
    }

    private function answer(string $status, string $detail): void
    {
        $this->body = array_replace($this->body, TransactionFixtures::response($status, $detail));
    }

    private function notify(): int
    {
        return $this->processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID))['status'];
    }

    private function declinedEarlierAttempt(): void
    {
        $this->attempts->save($this->order(), array_replace(TransactionMetadataStore::linked('PPORDOLD'), [
            'external_reference' => 'STORE75', 'state' => 'declined', 'order_reference' => 'PPORDOLD',
            'payments' => [['reference' => 'PPPAYOLD', 'amount' => '27.00', 'currency' => 'BRL']],
        ]));
    }

    /** @testWith ["processing", "processing", "unsettled", 0]
     *            ["processed", "accredited", "paid", 1]
     */
    public function testAChargeStaysHeldWhenAnotherOnePaidTheOrder(string $status, string $detail, string $outcome, int $completions): void
    {
        $this->hold(false, true);
        $this->store->seed(TransactionStateApplicator::PAID_REFERENCE, 'PPPAYOTHER');
        $this->nativeStatus = 'processing';
        $this->nativePaid = true;
        $this->answer($status, $detail);
        $this->allowReads();
        $this->assertSame(200, $this->notify());
        $this->assertSame(['PPORDTESTA'], array_keys(TransactionReferences::unsettledCharges($this->order())));

        // The merchant returns the payment that settled the order and reopens it.
        $this->nativeStatus = 'pending';
        $this->nativePaid = false;
        $this->assertSame($outcome, $this->processor->settleAcceptedCharges($this->order()));
        $this->assertSame($completions, $this->completions);
    }

    public function testAKnownRefusalLetsTheBuyerChangeTheMethodWithoutAnotherRead(): void
    {
        $this->store->seed(TransactionReferences::RECOVERY_CONTEXTS_META_KEY, [
            'order_reference' => 'PPORDTESTA', 'amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL',
            'refused' => true,
        ]);
        $this->nativeMethod = 'woo-mercado-pago-pix';
        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_SETTLED, $this->processor->settleAcceptedCharges($this->order()));
        $this->assertSame('woo-mercado-pago-pix', $this->nativeMethod);
        $this->assertSame([], $this->requests);

        // The scheduled read still links the refused attempt and consumes its reference.
        $this->nativeMethod = 'woo-mercado-pago-custom';
        $this->answer('failed', 'rejected_by_issuer');
        $this->allowReads();
        $this->assertTrue($this->processor->handles($this->order()));
        $this->assertSame(OrdersPostPaymentProcessor::SYNC_COMPLETED, $this->processor->synchronizeWithStatus($this->order()));
        $this->assertSame('declined', $this->attempts->all($this->order())['PPORDTESTA']['state']);
        $this->assertSame([], TransactionReferences::recoveryOrderIds($this->order()));
    }

    public function testAFullyRefundedChargeReleasesTheOrder(): void
    {
        // The merchant edited the total, so the approval could not pay the order, and then refunded it at the provider.
        $this->hold(false, true);
        $this->nativeTotal = '32.00';
        $this->allowReads();
        $this->assertSame(500, $this->notify());
        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_UNSETTLED, $this->processor->settleAcceptedCharges($this->order()));

        $this->answer('refunded', 'refunded');
        $this->body['payments'][0]['refunds'] = [['amount' => '27.00', 'status' => 'processed', 'references' => ['refund_order_id' => 'REFTESTA']]];
        $this->assertSame(OrdersPostPaymentProcessor::CHARGES_SETTLED, $this->processor->settleAcceptedCharges($this->order()));
        $this->assertSame([], TransactionReferences::acceptedCharges($this->order()));
    }

    public function testTheMarkAloneStopsTheAutomaticCancellation(): void
    {
        $this->hold();
        $this->store->seed('_Mercado_Pago_Payment_IDs', '123');
        $this->plugin->helpers->requester->shouldReceive('get')->andReturn(new HttpResponse(200, [], '', $this->legacyPayment()));
        $this->answer('processing', 'processing');
        $this->allowReads();
        $reconciliation = new PaymentReconciliation($this->plugin->orderMetadata, $this->plugin->orderStatus,
            $this->plugin->helpers->requester, $this->plugin->logs);
        $reconciliation->setFastPaymentsPostPayment($this->processor);

        $this->assertTrue($this->processor->handles($this->order()));
        $this->assertFalse($reconciliation->canCancelOrder($this->order(), 'STORE75', 'woo-mercado-pago-custom'));
        $this->assertSame('processing', $this->attempts->all($this->order())['PPORDTESTA']['state']);
    }

    /** @testWith ["cancelled", true]
     *            ["cancelled", false]
     *            ["rejected", true]
     *            ["rejected", false]
     */
    public function testAnotherPaymentThatFailedDoesNotCloseTheOrder(string $status, bool $withContext): void
    {
        $this->hold(false, $withContext);
        $this->store->seed('_Mercado_Pago_Payment_IDs', '123');
        $this->plugin->orderStatus->setTransactionLock($this->lock);

        $this->plugin->orderStatus->processStatus($status, ['id' => 123, 'status' => $status], $this->order(), 'woo-mercado-pago-custom');

        $this->assertSame('pending', $this->nativeStatus);
    }

    /** @testWith ["failed", "rejected_by_issuer"]
     *            ["expired", "expired"]
     */
    public function testARefusedRetryReturnsTheOrderToFailed(string $status, string $detail): void
    {
        $this->declinedEarlierAttempt();
        $this->hold(true, true);
        $this->answer($status, $detail);
        $this->allowReads();

        $this->assertSame(200, $this->notify());
        $this->assertSame('failed', $this->nativeStatus);
        $this->assertSame([], TransactionReferences::acceptedCharges($this->order()));
        // The merchant can reopen the order, and a redelivery changes nothing.
        $this->nativeStatus = 'pending';
        $this->assertSame(200, $this->notify());
        $this->assertSame('pending', $this->nativeStatus);
    }

    public function testARefusedRetryKeepsAnOrderThatWasNotFailed(): void
    {
        // The order was waiting for an earlier Pix, not failed, when this charge was accepted.
        $this->store->seed('_Mercado_Pago_Payment_IDs', '123');
        $this->hold(false, true);
        $this->answer('failed', 'rejected_by_issuer');
        $this->allowReads();

        $this->assertSame(200, $this->notify());
        $this->assertSame('pending', $this->nativeStatus);
        $this->assertSame([], TransactionReferences::acceptedCharges($this->order()));
    }

    public function testAnOpenReadTakesTheOrderOutOfFailedWhenCheckoutCouldNot(): void
    {
        $this->declinedEarlierAttempt();
        $this->hold(false, true);
        $this->nativeStatus = 'failed';
        $this->answer('processing', 'processing');
        $this->allowReads();

        $this->processor->reconcile(75, 'PPORDTESTA', 1);
        $this->assertSame('pending', $this->nativeStatus);

        $this->answer('failed', 'rejected_by_issuer');
        $this->assertSame(200, $this->notify());
        $this->assertSame('failed', $this->nativeStatus);
    }
}
