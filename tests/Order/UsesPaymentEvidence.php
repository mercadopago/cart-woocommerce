<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\PaymentAttempt;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use Mockery;
use WC_Order;

trait UsesPaymentEvidence
{
    private $previousDatabase;

    private function installOwnershipDatabase(): void
    {
        $this->previousDatabase = $GLOBALS['wpdb'] ?? null;
        $database = Mockery::mock(\stdClass::class);
        $database->options = 'wp_options';
        $database->shouldReceive('prepare')->andReturnUsing(static function ($sql, ...$values) {
            return $values;
        });
        $owners = [];
        $database->shouldReceive('query')->andReturnUsing(static function (array $values) use (&$owners) {
            [$key, $owner] = $values;
            if (isset($owners[$key])) {
                return 0;
            }
            $owners[$key] = $owner;
            return 1;
        });
        $database->shouldReceive('get_var')->andReturnUsing(static function (array $values) use (&$owners) {
            return $owners[$values[0]] ?? null;
        });
        $GLOBALS['wpdb'] = $database;
    }

    private function statusUsingEvidence(OrderMetadata $metadata, Requester $requester, Logs $logs): OrderStatus
    {
        $translations = Mockery::mock(StoreTranslations::class);
        $translations->orderStatus = [];
        $translations->commonMessages = [];
        $seller = Mockery::mock(Seller::class);
        $seller->shouldReceive('getCollectorId')->andReturn('310');
        return Mockery::mock(OrderStatus::class, [$translations, $metadata, $seller, $requester, $logs])
            ->makePartial();
    }

    private function withAttemptStorage(WC_Order $order): void
    {
        $values = [];
        $order->shouldReceive('get_meta')->andReturnUsing(static function ($key, bool $single = true) use (&$values) {
            return $single ? ($values[$key] ?? '') : (isset($values[$key]) ? [$values[$key]] : []);
        })->byDefault();
        $order->shouldReceive('update_meta_data')->andReturnUsing(static function ($key, $value) use (&$values) {
            $values[$key] = $value;
        });
        $order->shouldReceive('save_meta_data');
    }

    private function recordAttempts(WC_Order $order, array $ids, string $kind, string $reference): void
    {
        foreach ($ids as $id) {
            PaymentAttempt::record($order, $kind, (string) $id, [
                'reference' => $reference,
                'currency' => 'BRL',
                'amount' => 100,
                'collector' => '310',
                'ratio' => 1,
            ]);
        }
    }
}
