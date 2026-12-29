<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

if (!defined('ABSPATH')) {
    exit;
}

final class TransactionException extends \RuntimeException
{
    private string $category;

    private ?string $apiCode;

    public function __construct(string $category, int $httpStatus = 0, ?string $apiCode = null)
    {
        parent::__construct('Fast Payments transaction could not be completed.', $httpStatus);
        $this->category = $category;
        $this->apiCode = $apiCode !== null && preg_match('/\ACPP_OA_[0-9]{1,16}\z/D', $apiCode) === 1 ? $apiCode : null;
    }

    public function category(): string
    {
        return $this->category;
    }

    public function apiCode(): ?string
    {
        return $this->apiCode;
    }
}
