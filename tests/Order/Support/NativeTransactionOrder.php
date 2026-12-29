<?php

namespace MercadoPago\Woocommerce\Tests\Order\Support;

/** Native API declaration needed by the legacy method_exists guard; behavior is a CRUD boundary double. */
class NativeTransactionOrder extends \WC_Order
{
    public function get_status($context = 'view')
    {
        return 'pending';
    }
}
