<?php

namespace MercadoPago\Woocommerce\Tests\Notification;

use MercadoPago\Woocommerce\Api\Http\HttpResponse as Response;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Interfaces\MercadoPagoGatewayInterface;
use MercadoPago\Woocommerce\Libraries\Logs\Transports\File;
use MercadoPago\Woocommerce\Notification\WebhookNotification;
use MercadoPago\Woocommerce\Order\OrderStatus;
use Mockery;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Tests\Traits\WoocommerceMock;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;
use WC_Order;

class WebhookNotificationTest extends TestCase
{
    use WoocommerceMock;
    use MockeryPHPUnitIntegration;

    /** @var MockInterface|WebhookNotification */
    private $notification;

    public function setUp(): void
    {
        $logs = Mockery::mock(Logs::class);
        $logs->file = Mockery::mock(File::class)
            ->shouldReceive('info', 'error')
            ->withAnyArgs()
            ->getMock();

        $this->notification = Mockery::mock(WebhookNotification::class)->makePartial();
        $this->notification->logs = $logs;
    }

    /**
     * @testWith [[]]
     *           [{"data_id": "random", "type": "fake"}]
     *           [{"data_id": "123", "type": "payment"}, {"status": 422}]
     */
    public function testHandleReceivedNotification(array $data, array $response = [])
    {
        if (empty($data) || $data['type'] != 'payment') {
            $this->notification->expects()->setResponse(422, Mockery::type('string'));
            $this->notification->handleReceivedNotification($data);
            return;
        }

        $this->notification->seller = Mockery::mock(Seller::class)
            ->expects()
            ->getCredentialsAccessToken()
            ->andReturn($token = random()->uuid())
            ->getMock();
        $this->notification->requester = Mockery::mock(Requester::class)
            ->expects()
            ->get("/v1/payments/{$data['data_id']}", ["Authorization: Bearer $token"])
            ->andReturn(
                $responseMock = Mockery::mock(Response::class)
                    ->expects()
                    ->getStatus()
                    ->andReturn($response['status'])
                    ->getMock()
            )
            ->getMock();

        if ($response['status'] != 200) {
            $this->notification->expects()->setResponse(422, Mockery::type('string'));
            $this->notification->handleReceivedNotification($data);
            return;
        }

        $responseMock
            ->expects()
            ->getData()
            ->andReturn([]);

        $this->notification->expects()->handleSuccessfulRequest([]);

        $this->notification->handleReceivedNotification($data);
    }

    /**
     * @testWith [[], "123"]
     *           [["PPPAYTESTA"], "123, PPPAYTESTA"]
     */
    public function testSuccessfulPaymentWebhookProcessesOrderThroughPublicEntryPoint(array $existingPaymentIds, string $paymentIdsAtSave): void
    {
        $payment = [
            'id' => '123',
            'external_reference' => 'WC-84',
            'status' => 'approved',
            'transaction_amount' => 100,
            'transaction_details' => ['total_paid_amount' => 100],
            'transaction_amount_refunded' => 0,
            'coupon_amount' => 0,
            'date_created' => '2026-12-08T10:00:00Z',
            'payer' => ['email' => 'buyer@example.test'],
            'payment_type_id' => 'credit_card',
            'payment_method_id' => 'visa',
        ];
        $gateway = Mockery::mock(MercadoPagoGatewayInterface::class);
        $logs = Mockery::mock(Logs::class);
        $logs->file = Mockery::mock(File::class);
        $logs->file->shouldReceive('info')->zeroOrMoreTimes();
        $logs->file->shouldReceive('error', 'warning')->never();
        $seller = Mockery::mock(Seller::class);
        $seller->shouldReceive('getCredentialsAccessToken')
            ->once()
            ->andReturn('test-webhook-token');
        $requester = Mockery::mock(Requester::class);
        $requester->shouldReceive('get')
            ->once()
            ->with('/v1/payments/123', ['Authorization: Bearer test-webhook-token'])
            ->andReturn(new Response(200, [], '', $payment));
        $requester->shouldReceive('post', 'put', 'delete')->never();

        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->once()->andReturn(84);
        $order->shouldReceive('get_status')->once()->andReturn('pending');
        $order->shouldReceive('get_meta')->once()->with('_Mercado_Pago_Payment_IDs', false)->andReturn($existingPaymentIds);
        $writtenMetadata = [];
        $metadataAtSave = [];
        $orderEffects = [];
        $metadata = [
            '_used_gateway' => WebhookNotification::class,
            'Buyer email' => 'buyer@example.test',
            'Payment type' => 'credit_card',
            'Payment method' => 'visa',
            'Mercado Pago - Payment 123' => '[Date 2026-12-08 10:00:00]/[Amount 100]/[Paid 100]/[Coupon 0]/[Refund 0]',
            '_Mercado_Pago_Payment_IDs' => $paymentIdsAtSave,
        ];
        foreach ($metadata as $key => $value) {
            $order->shouldReceive('update_meta_data')
                ->once()
                ->with($key, Mockery::on(static function ($actual) use ($value): bool {
                    return $actual === $value;
                }))
                ->andReturnUsing(static function ($key, $value) use (&$writtenMetadata): void {
                    $writtenMetadata[$key] = $value;
                });
        }
        $order->shouldReceive('save')
            ->once()
            ->andReturnUsing(static function () use (&$writtenMetadata, &$metadataAtSave, &$orderEffects): void {
                $metadataAtSave = $writtenMetadata;
                $orderEffects[] = 'save';
            });

        $orderStatus = Mockery::mock(OrderStatus::class);
        $orderStatus->shouldReceive('isOwnedBySmartPixOrders')
            ->once()
            ->with($order)
            ->andReturn(false);
        $orderStatus->shouldReceive('recordApprovedPaymentsOnSmartPixOrder')->never();
        // The provider must certify the payment for this order before any metadata or status write.
        $orderStatus->shouldReceive('verifyNotification')
            ->once()
            ->with($order, Mockery::on(static function ($actual) use ($payment): bool {
                return $actual === $payment;
            }))
            ->andReturnUsing(static function () use (&$orderEffects): bool {
                $orderEffects[] = 'verifyNotification';

                return false;
            });
        $orderStatus->shouldReceive('mapMpStatusToWoocommerceStatus')
            ->once()
            ->with('approved')
            ->andReturn('processing');
        $orderStatus->shouldReceive('processStatus')
            ->once()
            ->with('approved', Mockery::on(static function ($actual) use ($payment): bool {
                return $actual === $payment;
            }), $order, get_class($gateway), 'webhook')
            ->andReturnUsing(static function () use (&$orderEffects): bool {
                $orderEffects[] = 'processStatus';

                return true;
            });

        \WP_Mock::userFunction('get_option')
            ->once()
            ->with('_mp_store_identificator', 'WC-')
            ->andReturn('WC-');
        \WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(Mockery::on(static function ($id): bool {
                return $id === 84;
            }))
            ->andReturn($order);

        $response = null;
        $status = null;
        $requestTerminated = new \Error('wp_send_json terminated the request');
        \WP_Mock::userFunction('wp_send_json')
            ->once()
            ->andReturnUsing(static function ($payload, $statusCode) use (&$response, &$status, $requestTerminated): void {
                $response = $payload;
                $status = $statusCode;

                throw $requestTerminated;
            });

        $notification = new WebhookNotification(
            $gateway,
            $logs,
            $orderStatus,
            $seller,
            Mockery::mock(Store::class),
            $requester
        );

        try {
            $notification->handleReceivedNotification(['data_id' => '123', 'type' => 'payment']);
            $this->fail('The JSON response must terminate the notification request.');
        } catch (\Error $termination) {
            $this->assertSame($requestTerminated, $termination);
        }

        $this->assertCount(count($metadata), $metadataAtSave);
        foreach ($metadata as $key => $value) {
            $this->assertSame($value, $metadataAtSave[$key] ?? null, $key . ' must be written before saving.');
        }
        $this->assertSame(['verifyNotification', 'save', 'processStatus'], $orderEffects);
        $this->assertSame(200, $status);
        $this->assertSame([
            'status' => 200,
            'message' => 'Webhook Notification Successfully',
        ], $response);
    }

