<?php

namespace MercadoPago\Woocommerce\Tests\Helpers;

use MercadoPago\Woocommerce\Helpers\PaymentMethods;
use MercadoPago\Woocommerce\Helpers\Url;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class PaymentMethodsTest extends TestCase
{
    private PaymentMethods $paymentMethods;
    private $urlMock;

    public function setUp(): void
    {
        WP_Mock::setUp();

        $this->urlMock = Mockery::mock(Url::class);
        $this->paymentMethods = new PaymentMethods($this->urlMock);
    }

    public function tearDown(): void
    {
        WP_Mock::tearDown();
        Mockery::close();
    }

    public function testGetEnabledPaymentMethodsReturnsCachedResult()
    {
        $expectedPaymentMethods = ['woo-mercado-pago-basic', 'woo-mercado-pago-custom'];

        $reflection = new \ReflectionClass($this->paymentMethods);
        $property = $reflection->getProperty('enabledPaymentMethods');
        $property->setAccessible(true);
        $property->setValue($this->paymentMethods, $expectedPaymentMethods);

        $result = $this->paymentMethods->getEnabledPaymentMethods();

        $this->assertEquals($expectedPaymentMethods, $result);
    }

    public function testAvailableRegistryIsReadAndItsEnabledResultIsCached(): void
    {
        $registry = new class {
            public function get_available_payment_gateways(): array
            {
                return [new class {
                    public string $id = 'enabled-gateway';

                    public function get_option(string $key): string
                    {
                        return $key === 'enabled' ? 'yes' : '';
                    }
                }];
            }
        };
        $wc = Mockery::mock();
        $wc->shouldReceive('payment_gateways')->twice()->andReturn($registry);
        WP_Mock::userFunction('WC')->twice()->andReturn($wc);

        $this->assertSame(['enabled-gateway'], $this->paymentMethods->getEnabledPaymentMethods());
        $this->assertSame(['enabled-gateway'], $this->paymentMethods->getEnabledPaymentMethods());
    }

    public function testGetEnabledPaymentMethodsReturnsEmptyArrayWhenWCReturnsNull()
    {
        $wcMock = Mockery::mock();
        $wcMock->shouldReceive('payment_gateways')
            ->andReturn(new \stdClass());

        WP_Mock::userFunction('WC')
            ->andReturn($wcMock);

        $result = $this->paymentMethods->getEnabledPaymentMethods();

        $this->assertEquals([], $result);
    }

    public function testGetEnabledPaymentMethodsReturnsEmptyArrayWhenPaymentGatewaysMethodNotExists()
    {
        $wcMock = Mockery::mock('WC');
        $paymentGatewaysMock = Mockery::mock('WC_Payment_Gateways');

        WP_Mock::userFunction('WC')
            ->once()
            ->andReturn($wcMock);

        $wcMock->shouldReceive('payment_gateways')
            ->once()
            ->andReturn($paymentGatewaysMock);

        $result = $this->paymentMethods->getEnabledPaymentMethods();

        $this->assertEquals([], $result);
    }

    public function testGenerateIdFromPlace()
    {
        $result = $this->paymentMethods->generateIdFromPlace('visa', 'atm');

        $this->assertEquals('visa_atm', $result);
    }

    public function testGetPaymentMethodId()
    {
        $result = $this->paymentMethods->getPaymentMethodId('visa_atm');

        $this->assertEquals('visa', $result);
    }

    public function testGetPaymentPlaceId()
    {
        $result = $this->paymentMethods->getPaymentPlaceId('visa_atm');

        $this->assertEquals('atm', $result);
    }

    public function testGetPaymentPlaceIdWithoutPlaceId()
    {
        $result = $this->paymentMethods->getPaymentPlaceId('visa');

        $this->assertEquals('', $result);
    }

    /** @dataProvider walletAvailability */
    public function testEnabledGatewayIncludesWalletOnlyWhenItsButtonIsAvailable(bool $walletEnabled, array $expected): void
    {
        $gateway = Mockery::mock('WC_Payment_Gateway');
        $gateway->id = 'woo-mercado-pago-custom';
        $gateway->shouldReceive('get_option')->once()->with('enabled')->andReturn('yes');
        $gateway->shouldReceive('getWalletButtonEnabled')->once()->withNoArgs()->andReturn($walletEnabled);
        $registry = $this->availableGatewayRegistry([$gateway]);
        $wc = Mockery::mock('WooCommerce');
        $wc->shouldReceive('payment_gateways')->twice()->withNoArgs()->andReturn($registry);
        WP_Mock::userFunction('WC')->twice()->withNoArgs()->andReturn($wc);

        $this->assertSame($expected, $this->paymentMethods->getEnabledPaymentMethods());
        $this->assertSame(1, $registry->reads);
    }

    public function walletAvailability(): array
    {
        return [
            'gateway and wallet enabled' => [true, ['woo-mercado-pago-custom', 'woo-mercado-pago-wallet-button']],
            'only gateway enabled' => [false, ['woo-mercado-pago-custom']],
        ];
    }

    public function testAnEmptyGatewayResultIsReadAgainWhenAvailabilityChanges(): void
    {
        $gateway = new class {
            public string $id = 'bank-transfer';

            public function get_option(string $key): string
            {
                return $key === 'enabled' ? 'yes' : '';
            }
        };
        $registry = $this->availableGatewayRegistry([]);
        $wc = Mockery::mock('WooCommerce');
        $wc->shouldReceive('payment_gateways')->times(4)->withNoArgs()->andReturn($registry);
        WP_Mock::userFunction('WC')->times(4)->withNoArgs()->andReturn($wc);

        $this->assertSame([], $this->paymentMethods->getEnabledPaymentMethods());
        $registry->gateways = [$gateway];
        $this->assertSame(['bank-transfer'], $this->paymentMethods->getEnabledPaymentMethods());
        $this->assertSame(2, $registry->reads);
    }

    private function availableGatewayRegistry(array $gateways): object
    {
        return new class ($gateways) {
            public array $gateways;
            public int $reads = 0;

            public function __construct(array $gateways)
            {
                $this->gateways = $gateways;
            }

            public function get_available_payment_gateways(): array
            {
                $this->reads++;
                return $this->gateways;
            }
        };
    }

    public function testTicketPlacesExpandInOrderAndKeepTheStandalonePaymentMethod(): void
    {
        $methods = [
            [
                'id' => 'boleto',
                'payment_places' => [
                    ['payment_option_id' => 'bank', 'name' => 'Bank', 'thumbnail' => 'https://example.test/bank.png'],
                    ['payment_option_id' => 'store', 'name' => 'Store', 'thumbnail' => 'https://example.test/store.png'],
                ],
            ],
            ['id' => 'ticket', 'name' => 'Ticket', 'secure_thumbnail' => 'https://example.test/ticket.png'],
        ];

        $this->assertSame([
            ['id' => 'boleto_bank', 'value' => 'boleto_bank', 'rowText' => 'Bank', 'img' => 'https://example.test/bank.png', 'alt' => 'Bank'],
            ['id' => 'boleto_store', 'value' => 'boleto_store', 'rowText' => 'Store', 'img' => 'https://example.test/store.png', 'alt' => 'Store'],
            ['id' => 'ticket', 'value' => 'ticket', 'rowText' => 'Ticket', 'img' => 'https://example.test/ticket.png', 'alt' => 'Ticket'],
        ], $this->paymentMethods->treatTicketPaymentMethods($methods));
    }

    public function testEmptyTicketPlacesDoNotInventASelectableLocation(): void
    {
        $this->assertSame([], $this->paymentMethods->treatTicketPaymentMethods([]));
        $this->assertSame([], $this->paymentMethods->treatTicketPaymentMethods([
            ['id' => 'boleto', 'payment_places' => []],
        ]));
    }
}
