<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

if (!defined('ABSPATH')) {
    exit;
}

/** Authenticated transaction facts and individually identified refund observations. */
final class TransactionUpdate
{
    private TransactionResult $transaction;
    private array $refunds;

    public function __construct(TransactionResult $transaction, array $refunds)
    {
        $this->transaction = $transaction;
        $this->refunds = $refunds;
    }

    public function transaction(): TransactionResult
    {
        return $this->transaction;
    }

    /** @return RefundResult[] */
    public function refunds(): array
    {
        return $this->refunds;
    }
}
