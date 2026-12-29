<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\SuperToken\TransactionException;
use MercadoPago\Woocommerce\Tests\Order\Support\TransactionMetadataStore;
use Mockery;
use WC_Order;

class TransactionPostPaymentContextTest extends PostPaymentContextFixture
{
    /** @dataProvider invalidExternalReferences */
    public function testInvalidExternalReferenceNeverLooksUpAnOrder($reference): void
    {
        try {
            $this->context->candidate(['external_reference' => $reference]);
            $this->fail('Invalid references must not select an order.');
        } catch (TransactionException $failure) {
            $this->assertSame('invalid_linkage', $failure->category());
        }
        $this->assertSame([], $this->lookups);
        $this->assertNoAssociationOrNativeEffect();
    }

    public static function invalidExternalReferences(): array
    {
        return [
            'missing reference' => [null],
            'non-string reference' => [75],
            'other store' => ['OTHER75'],
            'zero order' => ['STORE0'],
            'leading zero' => ['STORE075'],
            'trailing input' => ["STORE75\n"],
            'integer overflow' => ['STORE9999999999999999999'],
        ];
    }

    /** @testWith [false]
     *            [true]
     */
    public function testMissingOrDifferentReturnedOrderCannotBeSelected(bool $different): void
    {
        $this->candidate = false;
        if ($different) {
            $this->candidate = Mockery::mock(WC_Order::class);
            $this->candidate->shouldReceive('get_id')->once()->andReturn(76);
            $this->candidate->shouldNotReceive('save', 'save_meta_data', 'payment_complete', 'update_status');
        }
        try {
            $this->context->candidate(['external_reference' => 'STORE75']);
            $this->fail('The lookup must return the exact requested order.');
        } catch (TransactionException $failure) {
            $this->assertSame('invalid_linkage', $failure->category());
        }
        $this->assertSame([75], $this->lookups);
        $this->assertNoAssociationOrNativeEffect();
    }

    public function testMissingCredentialRejectsTheRequestWithoutAssociation(): void
    {
        $this->credential = '';

        try {
            $this->context->request($this->order);
            $this->fail('A missing seller credential cannot authorize a read.');
        } catch (TransactionException $failure) {
            $this->assertSame('authentication', $failure->category());
            $this->assertSame(0, $failure->getCode());
        }
        $this->assertNoAssociationOrNativeEffect();
    }

    /** @testWith ["invalid_reference", "invalid_linkage"]
     *            ["smart_pix_contract", "invalid_linkage"]
     *            ["credential_without_seller", "authentication"]
     *            ["snapshot_seller", "invalid_linkage"]
     *            ["snapshot_platform", "invalid_linkage"]
     *            ["saved_currency", "invalid_linkage"]
     *            ["missing_conversion", "unresolved_linkage"]
     *            ["invalid_currency", "invalid_amount"]
     */
    public function testUnprovenRecoveryContextCannotCreateAnAssociation(string $case, string $category): void
    {
        $reference = 'PPORDTESTA';
        $snapshot = $this->recoverySnapshot();
        if ($case === 'invalid_reference') $reference = '123';
        if ($case === 'smart_pix_contract') $this->store->seed('_mp_payment_contract', OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        if ($case === 'credential_without_seller') $this->credential = 'synthetic-credential-no-seller';
        if ($case === 'snapshot_seller') $snapshot['collector_id'] = '9999';
        if ($case === 'snapshot_platform') $snapshot['platform_id'] = 'OTHER';
        if ($case === 'saved_currency') {
            $this->store->seed(TransactionReferences::RECOVERY_CONTEXTS_META_KEY, [
                'order_reference' => $reference, 'amount' => '27.00', 'currency' => 'ARS', 'ratio' => 1.0, 'native_currency' => 'BRL',
            ]);
        }
        if ($case === 'missing_conversion') {
            $snapshot['currency'] = 'ARS';
            $gateways = Mockery::mock('WC_Payment_Gateways');
            $gateways->shouldReceive('payment_gateways')->once()->andReturn([]);
            $this->plugin->woocommerce->shouldReceive('payment_gateways')->once()->andReturn($gateways);
        }
        if ($case === 'invalid_currency') $snapshot['currency'] = $this->nativeCurrency = 'brl';
        $before = $this->store->rows;
        $this->order->read_meta_data(true);

        try {
            $this->context->build($this->order, $reference, $snapshot);
            $this->fail('Recovery without a compatible context must fail.');
        } catch (TransactionException $failure) {
            $this->assertSame($category, $failure->category());
            $this->assertSame('Fast Payments transaction could not be completed.', $failure->getMessage());
        }
        $this->assertNoAssociationOrNativeEffect($before);
    }

    /** @testWith ["seller_reference", "9999"]
     *            ["gateway_id", "woo-mercado-pago-basic"]
     *            ["environment", "homologation"]
     */
    public function testAnExistingAttemptMustMatchTheCurrentSellerGatewayAndEnvironment(string $field, string $value): void
    {
        $record = array_replace(TransactionMetadataStore::linked('PPORDTESTA'), ['external_reference' => 'STORE75', $field => $value]);
        $this->attempts->save($this->order, $record);
        $before = $this->store->rows;
        $saves = $this->store->saves;

        try {
            $this->context->build($this->order, 'PPORDTESTA', $this->recoverySnapshot());
            $this->fail('An incompatible historical attempt cannot authorize postpayment effects.');
        } catch (TransactionException $failure) {
            $this->assertSame('invalid_linkage', $failure->category());
        }
        $this->assertNoAssociationOrNativeEffect($before, $saves);
    }

    public function testAHistoricalForeignCurrencyAttemptRemainsReadableWithoutAConversionGateway(): void
    {
        $record = array_replace(TransactionMetadataStore::linked('PPORDTESTA'), [
            'external_reference' => 'STORE75', 'currency' => 'ARS',
            'payments' => [['reference' => 'PPPAYTESTA', 'amount' => '27.00', 'currency' => 'ARS']],
        ]);
        $this->attempts->save($this->order, $record);
        $before = $this->store->rows;
        $saves = $this->store->saves;
        $gateways = Mockery::mock('WC_Payment_Gateways');
        $gateways->shouldReceive('payment_gateways')->once()->andReturn([]);
        $this->plugin->woocommerce->shouldReceive('payment_gateways')->once()->andReturn($gateways);

        $context = $this->context->build($this->order, 'PPORDTESTA', $this->recoverySnapshot());

        $this->assertSame('27.00', $context['amount']);
        $this->assertSame('ARS', $context['currency']);
        $this->assertSame(0.0, $context['ratio']);
        try {
            $this->context::requireCurrentFinancialContext($this->order, $context);
            $this->fail('A readable historical amount without a quote must not authorize native effects.');
        } catch (TransactionException $failure) {
            $this->assertSame('invalid_linkage', $failure->category());
        }
        $this->assertNoAssociationOrNativeEffect($before, $saves);
    }
}
