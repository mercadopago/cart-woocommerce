<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\SuperToken\OrdersTransactionReader;
use MercadoPago\Woocommerce\SuperToken\TransactionException;
use Mockery;

class OrdersTransactionReaderTest extends PostPaymentContextFixture
{
    /** @dataProvider nonStructuredResponses */
    public function testNonStructuredResponseKeepsTheStatusAndDoesNotAssociateTheOrder(int $status, $body): void
    {
        $http = Mockery::mock(HttpClientInterface::class);
        $http->shouldReceive('request')->once()->with('GET', '/plugins-platforms/v1/orders/PPORDTESTA', [
            'Authorization' => 'Bearer synthetic-credential-1234', 'x-platform-id' => MP_PLATFORM_ID,
            'x-product-id' => MP_PRODUCT_ID_DESKTOP, 'x-integrator-id' => 'synthetic-integrator',
        ])->andReturn(new HttpResponse($status, ['x-request-id' => 'query-1'], 'PRIVATE_SENTINEL', $body));

        try {
            (new OrdersTransactionReader($http, $this->context))->read($this->order, 'PPORDTESTA');
            $this->fail('A non-structured response must not be adapted or associated.');
        } catch (TransactionException $failure) {
            $this->assertSame('invalid_response', $failure->category());
            $this->assertSame($status, $failure->getCode());
            $this->assertNull($failure->apiCode());
            $this->assertSame('Fast Payments transaction could not be completed.', $failure->getMessage());
        }
        $this->assertNoAssociationOrNativeEffect();
    }

    public static function nonStructuredResponses(): array
    {
        return [
            'success with no decoded body' => [200, null],
            'upstream error string' => [503, 'PRIVATE_SENTINEL'],
            'successful scalar' => [200, true],
            'successful object' => [200, (object) ['id' => 'PPORDTESTA']],
        ];
    }
}
