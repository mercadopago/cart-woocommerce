<?php

namespace MercadoPago\Woocommerce\Order;

use Exception;
use MercadoPago\Woocommerce\Api\Http\HttpGetInterface;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;

if (!defined('ABSPATH')) {
    exit;
}

/** Provider responses for one order synchronization, including any observed outage. */
final class OrderSyncReads implements HttpGetInterface
{
    private HttpGetInterface $provider;
    private array $responses = [];
    private array $failures = [];

    public function __construct(HttpGetInterface $provider)
    {
        $this->provider = $provider;
    }

    public function get(string $uri, array $headers = []): HttpResponse
    {
        $key = hash('sha256', serialize([$uri, $headers]));
        if (isset($this->failures[$key])) {
            throw $this->failures[$key];
        }
        try {
            return $this->responses[$key] ??= $this->provider->get($uri, $headers);
        } catch (Exception $failure) {
            $this->failures[$key] = $failure;
            throw $failure;
        }
    }
}
