<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Helpers\PaymentMetadata;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Interfaces\LogInterface;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\Order\TransactionResolver;
use MercadoPago\Woocommerce\Tests\Order\Support\TransactionMetadataStore;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

class TransactionResolverTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private TransactionMetadataStore $store;
    private TransactionResolver $resolver;
    private LogInterface $logger;

    protected function setUp(): void
    {
        $this->store = new TransactionMetadataStore();
        $this->logger = Mockery::mock(LogInterface::class);
        $this->logger->shouldReceive('warning')->never()->byDefault();
        $metadata = new OrderMetadata(new OrderMeta(), Mockery::mock(Logs::class));
        $this->resolver = new TransactionResolver($metadata, $this->logger, new TransactionAttemptRepository(function (int $id) {
            return $this->store->order($id);
        }));
    }

    public function testLegacyHistoryResolvesWithoutBackfillAndWithoutUsingTheLatestId(): void
    {
        $this->store->seed(PaymentMetadata::PAYMENT_IDS_META_KEY, '456');
        $this->store->seed('PAYMENT_ID: DATE', "123: 2026-11-01,\n456: 2026-11-02");
        $this->assertSame('payments', $this->resolver->resolve($this->store->order(), '123')['origin']);
        $this->assertSame('123', $this->resolver->resolve($this->store->order(), '123')['payment_reference']);
        $this->assertSame('unknown', $this->resolver->resolve($this->store->order(), '789')['origin']);
        $this->assertSame(0, $this->store->saves);
        $this->assertFalse(TransactionResolver::hasOrdersContext($this->store->order()));
    }

    public function testOrdersReferenceRequiresTheExplicitAssociationAndIsIndependentOfListPosition(): void
    {
        $this->store->seed(PaymentMetadata::PAYMENT_IDS_META_KEY, 'PPPAYTESTB, 123, PPPAYTESTA');
        $this->store->seed(TransactionReferences::ORDER_IDS_META_KEY, 'PPORDTESTB, PPORDTESTA');
        $this->store->seed(TransactionAttemptRepository::META_KEY, TransactionMetadataStore::linked());
        $order = $this->store->order();
        foreach (['PPORDTESTA', 'PPPAYTESTA'] as $reference) {
            $resolved = $this->resolver->resolve($order, $reference);
            $this->assertSame('orders', $resolved['origin']);
            $this->assertSame('fast_payments', $resolved['product']);
            $this->assertSame('attempt-a', $resolved['attempt_id']);
            $this->assertSame('PPPAYTESTA', $resolved['payment_reference']);
        }
        $this->assertSame('unknown', $this->resolver->resolve($order, 'PPPAYTESTB')['origin']);
        $this->assertTrue(TransactionResolver::hasOrdersContext($order));
    }

    /** @dataProvider incompleteMetadataProvider */
    public function testIncompleteOrConflictingContextRemainsUnknown(array $values, ?string $failureType): void
    {
        if ($failureType !== null) {
            $this->logger->shouldReceive('warning')->once()->with(
                'Transaction reference resolution failed.',
                'TransactionResolver',
                ['order_id' => 75, 'failure_type' => $failureType]
            );
        }
        $this->store->seed(PaymentMetadata::PAYMENT_IDS_META_KEY, 'PPPAYTESTA');
        foreach ($values as $value) {
            $this->store->seed(TransactionAttemptRepository::META_KEY, $value);
        }
        $order = $this->store->order();
        $this->assertSame('unknown', $this->resolver->resolve($order, 'PPPAYTESTA')['origin']);
        $this->assertSame('unknown', $this->resolver->resolve($order, 'not-a-reference')['origin']);
        $this->assertTrue(TransactionResolver::hasOrdersContext($order));
        $this->assertSame(0, $this->store->saves);
    }

    public function incompleteMetadataProvider(): array
    {
        return [
            [[], null], [[null], \RuntimeException::class], [[['schema_version' => 9]], \InvalidArgumentException::class],
            [[TransactionMetadataStore::attempt()], null],
            [[TransactionMetadataStore::linked(), array_replace(TransactionMetadataStore::linked(), ['seller_reference' => '5678'])], \RuntimeException::class],
        ];
    }

    public function testResolutionFailureLogsOnlyOrderAndFailureTypeEvenWhenTheExceptionContainsSensitiveDetails(): void
    {
        $metadata = new OrderMetadata(new OrderMeta(), Mockery::mock(Logs::class));
        $repository = new TransactionAttemptRepository(static function () {
            throw new \RuntimeException('sensitive-test-value must never enter the warning');
        });
        $this->logger->shouldReceive('warning')->once()->with(
            'Transaction reference resolution failed.',
            'TransactionResolver',
            ['order_id' => 75, 'failure_type' => \RuntimeException::class]
        );
        $resolver = new TransactionResolver($metadata, $this->logger, $repository);

        $this->assertSame('unknown', $resolver->resolve($this->store->order(), 'PPPAYTESTA')['origin']);
        $this->assertSame(0, $this->store->saves);
    }

    public function testLoggerFailureDoesNotChangeUnknownOwnershipOrWriteMetadata(): void
    {
        $this->store->seed(TransactionAttemptRepository::META_KEY, null);
        $this->logger->shouldReceive('warning')->once()->with(
            'Transaction reference resolution failed.',
            'TransactionResolver',
            ['order_id' => 75, 'failure_type' => \RuntimeException::class]
        )->andThrow(new \RuntimeException('Logger unavailable'));

        $this->assertSame('unknown', $this->resolver->resolve($this->store->order(), 'PPPAYTESTA')['origin']);
        $this->assertSame(0, $this->store->saves);
    }

    public function testSmartPixUsesItsOwnContractAndBinding(): void
    {
        $this->store->seed('_mp_payment_contract', OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1);
        $this->store->seed('_mp_pp_order_id', 'PPORDSMARTPIX');
        $this->store->seed('_mp_pp_payment_id', 'PPPAYSMARTPIX');
        $resolved = $this->resolver->resolve($this->store->order(), 'PPORDSMARTPIX');
        $this->assertSame('orders', $resolved['origin']);
        $this->assertSame('smart_pix', $resolved['product']);
        $this->assertNull($resolved['attempt_id']);
        $this->assertSame('unknown', $this->resolver->resolve($this->store->order(), 'PPORDOTHER')['origin']);
    }

    public function testPreparedAttemptBlocksLegacyFallbackEvenWithoutRemoteIds(): void
    {
        $this->store->seed(TransactionAttemptRepository::META_KEY, TransactionMetadataStore::attempt());
        $this->assertTrue(TransactionResolver::hasOrdersContext($this->store->order()));
        $this->assertSame('unknown', $this->resolver->resolve($this->store->order(), 'PPORDTESTA')['origin']);
    }
}
