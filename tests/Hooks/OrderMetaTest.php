<?php

namespace MercadoPago\Woocommerce\Tests\Hooks;

use MercadoPago\Woocommerce\Hooks\OrderMeta;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

if (!defined('ABSPATH')) {
    exit;
}

class OrderMetaTest extends TestCase
{
    protected function setUp(): void
    {
        WP_Mock::setUp();
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
        Mockery::close();
    }

    /** @dataProvider singleValueProvider */
    public function testGetPreservesSingleFlagAndWooCommerceValue(bool $single): void
    {
        $value = $single ? 'first-attempt' : [new \WC_Meta_Data(['key' => '_fixture_attempt', 'value' => 'first-attempt'])];
        $arguments = null;
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_meta')->once()
            ->andReturnUsing(function ($key, $requestedSingle) use (&$arguments, $value) {
                $arguments = [$key, $requestedSingle];
                return $value;
            });

        $this->assertSame($value, (new OrderMeta())->get($order, '_fixture_attempt', $single));
        $this->assertSame(['_fixture_attempt', $single], $arguments);
    }

    public static function singleValueProvider(): array
    {
        return ['single value' => [true], 'multiple WC_Meta_Data objects' => [false]];
    }

    public function testGetDefaultsToSingleValue(): void
    {
        $arguments = null;
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('get_meta')->once()
            ->andReturnUsing(function ($key, $single) use (&$arguments) {
                $arguments = [$key, $single];
                return '';
            });

        $this->assertSame('', (new OrderMeta())->get($order, '_fixture_absent'));
        $this->assertSame(['_fixture_absent', true], $arguments);
    }

    /** @dataProvider uniqueValueProvider */
    public function testAddPreservesValueAndUniqueFlagWithoutSaving(bool $unique): void
    {
        $arguments = null;
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('add_meta_data')->once()
            ->andReturnUsing(function ($key, $value, $requestedUnique) use (&$arguments) {
                $arguments = [$key, $value, $requestedUnique];
            });
        $order->shouldNotReceive('save');

        (new OrderMeta())->add($order, '_fixture_attempt', ['id' => 'attempt-one'], $unique);

        $this->assertSame(['_fixture_attempt', ['id' => 'attempt-one'], $unique], $arguments);
    }

    public static function uniqueValueProvider(): array
    {
        return ['append allowed' => [false], 'unique entry' => [true]];
    }

    public function testAddDefaultsToNonUniqueMetadata(): void
    {
        $arguments = null;
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('add_meta_data')->once()
            ->andReturnUsing(function (...$args) use (&$arguments) {
                $arguments = $args;
            });
        $order->shouldNotReceive('save');

        (new OrderMeta())->add($order, '_fixture_attempt', 'attempt-one');

        $this->assertSame(['_fixture_attempt', 'attempt-one', false], $arguments);
    }

    /** @dataProvider metadataValueProvider */
    public function testUpdatePersistsAfterWritingTheUnchangedMetadataValue($value): void
    {
        $calls = [];
        $order = Mockery::mock('WC_Order');
        $order->shouldReceive('update_meta_data')->once()
            ->andReturnUsing(function ($key, $updatedValue) use (&$calls) {
                $calls[] = ['update', $key, $updatedValue];
            });
        $order->shouldReceive('save')
            ->andReturnUsing(function () use (&$calls) {
                $calls[] = ['save'];
                return 12;
            });

        (new OrderMeta())->update($order, '_fixture_state', $value);

        $this->assertSame([['update', '_fixture_state', $value], ['save']], $calls);
    }

    public function testAddWithoutOrderSaveWritesOnlyTheMetaWithTheFullSaveSkippedAroundIt(): void
    {
        $filter = 'woocommerce_orders_table_datastore_should_save_after_meta_change';
        $steps = [];
        $added = null;

        WP_Mock::expectFilterAdded($filter, WP_Mock\Functions::type('callable'), PHP_INT_MAX);
        WP_Mock::userFunction('remove_filter', [
            'times' => 1,
            'return' => function ($tag, $callback, $priority) use ($filter, &$steps, &$added) {
                $steps[] = 'remove';
                $this->assertSame($filter, $tag);
                $this->assertSame(PHP_INT_MAX, $priority);
                $added = $callback;
                return true;
            },
        ]);

        $order = Mockery::mock(\WC_Order::class);
        $order->expects()->add_meta_data('_mp_approved_payment', ['id' => '111'], false)->andReturnUsing(function () use (&$steps) {
            $steps[] = 'update';
        });
        $order->expects()->save_meta_data()->andReturnUsing(function () use (&$steps) {
            $steps[] = 'save_meta';
        });
        $order->shouldNotReceive('save');

        (new OrderMeta())->addWithoutOrderSave($order, '_mp_approved_payment', ['id' => '111']);

        $this->assertSame(['update', 'save_meta', 'remove'], $steps);
        $this->assertFalse($added(), 'HPOS must not run the full save after this meta change');
    }

