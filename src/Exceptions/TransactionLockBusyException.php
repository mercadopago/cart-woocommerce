<?php

namespace MercadoPago\Woocommerce\Exceptions;

use RuntimeException;

if (!defined('ABSPATH')) {
    // @codeCoverageIgnoreStart
    exit;
    // @codeCoverageIgnoreEnd
}

/**
 * Another worker owns the order's transaction postpayment lock, so no status effect was applied.
 * Callers that report a result must not present it as success. The message is fixed on purpose.
 */
class TransactionLockBusyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Transaction effects are busy.');
    }
}
