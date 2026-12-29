<?php

namespace MercadoPago\Woocommerce\Tests\SuperToken;

use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Exceptions\InvalidCheckoutDataException;
use MercadoPago\Woocommerce\Gateways\AbstractGateway;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\SuperToken\Adapters\OrdersTransactionResultAdapter;
use MercadoPago\Woocommerce\SuperToken\OrdersTransactionProcessor;
use MercadoPago\Woocommerce\SuperToken\SuperTokenPaymentProcessor;
use MercadoPago\Woocommerce\SuperToken\SuperTokenValidator;
use MercadoPago\Woocommerce\SuperToken\TransactionCheckoutResultHandler;
use MercadoPago\Woocommerce\SuperToken\TransactionRequestBuilder;
use MercadoPago\Woocommerce\Tests\Mocks\MercadoPagoMock;
use MercadoPago\Woocommerce\Tests\Mocks\DirectAccessTestTrait;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class SuperTokenPaymentProcessorTest extends TestCase
{
    use DirectAccessTestTrait;

    protected function setUp(): void { WP_Mock::setUp(); }
    protected function tearDown(): void { Mockery::close(); WP_Mock::tearDown(); }

    public function testDirectAccessWithoutWordPressStopsExecution(): void
    {
        $this->assertDirectAccessIsBlocked('src/SuperToken/SuperTokenPaymentProcessor.php');
    }

    /** @dataProvider invalidCheckoutProvider */
    public function testInvalidCheckoutStopsBeforeOrdersTransport(array $patch, string $missing): void
    {
        $http = Mockery::mock(HttpClientInterface::class);
        $http->shouldNotReceive('request');
        $orders = new OrdersTransactionProcessor(new TransactionAttemptRepository(),
            new TransactionRequestBuilder(), new OrdersTransactionResultAdapter(), new TransactionCheckoutResultHandler(), $http);
        $processor = new SuperTokenPaymentProcessor(new SuperTokenValidator(), $orders);
        $gateway = Mockery::mock(AbstractGateway::class);
        $gateway->mercadopago = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        $gateway->shouldReceive('setPaymentMethodName')->once()->with('woo-mercado-pago-super-token');
        $order = Mockery::mock('WC_Order');
        $order->shouldNotReceive('get_id', 'save');
        try {
            $processor->process($gateway, $order, array_replace(TransactionFixtures::checkout(), $patch));
            $this->fail('Invalid checkout was accepted.');
        } catch (InvalidCheckoutDataException $error) {
            $this->assertSame($missing, $error->getDetails()['missing_fields']);
            $this->assertSame('credit_card', $error->getDetails()['payment_type_id']);
        }
    }

    public static function invalidCheckoutProvider(): array
    {
        return [[['authorized_pseudotoken' => ''], 'authorized_pseudotoken'], [['installments' => 0], 'installments_required_for_credit']];
    }
}