    public function testAddWithoutOrderSaveRemovesTheFilterWhenTheWriteFails(): void
    {
        WP_Mock::expectFilterAdded(
            'woocommerce_orders_table_datastore_should_save_after_meta_change',
            WP_Mock\Functions::type('callable'),
            PHP_INT_MAX
        );
        WP_Mock::userFunction('remove_filter', ['times' => 1, 'return' => true]);

        $order = Mockery::mock(\WC_Order::class);
        $order->expects()->add_meta_data('_mp_approved_payment', ['id' => '111'], false);
        $order->expects()->save_meta_data()->andThrow(new \RuntimeException('db down'));

        $this->expectException(\RuntimeException::class);

        (new OrderMeta())->addWithoutOrderSave($order, '_mp_approved_payment', ['id' => '111']);
    }

    /** @dataProvider metaOnlyWriteSupportProvider */
    public function testAddWithoutOrderSaveWritesOnlyWhereTheFullSaveCanBeSkipped(
        bool $ordersTable,
        string $version,
        bool $writes
    ): void {
        $meta = new class ($ordersTable, $version) extends OrderMeta {
            private bool $ordersTable;
            private string $version;

            public function __construct(bool $ordersTable, string $version)
            {
                $this->ordersTable = $ordersTable;
                $this->version = $version;
            }

            protected function usesOrdersTable(): bool
            {
                return $this->ordersTable;
            }

            protected function wooCommerceVersion(): string
            {
                return $this->version;
            }
        };

        $order = Mockery::mock(\WC_Order::class);
        $order->shouldNotReceive('save');
        if ($writes) {
            WP_Mock::expectFilterAdded(
                'woocommerce_orders_table_datastore_should_save_after_meta_change',
                WP_Mock\Functions::type('callable'),
                PHP_INT_MAX
            );
            WP_Mock::userFunction('remove_filter', ['times' => 1, 'return' => true]);
            $order->expects()->add_meta_data('_mp_approved_payment', ['id' => '111'], false);
            $order->expects()->save_meta_data();
        } else {
            $order->shouldNotReceive('add_meta_data');
            $order->shouldNotReceive('save_meta_data');
        }

        $this->assertSame($writes, $meta->addWithoutOrderSave($order, '_mp_approved_payment', ['id' => '111']));
    }

    public function testRealStoreProbesReadTheOrdersTableAndTheWooCommerceVersion(): void
    {
        $meta = new OrderMeta();
        $probe = static function (string $method) use ($meta) {
            $reflection = new \ReflectionMethod(OrderMeta::class, $method);
            $reflection->setAccessible(true);

            return $reflection->invoke($meta);
        };

        // Without WooCommerce's OrderUtil (no HPOS support) the store is the legacy one, which always writes.
        $this->assertFalse($probe('usesOrdersTable'));
        $this->assertSame(defined('WC_VERSION') ? (string) WC_VERSION : '', $probe('wooCommerceVersion'));
        $this->assertTrue($probe('canWriteWithoutOrderSave'));
    }

    public function testGetAllByInsertionReturnsEveryValueOrderedByRowId(): void
    {
        $order = Mockery::mock(\WC_Order::class);
        $order->expects()->get_meta('_mp_approved_payment', false)->andReturn([
            $this->metaRow(12, 'second'),
            $this->metaRow(null, 'unsaved'),
            $this->metaRow(7, 'first'),
        ]);

        $this->assertSame(['first', 'second', 'unsaved'], (new OrderMeta())->getAllByInsertion($order, '_mp_approved_payment'));
    }

    public function testGetAllByInsertionReturnsAnEmptyListWithoutRows(): void
    {
        $order = Mockery::mock(\WC_Order::class);
        $order->expects()->get_meta('_mp_approved_payment', false)->andReturn([]);

        $this->assertSame([], (new OrderMeta())->getAllByInsertion($order, '_mp_approved_payment'));
    }

    public static function metaOnlyWriteSupportProvider(): array
    {
        return [
            'HPOS before WooCommerce 8.8 (review: full save on 8.7)' => [true, '8.7.0', false],
            'HPOS without a known WooCommerce version' => [true, '', false],
            'HPOS from WooCommerce 8.8' => [true, '8.8.0', true],
            'HPOS on a current WooCommerce' => [true, '10.7.0', true],
            'legacy storage on the oldest supported WooCommerce' => [false, '5.5.2', true],
            'legacy storage on WooCommerce 8.7' => [false, '8.7.0', true],
        ];
    }

    public static function metadataValueProvider(): array
    {
        return ['string' => ['approved'], 'array' => [['attempt' => 'one', 'status' => 'pending']], 'empty string' => ['']];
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
}
