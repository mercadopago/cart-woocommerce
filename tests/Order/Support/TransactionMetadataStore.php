<?php

namespace MercadoPago\Woocommerce\Tests\Order\Support;

use Mockery;
use WC_Meta_Data;
use WC_Order;

/** External WooCommerce CRUD boundary double, not a transaction implementation. */
class TransactionMetadataStore
{
    public array $rows = [];
    public int $saves = 0;
    public bool $discardWrites = false;
    public array $discardKeys = [];

    public function order(int $id = 75, string $class = WC_Order::class): WC_Order
    {
        $order = Mockery::mock($class);
        $pending = $this->rows;
        $order->shouldReceive('get_id')->andReturn($id);
        $order->shouldReceive('read_meta_data')->with(true)->andReturnUsing(function () use (&$pending): void {
            $pending = $this->rows;
        })->byDefault();
        $order->shouldReceive('get_meta')->andReturnUsing(static function (string $key, bool $single = true) use (&$pending) {
            $rows = array_values(array_filter($pending, static function (array $row) use ($key): bool {
                return $row['key'] === $key;
            }));
            return $single ? ($rows[0]['value'] ?? '') : array_map(static function (array $row): WC_Meta_Data {
                $meta = Mockery::mock(WC_Meta_Data::class);
                $meta->id = $row['id'];
                $meta->value = $row['value'];
                $meta->shouldReceive('get_data')->andReturn($row);
                return $meta;
            }, $rows);
        });
        $order->shouldReceive('add_meta_data')->andReturnUsing(static function (string $key, $value) use (&$pending): void {
            $metaId = $pending === [] ? 1 : max(array_keys($pending)) + 1;
            $pending[$metaId] = ['id' => $metaId, 'key' => $key, 'value' => $value];
        });
        $order->shouldReceive('update_meta_data')->andReturnUsing(static function (string $key, $value, int $metaId = 0) use (&$pending): void {
            foreach ($pending as $id => $row) {
                if ($row['key'] === $key && ($metaId === 0 || $metaId === $id)) {
                    $pending[$id]['value'] = $value;
                    return;
                }
            }
            $id = $pending === [] ? 1 : max(array_keys($pending)) + 1;
            $pending[$id] = ['id' => $id, 'key' => $key, 'value' => $value];
        });
        $order->shouldReceive('delete_meta_data')->andReturnUsing(static function (string $key) use (&$pending): void {
            foreach ($pending as $id => $row) {
                if ($row['key'] === $key) {
                    unset($pending[$id]);
                }
            }
        });
        $order->shouldReceive('delete_meta_data_value')->andReturnUsing(static function (string $key, $value) use (&$pending): void {
            foreach ($pending as $id => $row) {
                if ($row['key'] === $key && $row['value'] === $value) {
                    unset($pending[$id]);
                }
            }
        });
        $persist = function () use (&$pending): void {
            $this->saves++;
            if (!$this->discardWrites) {
                $this->rows = array_filter($pending, function (array $row): bool {
                    return !in_array($row['key'], $this->discardKeys, true);
                });
            }
        };
        $order->shouldReceive('save_meta_data')->andReturnUsing($persist)->byDefault();
        $order->shouldReceive('save')->andReturnUsing(static function () use ($persist, $id): int {
            $persist();
            return $id;
        })->byDefault();
        return $order;
    }

    public function seed(string $key, $value): void
    {
        $id = count($this->rows) + 1;
        $this->rows[$id] = ['id' => $id, 'key' => $key, 'value' => $value];
    }

    public static function attempt(string $id = 'attempt-a'): array
    {
        return [
            'schema_version' => 1, 'attempt_id' => $id, 'order_id' => 75,
            'gateway_id' => 'woo-mercado-pago-custom', 'seller_reference' => '1234',
            'environment' => 'production', 'external_reference' => 'WC-75',
            'amount' => '27.00', 'currency' => 'BRL', 'fingerprint' => str_repeat('a', 64),
            'idempotency_key' => 'key-' . $id, 'dispatch_state' => 'prepared',
            'order_reference' => null, 'payments' => [],
        ];
    }

    public static function linked(string $id = 'attempt-a'): array
    {
        return array_replace(self::attempt($id), [
            'order_reference' => 'PPORDTESTA', 'dispatch_state' => 'resolved',
            'payments' => [['reference' => 'PPPAYTESTA', 'amount' => '27.00', 'currency' => 'BRL']],
        ]);
    }
}
