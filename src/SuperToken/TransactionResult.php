<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

if (!defined('ABSPATH')) {
    exit;
}

/** Validated domain facts; contains neither credentials nor the original provider payload. */
final class TransactionResult
{
    private array $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function state(): string
    {
        return $this->data['state'];
    }

    public function orderReference(): string
    {
        return $this->data['order_reference'];
    }

    public function transactionReference(): string
    {
        return $this->data['transaction_reference'];
    }

    public function toArray(): array
    {
        return $this->data;
    }
}
