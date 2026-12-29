<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use InvalidArgumentException;
use MercadoPago\Woocommerce\Helpers\PaymentMetadata;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\Tests\Order\Support\TransactionMetadataStore;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class TransactionAttemptRepositoryTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private TransactionMetadataStore $store;
    private TransactionAttemptRepository $repository;

    protected function setUp(): void
    {
        $this->store = new TransactionMetadataStore();
        $this->repository = new TransactionAttemptRepository(function (int $id) {
            return $this->store->order($id);
        });
    }

    public function testPreparedAttemptCanBeEnrichedWithoutErasingOtherAttemptsOrCallerChanges(): void
    {
        $this->store->seed(PaymentMetadata::PAYMENT_IDS_META_KEY, '123, 456');
        $caller = $this->store->order();
        $caller->add_meta_data('_pending_change', 'preserved', false);
        $caller->shouldNotReceive('read_meta_data', 'save', 'save_meta_data');
        $this->repository->save($caller, TransactionMetadataStore::attempt());
        $this->repository->save($caller, TransactionMetadataStore::attempt('attempt-b'));
        $linked = $this->repository->save($caller, TransactionMetadataStore::linked());
        $saves = $this->store->saves;
        $this->assertSame($linked, $this->repository->save($caller, TransactionMetadataStore::linked()));
        $this->assertSame($saves, $this->store->saves, 'An identical replay must not write again.');
        $this->assertSame($linked, $this->repository->save($caller, TransactionMetadataStore::attempt()));
        $this->assertCount(2, $this->repository->all($caller));
        $fresh = $this->store->order();
        $this->assertSame('123, 456, PPPAYTESTA', $fresh->get_meta(PaymentMetadata::PAYMENT_IDS_META_KEY));
        $this->assertSame('PPORDTESTA', $fresh->get_meta(TransactionReferences::ORDER_IDS_META_KEY));
        $this->assertSame('preserved', $caller->get_meta('_pending_change'));
        $this->assertSame('', $fresh->get_meta('_pending_change'));
    }

    /** @dataProvider attemptObservationProvider */
    public function testStoredOutcomeResistsDelayedObservationsWithoutBlockingFinancialProgress(
        string $storedState,
        ?string $incomingState,
        bool $accepted
    ): void {
        $order = $this->store->order();
        $storedObservation = ['state' => $storedState, 'source_status' => 'stored-status', 'source_status_detail' => 'stored-detail'];
        $incomingObservation = ['state' => $incomingState, 'source_status' => 'incoming-status', 'source_status_detail' => 'incoming-detail'];
        $this->repository->save($order, array_replace(TransactionMetadataStore::linked(), $storedObservation));
        $saves = $this->store->saves;

        $saved = $this->repository->save($order, array_replace(TransactionMetadataStore::linked(), $incomingObservation));

        $this->assertSame($accepted ? $incomingObservation : $storedObservation, array_intersect_key($saved, $storedObservation));
        $this->assertSame($saved, $this->repository->all($order)['attempt-a']);
        $this->assertSame($saves + ($accepted ? 1 : 0), $this->store->saves);
    }

    public static function attemptObservationProvider(): array
    {
        return [
            'confirmation survives a delayed processing snapshot' => ['confirmed', 'processing', false],
            'confirmation survives a delayed decline' => ['confirmed', 'declined', false],
            'confirmation cannot require another buyer action' => ['confirmed', 'requires_action', false],
            'confirmation cannot return to prepayment review' => ['confirmed', 'under_review', false],
            'an uncertain observation cannot erase confirmation' => ['confirmed', 'unknown', false],
            'a confirmed transaction may be refunded' => ['confirmed', 'refunded', true],
            'a confirmed transaction may enter a dispute' => ['confirmed', 'disputed', true],
            'a confirmed transaction may be charged back' => ['confirmed', 'charged_back', true],
            'a delayed approval cannot undo a refund' => ['refunded', 'confirmed', false],
            'a chargeback cannot return to dispute processing' => ['charged_back', 'disputed', false],
            'declined attempts require a new attempt to retry' => ['declined', 'processing', false],
            'canceled attempts cannot become pending again' => ['canceled', 'processing', false],
            'expired attempts cannot become pending again' => ['expired', 'processing', false],
            'a dispute may resolve in the sellers favor' => ['disputed', 'confirmed', true],
            'a dispute cannot return to prepayment processing' => ['disputed', 'processing', false],
            'a pending transaction may become uncertain' => ['processing', 'unknown', true],
            'an uncertain transaction may be confirmed' => ['unknown', 'confirmed', true],
            'missing normalized state cannot replace an observation' => ['confirmed', null, false],
            'same-state observations can refresh source diagnostics' => ['confirmed', 'confirmed', true],
        ];
    }

    public function testAcceptedObservationDoesNotBorrowAnOlderSourceDetail(): void
    {
        $order = $this->store->order();
        $attempt = array_replace(TransactionMetadataStore::linked(), [
            'state' => 'processing', 'source_status' => 'processing', 'source_status_detail' => 'pending',
        ]);
        $this->repository->save($order, $attempt);
        $attempt = array_replace($attempt, ['state' => 'confirmed', 'source_status' => 'processed', 'source_status_detail' => null]);

        $saved = $this->repository->save($order, $attempt);

        $this->assertSame('confirmed', $saved['state']);
        $this->assertSame('processed', $saved['source_status']);
        $this->assertNull($saved['source_status_detail']);
    }

    /** @dataProvider operationObservationProvider */
    public function testOperationOutcomesSurviveDelayedWritesWhileReferenceAliasesAreEnriched(
        string $storedState,
        string $incomingState,
        string $expectedState
    ): void {
        $order = $this->store->order();
        $attempt = TransactionMetadataStore::linked();
        $attempt['operations'] = [[
            'operation_id' => 'refund-a', 'amount' => '5.00', 'currency' => 'BRL',
            'state' => $storedState, 'references' => ['refund_payment_id' => 'REFPAYA'],
        ]];
        $this->repository->save($order, $attempt);
        $attempt['operations'][0]['state'] = $incomingState;
        $attempt['operations'][0]['references'] = ['refund_order_id' => 'REFORDA'];

        $saved = $this->repository->save($order, $attempt);

        $this->assertSame($expectedState, $saved['operations'][0]['state']);
        $this->assertSame(['refund_order_id' => 'REFORDA', 'refund_payment_id' => 'REFPAYA'], $saved['operations'][0]['references']);
        $this->assertSame($saved, $this->repository->all($order)['attempt-a']);
        $saves = $this->store->saves;
        $this->assertSame($saved, $this->repository->save($order, $attempt));
        $this->assertSame($saves, $this->store->saves);
    }

    public static function operationObservationProvider(): array
    {
        return [
            'a confirmed refund cannot return to processing' => ['confirmed', 'processing', 'confirmed'],
            'an uncertain response cannot erase a confirmed refund' => ['confirmed', 'unknown', 'confirmed'],
            'a delayed failure cannot erase a confirmed refund' => ['confirmed', 'failed', 'confirmed'],
            'a failed operation cannot become pending again' => ['failed', 'processing', 'failed'],
            'a failed operation cannot become uncertain again' => ['failed', 'unknown', 'failed'],
            'a definitive confirmation can resolve an earlier failure' => ['failed', 'confirmed', 'confirmed'],
            'a pending operation may need reconciliation' => ['processing', 'unknown', 'unknown'],
            'a pending refund can be confirmed' => ['processing', 'confirmed', 'confirmed'],
            'a pending refund can fail' => ['processing', 'failed', 'failed'],
            'an uncertain refund may be observed as processing' => ['unknown', 'processing', 'processing'],
            'an uncertain refund can be confirmed' => ['unknown', 'confirmed', 'confirmed'],
        ];
    }

    /** @testWith ["5.01", "USD"]
     *            ["5", "CLP"]
     */
    public function testNativeRefundContextEnrichesLegacyOperationsAndSurvivesOlderObservations(string $nativeAmount, string $nativeCurrency): void
    {
        $order = $this->store->order();
        $legacy = TransactionMetadataStore::linked();
        $legacy['operations'] = [['operation_id' => 'wc_refund_501', 'amount' => '2.51', 'currency' => 'BRL',
            'state' => 'unknown', 'references' => ['refund_order_id' => 'REF1']]];
        $stored = $this->repository->save($order, $legacy);
        $this->assertArrayNotHasKey('native_amount', $this->repository->all($order)['attempt-a']['operations'][0]);
        $enriched = $legacy;
        $enriched['operations'][0] += ['native_amount' => $nativeAmount, 'native_currency' => $nativeCurrency];
        $saved = $this->repository->save($order, $enriched);
        $this->assertSame($nativeAmount, $saved['operations'][0]['native_amount']);
        $this->assertSame($nativeCurrency, $saved['operations'][0]['native_currency']);
        $this->assertSame($saved, $this->repository->save($order, $legacy));
        $this->assertSame($saved, $this->repository->all($order)['attempt-a']);
        $this->assertSame($stored['operations'][0], array_diff_key($saved['operations'][0], array_flip(['native_amount', 'native_currency'])));
    }

    /** @testWith ["native_amount", "5.02"]
     *            ["native_currency", "EUR"]
     */
    public function testRejectsReplacingTheOriginalNativeRefundContext(string $field, string $value): void
    {
        $order = $this->store->order();
        $attempt = TransactionMetadataStore::linked();
        $attempt['operations'] = [['operation_id' => 'wc_refund_501', 'amount' => '2.51', 'currency' => 'BRL', 'state' => 'processing',
            'references' => [], 'native_amount' => '5.01', 'native_currency' => 'USD']];
        $this->repository->save($order, $attempt);
        $before = $this->store->rows;
        $attempt['operations'][0][$field] = $value;
        try {
            $this->repository->save($order, $attempt);
            $this->fail('The original native amount/currency was replaced.');
        } catch (InvalidArgumentException $failure) {
            $this->assertSame($before, $this->store->rows);
        }
    }

    /** @testWith [{"native_amount":"5.01"}]
     *            [{"native_currency":"USD"}]
     *            [{"native_amount":5.01,"native_currency":"USD"}]
     *            [{"native_amount":"-5.01","native_currency":"USD"}]
     *            [{"native_amount":"0.00","native_currency":"USD"}]
     *            [{"native_amount":"5.001","native_currency":"USD"}]
     *            [{"native_amount":"5.01","native_currency":"usd"}]
     *            [{"native_amount":"5.01","native_currency":"CLP"}]
     *            [{"native_amount":null,"native_currency":null}]
     *            [{"native_amount":"5.01","native_currency":"USD","token":"invalid"}]
     */
    public function testRejectsIncompleteOrInvalidNativeRefundContext(array $patch): void
    {
        $attempt = TransactionMetadataStore::linked();
        $attempt['operations'] = [array_merge(['operation_id' => 'wc_refund_501', 'amount' => '2.51', 'currency' => 'BRL',
            'state' => 'processing', 'references' => []], $patch)];
        $this->expectException(InvalidArgumentException::class);
        $this->repository->save($this->store->order(), $attempt);
    }

    /** @dataProvider conflictingContextProvider */
    public function testRejectsReplacingAnExistingBinding(string $field, $value): void
    {
        $order = $this->store->order();
        $this->repository->save($order, TransactionMetadataStore::linked());
        $before = $this->store->rows;
        try {
            $this->repository->save($order, array_replace(TransactionMetadataStore::linked(), [$field => $value]));
            $this->fail('Conflicting attempt was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($before, $this->store->rows);
        }
    }

    public function conflictingContextProvider(): array
    {
        return [
            ['seller_reference', '5678'], ['gateway_id', 'another-gateway'], ['environment', 'homologation'],
            ['amount', '28.00'], ['currency', 'USD'], ['fingerprint', str_repeat('b', 64)],
            ['idempotency_key', 'other-key'], ['external_reference', 'WC-76'], ['order_reference', 'PPORDOTHER'],
            ['payments', [['reference' => 'PPPAYOTHER', 'amount' => '27.00', 'currency' => 'BRL']]],
        ];
    }

    /** @dataProvider invalidAttemptProvider */
    public function testRejectsInvalidOrSensitiveFields(array $patch): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repository->save($this->store->order(), array_replace(TransactionMetadataStore::attempt(), $patch));
    }

    public function invalidAttemptProvider(): array
    {
        return [
            [['schema_version' => 2]], [['order_id' => 76]], [['amount' => 27.0]], [['amount' => '-1']],
            [['currency' => 'brl']], [['seller_reference' => 1234]], [['attempt_id' => '']],
            [['fingerprint' => 'incomplete']], [['environment' => 'test']], [['dispatch_state' => 'rejected']],
            [['token' => 'must-never-persist']], [['state' => 'approved']], [['source_status' => ['invalid']]],
            [['payments' => [['reference' => 'PPPAYTESTA', 'amount' => '27.00', 'currency' => 'BRL']]]],
            [['order_reference' => '123']], [['external_reference' => "WC-75\n"]], [['operations' => [['token' => 'invalid']]]],
        ];
    }

    public function testRejectsReferencesOwnedByAnotherAttempt(): void
    {
        $order = $this->store->order();
        $this->repository->save($order, TransactionMetadataStore::linked());
        $this->expectException(RuntimeException::class);
        $this->repository->save($order, TransactionMetadataStore::linked('attempt-b'));
    }

    public function testDetectsFailedPersistence(): void
    {
        $this->store->discardWrites = true;
        $this->expectException(RuntimeException::class);
        $this->repository->save($this->store->order(), TransactionMetadataStore::linked());
    }

    public function testRepairsIndexesFromTheAuthoritativeRecord(): void
    {
        $order = $this->store->order();
        $this->store->seed(TransactionAttemptRepository::META_KEY, TransactionMetadataStore::linked());
        $this->repository->save($order, TransactionMetadataStore::attempt());
        $this->assertSame('PPPAYTESTA', $this->store->order()->get_meta(PaymentMetadata::PAYMENT_IDS_META_KEY));
    }

    public function testRejectsConflictingDuplicateMetadataWithoutDependingOnReadOrder(): void
    {
        $this->store->seed(TransactionAttemptRepository::META_KEY, TransactionMetadataStore::linked());
        $this->store->seed(TransactionAttemptRepository::META_KEY, array_replace(TransactionMetadataStore::linked(), ['seller_reference' => '5678']));
        $this->expectException(RuntimeException::class);
        $this->repository->all($this->store->order());
    }

    public function testIdenticalDuplicateRowsAndOperationAliasesRemainStable(): void
    {
        $attempt = TransactionMetadataStore::linked();
        $attempt['operations'] = [['operation_id' => 'refund-a', 'amount' => '5.00', 'currency' => 'BRL', 'state' => 'processing', 'references' => ['refund_payment_id' => 'REFPAYA']]];
        $this->store->seed(TransactionAttemptRepository::META_KEY, $attempt);
        $this->store->seed(TransactionAttemptRepository::META_KEY, $attempt);
        $attempt['operations'][0]['references'] = ['refund_order_id' => 'REFORDA'];
        $saved = $this->repository->save($this->store->order(), $attempt);
        $this->assertSame(['refund_order_id' => 'REFORDA', 'refund_payment_id' => 'REFPAYA'], $saved['operations'][0]['references']);
        $this->assertCount(1, $this->repository->all($this->store->order()));
    }

    /** @dataProvider conflictingOperationProvider */
    public function testRefundOperationIdentityCannotBeRebound(array $patch): void
    {
        $attempt = TransactionMetadataStore::linked();
        $attempt['operations'] = [['operation_id' => 'refund-a', 'amount' => '5.00', 'currency' => 'BRL', 'state' => 'processing', 'references' => ['refund_order_id' => 'REFORDA']]];
        $this->repository->save($this->store->order(), $attempt);
        $before = $this->store->rows;
        $attempt['operations'][0] = array_replace($attempt['operations'][0], $patch);
        try {
            $this->repository->save($this->store->order(), $attempt);
            $this->fail('Conflicting refund operation was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($before, $this->store->rows);
        }
    }

    public function conflictingOperationProvider(): array
    {
        return [[['amount' => '6.00']], [['references' => ['refund_order_id' => 'REFORDB']]]];
    }

    public function testRejectsUnsavedOrdersAndReusingTheCallersInstance(): void
    {
        try {
            $this->repository->all($this->store->order(0));
            $this->fail('Unsaved order accepted.');
        } catch (InvalidArgumentException $exception) {
            $order = $this->store->order();
            $repository = new TransactionAttemptRepository(static function () use ($order) { return $order; });
            $this->expectException(RuntimeException::class);
            $repository->all($order);
        }
    }
    public function testRecoveredAssociationCanLackOriginalCreateKeyAndLaterEnrichIt(): void
    {
        $record = TransactionMetadataStore::linked('PPORDTESTA');
        $record['idempotency_key'] = null;
        $this->assertNull($this->repository->save($this->store->order(), $record)['idempotency_key']);
        $record['idempotency_key'] = 'real-original-key';
        $this->assertSame('real-original-key', $this->repository->save($this->store->order(), $record)['idempotency_key']);
        $record['idempotency_key'] = null;
        $this->assertSame('real-original-key', $this->repository->save($this->store->order(), $record)['idempotency_key']);
    }

    public function testAnUnlinkedCreateStillRequiresItsOriginalKey(): void
    {
        $record = TransactionMetadataStore::attempt();
        $record['idempotency_key'] = null;
        $this->expectException(\InvalidArgumentException::class);
        $this->repository->save($this->store->order(), $record);
    }

    /** @dataProvider malformedPersistedRows */
    public function testMalformedPersistedRowsAreRejectedBeforeAnyWrite(string $variant): void
    {
        $fresh = Mockery::mock(\WC_Order::class);
        $fresh->shouldReceive('get_id')->andReturn(75);
        $fresh->shouldReceive('read_meta_data')->once()->with(true);
        $rows = 'not-an-array';
        if ($variant === 'not metadata') {
            $rows = [new \stdClass()];
        } elseif ($variant !== 'not array') {
            $meta = Mockery::mock(\WC_Meta_Data::class);
            $data = ['id' => 1, 'value' => TransactionMetadataStore::linked()];
            if ($variant === 'missing id') unset($data['id']);
            if ($variant === 'zero id') $data['id'] = 0;
            if ($variant === 'invalid id') $data['id'] = 'metadata-id';
            if ($variant === 'invalid value') $data['value'] = 'not-an-attempt';
            $meta->shouldReceive('get_data')->once()->andReturn($data);
            $rows = [$meta];
        }
        $fresh->shouldReceive('get_meta')->once()->with(TransactionAttemptRepository::META_KEY, false)->andReturn($rows);
        $fresh->shouldNotReceive('save', 'save_meta_data', 'update_meta_data', 'add_meta_data');
        $repository = new TransactionAttemptRepository(static function () use ($fresh) { return $fresh; });

        try {
            $repository->save($this->store->order(), TransactionMetadataStore::linked());
            self::fail('Malformed persisted metadata was accepted.');
        } catch (RuntimeException $failure) {
            self::assertStringStartsWith('Invalid transaction attempt metadata', $failure->getMessage());
            self::assertSame([], $this->store->rows);
            self::assertSame(0, $this->store->saves);
        }
    }

    public static function malformedPersistedRows(): array
    {
        return array_map(static function (string $variant): array { return [$variant]; },
            ['not array', 'not metadata', 'missing id', 'zero id', 'invalid id', 'invalid value']);
    }

    public function testPersistedAttemptsWithSharedReferencesCannotBeReadOrRebound(): void
    {
        $this->store->seed(TransactionAttemptRepository::META_KEY, TransactionMetadataStore::linked());
        $this->store->seed(TransactionAttemptRepository::META_KEY, TransactionMetadataStore::linked('attempt-b'));
        $before = $this->store->rows;
        try {
            $this->repository->save($this->store->order(), TransactionMetadataStore::attempt('attempt-c'));
            self::fail('Ambiguous reference ownership was accepted.');
        } catch (RuntimeException $failure) {
            self::assertSame('Conflicting transaction reference ownership.', $failure->getMessage());
            self::assertSame($before, $this->store->rows);
            self::assertSame(0, $this->store->saves);
        }
    }

    /** @dataProvider malformedOperations */
    public function testMalformedOperationCollectionsAreRejectedWithoutPersistence($operations, string $message): void
    {
        $attempt = TransactionMetadataStore::linked();
        $attempt['operations'] = $operations;
        try {
            $this->repository->save($this->store->order(), $attempt);
            self::fail('Invalid operations were persisted.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame($message, $failure->getMessage());
            self::assertSame([], $this->store->rows);
            self::assertSame(0, $this->store->saves);
        }
    }

    public static function malformedOperations(): array
    {
        $operation = ['operation_id' => 'refund-a', 'amount' => '5.00', 'currency' => 'BRL', 'state' => 'processing', 'references' => []];
        return [
            'scalar collection' => ['invalid', 'Invalid transaction operations.'],
            'associative collection' => [['refund-a' => $operation], 'Invalid transaction operations.'],
            'duplicate operation' => [[$operation, $operation], 'Duplicate transaction operation.'],
            'references not array' => [[array_replace($operation, ['references' => null])], 'Invalid transaction operation references.'],
            'unknown reference key' => [[array_replace($operation, ['references' => ['payment_id' => 'REF1']])], 'Invalid transaction operation references.'],
            'non-string reference' => [[array_replace($operation, ['references' => ['refund_payment_id' => 123]])], 'Invalid transaction operation reference.'],
            'control character reference' => [[array_replace($operation, ['references' => ['refund_order_id' => "REF1\n"]])], 'Invalid transaction operation reference.'],
        ];
    }

    public function testPersistedRecordDoesNotCompensateForALostPaymentIndex(): void
    {
        $this->store->discardKeys = [PaymentMetadata::PAYMENT_IDS_META_KEY];
        try {
            $this->repository->save($this->store->order(), TransactionMetadataStore::linked());
            self::fail('An unverified index was accepted.');
        } catch (RuntimeException $failure) {
            self::assertSame('Transaction indexes persistence could not be verified.', $failure->getMessage());
            self::assertSame(1, $this->store->saves);
            $fresh = $this->store->order();
            self::assertSame('', $fresh->get_meta(PaymentMetadata::PAYMENT_IDS_META_KEY));
            self::assertSame('PPORDTESTA', $fresh->get_meta(TransactionReferences::ORDER_IDS_META_KEY));
            $records = $fresh->get_meta(TransactionAttemptRepository::META_KEY, false);
            self::assertCount(1, $records);
            self::assertSame('attempt-a', $records[0]->get_data()['value']['attempt_id']);
        }
    }
}
