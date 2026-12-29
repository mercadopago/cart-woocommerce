<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\Api\Core;

use InvalidArgumentException;
use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;

if (!defined('ABSPATH')) {
    exit;
}

/** P&P Orders protocol. Product validation and response interpretation belong to callers. */
final class OrdersClient
{
    private HttpClientInterface $httpClient;

    private string $basePath;

    public function __construct(HttpClientInterface $httpClient, string $environment = 'production')
    {
        if (!in_array($environment, ['production', 'homologation'], true)) {
            throw new InvalidArgumentException('Invalid Orders environment.');
        }
        $this->httpClient = $httpClient;
        $this->basePath = $environment === 'homologation' ? '/homol/plugins-platforms' : '/plugins-platforms';
    }

    public function basePath(): string
    {
        return $this->basePath;
    }

    public function create(array $payload, array $headers, ?callable $onDispatch = null): HttpResponse
    {
        return $this->request('POST', '', $headers, $payload, $onDispatch);
    }

    public function find(string $reference, array $headers): HttpResponse
    {
        return $this->request('GET', $this->referencePath($reference), $headers);
    }

    public function cancel(string $reference, array $headers, ?callable $onDispatch = null): HttpResponse
    {
        return $this->request('POST', $this->referencePath($reference) . '/cancel', $headers, null, $onDispatch);
    }

    public function refund(string $reference, ?array $payload, array $headers, ?callable $onDispatch = null): HttpResponse
    {
        return $this->request('POST', $this->referencePath($reference) . '/refund', $headers, $payload, $onDispatch);
    }

    public static function requestId(HttpResponse $response): ?string
    {
        foreach ($response->getHeaders() as $name => $value) {
            if (!is_string($name) || strcasecmp($name, 'x-request-id') !== 0 || !is_string($value)) {
                continue;
            }
            $value = trim($value);
            return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $value) === 1 ? $value : null;
        }
        return null;
    }

    private function referencePath(string $reference): string
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,255}\z/D', $reference) !== 1) {
            throw new InvalidArgumentException('Invalid Orders reference.');
        }
        return '/' . rawurlencode($reference);
    }

    private function request(
        string $method,
        string $suffix,
        array $headers,
        ?array $payload = null,
        ?callable $onDispatch = null
    ): HttpResponse {
        $body = $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR);
        if ($body !== null && !$this->hasContentType($headers)) {
            $headers['Content-Type'] = 'application/json';
        }
        // Serialization and path validation must finish before financial admission.
        if ($onDispatch !== null) {
            $onDispatch();
        }
        if ($method === 'GET') {
            return $this->httpClient->request($method, $this->basePath . '/v1/orders' . $suffix, $headers);
        }
        return $this->httpClient->request($method, $this->basePath . '/v1/orders' . $suffix, $headers, $body);
    }

    private function hasContentType(array $headers): bool
    {
        foreach ($headers as $name => $value) {
            if (is_string($name) && strcasecmp($name, 'content-type') === 0) {
                return true;
            }
        }
        return false;
    }
}
