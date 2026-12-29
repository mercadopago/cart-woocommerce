<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\Tests\Api\Core;

use InvalidArgumentException;
use JsonException;
use MercadoPago\Woocommerce\Api\Core\OrdersClient;
use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Api\Http\TransportException;
use Mockery;
use PHPUnit\Framework\TestCase;

class OrdersClientTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
    }

    /** @dataProvider responseProvider */
    public function testCreatePreservesHttpResponseAndAdmitsOnlyAfterSerialization(string $environment, int $status): void
    {
        $events = [];
        $http = Mockery::mock(HttpClientInterface::class);
        $response = new HttpResponse($status, ['X-Request-Id' => 'request-1'], '', ['code' => 'CPP_OA_0000013']);
        $path = ($environment === 'production' ? '' : '/homol') . '/plugins-platforms/v1/orders';
        $headers = ['Authorization' => 'Bearer synthetic', 'x-idempotency-key' => 'synthetic-operation'];
        $http->shouldReceive('request')->once()->with('POST', $path, $headers + ['Content-Type' => 'application/json'],
            '{"payments":[{"amount":27,"payment_method":{"token":"synthetic-token"}}]}')
            ->andReturnUsing(static function () use (&$events, $response): HttpResponse {
                $events[] = 'transport';
                return $response;
            });
        $client = new OrdersClient($http, $environment);
        $result = $client->create(['payments' => [['amount' => 27, 'payment_method' => ['token' => 'synthetic-token']]]], $headers,
            static function () use (&$events): void { $events[] = 'admitted'; });
        $this->assertSame($response, $result);
        $this->assertSame(['admitted', 'transport'], $events);
        $this->assertSame('request-1', OrdersClient::requestId($result));
    }

    public static function responseProvider(): array
    {
        $cases = [];
        foreach (['production', 'homologation'] as $environment) {
            foreach ([200, 201, 400, 401, 409, 418, 422, 423] as $status) {
                $cases[$environment . '-' . $status] = [$environment, $status];
            }
        }
        return $cases;
    }

    public function testQueryAndMutationsUseTheSameProtocolWithoutInventingANullBody(): void
    {
        $http = Mockery::mock(HttpClientInterface::class);
        $response = new HttpResponse(200);
        $headers = ['Authorization' => 'Bearer synthetic', 'content-type' => 'application/json'];
        $prefix = '/plugins-platforms/v1/orders/PPORD_EXAMPLE';
        $http->shouldReceive('request')->once()->with('GET', $prefix, $headers)->andReturn($response);
        $http->shouldReceive('request')->once()->with('POST', $prefix . '/cancel', $headers, null)->andReturn($response);
        $http->shouldReceive('request')->once()->with('POST', $prefix . '/refund', $headers, null)->andReturn($response);
        $http->shouldReceive('request')->once()->with('POST', $prefix . '/refund', $headers,
            '{"payments":[{"id":"PPPAY_EXAMPLE","amount":"7.00"}]}')->andReturn($response);
        $client = new OrdersClient($http);
        $this->assertSame($response, $client->find('PPORD_EXAMPLE', $headers));
        $this->assertSame($response, $client->cancel('PPORD_EXAMPLE', $headers));
        $this->assertSame($response, $client->refund('PPORD_EXAMPLE', null, $headers));
        $this->assertSame($response, $client->refund('PPORD_EXAMPLE', ['payments' => [['id' => 'PPPAY_EXAMPLE', 'amount' => '7.00']]], $headers));
    }

    public function testEncodingFailureNeverAdmitsOrSendsTheOperation(): void
    {
        $http = Mockery::mock(HttpClientInterface::class);
        $http->shouldNotReceive('request');
        $admitted = false;
        try {
            (new OrdersClient($http))->create(['invalid' => "\xB1"], [], static function () use (&$admitted): void { $admitted = true; });
            $this->fail('Expected an encoding failure.');
        } catch (JsonException $failure) {
            $this->assertFalse($admitted);
        }
    }

    public function testRejectedAdmissionDoesNotReachTransport(): void
    {
        $http = Mockery::mock(HttpClientInterface::class);
        $http->shouldNotReceive('request');
        $this->expectException(\RuntimeException::class);
        (new OrdersClient($http))->create([], [], static function (): void { throw new \RuntimeException('admission_rejected'); });
    }

    public function testTransportFailureIsNotRetriedOrConvertedIntoADecline(): void
    {
        $http = Mockery::mock(HttpClientInterface::class);
        $http->shouldReceive('request')->once()->andThrow(new TransportException('http_request_failed', 'synthetic timeout'));
        $this->expectException(TransportException::class);
        (new OrdersClient($http))->create([], []);
    }

    /** @dataProvider invalidReferenceProvider */
    public function testInvalidReferencesDoNotReachTransport(string $reference): void
    {
        $http = Mockery::mock(HttpClientInterface::class);
        $http->shouldNotReceive('request');
        $this->expectException(InvalidArgumentException::class);
        (new OrdersClient($http))->find($reference, []);
    }

    public static function invalidReferenceProvider(): array
    {
        return [[''], ['../orders'], ['https://example.test'], ['ORDER?x=1'], ["ORDER\n"], [str_repeat('A', 257)]];
    }

    public function testInvalidEnvironmentFailsBeforeAnyRequest(): void
    {
        $http = Mockery::mock(HttpClientInterface::class);
        $http->shouldNotReceive('request');
        $this->expectException(InvalidArgumentException::class);
        new OrdersClient($http, 'arbitrary');
    }

    /** @dataProvider requestIdProvider */
    public function testOnlySafeRequestIdsAreExposed(array $headers, ?string $expected): void
    {
        $this->assertSame($expected, OrdersClient::requestId(new HttpResponse(200, $headers)));
    }

    public static function requestIdProvider(): array
    {
        return [[[], null], [['x-request-id' => 'safe.1_A-2'], 'safe.1_A-2'], [['X-REQUEST-ID' => ['a']], null],
            [['x-request-id' => "request\nprivate"], null], [['x-request-id' => str_repeat('a', 129)], null]];
    }
}
