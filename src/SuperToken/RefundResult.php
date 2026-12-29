<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

if (!defined('ABSPATH')) {
    exit;
}

/** A provider refund observation, not evidence that a native refund was applied. */
final class RefundResult
{
    private array $data;

    public function __construct(string $reference, string $amount, string $currency, string $state, array $references)
    {
        $this->data = ['reference' => $reference, 'amount' => $amount, 'currency' => $currency,
            'state' => $state, 'references' => $references];
    }

    public function toArray(): array
    {
        return $this->data;
    }
}