    public function testHandleSuccessfulRequestInternal(): void
    {
        $data = [];
        $order = Mockery::mock(WC_Order::class)
            ->expects()
            ->get_status()
            ->getMock();

        $this->notification
            ->expects()
            ->getProcessedStatus($order, $data)
            ->andReturn($processedStatus = random()->word() . '_');

        $this->notification->orderStatus = Mockery::mock(OrderStatus::class)
            ->expects()
            ->mapMpStatusToWoocommerceStatus(str_replace('_', '', $processedStatus))
            ->getMock();

        $this->notification
            ->expects()
            ->processStatus($processedStatus, $order, $data);

        $this->notification->expects()->setResponse(200, Mockery::type('string'));

        $this->notification->handleSuccessfulRequestInternal($data, $order);
    }

    /**
     * @testWith [false]
     *           [true]
     */
    public function testGetProcessedStatus(bool $completeData): void
    {
        $order = Mockery::mock(WC_Order::class)
            ->expects()
            ->save()
            ->getMock();

        $data = [
            'id' => random()->uuid(),
            'date_created' => random()->date(),
            'transaction_amount' => random()->randomFloat(),
        ];

        if ($completeData) {
            $data = array_merge($data, [
                'status' => random()->word(),
                'transaction_details' => [
                    'total_paid_amount' => random()->randomFloat()
                ],
                'transaction_amount_refunded' => random()->randomFloat(),
                'coupon_amount' => random()->randomFloat(),
                'payer' => [
                    'email' => random()->email()
                ],
                'payment_type_id' => random()->word(),
                'payment_method_id' => random()->word(),
            ]);

            $this->notification
                ->expects()
                ->updateMeta($order, 'Buyer email', $data['payer']['email'])
                ->getMock()
                ->expects()
                ->updateMeta($order, 'Payment type', $data['payment_type_id'])
                ->getMock()
                ->expects()
                ->updateMeta($order, 'Payment method', $data['payment_method_id']);
        }

        $this->notification
            ->expects()
            ->updateMeta($order, '_used_gateway', get_class($this->notification))
            ->getMock()
            ->expects()
            ->updateMeta(
                $order,
                'Mercado Pago - Payment ' . $data['id'],
                '[Date ' . gmdate('Y-m-d H:i:s', strtotime($data['date_created'])) .
                ']/[Amount ' . $data['transaction_amount'] .
                ']/[Paid ' . ($data['transaction_details']['total_paid_amount'] ?? 0.00) .
                ']/[Coupon ' . ($data['coupon_amount'] ?? 0.00) .
                ']/[Refund ' . ($data['transaction_amount_refunded'] ?? 0.00) . ']'
            )
            ->getMock()
            ->expects()
            ->updateMeta($order, '_Mercado_Pago_Payment_IDs', $data['id']);

        $this->assertEquals($data['status'] ?? 'pending', $this->notification->getProcessedStatus(
            $order,
            $data
        ));
    }
}
