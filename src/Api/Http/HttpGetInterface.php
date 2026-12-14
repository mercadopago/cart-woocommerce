<?php

namespace MercadoPago\Woocommerce\Api\Http;

if (!defined('ABSPATH')) {
    exit;
}

interface HttpGetInterface
{
    public function get(string $uri, array $headers = []): HttpResponse;
}
