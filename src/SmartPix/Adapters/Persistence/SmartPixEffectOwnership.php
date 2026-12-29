<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SmartPix\Adapters\Persistence;

use MercadoPago\Woocommerce\Order\TransactionEffectOwnership;
use MercadoPago\Woocommerce\SmartPix\Contracts\SmartPixEffectOwnershipStore;
use wpdb;

if (!defined('ABSPATH')) {
    exit;
}

/** Preserves Smart Pix's storage namespace, contract and supported native effects. */
final class SmartPixEffectOwnership extends TransactionEffectOwnership implements SmartPixEffectOwnershipStore
{
    public function __construct(wpdb $database, ?callable $clock = null)
    {
        parent::__construct($database, $clock, '_mp_smart_pix_effect_owner_');
    }

    protected function effects(): array
    {
        return ['complete_payment', 'mark_failed', 'mark_cancelled', 'record_full_refund'];
    }
}
