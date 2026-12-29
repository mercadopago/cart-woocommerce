<?php

namespace MercadoPago\Woocommerce\Tests\Endpoints;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Endpoints\CheckoutCustom;
use MercadoPago\Woocommerce\Hooks\Endpoints;
use MercadoPago\Woocommerce\Tests\Mocks\MercadoPagoMock;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class CheckoutCustomTest extends TestCase
{
    private $plugin;
    private array $session;
    private array $responses;

    protected function setUp(): void
    {
        WP_Mock::setUp();
        $this->session = ['mp_order_id' => 75, 'mp_payment_id' => '123',
            'mp_3ds_url' => 'https://acs.example.test/challenge', 'mp_3ds_creq' => 'synthetic-creq'];
        $this->responses = [];
        $this->plugin = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        $this->plugin->storeTranslations->threeDsTranslations = ['message_3ds_declined' => 'Synthetic decline'];
        $this->plugin->helpers->session->shouldReceive('getSession')->andReturnUsing(function ($key) { return $this->session[$key] ?? null; });
        $this->plugin->helpers->session->shouldReceive('deleteSession')->andReturnUsing(function ($key): void { unset($this->session[$key]); });
        foreach (['wp_send_json_success' => true, 'wp_send_json_error' => false] as $function => $success) {
            WP_Mock::userFunction($function)->andReturnUsing(function ($data, $status = 200) use ($success): void {
                $this->responses[] = [$success, $status, $data];
            });
        }
        $this->plugin->helpers->requester->shouldNotReceive('post', 'put');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        WP_Mock::tearDown();
    }

    private function endpoint(): CheckoutCustom
    {
        $endpoints = Mockery::mock(Endpoints::class);
        $endpoints->shouldReceive('registerWCAjaxEndpoint')->twice();
        return new CheckoutCustom($endpoints, $this->plugin->logs, $this->plugin->helpers->requester,
            $this->plugin->helpers->session, $this->plugin->sellerConfig, $this->plugin->storeTranslations);
    }

    public function testChallengeDataRetainsThePaymentsSessionContract(): void
    {
        $this->plugin->helpers->requester->shouldNotReceive('get');
        $this->endpoint()->mercadopagoGet3DSFromSession();
        $this->assertSame([[true, 200, ['result' => 'success', 'data' => [
            '3ds_url' => 'https://acs.example.test/challenge', '3ds_creq' => 'synthetic-creq',
        ]]]], $this->responses);
    }

    /** @testWith ["approved", true]
     *            ["pending", true]
     *            ["rejected", false]
     *            ["in_process", false]
     */
    public function testContinuationQueriesPaymentsAndPreservesItsResponse(string $status, bool $success): void
    {
        $order = Mockery::mock('WC_Order');
        if ($success) {
            $order->shouldReceive('get_checkout_order_received_url')->once()->andReturn('https://store.example.test/received');
        }
        WP_Mock::userFunction('wc_get_order')->with(75)->once()->andReturn($order);
        $this->plugin->sellerConfig->shouldReceive('getCredentialsAccessToken')->once()->andReturn('synthetic-credential');
        $this->plugin->helpers->requester->shouldReceive('get')->with('/v1/payments/123', ['Authorization: Bearer synthetic-credential'])->once()
            ->andReturn(new HttpResponse(200, [], '', ['status' => $status]));

        $this->endpoint()->mercadopagoRedirectAfter3DSChallenge();

        $expected = $success ? ['result' => 'success', 'redirect' => 'https://store.example.test/received']
            : ['result' => 'failure', 'redirect' => '', 'data' => ['error' => 'Synthetic decline']];
        $this->assertSame([[$success, 200, $expected]], $this->responses);
        $this->assertSame([], $this->session);
    }
}
