<?php

namespace MercadoPago\Woocommerce\Tests\Gateways;

use PHPUnit\Framework\TestCase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use MercadoPago\Woocommerce\Tests\Traits\WoocommerceMock;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Gateways\PixGateway;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\RefundReconciliationLock;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use Mockery;
use WC_Meta_Data;
use WC_Order;

class OrderMetadataTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use WoocommerceMock;

    private OrderMeta $orderMetaMock;

    private \WC_Order $orderMock;

    private Logs $logsMock;

    private OrderMetadata $orderMetadata;

    private RefundReconciliationLock $refundLockMock;

    public function setUp(): void
    {
        $this->orderMetaMock = Mockery::mock(OrderMeta::class);
        $this->orderMetaMock->shouldReceive('get')->with(Mockery::any(), '_Mercado_Pago_Payment_IDs', false)->andReturn([])->byDefault();
        $this->orderMock = Mockery::mock('WC_Order');
        $this->orderMock->shouldReceive('get_id')->andReturn(1)->byDefault();

        $this->refundLockMock = Mockery::mock(RefundReconciliationLock::class);
        $this->refundLockMock->shouldReceive('acquire')
            ->andReturn(['name' => 'test-lock', 'value' => 'test-owner'])->byDefault();
        $this->refundLockMock->shouldReceive('release')->andReturn(true)->byDefault();

        $this->logsMock = Mockery::mock('MercadoPago\Woocommerce\Libraries\Logs\Logs');
        $this->logsMock->file = Mockery::mock('MercadoPago\Woocommerce\Libraries\Logs\Transports\File');
        $this->logsMock->remote = Mockery::mock('MercadoPago\Woocommerce\Libraries\Logs\Transports\Remote');

        $this->logsMock->file->shouldReceive('error')->andReturn(null)->byDefault();
        $this->logsMock->file->shouldReceive('info')->andReturn(null)->byDefault();

        $this->orderMetadata = new OrderMetadata($this->orderMetaMock, $this->logsMock, $this->refundLockMock);
    }

    /**
     * Helper method to create a properly configured logs mock
     */
    private function createLogsMock(): Logs
    {
        $logsMock = Mockery::mock('MercadoPago\Woocommerce\Libraries\Logs\Logs');
        $logsMock->file = Mockery::mock('MercadoPago\Woocommerce\Libraries\Logs\Transports\File');
        $logsMock->remote = Mockery::mock('MercadoPago\Woocommerce\Libraries\Logs\Transports\Remote');

        $logsMock->file->shouldReceive('error')->andReturn(null)->byDefault();

        return $logsMock;
    }

    public function testCreationEvidenceRequiresAValidIdentifierTimestampAndStoredHistory(): void
    {
        $timestamp = '2026-12-09T11:00:00.000Z';
        $this->orderMetaMock->shouldReceive('get')->once()->with($this->orderMock, 'PAYMENT_ID: DATE')->andReturn([]);
        $this->assertFalse($this->orderMetadata->hasCreatedPayment($this->orderMock, 'abc', $timestamp));
        $this->assertFalse($this->orderMetadata->hasCreatedPayment($this->orderMock, '41', 'yesterday'));
        $this->assertFalse($this->orderMetadata->hasCreatedPayment($this->orderMock, '41', $timestamp));
    }

    public function testGetUsedGatewayData()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, '_used_gateway')->andReturn('test_gateway');
        $result = $this->orderMetadata->getUsedGatewayData($this->orderMock);
        $this->assertEquals('test_gateway', $result);
    }

    /** @dataProvider transactionPaymentHistoryProvider */
    public function testTransactionPaymentReaderIncludesOrdersWithoutChangingLegacyReader(
        array $storedValues,
        string $history,
        array $expectedTransactions,
        array $expectedLegacy
    ): void {
        $rows = array_map(static function ($value): WC_Meta_Data {
            return new WC_Meta_Data(['key' => '_Mercado_Pago_Payment_IDs', 'value' => $value]);
        }, $storedValues);
        $this->orderMock->shouldReceive('get_meta')->twice()->with('_Mercado_Pago_Payment_IDs', false)->andReturn($rows);
        $this->orderMock->shouldReceive('get_meta')->twice()->with('PAYMENT_ID: DATE', true)->andReturn($history);
        $this->orderMock->shouldNotReceive('update_meta_data', 'save', 'save_meta_data');
        $metadata = new OrderMetadata(new OrderMeta(), $this->logsMock);

        $this->assertSame($expectedTransactions, $metadata->getTransactionPaymentIds($this->orderMock));
        $this->assertSame($expectedLegacy, $metadata->getPaymentIds($this->orderMock));
    }

    public static function transactionPaymentHistoryProvider(): array
    {
        return [
            'mixed rows preserve Orders and recover numeric history' => [
                ['123, PPPAYTESTA', ['456', 'PPPAYTESTA', 'invalid', 12.5]],
                "456: 2026-11-01T10:00:00.000-04:00,\n789: 2026-11-02T10:00:00.000-04:00,\nPPPAYOLD: 2026-11-03T10:00:00.000-04:00",
                ['123', 'PPPAYTESTA', '456', '789'],
                ['123', '456', '789'],
            ],
            'historical Payments without a current snapshot' => [
                [], "123: 2026-11-01T10:00:00.000-04:00,\n123: 2026-11-02T10:00:00.000-04:00", ['123'], ['123'],
            ],
            'Orders payments are excluded from the legacy reader' => [
                ['PPPAYTESTA'], '', ['PPPAYTESTA'], [],
            ],
            'no transaction metadata' => [[], '', [], []],
        ];
    }

    /** @dataProvider transactionOrderReferencesProvider */
    public function testTransactionOrderReaderKeepsOnlyDistinctOrderReferences(array $storedValues, array $expected): void
    {
        $rows = array_map(static function ($value): WC_Meta_Data {
            return new WC_Meta_Data(['key' => '_Mercado_Pago_Order_IDs', 'value' => $value]);
        }, $storedValues);
        $this->orderMock->shouldReceive('get_meta')->once()->with('_Mercado_Pago_Order_IDs', false)->andReturn($rows);
        $this->orderMock->shouldNotReceive('update_meta_data', 'save', 'save_meta_data');
        $metadata = new OrderMetadata(new OrderMeta(), $this->logsMock);

        $this->assertSame($expected, $metadata->getTransactionOrderIds($this->orderMock));
    }

    public static function transactionOrderReferencesProvider(): array
    {
        return [
            'mixed rows deduplicate Orders without treating payments as Orders' => [
                ['PPORDTESTA, PPORDTESTB', ['PPORDTESTA', 'PPPAYTESTA', '123', 'invalid']],
                ['PPORDTESTA', 'PPORDTESTB'],
            ],
            'no Orders metadata' => [[], []],
            'payment references cannot populate the Orders index' => [['PPPAYTESTA, 123'], []],
        ];
    }

    public function testLegacyAppendPreservesOrdersPaymentReferences(): void
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, '_Mercado_Pago_Payment_IDs', false)->andReturn(['123, PPPAYTESTA']);
        $this->orderMetaMock->shouldReceive('add')->once()->with($this->orderMock, '_Mercado_Pago_Payment_IDs', '456, PPPAYTESTA');
        $this->orderMetadata->setPaymentsIdData($this->orderMock, '456');
    }

    public function testLegacyReplacementPreservesOrdersPaymentReferences(): void
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, '_Mercado_Pago_Payment_IDs', false)->andReturn(['123, PPPAYTESTA']);
        $this->orderMetaMock->shouldReceive('update')->once()->with($this->orderMock, '_Mercado_Pago_Payment_IDs', '456, PPPAYTESTA');
        $this->assertTrue($this->orderMetadata->replacePaymentIds($this->orderMock, ['456']));
    }

    public function testSelectingTheLatestLegacyPaymentDoesNotEraseOrdersReferences(): void
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'PAYMENT_ID: DATE')
            ->andReturn("123: 2026-11-01T10:00:00.000-04:00,\n456: 2026-11-02T10:00:00.000-04:00");
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, '_Mercado_Pago_Payment_IDs', false)->andReturn(['PPPAYTESTA']);
        $this->orderMetaMock->shouldReceive('update')->once()->with($this->orderMock, '_Mercado_Pago_Payment_IDs', '456, PPPAYTESTA');
        $this->invokePrivateMethod($this->orderMetadata, 'updateLatestPaymentId', [$this->orderMock]);
    }

    public function testGetIsProductionModeData()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'is_production_mode')->andReturn(true);
        $result = $this->orderMetadata->getIsProductionModeData($this->orderMock);
        $this->assertTrue($result);
    }

    public function testGetCheckoutTypeReturnsStoredValue()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'checkout_type')->andReturn('super_token');
        $this->assertSame('super_token', $this->orderMetadata->getCheckoutType($this->orderMock));
    }

    public function testGetCheckoutTypeReturnsNullForLegacyOrder()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'checkout_type')->andReturn('');
        $this->assertNull($this->orderMetadata->getCheckoutType($this->orderMock));
    }

    public function testGetCheckoutTypeReturnsNullWhenOrderMissing()
    {
        $this->assertNull($this->orderMetadata->getCheckoutType(null));
    }

    private function metaEntry(int $id, $value): WC_Meta_Data
    {
        $meta        = Mockery::mock(WC_Meta_Data::class);
        $meta->id    = $id;
        $meta->value = $value;

        return $meta;
    }

    public function testPaymentContractAccessors()
    {
        $paymentContract = 'orders_smart_pix_v1';
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);

        $this->assertSame($paymentContract, OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);

        $this->orderMock
            ->shouldReceive('update_meta_data')
            ->with('_mp_payment_contract', $paymentContract)
            ->once();
        $this->orderMock
            ->shouldReceive('save')
            ->once();
        $this->orderMock
            ->shouldReceive('get_meta')
            ->with('_mp_payment_contract', false)
            ->once()
            ->andReturn([$this->metaEntry(1, $paymentContract)]);

        $orderMetadata->setPaymentContract($this->orderMock, $paymentContract);

        $this->assertSame($paymentContract, $orderMetadata->getPaymentContract($this->orderMock));
    }

    public function testPaymentContractRemainsAbsentForLegacyOrders()
    {
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);

        $this->orderMock
            ->shouldReceive('get_meta')
            ->with('_mp_payment_contract', false)
            ->once()
            ->andReturn([]);

        $this->assertSame('', $orderMetadata->getPaymentContract($this->orderMock));
    }

    public function testIdempotencyKeyAccessors()
    {
        $idempotencyKey = 'opaque-key';
        $orderMetadata  = new OrderMetadata(new OrderMeta(), $this->logsMock);

        $this->orderMock
            ->shouldReceive('update_meta_data')
            ->with('_mp_idempotency_key', $idempotencyKey)
            ->once();
        $this->orderMock
            ->shouldReceive('save')
            ->once();
        $this->orderMock
            ->shouldReceive('get_meta')
            ->with('_mp_idempotency_key', false)
            ->once()
            ->andReturn([$this->metaEntry(1, $idempotencyKey)]);

        $orderMetadata->setIdempotencyKey($this->orderMock, $idempotencyKey);

        $this->assertSame($idempotencyKey, $orderMetadata->getIdempotencyKey($this->orderMock));
    }

    /**
     * Reproduces the duplicate-row conflict a concurrent Smart Pix write can
     * leave behind (see SmartPixAttemptRepository): two competing rows for
     * the same key, with the earliest-persisted one (lowest id) returned
     * SECOND by `get_meta(..., false)`. `getIdempotencyKey()` must resolve
     * to the earliest row regardless of that order, or the verification
     * step in `SmartPixAttemptRepository::createOrRead()` could accept a
     * late writer's own key as "confirmed".
     */
    public function testGetIdempotencyKeyResolvesToTheEarliestRowUnderConcurrentDuplicates()
    {
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);

        $this->orderMock
            ->shouldReceive('get_meta')
            ->with('_mp_idempotency_key', false)
            ->once()
            ->andReturn([
                $this->metaEntry(9, 'persisted-later'),
                $this->metaEntry(3, 'persisted-first'),
            ]);

        $this->assertSame('persisted-first', $orderMetadata->getIdempotencyKey($this->orderMock));
    }

    public function testPersistSmartPixAttemptWritesContractAndKeyInOneCrudSave(): void
    {
        $idempotencyKey = 'attempt_aaaaaaaaaaaaaaaa';
        $orderMetadata  = new OrderMetadata(new OrderMeta(), $this->logsMock);

        $this->orderMock
            ->shouldReceive('update_meta_data')
            ->with('_mp_payment_contract', OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1)
            ->once();
        $this->orderMock
            ->shouldReceive('update_meta_data')
            ->with('_mp_idempotency_key', $idempotencyKey)
            ->once();
        $this->orderMock
            ->shouldReceive('save')
            ->once();

        $this->orderMock->shouldReceive('get_id')->once()->andReturn(321);
        \WP_Mock::userFunction('get_option', ['args' => ['_mp_store_identificator', 'WC-'], 'return' => 'WC-']);
        $this->orderMock->shouldReceive('update_meta_data')->with('_mp_smart_pix_attempt_reference', 'WC-321')->once();
        $orderMetadata->persistSmartPixAttempt($this->orderMock, $idempotencyKey);

        $this->addToAssertionCount(1);
    }

    public function testPersistSmartPixAttemptUsesTheStoreIdentificatorPrefix(): void
    {
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        \WP_Mock::userFunction('get_option', ['args' => ['_mp_store_identificator', 'WC-'], 'return' => 'STORE-']);
        $this->orderMock->shouldReceive('get_id')->once()->andReturn(321);
        $this->orderMock->shouldReceive('update_meta_data')
            ->with('_mp_payment_contract', OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1)->once();
        $this->orderMock->shouldReceive('update_meta_data')->with('_mp_idempotency_key', 'attempt_aaaaaaaaaaaaaaaa')->once();
        $this->orderMock->shouldReceive('update_meta_data')->with('_mp_smart_pix_attempt_reference', 'STORE-321')->once();
        $this->orderMock->shouldReceive('save')->once();

        $orderMetadata->persistSmartPixAttempt($this->orderMock, 'attempt_aaaaaaaaaaaaaaaa');

        $this->addToAssertionCount(1);
    }

    public function testAMissingStoredCorrelationFallsBackToTheStoreIdentificatorPrefix(): void
    {
        $metadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        \WP_Mock::userFunction('get_option', ['args' => ['_mp_store_identificator', 'WC-'], 'return' => 'STORE-']);
        $this->orderMock->shouldReceive('get_meta')->with('_mp_smart_pix_attempt_reference', true)->once()->andReturn('');
        $this->orderMock->shouldReceive('get_id')->andReturn(321);

        $this->assertSame('STORE-321', $metadata->getSmartPixAttemptReference($this->orderMock));
    }

    /** @dataProvider smartPixAttemptReferenceProvider */
    public function testReadOriginalSmartPixCorrelation($stored, string $expected): void
    {
        $metadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        $this->orderMock->shouldReceive('get_meta')->with('_mp_smart_pix_attempt_reference', true)->once()->andReturn($stored);
        $this->orderMock->shouldReceive('get_id')->andReturn(321);
        \WP_Mock::userFunction('get_option', ['args' => ['_mp_store_identificator', 'WC-'], 'return' => 'WC-']);
        $this->assertSame($expected, $metadata->getSmartPixAttemptReference($this->orderMock));
    }

    public static function smartPixAttemptReferenceProvider(): array
    {
        return [['', 'WC-321'], ['ORIGINAL_PROVIDER_ATTEMPT', 'ORIGINAL_PROVIDER_ATTEMPT'], [null, ''], [[], '']];
    }

    public function testGivenAPendingOrdersCreationWhenLinkingItThenTheReferenceAndAttemptStartAreWrittenInOneSave(): void
    {
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        $this->orderMock->shouldReceive('update_meta_data')->with('_mp_pp_order_id', 'ORDER_SYNTHETIC_001')->once();
        $this->orderMock->shouldReceive('update_meta_data')->with('_mp_pp_order_pending_since', '1760000000')->once();
        $this->orderMock->shouldReceive('save')->once();

        $orderMetadata->linkSmartPixOrder($this->orderMock, 'ORDER_SYNTHETIC_001', 1760000000);

        $this->addToAssertionCount(1);
    }

    public function testGivenALinkedAttemptWhenReadingItsStartThenThePersistedTimestampIsReturned(): void
    {
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        $this->orderMock->shouldReceive('get_meta')->with('_mp_pp_order_pending_since', true)->once()->andReturn('1760000000');

        $this->assertSame('1760000000', $orderMetadata->getPpOrderPendingSince($this->orderMock));
    }

    public function testGivenAFullSmartPixAttemptWhenEndingItThenItsStartAndTerminalFlagAreDeletedWithIt(): void
    {
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        $this->orderMock->shouldReceive('meta_exists')->andReturn(true);
        $deleted = [];
        $this->orderMock->shouldReceive('delete_meta_data')->andReturnUsing(static function (string $metaKey) use (&$deleted): void {
            $deleted[] = $metaKey;
        });
        $this->orderMock->shouldReceive('save')->once();

        $this->orderMock->shouldReceive('get_meta')->andReturn('');
        $orderMetadata->endSmartPixAttempt($this->orderMock);

        $this->assertContains('_mp_pp_order_pending_since', $deleted);
        $this->assertContains('_mp_pp_order_terminal_reported', $deleted);
        $this->assertContains('_mp_pp_order_thankyou_result_reported', $deleted);
        $this->assertContains('_mp_pp_order_id', $deleted);
        $this->assertContains('_mp_pp_payment_id', $deleted);
        $this->assertContains('_mp_order_id', $deleted);
        $this->assertContains('Mercado Pago - Order ID', $deleted);
        $this->assertContains('_mp_transaction_intent_id', $deleted);
    }

    /** @dataProvider displayedOrderIdProvider */
    public function testGivenSmartTransferWhenSavingThenCustomFieldUsesProviderOrderIdWithoutAnotherSave(string $displayed): void
    {
        $this->orderMock->shouldReceive('get_payment_method')->with('edit')->andReturn(PixGateway::ID);
        $this->orderMetaMock->shouldReceive('getEarliest')->with($this->orderMock, '_mp_payment_contract')
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, '_mp_order_id')->andReturn('ORDSYNTHETIC001');
        $this->orderMock->shouldReceive('get_meta')->with('Mercado Pago - Order ID', true, 'edit')->andReturn($displayed);
        if ($displayed === 'ORDSYNTHETIC001') {
            $this->orderMock->shouldNotReceive('update_meta_data');
        } else {
            $this->orderMock->shouldReceive('update_meta_data')->once()->with('Mercado Pago - Order ID', 'ORDSYNTHETIC001');
        }
        $this->orderMock->shouldNotReceive('save', 'save_meta_data', 'payment_complete', 'update_status', 'add_order_note');
        $this->orderMetaMock->shouldNotReceive('update', 'updateMany');

        $this->orderMetadata->prepareSmartPixOrderIdCustomField($this->orderMock);
        $this->addToAssertionCount(1);
    }

    public static function displayedOrderIdProvider(): array
    {
        return ['existing order without field' => [''], 'unchanged' => ['ORDSYNTHETIC001'], 'edited display copy' => ['DISPLAY_EDITED']];
    }

    /** @dataProvider missingProviderOrderIdProvider */
    public function testGivenNoProviderOrderIdWhenSavingThenNoPpordOrOtherIdentifierIsSubstituted($reference): void
    {
        $this->orderMock->shouldReceive('get_payment_method')->with('edit')->andReturn(PixGateway::ID);
        $this->orderMetaMock->shouldReceive('getEarliest')->with($this->orderMock, '_mp_payment_contract')
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, '_mp_order_id')->andReturn($reference);
        $this->orderMock->shouldNotReceive('update_meta_data', 'save', 'payment_complete', 'update_status');

        $this->orderMetadata->prepareSmartPixOrderIdCustomField($this->orderMock);
        $this->addToAssertionCount(1);
    }

    public static function missingProviderOrderIdProvider(): array
    {
        return [[''], ['  '], [null], [[]], [123]];
    }

    /** @dataProvider otherCustomFieldGatewayProvider */
    public function testGivenAnotherPaymentFlowWhenSavingThenItsCustomFieldsAreUnchanged(string $gateway, string $contract): void
    {
        $this->orderMock->shouldReceive('get_payment_method')->with('edit')->andReturn($gateway);
        if ($gateway === PixGateway::ID) {
            $this->orderMetaMock->shouldReceive('getEarliest')->with($this->orderMock, '_mp_payment_contract')->andReturn($contract);
        }
        $this->orderMetaMock->shouldNotReceive('get');
        $this->orderMock->shouldNotReceive('update_meta_data', 'save');

        $this->orderMetadata->prepareSmartPixOrderIdCustomField($this->orderMock);
        $this->addToAssertionCount(1);
    }

    public static function otherCustomFieldGatewayProvider(): array
    {
        return [
            [PixGateway::ID, ''], ['woo-mercado-pago-custom', OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1],
            ['cod', OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1],
        ];
    }

    public function testCreationReferencesAreSavedTogetherAndCanBeReadWithoutPaymentEffects(): void
    {
        $stored = [];
        $this->orderMock->shouldReceive('update_meta_data')->andReturnUsing(static function ($key, $value) use (&$stored): void {
            $stored[$key] = $value;
        });
        $this->orderMock->shouldReceive('get_meta')->andReturnUsing(static function ($key) use (&$stored) {
            return $stored[$key] ?? '';
        });
        $this->orderMock->shouldReceive('save')->once();
        $this->orderMock->shouldNotReceive('payment_complete', 'update_status');
        $metadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        $metadata->linkSmartPixOrder($this->orderMock, 'PPORDSYNTHETIC001', 1760000000, [
            'order_reference' => 'PPORDSYNTHETIC001', 'payment_reference' => 'PPPAYSYNTHETIC001',
            'provider_order_reference' => 'ORDSYNTHETIC001', 'transaction_intent_reference' => 'syntheticintent001',
        ]);
        $this->assertSame([
            '_mp_pp_order_id' => 'PPORDSYNTHETIC001', '_mp_pp_order_pending_since' => '1760000000',
            '_mp_pp_payment_id' => 'PPPAYSYNTHETIC001', '_mp_order_id' => 'ORDSYNTHETIC001',
            '_mp_transaction_intent_id' => 'syntheticintent001',
        ], $stored);
        $this->assertSame('PPPAYSYNTHETIC001', $metadata->getPpPaymentId($this->orderMock));
        $this->assertSame('ORDSYNTHETIC001', $metadata->getMpOrderId($this->orderMock));
        $this->assertSame('syntheticintent001', $metadata->getTransactionIntentId($this->orderMock));
    }

    /** @dataProvider invalidCreationReferencesProvider */
    public function testInvalidOrUnrelatedReferencesAreRejectedBeforeAnySave(array $changes): void
    {
        $this->orderMock->shouldNotReceive('update_meta_data', 'save');
        $metadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        $this->expectException(\InvalidArgumentException::class);
        $metadata->linkSmartPixOrder($this->orderMock, 'PPORDSYNTHETIC001', 1760000000, array_replace([
            'order_reference' => 'PPORDSYNTHETIC001', 'payment_reference' => 'PPPAYSYNTHETIC001',
        ], $changes));
    }

    public static function invalidCreationReferencesProvider(): array
    {
        return [
            'another Order' => [['order_reference' => 'PPORDOTHER001']],
            'missing payment' => [['payment_reference' => null]],
            'unknown field' => [['token' => 'SYNTHETIC_PRIVATE_PROOF']],
            'non-string intent' => [['transaction_intent_reference' => ['syntheticintent001']]],
            'control character' => [['provider_order_reference' => "ORDSYNTHETIC\n001"]],
            'oversized identifier' => [['transaction_intent_reference' => str_repeat('x', 129)]],
        ];
    }

    public function testBackfillRefusesToOverwriteAnExistingDifferentPaymentReference(): void
    {
        $this->orderMetaMock->shouldReceive('getEarliest')->with($this->orderMock, '_mp_payment_contract')
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $this->orderMetaMock->shouldReceive('get')->andReturnUsing(static function ($order, $key) {
            return [
                '_mp_payment_contract' => OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1,
                '_mp_pp_order_id' => 'PPORDSYNTHETIC001', '_mp_pp_payment_id' => 'PPPAYOTHER001',
            ][$key] ?? '';
        });
        $this->orderMetaMock->shouldNotReceive('updateMany');
        $this->orderMock->shouldNotReceive('update_meta_data', 'save', 'payment_complete', 'update_status');
        $this->expectException(\InvalidArgumentException::class);
        $this->orderMetadata->persistSmartPixReferences($this->orderMock, [
            'order_reference' => 'PPORDSYNTHETIC001', 'payment_reference' => 'PPPAYSYNTHETIC001',
        ]);
    }

    /** @dataProvider invalidReferenceContextProvider */
    public function testBackfillIsRefusedOutsideALinkedSmartPixAttempt(?string $contract, $linked): void
    {
        $this->orderMetaMock->shouldReceive('getEarliest')->with($this->orderMock, '_mp_payment_contract')
            ->andReturn($contract);
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, '_mp_pp_order_id')->andReturn($linked);
        $this->orderMetaMock->shouldNotReceive('updateMany');
        $this->orderMock->shouldNotReceive('update_meta_data', 'save', 'payment_complete', 'update_status');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid Smart Pix reference context.');

        $this->orderMetadata->persistSmartPixReferences($this->orderMock, [
            'order_reference' => 'PPORDSYNTHETIC001', 'payment_reference' => 'PPPAYSYNTHETIC001',
        ]);
    }

    public static function invalidReferenceContextProvider(): array
    {
        return [
            'conventional Pix order' => ['', 'PPORDSYNTHETIC001'],
            'unlinked Smart Pix attempt' => [OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1, ''],
            'missing link' => [OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1, null],
        ];
    }

    public function testBackfillAddsOnlyTheCorrelatedReferencesWithoutResettingTheAttemptClock(): void
    {
        $this->orderMetaMock->shouldReceive('getEarliest')->with($this->orderMock, '_mp_payment_contract')
            ->andReturn(OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $this->orderMetaMock->shouldReceive('get')->andReturnUsing(static function ($order, $key) {
            return $key === '_mp_pp_order_id' ? 'PPORDSYNTHETIC001' : '';
        });
        $this->orderMetaMock->shouldReceive('updateMany')->with($this->orderMock, [
            '_mp_pp_order_id' => 'PPORDSYNTHETIC001', '_mp_pp_payment_id' => 'PPPAYSYNTHETIC001',
            '_mp_order_id' => 'ORDSYNTHETIC001', '_mp_transaction_intent_id' => 'syntheticintent001',
        ])->once();
        $this->orderMock->shouldNotReceive('payment_complete', 'update_status', 'add_order_note');
        $this->orderMetadata->persistSmartPixReferences($this->orderMock, [
            'order_reference' => 'PPORDSYNTHETIC001', 'payment_reference' => 'PPPAYSYNTHETIC001',
            'provider_order_reference' => 'ORDSYNTHETIC001', 'transaction_intent_reference' => 'syntheticintent001',
        ]);
        $this->addToAssertionCount(1);
    }

    public function testGivenAnObservedSmartPixAttemptWhenEndingItThenEveryObservationIsDeletedWithIt(): void
    {
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        $this->orderMock->shouldReceive('meta_exists')->andReturn(true);
        $deleted = [];
        $this->orderMock->shouldReceive('delete_meta_data')->andReturnUsing(static function (string $metaKey) use (&$deleted): void {
            $deleted[] = $metaKey;
        });
        $this->orderMock->shouldReceive('save')->once();

        $this->orderMock->shouldReceive('get_meta')->andReturn('');
        $orderMetadata->endSmartPixAttempt($this->orderMock);

        foreach (
            [
                '_mp_pp_order_status', '_mp_pp_order_status_detail', '_mp_pp_payment_status',
                '_mp_pp_payment_status_detail', '_mp_pp_order_total_failed', '_mp_pp_payment_id',
            ] as $metaKey
        ) {
            $this->assertContains($metaKey, $deleted);
        }
    }

    public function testGivenAPreviousSmartPixAttemptWhenEndingItThenOnlyItsStoredKeysAreDeletedInOneSave(): void
    {
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        $stored = ['_mp_payment_contract', '_mp_idempotency_key', '_mp_pp_order_id'];
        $this->orderMock->shouldReceive('meta_exists')->andReturnUsing(
            static fn(string $metaKey): bool => in_array($metaKey, $stored, true)
        );
        foreach ($stored as $metaKey) {
            $this->orderMock->shouldReceive('delete_meta_data')->with($metaKey)->once();
        }
        $this->orderMock->shouldReceive('save')->once();

        $this->orderMock->shouldReceive('get_meta')->andReturn('');
        $orderMetadata->endSmartPixAttempt($this->orderMock);

        $this->addToAssertionCount(1);
    }

    public function testGivenNoSmartPixAttemptWhenEndingItThenTheOrderIsNotSaved(): void
    {
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        $this->orderMock->shouldReceive('meta_exists')->andReturn(false);
        $this->orderMock->shouldNotReceive('delete_meta_data', 'save');

        $this->orderMock->shouldReceive('get_meta')->andReturn('');
        $orderMetadata->endSmartPixAttempt($this->orderMock);

        $this->addToAssertionCount(1);
    }

    /** @param array<string, mixed> $meta Single values, also served as one row to multi-row reads. */
    private function stubMeta(array $meta): void
    {
        $this->orderMock->shouldReceive('get_meta')->andReturnUsing(function ($key, $single = true) use ($meta) {
            if ($single !== false) {
                return $meta[$key] ?? '';
            }
            return array_key_exists($key, $meta) ? [$this->metaEntry(1, $meta[$key])] : [];
        });
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed> Written meta, by key
     */
    private function endAttemptWith(array $meta): array
    {
        $written = [];
        $this->stubMeta($meta);
        $this->orderMock->shouldReceive('meta_exists')->andReturnUsing(static function ($key) use (&$meta): bool {
            return array_key_exists($key, $meta);
        });
        $this->orderMock->shouldReceive('update_meta_data')->andReturnUsing(static function ($key, $value) use (&$written): void {
            $written[$key] = $value;
        });
        $this->orderMock->shouldReceive('delete_meta_data')->andReturnNull();
        $this->orderMock->shouldReceive('save')->andReturnNull();
        $this->orderMock->shouldReceive('get_id')->andReturn(321);

        (new OrderMetadata(new OrderMeta(), $this->logsMock))->endSmartPixAttempt($this->orderMock);

        return $written;
    }

    public function testGivenAnAdmittedCreateWithoutAnswerWhenEndingTheAttemptThenItStaysTraceable(): void
    {
        $written = $this->endAttemptWith([
            '_mp_payment_contract' => OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1,
            '_mp_idempotency_key' => 'attempt_aaaaaaaaaaaaaaaa',
            '_mp_smart_pix_attempt_reference' => 'STORE-321',
            '_mp_smart_pix_creation_started' => str_repeat('a', 64),
        ]);

        $this->assertSame([
            '_mp_smart_pix_superseded_key' => 'attempt_aaaaaaaaaaaaaaaa',
            '_mp_smart_pix_superseded_reference' => 'STORE-321',
        ], $written);
    }

    /** @dataProvider resolvedAttemptProvider */
    public function testGivenAResolvedAttemptWhenEndingItThenNothingIsPreserved(array $meta): void
    {
        $this->assertSame([], $this->endAttemptWith($meta));
    }

    public static function resolvedAttemptProvider(): array
    {
        $base = [
            '_mp_payment_contract' => OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1,
            '_mp_idempotency_key' => 'attempt_aaaaaaaaaaaaaaaa',
            '_mp_smart_pix_attempt_reference' => 'WC-321',
            '_mp_smart_pix_creation_started' => str_repeat('a', 64),
        ];
        return [
            'linked Order' => [$base + ['_mp_pp_order_id' => 'PPORDSYNTHETIC001']],
            'known provider failure' => [$base + ['_mp_smart_pix_creation_failure' => str_repeat('a', 64) . ':validation']],
            'never dispatched' => [array_diff_key($base, ['_mp_smart_pix_creation_started' => true])],
        ];
    }

    public function testGivenAnotherGatewayAfterAnUnansweredCreateThenTheActiveAttemptIsSuperseded(): void
    {
        $meta = [
            '_mp_payment_contract' => OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1,
            '_mp_idempotency_key' => 'attempt_aaaaaaaaaaaaaaaa',
            '_mp_smart_pix_attempt_reference' => 'WC-321',
            '_mp_smart_pix_creation_started' => str_repeat('a', 64),
        ];
        $this->stubMeta($meta);
        $this->orderMock->shouldReceive('get_payment_method')->with('edit')->andReturn('woo-mercado-pago-custom');

        $this->assertSame(
            ['attempt_key' => 'attempt_aaaaaaaaaaaaaaaa', 'attempt_reference' => 'WC-321'],
            (new OrderMetadata(new OrderMeta(), $this->logsMock))->getSupersededSmartPixAttempt($this->orderMock)
        );
    }

    public function testGivenAnUnansweredCreateWhenAnotherMethodPaysThenTheContractEndsAndTheLateOrderStaysReviewable(): void
    {
        $meta = [
            '_mp_payment_contract' => OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1,
            '_mp_idempotency_key' => 'attempt_aaaaaaaaaaaaaaaa',
            '_mp_smart_pix_attempt_reference' => 'WC-321',
            '_mp_smart_pix_creation_started' => str_repeat('a', 64),
        ];
        $this->orderMock->shouldReceive('get_meta')->andReturnUsing(function ($key, $single = true) use (&$meta) {
            if ($single !== false) {
                return $meta[$key] ?? '';
            }
            return array_key_exists($key, $meta) ? [$this->metaEntry(1, $meta[$key])] : [];
        });
        $this->orderMock->shouldReceive('meta_exists')->andReturnUsing(static function ($key) use (&$meta): bool {
            return array_key_exists($key, $meta);
        });
        $this->orderMock->shouldReceive('update_meta_data')->andReturnUsing(static function ($key, $value) use (&$meta): void {
            $meta[$key] = $value;
        });
        $this->orderMock->shouldReceive('delete_meta_data')->andReturnUsing(static function ($key) use (&$meta): void {
            unset($meta[$key]);
        });
        $this->orderMock->shouldReceive('save')->andReturnNull();
        $this->orderMock->shouldReceive('get_id')->andReturn(321);
        $this->orderMock->shouldReceive('get_payment_method')->with('edit')->andReturn('woo-mercado-pago-custom');
        $metadata = new OrderMetadata(new OrderMeta(), $this->logsMock);

        // AbstractGateway::process_payment ends the attempt before the card payment is processed.
        $metadata->endSmartPixAttempt($this->orderMock);

        // The card notification is no longer skipped as a Smart Pix contract (OrderStatus::processStatus).
        $this->assertSame('', $metadata->getPaymentContract($this->orderMock));
        // A late Smart Pix Order of that attempt is still recognized for manual review.
        $this->assertSame(
            ['attempt_key' => 'attempt_aaaaaaaaaaaaaaaa', 'attempt_reference' => 'WC-321'],
            $metadata->getSupersededSmartPixAttempt($this->orderMock)
        );
    }

    public function testGivenAPreservedSupersededAttemptThenItIsReturnedWithoutReadingTheActiveAttempt(): void
    {
        $this->stubMeta([
            '_mp_smart_pix_superseded_key' => 'attempt_aaaaaaaaaaaaaaaa',
            '_mp_smart_pix_superseded_reference' => 'STORE-321',
        ]);
        // The preserved attempt wins even after the buyer switched back to Pix.
        $this->orderMock->shouldNotReceive('get_payment_method');

        $this->assertSame(
            ['attempt_key' => 'attempt_aaaaaaaaaaaaaaaa', 'attempt_reference' => 'STORE-321'],
            (new OrderMetadata(new OrderMeta(), $this->logsMock))->getSupersededSmartPixAttempt($this->orderMock)
        );
    }

    public function testGivenTheSameLateOrderTwiceThenItIsRecordedOnce(): void
    {
        $settled = '';
        $this->orderMock->shouldReceive('get_meta')->with('_mp_smart_pix_superseded_settled', true)
            ->andReturnUsing(static function () use (&$settled) {
                return $settled;
            });
        $this->orderMock->shouldReceive('update_meta_data')->with('_mp_smart_pix_superseded_settled', 'PPORDSYNTHETIC001')
            ->once()->ordered()->andReturnUsing(static function ($key, $value) use (&$settled): void {
                $settled = $value;
            });
        $this->orderMock->shouldReceive('update_meta_data')
            ->with('_mp_pp_order_reconcile_state', OrderMetadata::PP_ORDER_RECONCILE_STATE_MANUAL_REVIEW)
            ->once()->ordered();
        // One save for both keys: the marker never lands without the manual review.
        $this->orderMock->shouldReceive('save')->once()->ordered();
        $metadata = new OrderMetadata(new OrderMeta(), $this->logsMock);

        $this->assertFalse($metadata->isSupersededSmartPixSettled($this->orderMock, 'PPORDSYNTHETIC001'));
        $metadata->settleSupersededSmartPixReview($this->orderMock, 'PPORDSYNTHETIC001');
        $this->assertTrue($metadata->isSupersededSmartPixSettled($this->orderMock, 'PPORDSYNTHETIC001'));
    }

    /**
     * @testWith ["setPpOrderId", "getPpOrderId", "_mp_pp_order_id", "pp-order-123"]
     *           ["setPpOrderStatus", "getPpOrderStatus", "_mp_pp_order_status", "status-value"]
     *           ["setPpOrderStatusDetail", "getPpOrderStatusDetail", "_mp_pp_order_status_detail", "status-detail"]
     *           ["setPpOrderEventFingerprint", "getPpOrderEventFingerprint", "_mp_pp_order_event_fingerprint", "fingerprint-123"]
     *           ["setPpOrderReconcileState", "getPpOrderReconcileState", "_mp_pp_order_reconcile_state", "scheduled"]
     *           ["setPpOrderTerminalReported", "getPpOrderTerminalReported", "_mp_pp_order_terminal_reported", "approved"]
     *           ["setPpOrderThankyouResultReported", "getPpOrderThankyouResultReported", "_mp_pp_order_thankyou_result_reported", "rejected"]
     */
    public function testSmartPixMetadataAccessors(string $setter, string $getter, string $metaKey, string $value)
    {
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);

        $this->orderMock
            ->shouldReceive('update_meta_data')
            ->with($metaKey, $value)
            ->once();
        $this->orderMock
            ->shouldReceive('save')
            ->once();
        $this->orderMock
            ->shouldReceive('get_meta')
            ->with($metaKey, true)
            ->once()
            ->andReturn($value);

        $orderMetadata->{$setter}($this->orderMock, $value);

        $this->assertSame($value, $orderMetadata->{$getter}($this->orderMock));
    }

    public function testGivenAPersistedSmartPixObservationWhenReadingItThenThePaymentFactsAndFailedTotalAreReturned(): void
    {
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock);
        $stored        = [];

        $this->orderMock->shouldReceive('update_meta_data')->andReturnUsing(
            static function (string $metaKey, $value) use (&$stored): void {
                $stored[$metaKey] = $value;
            }
        );
        $this->orderMock->shouldReceive('save')->once();
        $this->orderMock->shouldReceive('get_meta')->andReturnUsing(
            static function (string $metaKey) use (&$stored) {
                return $stored[$metaKey] ?? '';
            }
        );

        $orderMetadata->persistSmartPixObservation($this->orderMock, [
            'order_status'          => 'processed',
            'order_status_detail'   => 'accredited',
            'payment_status'        => 'processed',
            'payment_status_detail' => 'accredited',
            'total_failed'          => '0.00',
            'payment_id'            => 'PPPAYSYNTHETIC001',
            'payment_reference'     => 'ORDSYNTHETIC001',
        ]);

        $this->assertSame('processed', $orderMetadata->getPpPaymentStatus($this->orderMock));
        $this->assertSame('accredited', $orderMetadata->getPpPaymentStatusDetail($this->orderMock));
        $this->assertSame('0.00', $orderMetadata->getPpOrderTotalFailed($this->orderMock));
    }

    public function testPpOrderReconcileStateConstantsMatchAllowList()
    {
        $this->assertSame('scheduled', OrderMetadata::PP_ORDER_RECONCILE_STATE_SCHEDULED);
        $this->assertSame('waiting', OrderMetadata::PP_ORDER_RECONCILE_STATE_WAITING);
        $this->assertSame('terminal', OrderMetadata::PP_ORDER_RECONCILE_STATE_TERMINAL);
        $this->assertSame('manual_review', OrderMetadata::PP_ORDER_RECONCILE_STATE_MANUAL_REVIEW);
    }

    public function testPpOrderEventCursorIsNotDeclaredWithoutOfficialContract()
    {
        $constants = (new \ReflectionClass(OrderMetadata::class))->getConstants();

        $this->assertNotContains('_mp_pp_order_event_cursor', $constants, true);
    }

    public function testGetDiscountData()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'Mercado Pago: discount')->andReturn(10);
        $result = $this->orderMetadata->getDiscountData($this->orderMock);
        $this->assertEquals(10, $result);
    }

    public function testGetCommissionData()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'Mercado Pago: commission')->andReturn(5);
        $result = $this->orderMetadata->getCommissionData($this->orderMock);
        $this->assertEquals(5, $result);
    }

    public function testGetInstallmentsMeta()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_installments')->andReturn(12);
        $result = $this->orderMetadata->getInstallmentsMeta($this->orderMock);
        $this->assertEquals(12, $result);
    }

    public function testGetTransactionDetailsMeta()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_transaction_details')->andReturn('details');
        $result = $this->orderMetadata->getTransactionDetailsMeta($this->orderMock);
        $this->assertEquals('details', $result);
    }

    public function testGetTransactionAmountMeta()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_transaction_amount')->andReturn(100.00);
        $result = $this->orderMetadata->getTransactionAmountMeta($this->orderMock);
        $this->assertEquals(100.00, $result);
    }

    public function testGetTotalPaidAmountMeta()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_total_paid_amount')->andReturn(95.00);
        $result = $this->orderMetadata->getTotalPaidAmountMeta($this->orderMock);
        $this->assertEquals(95.00, $result);
    }

    public function testGetPaymentsIdMeta()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, '_Mercado_Pago_Payment_IDs', true)->andReturn('123');
        $result = $this->orderMetadata->getPaymentsIdMeta($this->orderMock);
        $this->assertEquals('123', $result);
    }

    public function testGetPaymentIdsNormalizesAllStoredMetadataEntries(): void
    {
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', false)
            ->andReturn([
                new \WC_Meta_Data([
                    'key' => '_Mercado_Pago_Payment_IDs',
                    'value' => '123, 456',
                ]),
                new \WC_Meta_Data([
                    'key' => '_Mercado_Pago_Payment_IDs',
                    'value' => '456',
                ]),
                new \WC_Meta_Data([
                    'key' => '_Mercado_Pago_Payment_IDs',
                    'value' => 'invalid',
                ]),
            ]);
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'PAYMENT_ID: DATE')
            ->andReturn('');

        $this->assertSame(['123', '456'], $this->orderMetadata->getPaymentIds($this->orderMock));
    }

    public function testGetPaymentIdsNormalizesLegacyScalarMetadata(): void
    {
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', false)
            ->andReturn('123, 456');
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'PAYMENT_ID: DATE')
            ->andReturn('');

        $this->assertSame(['123', '456'], $this->orderMetadata->getPaymentIds($this->orderMock));
    }

    public function testGetPaymentIdsIncludesPreviousDirectPaymentAttempts(): void
    {
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', false)
            ->andReturn('200');
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'PAYMENT_ID: DATE')
            ->andReturn(
                "100: 2026-10-05T10:00:00.000-03:00,\n"
                . "200: 2026-10-05T10:05:00.000-03:00,\n"
                . 'invalid: 2026-10-05T10:10:00.000-03:00'
            );

        $this->assertSame(['200', '100'], $this->orderMetadata->getPaymentIds($this->orderMock));
    }

    public function testReplacePaymentIdsIgnoresUnsupportedNestedValues(): void
    {
        $this->orderMetaMock->shouldReceive('update')
            ->once()
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', '123, 456');

        $this->assertTrue(
            $this->orderMetadata->replacePaymentIds(
                $this->orderMock,
                [['123', new \stdClass(), 456], new \stdClass()]
            )
        );
    }

    public function testReplacePaymentIdsPersistsNormalizedSnapshot(): void
    {
        $this->orderMetaMock->shouldReceive('update')
            ->once()
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', '123, 456');

        $this->assertTrue(
            $this->orderMetadata->replacePaymentIds($this->orderMock, ['123', '456', '123', 'invalid'])
        );
    }

    public function testReplacePaymentIdsRejectsSnapshotWithoutValidIdentifiers(): void
    {
        $this->orderMetaMock->shouldNotReceive('update');

        $this->assertFalse($this->orderMetadata->replacePaymentIds($this->orderMock, ['', 'invalid']));
    }

    public function testGetPreferenceIdsNormalizesAndDeduplicatesStoredValues(): void
    {
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, OrderMetadata::PREFERENCE_IDS, false)
            ->andReturn([
                new \WC_Meta_Data([
                    'key' => OrderMetadata::PREFERENCE_IDS,
                    'value' => ['123456789-first', '123456789-first'],
                ]),
                new \WC_Meta_Data([
                    'key' => OrderMetadata::PREFERENCE_IDS,
                    'value' => '123456789_second',
                ]),
                new \WC_Meta_Data([
                    'key' => OrderMetadata::PREFERENCE_IDS,
                    'value' => 'invalid preference',
                ]),
            ]);

        $this->assertSame(
            ['123456789-first', '123456789_second'],
            $this->orderMetadata->getPreferenceIds($this->orderMock)
        );
    }

    public function testGetPreferenceIdsNormalizesLegacyCommaSeparatedMetadata(): void
    {
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, OrderMetadata::PREFERENCE_IDS, false)
            ->andReturn([
                new \WC_Meta_Data([
                    'key' => OrderMetadata::PREFERENCE_IDS,
                    'value' => '123456789-first, 123456789_second, 123456789-first',
                ]),
            ]);

        $this->assertSame(
            ['123456789-first', '123456789_second'],
            $this->orderMetadata->getPreferenceIds($this->orderMock)
        );
    }

    public function testGetPreferenceIdsRejectsUnsupportedMetadataType(): void
    {
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, OrderMetadata::PREFERENCE_IDS, false)
            ->andReturn([
                new \WC_Meta_Data([
                    'key' => OrderMetadata::PREFERENCE_IDS,
                    'value' => 123456789,
                ]),
            ]);

        $this->assertSame([], $this->orderMetadata->getPreferenceIds($this->orderMock));
    }

    public function testAddPreferenceIdPreservesMultipleAttempts(): void
    {
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, OrderMetadata::PREFERENCE_IDS, false)
            ->andReturn([], [
                new \WC_Meta_Data([
                    'key' => OrderMetadata::PREFERENCE_IDS,
                    'value' => '123456789-first',
                ]),
            ]);
        $this->orderMetaMock->shouldReceive('add')
            ->once()
            ->with($this->orderMock, OrderMetadata::PREFERENCE_IDS, '123456789-first');
        $this->orderMetaMock->shouldReceive('add')
            ->once()
            ->with($this->orderMock, OrderMetadata::PREFERENCE_IDS, '123456789-second');
        $this->orderMetaMock->shouldNotReceive('update');
        $this->orderMock->shouldReceive('save')->twice();

        $this->assertTrue($this->orderMetadata->addPreferenceId($this->orderMock, '123456789-first'));
        $this->assertTrue($this->orderMetadata->addPreferenceId($this->orderMock, '123456789-second'));
    }

    public function testAddPreferenceIdPreservesConcurrentAppendsFromStaleSnapshots(): void
    {
        $persistedPreferenceIds = [];
        $firstOrder = $this->concurrentPreferenceOrder($persistedPreferenceIds);
        $secondOrder = $this->concurrentPreferenceOrder($persistedPreferenceIds);
        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock, $this->refundLockMock);

        $this->assertTrue($orderMetadata->addPreferenceId($firstOrder, '123456789-first'));
        $this->assertTrue($orderMetadata->addPreferenceId($secondOrder, '123456789-second'));
        $this->assertSame(
            ['123456789-first', '123456789-second'],
            $persistedPreferenceIds
        );
    }

    public function testAddPreferenceIdDoesNotDuplicateExistingAttempt(): void
    {
        $this->orderMetaMock->shouldReceive('get')
            ->once()
            ->with($this->orderMock, OrderMetadata::PREFERENCE_IDS, false)
            ->andReturn([
                new \WC_Meta_Data([
                    'key' => OrderMetadata::PREFERENCE_IDS,
                    'value' => '123456789-existing',
                ]),
            ]);
        $this->orderMetaMock->shouldNotReceive('add');
        $this->orderMetaMock->shouldNotReceive('update');
        $this->orderMock->shouldNotReceive('save');

        $this->assertFalse($this->orderMetadata->addPreferenceId($this->orderMock, '123456789-existing'));
    }

    public function testAddPreferenceIdRejectsInvalidValueWithoutWritingMetadata(): void
    {
        $this->orderMetaMock->shouldNotReceive('get');
        $this->orderMetaMock->shouldNotReceive('add');
        $this->orderMetaMock->shouldNotReceive('update');
        $this->orderMock->shouldNotReceive('save');

        $this->assertFalse($this->orderMetadata->addPreferenceId($this->orderMock, 'invalid preference'));
        $this->assertFalse($this->orderMetadata->addPreferenceId($this->orderMock, ''));
    }

    private function concurrentPreferenceOrder(array &$persistedPreferenceIds): WC_Order
    {
        $pendingPreferenceIds = [];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_meta')
            ->once()
            ->with(OrderMetadata::PREFERENCE_IDS, false)
            ->andReturn([]);
        $order->shouldReceive('add_meta_data')
            ->once()
            ->andReturnUsing(
                static function (string $key, string $value) use (&$pendingPreferenceIds): void {
                    $pendingPreferenceIds[] = $value;
                }
            );
        $order->shouldReceive('save')
            ->once()
            ->andReturnUsing(
                static function () use (&$persistedPreferenceIds, &$pendingPreferenceIds): void {
                    array_push($persistedPreferenceIds, ...$pendingPreferenceIds);
                }
            );

        return $order;
    }

    public function testGetTicketTransactionDetailsMeta()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, '_transaction_details_ticket')->andReturn('ticket_details');
        $result = $this->orderMetadata->getTicketTransactionDetailsMeta($this->orderMock);
        $this->assertEquals('ticket_details', $result);
    }

    public function testGetPixQrBase64Meta()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_pix_qr_base64')->andReturn('base64string');
        $result = $this->orderMetadata->getPixQrBase64Meta($this->orderMock);
        $this->assertEquals('base64string', $result);
    }

    public function testGetPixQrCodeMeta()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_pix_qr_code')->andReturn('qrcode');
        $result = $this->orderMetadata->getPixQrCodeMeta($this->orderMock);
        $this->assertEquals('qrcode', $result);
    }

    public function testGetPixExpirationDateData()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'checkout_pix_date_expiration')->andReturn('2023-12-31');
        $result = $this->orderMetadata->getPixExpirationDateData($this->orderMock);
        $this->assertEquals('2023-12-31', $result);
    }

    public function testGetPixOnMeta()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'pix_on')->andReturn(true);
        $result = $this->orderMetadata->getPixOnMeta($this->orderMock);
        $this->assertTrue($result);
    }

    public function testHasConventionalPixPaymentWhenAPixQrWasIssuedThroughPayments(): void
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'pix_on')->andReturn('1');
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', false)
            ->andReturn('123456789');
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'PAYMENT_ID: DATE')
            ->andReturn('');

        $this->assertTrue($this->orderMetadata->hasConventionalPixPayment($this->orderMock));
    }

    public function testGetPaymentBlocks()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'blocks_payment')->andReturn('blocked');
        $result = $this->orderMetadata->getPaymentBlocks($this->orderMock);
        $this->assertEquals('blocked', $result);
    }

    public function testSetUsedGatewayData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, '_used_gateway', 'test_gateway')->once();
        $this->orderMetadata->setUsedGatewayData($this->orderMock, 'test_gateway');
    }

    public function testSetIsProductionModeData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'is_production_mode', true)->once();
        $this->orderMetadata->setIsProductionModeData($this->orderMock, true);
    }

    public function testSetDiscountData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'Mercado Pago: discount', 10)->once();
        $this->orderMetadata->setDiscountData($this->orderMock, 10);
    }

    public function testSetCommissionData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'Mercado Pago: commission', 5)->once();
        $this->orderMetadata->setCommissionData($this->orderMock, 5);
    }

    public function testSetInstallmentsData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_installments', 12)->once();
        $this->orderMetadata->setInstallmentsData($this->orderMock, 12);
    }

    public function testSetTransactionDetailsData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_transaction_details', 'details')->once();
        $this->orderMetadata->setTransactionDetailsData($this->orderMock, 'details');
    }

    public function testSetTransactionAmountData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_transaction_amount', 100.00)->once();
        $this->orderMetadata->setTransactionAmountData($this->orderMock, 100.00);
    }

    public function testSetTotalPaidAmountData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_total_paid_amount', 95.00)->once();
        $this->orderMetadata->setTotalPaidAmountData($this->orderMock, 95.00);
    }

    public function testSetPaymentsIdData()
    {
        $this->orderMetaMock->shouldReceive('add')->with($this->orderMock, '_Mercado_Pago_Payment_IDs', '123')->once();
        $this->orderMetadata->setPaymentsIdData($this->orderMock, '123');
    }

    public function testSetTicketTransactionDetailsData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, '_transaction_details_ticket', 'ticket_details')->once();
        $this->orderMetadata->setTicketTransactionDetailsData($this->orderMock, 'ticket_details');
    }

    public function testSetPixQrBase64Data()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_pix_qr_base64', 'base64string')->once();
        $this->orderMetadata->setPixQrBase64Data($this->orderMock, 'base64string');
    }

    public function testSetPixQrCodeData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_pix_qr_code', 'qrcode')->once();
        $this->orderMetadata->setPixQrCodeData($this->orderMock, 'qrcode');
    }

    public function testSetPixExpirationDateData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'checkout_pix_date_expiration', '2023-12-31')->once();
        $this->orderMetadata->setPixExpirationDateData($this->orderMock, '2023-12-31');
    }

    public function testSetPixOnData()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'pix_on', true)->once();
        $this->orderMetadata->setPixOnData($this->orderMock, true);
    }

    /**
     * Test setCurrencyRatioData method behavior
     *
     * GIVEN an order and a currency ratio value
     * WHEN setCurrencyRatioData is called
     * THEN it should update order metadata with currency ratio and save the order
     */
    public function testSetCurrencyRatioData()
    {
        // Given - Mock the order metadata update and save operations
        $currencyRatio = 3.85;

        $this->orderMetaMock
            ->shouldReceive('update')
            ->with($this->orderMock, '_currency_ratio', $currencyRatio)
            ->once();

        $this->orderMock
            ->shouldReceive('save')
            ->once();

        // When - Call setCurrencyRatioData
        $result = $this->orderMetadata->setCurrencyRatioData($this->orderMock, $currencyRatio);

        // Then - Verify the method completes successfully
        $this->assertNull($result);
    }

    /**
     * Test setCurrencyRatioData with different data types
     *
     * @testWith [1.0]
     *           [2.5]
     *           [0.5]
     *           [10]
     *           ["3.75"]
     */
    public function testSetCurrencyRatioDataWithDifferentTypes($ratioValue)
    {
        // Given - Mock the order metadata update and save operations
        $this->orderMetaMock
            ->shouldReceive('update')
            ->with($this->orderMock, '_currency_ratio', $ratioValue)
            ->once();

        $this->orderMock
            ->shouldReceive('save')
            ->once();

        // When - Call setCurrencyRatioData with different value types
        $result = $this->orderMetadata->setCurrencyRatioData($this->orderMock, $ratioValue);

        // Then - Verify the method handles different types correctly
        $this->assertNull($result);
    }

    public function testMarkPaymentAsBlocks()
    {
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'blocks_payment', 'blocked')->once();
        $this->orderMetadata->markPaymentAsBlocks($this->orderMock, 'blocked');
    }

    public function testSetCustomMetadata()
    {
        $data = [
            'installments' => 12,
            'transaction_details' => [
                'installment_amount' => 100.00,
                'total_paid_amount' => 1200.00
            ],
            'transaction_amount' => 1200.00,
            'id' => '123',
            'date_created' => '2024-03-20T10:00:00.000-04:00'
        ];

        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_installments', 12.0)->once();
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_transaction_details', 100.0)->once();
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_transaction_amount', 1200.0)->once();
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_total_paid_amount', 1200.0)->once();

        // Mock the updatePaymentsOrderMetadata method calls
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, '_Mercado_Pago_Payment_IDs', true)->andReturn(null);
        $this->orderMetaMock->shouldReceive('add')->with($this->orderMock, '_Mercado_Pago_Payment_IDs', '123')->twice();
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'PAYMENT_ID: DATE')->andReturn('', '123: 2024-03-20T10:00:00.000-04:00');
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'PAYMENT_ID: DATE', '123: 2024-03-20T10:00:00.000-04:00')->once();

        // Mock the setMercadoPagoPaymentId method calls
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'Mercado Pago - Payment 123')->andReturn(null);
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'Mercado Pago - Payment 123', Mockery::any())->once();

        $this->orderMock->shouldReceive('save')->once();

        $this->orderMetadata->setCustomMetadata($this->orderMock, $data);
    }

    public function testSetSupertokenMetadata()
    {
        $data = [
            'installments' => 12,
            'transaction_details' => [
                'installment_amount' => 100.00,
                'total_paid_amount' => 1200.00
            ],
            'transaction_amount' => 1200.00,
            'id' => '123'
        ];

        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_installments', 12.0)->once();
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_transaction_details', 100.0)->once();
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_transaction_amount', 1200.0)->once();
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'mp_total_paid_amount', 1200.0)->once();


        // Mock the updatePaymentsOrderMetadata method calls - setSupertokenMetadata passes ['id' => $data['id']]
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, '_Mercado_Pago_Payment_IDs', true)->andReturn(null);
        $this->orderMetaMock->shouldReceive('add')->with($this->orderMock, '_Mercado_Pago_Payment_IDs', '123')->twice();
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'PAYMENT_ID: DATE')->andReturn('');
        // formatPaymentDetail will return empty string because no date_created exists in ['id' => '123']
        // No update to PAYMENT_ID: DATE since paymentDetailValue will be empty

        // Mock the setMercadoPagoPaymentId method calls
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'Mercado Pago - Payment 123')->andReturn(null);
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'Mercado Pago - Payment 123', Mockery::any())->once();

        // Mock the setCheckoutDetails method calls
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'checkout', 'test_checkout')->once();
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, 'checkout_type', 'test_checkout_type')->once();

        $this->orderMock->shouldReceive('save')->once();

        // Mock the transactionMetadata object
        $transactionMetadata = Mockery::mock();
        $transactionMetadata->checkout = 'test_checkout';
        $transactionMetadata->checkout_type = 'test_checkout_type';

        $this->orderMetadata->setSupertokenMetadata($this->orderMock, $data, $transactionMetadata);
    }

    public function testGetSyncCronErrorCountValueReturnsZeroWhenErrorCountIsNull()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_sync_order_error_count')->andReturn(null);
        $result = $this->invokePrivateMethod($this->orderMetadata, 'getSyncCronErrorCountValue', [$this->orderMock]);
        $this->assertEquals(0, $result);
    }

    public function testGetSyncCronErrorCountValueReturnsZeroWhenErrorCountIsEmpty()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_sync_order_error_count')->andReturn('');
        $result = $this->invokePrivateMethod($this->orderMetadata, 'getSyncCronErrorCountValue', [$this->orderMock]);
        $this->assertEquals(0, $result);
    }

    public function testGetSyncCronErrorCountValueReturnsErrorCountWhenNotEmpty()
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_sync_order_error_count')->andReturn(3);
        $result = $this->invokePrivateMethod($this->orderMetadata, 'getSyncCronErrorCountValue', [$this->orderMock]);
        $this->assertEquals(3, $result);
    }

    public function testIncrementSyncCronErrorCountAddsTheFirstErrorAndSavesTheOrder(): void
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_sync_order_error_count')->andReturn('');
        $this->orderMetaMock->shouldReceive('add')->once()->with($this->orderMock, 'mp_sync_order_error_count', 1);
        $this->orderMetaMock->shouldNotReceive('update');
        $this->orderMock->shouldReceive('save')->once();

        $this->orderMetadata->incrementSyncCronErrorCount($this->orderMock);

        $this->addToAssertionCount(1);
    }

    public function testIncrementSyncCronErrorCountUpdatesAnExistingCountAndSavesTheOrder(): void
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_sync_order_error_count')->andReturn(2);
        $this->orderMock->shouldReceive('update_meta_data')->once()->with('_mp_sync_retry_after', Mockery::on(static function ($time) {
            return abs($time - time() - 86400) < 5;
        }));
        $this->orderMetaMock->shouldReceive('update')->once()->with($this->orderMock, 'mp_sync_order_error_count', 3);
        $this->orderMetaMock->shouldNotReceive('add');
        $this->orderMock->shouldReceive('save')->once();

        $this->orderMetadata->incrementSyncCronErrorCount($this->orderMock);

        $this->addToAssertionCount(1);
    }

    public function testTimedRetryRecoversExpiredAndHistoricalFailures(): void
    {
        $this->orderMock->shouldReceive('get_meta')->with('_mp_sync_retry_after')
            ->andReturn(time() + 300, time() - 1, '');
        $this->assertTrue($this->orderMetadata->syncRetryDelayed($this->orderMock));
        $this->assertFalse($this->orderMetadata->syncRetryDelayed($this->orderMock));
        $this->assertFalse($this->orderMetadata->syncRetryDelayed($this->orderMock));
        $this->orderMock->shouldReceive('delete_meta_data')->once()->with('mp_sync_order_error_count');
        $this->orderMock->shouldReceive('delete_meta_data')->once()->with('_mp_sync_retry_after');
        $this->orderMock->shouldReceive('save_meta_data')->once();
        $this->orderMetadata->clearSyncCronErrors($this->orderMock);
    }

    public function testGetSyncCronErrorCountReturnsTheStoredCount(): void
    {
        $this->orderMetaMock->shouldReceive('get')->with($this->orderMock, 'mp_sync_order_error_count')->andReturn(4);

        $this->assertSame(4, $this->orderMetadata->getSyncCronErrorCount($this->orderMock));
    }

    public function testFindLatestPaymentReturnsAnEmptyIdWithoutPaymentDetails(): void
    {
        $this->assertSame('', $this->invokePrivateMethod($this->orderMetadata, 'findLatestPayment', [[]]));
    }

    public function testUpdatePaymentsOrderMetadata()
    {
        // Arrange
        $paymentData = [
            'id' => '123456789',
            'date_created' => '2024-03-20T10:00:00.000-04:00'
        ];
        $this->orderMock->shouldReceive('get_meta')
            ->with('_Mercado_Pago_Payment_IDs', Mockery::any())
            ->andReturn('');
        $this->orderMock->shouldReceive('get_meta')
            ->with('PAYMENT_ID: DATE', true)
            ->andReturn('', '123456789: 2024-03-20T10:00:00.000-04:00');
        $this->orderMock->shouldReceive('add_meta_data')
            ->with('_Mercado_Pago_Payment_IDs', '123456789', false)
            ->twice();
        $this->orderMock->shouldReceive('update_meta_data')
            ->with('PAYMENT_ID: DATE', '123456789: 2024-03-20T10:00:00.000-04:00')
            ->once();

        // Mock the setMercadoPagoPaymentId method calls
        $this->orderMock->shouldReceive('get_meta')
            ->with('Mercado Pago - Payment 123456789', true)
            ->andReturn(null);
        $this->orderMock->shouldReceive('update_meta_data')
            ->with('Mercado Pago - Payment 123456789', Mockery::any())
            ->once();

        $this->orderMock->shouldReceive('save')
            ->twice()
            ->andReturn(true);

        $orderMeta = new \MercadoPago\Woocommerce\Hooks\OrderMeta();
        $logsMock = $this->createLogsMock();
        $orderMetadata = new \MercadoPago\Woocommerce\Order\OrderMetadata($orderMeta, $logsMock);

        // Act
        $orderMetadata->updatePaymentsOrderMetadata($this->orderMock, $paymentData);

        // Assert
    }

    public function testUpdatePaymentsOrderMetadataWithExistingPayments()
    {
        // Arrange
        $paymentData = [
            'id' => '987654321',
            'date_created' => '2024-03-21T10:00:00.000-04:00'
        ];
        $this->orderMock->shouldReceive('get_meta')
            ->with('_Mercado_Pago_Payment_IDs', Mockery::any())
            ->andReturn('123456789');
        $this->orderMock->shouldReceive('get_meta')
            ->with('PAYMENT_ID: DATE', Mockery::any())
            ->andReturn('123456789: 2024-03-20T10:00:00.000-04:00', "123456789: 2024-03-20T10:00:00.000-04:00,\n987654321: 2024-03-21T10:00:00.000-04:00");
        $this->orderMock->shouldReceive('update_meta_data')
            ->with('_Mercado_Pago_Payment_IDs', Mockery::any())
            ->once();
        $this->orderMock->shouldReceive('update_meta_data')
            ->with('PAYMENT_ID: DATE', "123456789: 2024-03-20T10:00:00.000-04:00,\n987654321: 2024-03-21T10:00:00.000-04:00")
            ->once();

        // Mock the setMercadoPagoPaymentId method calls
        $this->orderMock->shouldReceive('get_meta')
            ->with('Mercado Pago - Payment 987654321', true)
            ->andReturn(null);
        $this->orderMock->shouldReceive('update_meta_data')
            ->with('Mercado Pago - Payment 987654321', Mockery::any())
            ->once();

        $this->orderMock->shouldReceive('save')->times(3);

        $orderMeta = new \MercadoPago\Woocommerce\Hooks\OrderMeta();
        $logsMock = $this->createLogsMock();
        $orderMetadata = new \MercadoPago\Woocommerce\Order\OrderMetadata($orderMeta, $logsMock);

        // Act
        $orderMetadata->updatePaymentsOrderMetadata($this->orderMock, $paymentData);

        // Assert
    }

    public function testUpdatePaymentsOrderMetadataWithInvalidPaymentFormat()
    {
        // Arrange
        $paymentData = [
            'id' => '987654321',
            'date_created' => '2024-03-21T10:00:00.000-04:00'
        ];
        $this->orderMock->shouldReceive('get_meta')
            ->with('_Mercado_Pago_Payment_IDs', Mockery::any())
            ->andReturn('');
        $this->orderMock->shouldReceive('get_meta')
            ->with('PAYMENT_ID: DATE', Mockery::any())
            ->andReturn('invalid_format', 'invalid_format' . ",\n" . '987654321: 2024-03-21T10:00:00.000-04:00');
        $this->orderMock->shouldReceive('add_meta_data')
            ->with('_Mercado_Pago_Payment_IDs', '987654321', false)
            ->twice();
        $this->orderMock->shouldReceive('update_meta_data')
            ->with('PAYMENT_ID: DATE', 'invalid_format' . ",\n" . '987654321: 2024-03-21T10:00:00.000-04:00')
            ->once();

        // Mock the setMercadoPagoPaymentId method calls
        $this->orderMock->shouldReceive('get_meta')
            ->with('Mercado Pago - Payment 987654321', true)
            ->andReturn(null);
        $this->orderMock->shouldReceive('update_meta_data')
            ->with('Mercado Pago - Payment 987654321', Mockery::any())
            ->once();

        $this->orderMock->shouldReceive('save')
            ->twice()
            ->andReturn(true);

        $orderMeta = new \MercadoPago\Woocommerce\Hooks\OrderMeta();
        $logsMock = $this->createLogsMock();
        $orderMetadata = new \MercadoPago\Woocommerce\Order\OrderMetadata($orderMeta, $logsMock);

        // Act
        $orderMetadata->updatePaymentsOrderMetadata($this->orderMock, $paymentData);

        // Assert
    }
    public function testUpdatePaymentsOrderMetadataWithFeeDetails()
    {
        // Arrange
        $paymentData = [
            'id' => '123456789',
            'date_created' => '2024-03-20T10:00:00.000-04:00',
            'fee_details' => [
                [
                    'type' => 'mercadopago_fee',
                    'amount' => 3.3
                ],
                [
                    'type' => 'mercadopago_commission',
                    'amount' => 1.5
                ]
            ]
        ];

        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', true)
            ->andReturn('');

        $this->orderMetaMock->shouldReceive('add')
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', '123456789')
            ->twice();

        // Mock expectations for updatePaymentDetails
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'PAYMENT_ID: DATE')
            ->andReturn('');

        $this->orderMetaMock->shouldReceive('update')
            ->with($this->orderMock, 'PAYMENT_ID: DATE', '123456789: 2024-03-20T10:00:00.000-04:00')
            ->once();

        // Mock expectations for updateLatestPaymentId
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'PAYMENT_ID: DATE')
            ->andReturn('123456789: 2024-03-20T10:00:00.000-04:00');

        // Mock expectations for addFeeDetails
        $this->orderMetaMock->shouldReceive('update')
            ->with($this->orderMock, 'mercadopago_fee', 3.3)
            ->once();
        $this->orderMetaMock->shouldReceive('update')
            ->with($this->orderMock, 'mercadopago_commission', 1.5)
            ->once();

        // Mock the setMercadoPagoPaymentId method calls
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'Mercado Pago - Payment 123456789')
            ->andReturn(null);
        $this->orderMetaMock->shouldReceive('update')
            ->with($this->orderMock, 'Mercado Pago - Payment 123456789', Mockery::any())
            ->once();

        // Act
        $this->orderMetadata->updatePaymentsOrderMetadata($this->orderMock, $paymentData);

        // Assert
    }

    public function testUpdatePaymentsOrderMetadataWithoutFeeDetails()
    {
        // Arrange
        $paymentData = [
            'id' => '123456789',
            'date_created' => '2024-03-20T10:00:00.000-04:00'
            // No fee_details key
        ];

        // Mock expectations for initializePaymentMetadata
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', true)
            ->andReturn('');

        $this->orderMetaMock->shouldReceive('add')
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', '123456789')
            ->twice();

        // Mock expectations for updatePaymentDetails
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'PAYMENT_ID: DATE')
            ->andReturn('');

        $this->orderMetaMock->shouldReceive('update')
            ->with($this->orderMock, 'PAYMENT_ID: DATE', '123456789: 2024-03-20T10:00:00.000-04:00')
            ->once();

        // Mock expectations for updateLatestPaymentId
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'PAYMENT_ID: DATE')
            ->andReturn('123456789: 2024-03-20T10:00:00.000-04:00');

        // Mock the setMercadoPagoPaymentId method calls
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'Mercado Pago - Payment 123456789')
            ->andReturn(null);
        $this->orderMetaMock->shouldReceive('update')
            ->with($this->orderMock, 'Mercado Pago - Payment 123456789', Mockery::any())
            ->once();

        // No expectations for addFeeDetails since fee_details is not present

        // Act
        $this->orderMetadata->updatePaymentsOrderMetadata($this->orderMock, $paymentData);

        // Assert
    }

    public function testUpdatePaymentsOrderMetadataWithInvalidFeeDetails()
    {
        // Arrange
        $paymentData = [
            'id' => '123456789',
            'date_created' => '2024-03-20T10:00:00.000-04:00',
            'fee_details' => [
                [
                    'testA' => 'mercadopago_fee',
                    'testB' => 3.3
                ]
            ]
        ];

        // Mock expectations for initializePaymentMetadata
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', true)
            ->andReturn('');

        $this->orderMetaMock->shouldReceive('add')
            ->with($this->orderMock, '_Mercado_Pago_Payment_IDs', '123456789')
            ->twice();

        // Mock expectations for updatePaymentDetails
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'PAYMENT_ID: DATE')
            ->andReturn('');

        $this->orderMetaMock->shouldReceive('update')
            ->with($this->orderMock, 'PAYMENT_ID: DATE', '123456789: 2024-03-20T10:00:00.000-04:00')
            ->once();

        // Mock expectations for updateLatestPaymentId
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'PAYMENT_ID: DATE')
            ->andReturn('123456789: 2024-03-20T10:00:00.000-04:00');

        // Mock the setMercadoPagoPaymentId method calls
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, 'Mercado Pago - Payment 123456789')
            ->andReturn(null);
        $this->orderMetaMock->shouldReceive('update')
            ->with($this->orderMock, 'Mercado Pago - Payment 123456789', Mockery::any())
            ->once();

        // No expectations for addFeeDetails since fee_details is not present

        // Act
        $this->orderMetadata->updatePaymentsOrderMetadata($this->orderMock, $paymentData);

        // Assert
    }

    /**
     * Helper method to invoke private or protected methods for testing.
     *
     * @param object $object
     * @param string $methodName
     * @param array $parameters
     * @return mixed
     */
    private function invokePrivateMethod(object $object, string $methodName, array $parameters = [])
    {
        $reflection = new \ReflectionClass($object);
        $method = $reflection->getMethod($methodName);
        $method->setAccessible(true);
        return $method->invokeArgs($object, $parameters);
    }

    /**
     * Test extractPaymentId with associative array containing valid id
     */
    public function testExtractPaymentIdWithValidAssociativeArray()
    {
        $paymentData = ['id' => '123456789', 'date_created' => '2024-03-20T10:00:00.000-04:00'];
        $result = $this->invokePrivateMethod($this->orderMetadata, 'extractPaymentId', [$paymentData]);
        $this->assertEquals('123456789', $result);
    }

    /**
     * Test extractPaymentId with associative array containing numeric id
     */
    public function testExtractPaymentIdWithNumericIdInAssociativeArray()
    {
        $paymentData = ['id' => 987654321, 'status' => 'approved'];
        $result = $this->invokePrivateMethod($this->orderMetadata, 'extractPaymentId', [$paymentData]);
        $this->assertEquals('987654321', $result);
    }

    /**
     * Test extractPaymentId with indexed array containing valid numeric id
     */
    public function testExtractPaymentIdWithValidIndexedArray()
    {
        $paymentData = ['123456789'];
        $result = $this->invokePrivateMethod($this->orderMetadata, 'extractPaymentId', [$paymentData]);
        $this->assertEquals('123456789', $result);
    }

    /**
     * Test extractPaymentId with associative array containing empty/null id
     */
    public function testExtractPaymentIdWithEmptyIdInAssociativeArray()
    {
        $paymentData = ['id' => '', 'date_created' => '2024-03-20T10:00:00.000-04:00'];
        $result = $this->invokePrivateMethod($this->orderMetadata, 'extractPaymentId', [$paymentData]);
        $this->assertNull($result);
    }

    public function testExtractPaymentIdWithEmptyValueInIndexedArray()
    {
        $this->assertNull($this->invokePrivateMethod($this->orderMetadata, 'extractPaymentId', [['']]));
    }

    /**
     * hasMetadataField finds a value only inside an existing, non-empty field.
     */
    public function testHasMetadataFieldRequiresTheValueInsideAnExistingField()
    {
        $this->orderMock->shouldReceive('get_meta')->with('empty')->andReturn('');
        $this->orderMock->shouldReceive('get_meta')->with('other')->andReturn('[Amount 10]');
        $this->orderMock->shouldReceive('get_meta')->with('refunded')->andReturn('[Amount 10]/[Refund 5]');

        $this->assertFalse($this->orderMetadata->hasMetadataField($this->orderMock, 'empty', '[Refund'));
        $this->assertFalse($this->orderMetadata->hasMetadataField($this->orderMock, 'other', '[Refund'));
        $this->assertTrue($this->orderMetadata->hasMetadataField($this->orderMock, 'refunded', '[Refund'));
    }

    /**
     * Test extractPaymentId with indexed array containing non-numeric value
     */
    public function testExtractPaymentIdWithNonNumericValueInIndexedArray()
    {
        $paymentData = ['invalid_id'];
        $result = $this->invokePrivateMethod($this->orderMetadata, 'extractPaymentId', [$paymentData]);
        $this->assertNull($result);
    }

    /**
     * Test extractPaymentId with empty array
     */
    public function testExtractPaymentIdWithEmptyArray()
    {
        $paymentData = [];
        $result = $this->invokePrivateMethod($this->orderMetadata, 'extractPaymentId', [$paymentData]);
        $this->assertNull($result);
    }

    /**
     * Test extractPaymentId with mixed array prioritizes associative id key
     */
    public function testExtractPaymentIdWithMixedArray()
    {
        $paymentData = ['id' => '123456789', 0 => 'some_value', 'status' => 'approved'];
        $result = $this->invokePrivateMethod($this->orderMetadata, 'extractPaymentId', [$paymentData]);
        $this->assertEquals('123456789', $result);
    }

    /**
     * Test updateOrderCustomFieldsAfterSync with single card payment
     */
    public function testUpdateOrderCustomFieldsAfterSyncSinglePayment(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('save')->once();

        $paymentsData = [
            [
                'id' => 'PAY_123',
                'transaction_amount' => 100.0,
                'payment_type_id' => 'credit_card',
                'payment_method_id' => 'visa',
                'coupon_amount' => 5.0,
                'installments' => 3,
                'transaction_details' => [
                    'total_paid_amount' => 95.0,
                    'installment_amount' => 31.67
                ],
                'card' => [
                    'last_four_digits' => '1234'
                ],
                'transaction_amount_refunded' => 10.0
            ]
        ];

        $this->orderMetaMock->shouldReceive('add')
            ->with($order, '_Mercado_Pago_Payment_IDs', 'PAY_123')
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - PAY_123 - installments', 3)
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - PAY_123 - installment_amount', 31.67)
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - PAY_123 - transaction_amount', 100.0)
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - PAY_123 - total_paid_amount', 95.0)
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - PAY_123 - card_last_four_digits', '1234')
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - Payment PAY_123', Mockery::pattern('/\[Date.*\]\/\[Amount 100\]\/\[Payment Type credit_card\]\/\[Payment Method visa\]\/\[Paid 95\]\/\[Coupon 5\]\/\[Refund 10\]/'))
            ->once();

        $this->orderMetadata->updateOrderCustomFieldsAfterSync($order, $paymentsData);

        $this->assertTrue(true, 'updateOrderCustomFieldsAfterSync completed successfully for single payment');
    }

    public function testUpdateOrderCustomFieldsAfterReconciliationReplacesPaymentIds(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('save')->once();

        $payment = [
            'id' => '123',
            'transaction_amount' => 100.0,
            'payment_type_id' => 'account_money',
            'payment_method_id' => 'account_money',
            'coupon_amount' => 0,
            'transaction_details' => [
                'total_paid_amount' => 100.0,
            ],
            'transaction_amount_refunded' => 0,
        ];

        $this->orderMetaMock->shouldReceive('update')
            ->once()
            ->with($order, '_Mercado_Pago_Payment_IDs', '123');
        $this->orderMetaMock->shouldReceive('update')
            ->once()
            ->with(
                $order,
                'Mercado Pago - Payment 123',
                Mockery::pattern(
                    '/\[Amount 100\]\/\[Payment Type account_money\]\/\[Payment Method account_money\]/'
                )
            );

        $this->assertTrue(
            $this->orderMetadata->updateOrderCustomFieldsAfterReconciliation($order, [$payment])
        );
    }

    public function testUpdateOrderCustomFieldsAfterReconciliationRejectsPaymentsWithoutValidIds(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldNotReceive('save');
        $this->orderMetaMock->shouldNotReceive('update');

        $this->assertFalse(
            $this->orderMetadata->updateOrderCustomFieldsAfterReconciliation(
                $order,
                [['status' => 'approved']]
            )
        );
    }

    /**
     * Test updateOrderCustomFieldsAfterSync with multiple cards payments
     */
    public function testUpdateOrderCustomFieldsAfterSyncMultiplePayments(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('save')->once();

        $paymentsData = [
            [
                'id' => 'PAY_123',
                'transaction_amount' => 50.0,
                'payment_type_id' => 'credit_card',
                'payment_method_id' => 'visa',
                'coupon_amount' => 0,
                'installments' => 1,
                'transaction_details' => [
                    'total_paid_amount' => 50.0,
                    'installment_amount' => 50.0
                ],
                'card' => [
                    'last_four_digits' => '1234'
                ],
                'transaction_amount_refunded' => 0
            ],
            [
                'id' => 'PAY_456',
                'transaction_amount' => 75.0,
                'payment_type_id' => 'ticket',
                'payment_method_id' => 'bolbradesco',
                'coupon_amount' => 5.0,
                'transaction_details' => [
                    'total_paid_amount' => 70.0,
                ],
                'transaction_amount_refunded' => 25.0
            ]
        ];

        $this->orderMetaMock->shouldReceive('add')
            ->with($order, '_Mercado_Pago_Payment_IDs', 'PAY_123, PAY_456')
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - PAY_123 - installments', 1)
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - PAY_123 - installment_amount', 50.0)
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - PAY_123 - transaction_amount', 50.0)
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - PAY_123 - total_paid_amount', 50.0)
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - PAY_123 - card_last_four_digits', '1234')
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - Payment PAY_123', Mockery::pattern('/\[Date.*\]\/\[Amount 50\]\/\[Payment Type credit_card\]\/\[Payment Method visa\]\/\[Paid 50\]\/\[Coupon 0\]\/\[Refund 0\]/'))
            ->once();

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - Payment PAY_456', Mockery::pattern('/\[Date.*\]\/\[Amount 75\]\/\[Payment Type ticket\]\/\[Payment Method bolbradesco\]\/\[Paid 70\]\/\[Coupon 5\]\/\[Refund 25\]/'))
            ->once();

        $this->orderMetadata->updateOrderCustomFieldsAfterSync($order, $paymentsData);

        $this->assertCount(2, $paymentsData, 'Should process exactly 2 payments');
        $this->assertEquals('PAY_123', $paymentsData[0]['id'], 'First payment ID should be PAY_123');
        $this->assertEquals('PAY_456', $paymentsData[1]['id'], 'Second payment ID should be PAY_456');
    }

    /**
     * Test updateOrderCustomFieldsAfterSync with non-card payment (no card metadata)
     */
    public function testUpdateOrderCustomFieldsAfterSyncNonCardPayment(): void
    {
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('save')->once();

        $paymentsData = [
            [
                'id' => 'PAY_TICKET_789',
                'transaction_amount' => 200.0,
                'payment_type_id' => 'ticket',
                'payment_method_id' => 'bolbradesco',
                'coupon_amount' => 10.0,
                'transaction_details' => [
                    'total_paid_amount' => 190.0,
                ],
                'transaction_amount_refunded' => 50.0
            ]
        ];

        $this->orderMetaMock->shouldReceive('add')
            ->with($order, '_Mercado_Pago_Payment_IDs', 'PAY_TICKET_789')
            ->once();

        $this->orderMetaMock->shouldNotReceive('update')
            ->with($order, Mockery::pattern('/.*installments.*/'), Mockery::any());

        $this->orderMetaMock->shouldNotReceive('update')
            ->with($order, Mockery::pattern('/.*installment_amount.*/'), Mockery::any());

        $this->orderMetaMock->shouldNotReceive('update')
            ->with($order, Mockery::pattern('/.*card_last_four_digits.*/'), Mockery::any());

        $this->orderMetaMock->shouldReceive('update')
            ->with($order, 'Mercado Pago - Payment PAY_TICKET_789', Mockery::pattern('/\[Date.*\]\/\[Amount 200\]\/\[Payment Type ticket\]\/\[Payment Method bolbradesco\]\/\[Paid 190\]\/\[Coupon 10\]\/\[Refund 50\]/'))
            ->once();

        $this->orderMetadata->updateOrderCustomFieldsAfterSync($order, $paymentsData);

        $this->assertEquals('ticket', $paymentsData[0]['payment_type_id'], 'Should be a non-card payment type');
        $this->assertStringNotContainsString('card', $paymentsData[0]['payment_type_id'], 'Payment type should not contain "card"');
    }

    /**
     * Test hasMetadataField method returns true when field exists
     */
    public function testHasMetadataFieldReturnsTrueWhenFieldExists(): void
    {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_meta')
            ->with('Mercado Pago - Payment 123')
            ->andReturn('[Date 2025-09-23 21:40:56]/[Amount 18]/[Payment Type credit_card]/[Payment Method visa]/[Paid 18]/[Coupon 0]/[Refund 18]');

        $fields = [
            '[Date',
            '[Amount',
            '[Payment Type',
            '[Payment Method',
            '[Paid',
            '[Coupon',
            '[Refund'
        ];
        foreach ($fields as $field) {
            $result = $this->orderMetadata->hasMetadataField($order, 'Mercado Pago - Payment 123', $field);
            $this->assertTrue($result);
        }
    }

    /**
     * Test hasMetadataField method returns false when field does not exist
     */
    public function testHasMetadataFieldReturnsFalseWhenFieldDoesNotExist(): void
    {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_meta')
            ->with('Mercado Pago - Payment 123')
            ->andReturn('[Date 2024-01-15]');

        $result = $this->orderMetadata->hasMetadataField($order, 'Mercado Pago - Payment 123', '[Refund');
        $this->assertFalse($result);
    }

    /**
     * Test hasMetadataField method returns false when metadata is empty
     */
    public function testHasMetadataFieldReturnsFalseWhenMetadataIsEmpty(): void
    {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_meta')
            ->with('Mercado Pago - Payment 123')
            ->andReturn('');

        $result = $this->orderMetadata->hasMetadataField($order, 'Mercado Pago - Payment 123', '[Refund');
        $this->assertFalse($result);
    }

    /**
     * Test getMetadataFieldValue method returns correct value
     */
    public function testGetMetadataFieldValueReturnsCorrectValue(): void
    {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_meta')
            ->with('Mercado Pago - Payment 123')
            ->andReturn('[Date 2024-01-15]/[Amount 100]/[Refund 50.75]');

        $result = $this->orderMetadata->getMetadataFieldValue($order, 'Mercado Pago - Payment 123', 'Refund');
        $this->assertEquals('50.75', $result);
    }

    /**
     * Test getMetadataFieldValue method returns false when field not found
     */
    public function testGetMetadataFieldValueReturnsFalseWhenFieldNotFound(): void
    {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_meta')
            ->with('Mercado Pago - Payment 123')
            ->andReturn('[Date 2024-01-15]/[Amount 100]');

        $result = $this->orderMetadata->getMetadataFieldValue($order, 'Mercado Pago - Payment 123', 'Refund');
        $this->assertFalse($result);
    }

    /**
     * Test getMetadataFieldValue method returns false when metadata is empty
     */
    public function testGetMetadataFieldValueReturnsFalseWhenMetadataIsEmpty(): void
    {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_meta')
            ->with('Mercado Pago - Payment 123')
            ->andReturn('');

        $result = $this->orderMetadata->getMetadataFieldValue($order, 'Mercado Pago - Payment 123', 'Refund');
        $this->assertFalse($result);
    }

    /**
     * Test getMetadataFieldValue method returns correct value for different fields
     */
    public function testGetMetadataFieldValueWorksWithDifferentFields(): void
    {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_meta')
            ->with('Mercado Pago - Payment 123')
            ->andReturn('[Date 2025-09-23 21:40:56]/[Amount 100.50]/[Paid 90.25]/[Coupon 10.00]/[Refund 18]');

        $this->assertEquals('100.50', $this->orderMetadata->getMetadataFieldValue($order, 'Mercado Pago - Payment 123', 'Amount'));
        $this->assertEquals('90.25', $this->orderMetadata->getMetadataFieldValue($order, 'Mercado Pago - Payment 123', 'Paid'));
        $this->assertEquals('10.00', $this->orderMetadata->getMetadataFieldValue($order, 'Mercado Pago - Payment 123', 'Coupon'));
        $this->assertEquals('18', $this->orderMetadata->getMetadataFieldValue($order, 'Mercado Pago - Payment 123', 'Refund'));
    }

    /**
     * Test getMetadataFieldValue method returns false for invalid format
     */
    public function testGetMetadataFieldValueReturnsFalseForInvalidFormat(): void
    {
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_meta')
            ->with('Mercado Pago - Payment 123')
            ->andReturn('[Amount abc]/[Paid 100]/[Coupon 10]/[Refund 18]');

        $result = $this->orderMetadata->getMetadataFieldValue($order, 'Mercado Pago - Payment 123', 'Amount');
        $this->assertFalse($result);
    }

    // -------------------------------------------------------------------------
    // Applied refund IDs (refund dedup barrier)
    // -------------------------------------------------------------------------

    /**
     * Empty / missing meta (legacy orders) resolves to an empty array.
     */
    public function testGetAppliedRefundIdsReturnsEmptyArrayWhenMetaAbsent(): void
    {
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_mp_applied_refund_ids', true)
            ->andReturn('');

        $this->assertSame([], $this->orderMetadata->getAppliedRefundIds($this->orderMock));
    }

    /**
     * A JSON-encoded list is decoded into a normalized array of strings.
     */
    public function testGetAppliedRefundIdsDecodesJsonListToStrings(): void
    {
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_mp_applied_refund_ids', true)
            ->andReturn(json_encode(['refund_1', 'refund_2', 12345]));

        $result = $this->orderMetadata->getAppliedRefundIds($this->orderMock);

        $this->assertSame(['refund_1', 'refund_2', '12345'], $result);
    }

    /**
     * Corrupted meta (present but not a decodable JSON array) resolves to an empty array
     * AND logs at error level so it surfaces in monitoring — returning [] silently would
     * make the next notification re-create every already-applied refund.
     */
    public function testGetAppliedRefundIdsReturnsEmptyArrayForMalformedJson(): void
    {
        $this->orderMock->shouldReceive('get_id')->andReturn(77);

        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_mp_applied_refund_ids', true)
            ->andReturn('not-json');

        $this->logsMock->file->shouldReceive('error')
            ->once()
            ->with(Mockery::pattern('/Corrupted applied-refund-ids meta on order 77/'), Mockery::any());

        $this->assertSame([], $this->orderMetadata->getAppliedRefundIds($this->orderMock));
    }

    /**
     * When WP returns the meta as an already-decoded PHP array (WP serialization edge case),
     * getAppliedRefundIds must handle it without json_decode and still normalize to strings.
     */
    public function testGetAppliedRefundIdsHandlesAlreadyDecodedArray(): void
    {
        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_mp_applied_refund_ids', true)
            ->andReturn(['refund_1', 12345]);

        $this->assertSame(['refund_1', '12345'], $this->orderMetadata->getAppliedRefundIds($this->orderMock));
    }

    /**
     * addAppliedRefundId appends a new id, reloading meta first (HPOS-safe) and persisting JSON.
     */
    public function testAddAppliedRefundIdAppendsNewId(): void
    {
        \WP_Mock::userFunction('wp_json_encode', [
            'return' => function ($data) {
                return json_encode($data);
            },
        ]);

        // Reload-before-write barrier must be triggered.
        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();

        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_mp_applied_refund_ids', true)
            ->andReturn(json_encode(['refund_1']));

        $this->orderMetaMock->shouldReceive('update')
            ->with($this->orderMock, '_mp_applied_refund_ids', json_encode(['refund_1', 'refund_2']))
            ->once();

        $this->orderMock->shouldReceive('save')->once();

        $this->orderMetadata->addAppliedRefundId($this->orderMock, 'refund_2');
    }

    /**
     * addAppliedRefundId is a no-op when the id is already present (strict dedup),
     * without writing or saving.
     */
    public function testAddAppliedRefundIdSkipsDuplicate(): void
    {
        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();

        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_mp_applied_refund_ids', true)
            ->andReturn(json_encode(['refund_1']));

        $this->orderMetaMock->shouldNotReceive('update');
        $this->orderMock->shouldNotReceive('save');

        $this->orderMetadata->addAppliedRefundId($this->orderMock, 'refund_1');
    }

    /**
     * If wp_json_encode fails (e.g. invalid UTF-8 in a refund_id), addAppliedRefundId must
     * NOT persist the literal "false" (which would later decode to null and wipe the whole
     * dedup list). It bails out keeping the previous value and logs at error level.
     */
    public function testAddAppliedRefundIdDoesNotPersistWhenJsonEncodeFails(): void
    {
        \WP_Mock::userFunction('wp_json_encode', [
            'return' => false,
        ]);

        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();
        $this->orderMock->shouldReceive('get_id')->andReturn(88);

        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_mp_applied_refund_ids', true)
            ->andReturn(json_encode(['refund_1']));

        // Must neither update the meta nor save when encoding failed.
        $this->orderMetaMock->shouldNotReceive('update');
        $this->orderMock->shouldNotReceive('save');

        $this->logsMock->file->shouldReceive('error')
            ->once()
            ->with(Mockery::pattern('/Failed to JSON-encode applied refund ids for order 88/'), Mockery::any());

        $this->orderMetadata->addAppliedRefundId($this->orderMock, 'refund_2');
    }

    /**
     * A persistence failure (save throws) must be swallowed and logged — never propagated —
     * because the refund itself already succeeded and the caller (e.g. a multi-payment loop)
     * must not abort. The value-based barrier remains the dedup safety net.
     */
    public function testAddAppliedRefundIdSwallowsAndLogsWhenSaveThrows(): void
    {
        \WP_Mock::userFunction('wp_json_encode', [
            'return' => function ($data) {
                return json_encode($data);
            },
        ]);

        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();
        $this->orderMock->shouldReceive('get_id')->andReturn(99);

        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_mp_applied_refund_ids', true)
            ->andReturn(json_encode(['refund_1']));

        $this->orderMetaMock->shouldReceive('update')
            ->with($this->orderMock, '_mp_applied_refund_ids', json_encode(['refund_1', 'refund_2']))
            ->once();

        // save() blows up (DB timeout / HPOS constraint / etc.).
        $this->orderMock->shouldReceive('save')
            ->once()
            ->andThrow(new \Exception('DB write failed'));

        $this->logsMock->file->shouldReceive('error')
            ->once()
            ->with(Mockery::pattern('/Failed to persist applied refund id refund_2 for order 99/'), Mockery::any());

        // Must not throw.
        $this->orderMetadata->addAppliedRefundId($this->orderMock, 'refund_2');
    }

    public function testGetApprovedPaymentsKeepsTheFirstRowOfEachIdInInsertionOrderAndDropsInvalidRows(): void
    {
        $this->orderMetaMock->shouldReceive('getAllByInsertion')
            ->with($this->orderMock, '_mp_approved_payment')
            ->andReturn([
                ['id' => '222', 'type' => 'pix'],
                'not-a-payment',
                ['id' => 111],
                ['id' => '111', 'type' => 'credit_card'],
                ['id' => '222', 'type' => 'account_money'],
            ]);

        $this->assertSame(
            [['id' => '222', 'type' => 'pix'], ['id' => '111', 'type' => 'credit_card']],
            $this->orderMetadata->getApprovedPayments($this->orderMock)
        );
    }

    public function testRecordApprovedPaymentAddsOneRowAndReturnsTheListReadAfterTheInsert(): void
    {
        $rows = [['id' => '111', 'type' => 'credit_card']];
        $steps = [];
        $this->orderMock->shouldReceive('read_meta_data')->with(true)->twice()->andReturnUsing(function () use (&$steps) {
            $steps[] = 'reload';
        });
        $this->orderMetaMock->shouldReceive('getAllByInsertion')->andReturnUsing(function () use (&$rows) {
            return $rows;
        });
        $this->orderMetaMock->shouldReceive('addWithoutOrderSave')
            ->with($this->orderMock, '_mp_approved_payment', ['id' => '222', 'type' => 'pix'])
            ->once()
            ->andReturnUsing(function ($order, $key, $value) use (&$rows, &$steps) {
                $steps[] = 'insert';
                // A concurrent notification inserted its own row first; it must be seen after this insert.
                $rows[] = ['id' => '333', 'type' => 'ticket'];
                $rows[] = $value;
                return true;
            });
        $this->orderMock->shouldNotReceive('save');

        $this->assertSame(
            [['id' => '111', 'type' => 'credit_card'], ['id' => '333', 'type' => 'ticket'], ['id' => '222', 'type' => 'pix']],
            $this->orderMetadata->recordApprovedPayment($this->orderMock, '222', 'pix')
        );
        $this->assertSame(['reload', 'insert', 'reload'], $steps);
    }

    public function testRecordApprovedPaymentAddsNoRowForAPaymentAlreadyListed(): void
    {
        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();
        $this->orderMetaMock->shouldReceive('getAllByInsertion')->andReturn([['id' => '111', 'type' => 'credit_card']]);
        $this->orderMetaMock->shouldNotReceive('addWithoutOrderSave');

        $this->assertSame(
            [['id' => '111', 'type' => 'credit_card']],
            $this->orderMetadata->recordApprovedPayment($this->orderMock, '111', 'credit_card')
        );
    }

    public function testRecordApprovedPaymentIsNotRecordedWhenTheStoreCannotWriteTheRowAlone(): void
    {
        // HPOS before WooCommerce 8.8: OrderMeta writes nothing rather than a full order save.
        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();
        $this->orderMetaMock->shouldReceive('getAllByInsertion')->andReturn([]);
        $this->orderMetaMock->shouldReceive('addWithoutOrderSave')->once()->andReturn(false);
        $this->orderMock->shouldNotReceive('save');

        $this->assertNull($this->orderMetadata->recordApprovedPayment($this->orderMock, '222', 'pix'));
    }

    public function testRecordApprovedPaymentSwallowsAndLogsAWriteFailure(): void
    {
        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();
        $this->orderMock->shouldReceive('get_id')->andReturn(77);
        $this->orderMetaMock->shouldReceive('getAllByInsertion')->andReturn([['id' => '111', 'type' => 'credit_card']]);
        $this->orderMetaMock->shouldReceive('addWithoutOrderSave')->once()->andThrow(new \Exception('DB write failed'));

        $this->logsMock->file->shouldReceive('error')
            ->once()
            ->with(Mockery::pattern('/Failed to persist approved payment 222 for order 77/'), Mockery::any());

        $this->assertNull($this->orderMetadata->recordApprovedPayment($this->orderMock, '222', 'pix'));
    }

    public function testRecordApprovedPaymentAddsOnlyTheRowWithTheRealOrderMeta(): void
    {
        $saved = [$this->metaRow(5, ['id' => '111', 'type' => 'credit_card'])];
        $this->orderMock->shouldReceive('read_meta_data')->with(true)->twice();
        $this->orderMock->shouldReceive('get_meta')->with('_mp_approved_payment', false)
            ->andReturnUsing(function () use (&$saved) {
                return $saved;
            });
        $this->orderMock->shouldReceive('add_meta_data')->once()
            ->with('_mp_approved_payment', ['id' => '222', 'type' => 'pix'], false);
        // Only the new meta row: no WC_Order::save(), so no woocommerce_update_order / order.updated webhook.
        $this->orderMock->shouldReceive('save_meta_data')->once()->andReturnUsing(function () use (&$saved) {
            $saved[] = $this->metaRow(9, ['id' => '222', 'type' => 'pix']);
        });
        $this->orderMock->shouldNotReceive('save');
        $this->orderMock->shouldNotReceive('update_meta_data');
        \WP_Mock::expectFilterAdded(
            'woocommerce_orders_table_datastore_should_save_after_meta_change',
            \WP_Mock\Functions::type('callable'),
            PHP_INT_MAX
        );
        \WP_Mock::userFunction('remove_filter', ['times' => 1, 'return' => true]);

        $orderMetadata = new OrderMetadata(new OrderMeta(), $this->logsMock, Mockery::mock(RefundReconciliationLock::class));

        $this->assertSame(
            [['id' => '111', 'type' => 'credit_card'], ['id' => '222', 'type' => 'pix']],
            $orderMetadata->recordApprovedPayment($this->orderMock, '222', 'pix')
        );
    }

    /**
     * addAppliedRefundId initializes the list for a legacy order (meta absent).
     */
    public function testAddAppliedRefundIdInitializesListForLegacyOrder(): void
    {
        \WP_Mock::userFunction('wp_json_encode', [
            'return' => function ($data) {
                return json_encode($data);
            },
        ]);

        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();

        $this->orderMetaMock->shouldReceive('get')
            ->with($this->orderMock, '_mp_applied_refund_ids', true)
            ->andReturn('');

        $this->orderMetaMock->shouldReceive('update')
            ->with($this->orderMock, '_mp_applied_refund_ids', json_encode(['refund_1']))
            ->once();

        $this->orderMock->shouldReceive('save')->once();

        $this->orderMetadata->addAppliedRefundId($this->orderMock, 'refund_1');
    }

    // -------------------------------------------------------------------------
    // Per-payment refunded amount (source-of-truth write at refund time) — PSW-4412
    // -------------------------------------------------------------------------

    public function testReconciliationNeverLowersNewerLocalRefundTotal(): void
    {
        $key = 'Mercado Pago - Payment 12345';
        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();
        $this->orderMock->shouldReceive('get_meta')->with($key)
            ->andReturn('[Amount 100]/[Refund 19]');
        $this->orderMetaMock->shouldNotReceive('update');

        $this->assertTrue($this->orderMetadata->replaceRefundedAmountForPayment(
            $this->orderMock,
            '12345',
            14.0,
            []
        ));
    }

    public function testReconciliationRetriesWhenAnotherJobOwnsThePaymentLock(): void
    {
        $this->refundLockMock->shouldReceive('acquire')->with(1, '12345')->once()->andReturn(null);
        $this->refundLockMock->shouldNotReceive('release');
        $this->orderMock->shouldNotReceive('read_meta_data');
        $this->orderMetaMock->shouldNotReceive('update');

        $this->assertFalse($this->orderMetadata->replaceRefundedAmountForPayment(
            $this->orderMock,
            '12345',
            14.0,
            []
        ));
    }

    public function testOverlappingReconciliationsFinishWithTheHigherRefundTotal(): void
    {
        $key = 'Mercado Pago - Payment 12345';
        $stored = '[Amount 100]/[Refund 9]';
        $secondJobDeferred = null;
        $token = ['name' => 'test-lock', 'value' => 'test-owner'];
        $lock = Mockery::mock(RefundReconciliationLock::class);
        $lock->shouldReceive('acquire')->with(1, '12345')->times(3)
            ->andReturn($token, null, $token);
        $lock->shouldReceive('release')->with($token)->twice()->andReturn(true);
        $metadata = new OrderMetadata($this->orderMetaMock, $this->logsMock, $lock);

        $this->orderMock->shouldReceive('read_meta_data')->with(true)->times(4);
        $this->orderMock->shouldReceive('get_meta')->with($key)
            ->andReturnUsing(function () use (&$stored): string {
                return $stored;
            });
        $this->orderMetaMock->shouldReceive('update')->with($this->orderMock, $key, Mockery::type('string'))
            ->twice()->andReturnUsing(function ($order, $metaKey, $value) use (&$stored, &$secondJobDeferred, $metadata): void {
                if ($secondJobDeferred === null) {
                    // The 19 snapshot arrives while the first job is about to save 14.
                    $secondJobDeferred = $metadata->replaceRefundedAmountForPayment($order, '12345', 19.0, []);
                }
                $stored = $value;
            });

        $this->assertTrue($metadata->replaceRefundedAmountForPayment($this->orderMock, '12345', 14.0, []));
        $this->assertFalse($secondJobDeferred);
        $this->assertTrue($metadata->replaceRefundedAmountForPayment($this->orderMock, '12345', 19.0, []));
        $this->assertSame('[Amount 100]/[Refund 19]', $stored);
    }

    public function testReconciliationRejectsNegativeRemoteTotal(): void
    {
        $this->orderMock->shouldNotReceive('read_meta_data');
        $this->orderMetaMock->shouldNotReceive('update');

        $this->assertFalse($this->orderMetadata->replaceRefundedAmountForPayment(
            $this->orderMock,
            '12345',
            -1.0,
            []
        ));
    }

    public function testReconciliationBuildsMissingPaymentMetadata(): void
    {
        $key = 'Mercado Pago - Payment 12345';
        $stored = '';
        $this->orderMock->shouldReceive('read_meta_data')->with(true)->twice();
        $this->orderMock->shouldReceive('get_meta')->with($key)
            ->andReturnUsing(function () use (&$stored): string {
                return $stored;
            });
        $this->orderMetaMock->shouldReceive('update')->once()
            ->with($this->orderMock, $key, Mockery::on(function ($value): bool {
                return strpos($value, '[Amount 100]') !== false
                    && strpos($value, '[Refund 10]') !== false;
            }))
            ->andReturnUsing(function ($order, $metaKey, $value) use (&$stored): void {
                $stored = $value;
            });

        $this->assertTrue($this->orderMetadata->replaceRefundedAmountForPayment(
            $this->orderMock,
            '12345',
            10.0,
            ['date' => '2026-09-30', 'total_amount' => 100]
        ));
        $this->assertStringContainsString('[Refund 10]', $stored);
    }

    public function testReconciliationAddsMissingRefundSegment(): void
    {
        $key = 'Mercado Pago - Payment 12345';
        $stored = '[Amount 100]';
        $this->orderMock->shouldReceive('read_meta_data')->with(true)->twice();
        $this->orderMock->shouldReceive('get_meta')->with($key)
            ->andReturnUsing(function () use (&$stored): string {
                return $stored;
            });
        $this->orderMetaMock->shouldReceive('update')->once()
            ->with($this->orderMock, $key, '[Amount 100]/[Refund 10]')
            ->andReturnUsing(function ($order, $metaKey, $value) use (&$stored): void {
                $stored = $value;
            });

        $this->assertTrue($this->orderMetadata->replaceRefundedAmountForPayment(
            $this->orderMock,
            '12345',
            10.0,
            []
        ));
        $this->assertSame('[Amount 100]/[Refund 10]', $stored);
    }

    public function testReconciliationReportsMetadataReadFailure(): void
    {
        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once()
            ->andThrow(new \RuntimeException('simulated metadata read failure'));
        $this->orderMetaMock->shouldNotReceive('update');
        $this->logsMock->file->shouldReceive('error')->once()
            ->with('Refund reconciliation write failed: RuntimeException', OrderMetadata::class);

        $this->assertFalse($this->orderMetadata->replaceRefundedAmountForPayment(
            $this->orderMock,
            '12345',
            10.0,
            []
        ));
    }

    /**
     * A positive amount is added to the existing [Refund X] segment and persisted,
     * preserving every other stored field.
     */
    public function testAddRefundedAmountToPaymentIncrementsAndPersists(): void
    {
        $paymentId = '12345';
        $metaKey   = 'Mercado Pago - Payment 12345';
        $stored    = '[Date 2026-01-01 10:00:00]/[Amount 100]/[Payment Type credit_card]/[Payment Method visa]/[Paid 100]/[Coupon 0]/[Refund 9]';

        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();
        $this->orderMock->shouldReceive('get_meta')->with($metaKey)->andReturn($stored);
        $this->orderMock->shouldReceive('get_id')->andReturn(1);

        // 9 + 5 = 14; only the [Refund] segment changes, other fields are preserved.
        $this->orderMetaMock->shouldReceive('update')
            ->with(
                $this->orderMock,
                $metaKey,
                Mockery::on(function ($value) {
                    return strpos($value, '[Refund 14]') !== false
                        && strpos($value, '[Amount 100]') !== false
                        && strpos($value, '[Refund 9]') === false;
                })
            )
            ->once();

        $this->orderMetadata->addRefundedAmountToPayment($this->orderMock, $paymentId, 5.0);
    }

    /**
     * A non-positive amount is a no-op — no meta read or write.
     */
    public function testAddRefundedAmountToPaymentIsNoOpForNonPositiveAmount(): void
    {
        $this->orderMock->shouldNotReceive('read_meta_data');
        $this->orderMetaMock->shouldNotReceive('update');

        $this->orderMetadata->addRefundedAmountToPayment($this->orderMock, '12345', 0.0);
    }

    /**
     * When there is no per-payment metadata yet, it logs and does not persist
     * (the order-level refunded total still records the refund).
     */
    public function testAddRefundedAmountToPaymentBailsWhenNoMetadata(): void
    {
        $metaKey = 'Mercado Pago - Payment 12345';

        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();
        $this->orderMock->shouldReceive('get_meta')->with($metaKey)->andReturn('');
        $this->orderMock->shouldReceive('get_id')->andReturn(7);

        $this->orderMetaMock->shouldNotReceive('update');
        $this->logsMock->file->shouldReceive('info')->once();

        $this->orderMetadata->addRefundedAmountToPayment($this->orderMock, '12345', 5.0);
    }

    /**
     * A persistence failure is swallowed and logged — never propagated — so the
     * refund flow can complete.
     */
    public function testAddRefundedAmountToPaymentSwallowsAndLogsWhenUpdateThrows(): void
    {
        $paymentId = '12345';
        $metaKey   = 'Mercado Pago - Payment 12345';
        $stored    = '[Date 2026-01-01 10:00:00]/[Amount 100]/[Payment Type credit_card]/[Payment Method visa]/[Paid 100]/[Coupon 0]/[Refund 9]';

        $this->orderMock->shouldReceive('read_meta_data')->with(true)->once();
        $this->orderMock->shouldReceive('get_meta')->with($metaKey)->andReturn($stored);
        $this->orderMock->shouldReceive('get_id')->andReturn(66);

        $this->orderMetaMock->shouldReceive('update')
            ->once()
            ->andThrow(new \Exception('DB write failed'));

        $this->logsMock->file->shouldReceive('error')
            ->once()
            ->with(Mockery::pattern('/Failed to persist refunded amount for payment 12345/'), Mockery::any());

        $this->orderMetadata->addRefundedAmountToPayment($this->orderMock, $paymentId, 5.0);
    }

    private function metaRow(?int $id, $value): \WC_Meta_Data
    {
        $meta = Mockery::mock(\WC_Meta_Data::class);
        if ($id !== null) {
            $meta->id = $id;
        }
        $meta->value = $value;

        return $meta;
    }

    /** @testWith ["payment"]
     *            ["preference"]
     */
    public function testSuccessfulCreationPersistsTheSubmittedTerms(string $kind): void
    {
        $key = '_mp_attempt_' . $kind . '_' . hash('sha256', '321');
        $terms = ['reference' => 'WC-1', 'amount' => 10.15, 'currency' => 'BRL'];
        $this->orderMock->shouldReceive('update_meta_data')->once()->with($key, $terms + ['order_id' => '1']);
        $this->orderMock->shouldReceive('save_meta_data')->once();
        $this->orderMetadata->recordCreatedAttempt($this->orderMock, $kind, ['id' => '321'], static function () use ($terms) {
            return $terms;
        });
    }

    public function testDeclinedCreationWithoutAnIdentifierDoesNotWriteAnAttempt(): void
    {
        $this->orderMock->shouldNotReceive('save_meta_data', 'update_meta_data');
        $this->orderMetadata->recordCreatedAttempt($this->orderMock, 'payment', [], static function () {
            self::fail('Terms should only be read after a payment ID was issued.');
        });
    }

    public function testUnavailableAttemptTermsDoNotRetryAnAcceptedCharge(): void
    {
        $this->logsMock->file->shouldReceive('error')->once()->with('Payment attempt terms unavailable after creation', OrderMetadata::class);
        $this->orderMock->shouldNotReceive('save_meta_data', 'update_meta_data');
        $this->orderMetadata->recordCreatedAttempt($this->orderMock, 'payment', ['id' => '123'], static function () {
            throw new \UnexpectedValueException('Incomplete attempt');
        });
    }
}
