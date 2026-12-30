<?php

namespace MercadoPago\Woocommerce\Tests\Traits;

use MercadoPago\Woocommerce\Helpers\PaymentMetadata;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use WC_Order;

trait TransactionMetadataMock
{
    /** Empty metadata rows at the external WooCommerce boundary for legacy fixtures. */
    protected function mockLegacyTransactionMetadata(WC_Order $order): void
    {
        foreach ([TransactionAttemptRepository::META_KEY, TransactionReferences::ORDER_IDS_META_KEY,
            TransactionReferences::RECOVERY_ORDER_IDS_META_KEY, TransactionReferences::RECOVERY_CONTEXTS_META_KEY,
            TransactionReferences::UNSETTLED_CHARGES_META_KEY,
            PaymentMetadata::PAYMENT_IDS_META_KEY] as $key) {
            $order->shouldReceive('get_meta')->with($key, false)->andReturn([])->byDefault();
        }
    }
}
