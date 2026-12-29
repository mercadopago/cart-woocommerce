<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Order\TransactionReferences;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use WC_Meta_Data;
use WC_Order;

class TransactionReferencesTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function testReadsLegacyFormatsAndKeepsOpaqueIdentifiers(): void
    {
        $input = [
            new WC_Meta_Data(['value' => '00123, PPPAYTESTA, 00123']),
            ['456', 'PPPAYTESTB', 789], 'PPORDTESTA, -1, 1.5', 1.5, true, null, new \stdClass(),
        ];
        $this->assertSame(['00123', 'PPPAYTESTA', '456', 'PPPAYTESTB', '789'], TransactionReferences::paymentIds($input));
        $this->assertSame(['00123', '456', '789'], TransactionReferences::legacyPaymentIds($input));
        $this->assertSame(['PPPAYTESTA', 'PPPAYTESTB'], TransactionReferences::orderPaymentIds($input));
        $this->assertSame(['PPORDTESTA'], TransactionReferences::orderIds($input));
    }

    public function testRecoveryDiscoversValidContextsAndDeduplicatesReferences(): void
    {
        $context = ['amount' => '27.00', 'currency' => 'BRL', 'ratio' => 1.0, 'native_currency' => 'BRL'];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_meta')->with(TransactionReferences::RECOVERY_ORDER_IDS_META_KEY, false)
            ->andReturn([new WC_Meta_Data(['value' => 'PPORDHINT, PPORDBOTH'])]);
        $order->shouldReceive('get_meta')->with(TransactionReferences::RECOVERY_CONTEXTS_META_KEY, false)
            ->andReturn([
                new WC_Meta_Data(['value' => $context + ['order_reference' => 'PPORDBOTH']]),
                new WC_Meta_Data(['value' => $context + ['order_reference' => 'PPORDCONTEXT']]),
                new WC_Meta_Data(['value' => array_replace($context, ['order_reference' => 'PPORDINVALID', 'ratio' => 0.0])]),
            ]);

        $this->assertSame(['PPORDHINT', 'PPORDBOTH', 'PPORDCONTEXT'], TransactionReferences::recoveryOrderIds($order));
    }

    /** @dataProvider invalidReferenceProvider */
    public function testRejectsInvalidReferences($reference): void
    {
        $this->assertSame([], TransactionReferences::paymentIds($reference));
        $this->assertSame([], TransactionReferences::orderIds($reference));
    }

    public function invalidReferenceProvider(): array
    {
        return [[null], [true], [1.5], [new \stdClass()], ['PPPAY'], ['PPORD'], ['PPPAYabc/path'], ["PPORDabc\nINJECT"], [str_repeat('P', 300)]];
    }
}
