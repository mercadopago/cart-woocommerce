<?php

namespace MercadoPago\Woocommerce\Tests\Transactions;

use MercadoPago\Woocommerce\Api\Core\LegacyPayloadSerializer;
use MercadoPago\Woocommerce\Tests\Traits\TransactionMock;
use MercadoPago\Woocommerce\Tests\Traits\TransactionPayloadFixture;
use Mockery\MockInterface;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\TestCase;
use MercadoPago\Woocommerce\Tests\Mocks\MercadoPagoMock;
use MercadoPago\Woocommerce\Transactions\BasicTransaction;
use MercadoPago\Woocommerce\Entities\Metadata\PaymentMetadata;
use MercadoPago\Woocommerce\Gateways\BasicGateway;
use Mockery;
use WP_Mock;

class BasicTransactionTest extends TestCase
{
    use TransactionMock;
    use TransactionPayloadFixture;

    private string $transactionClass = BasicTransaction::class;

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var MockInterface|BasicTransaction
     */
    private $transaction;

    public function testConstructorAppliesValidatedGiftCardAmountsToPreference(): void
    {
        $fixture = $this->prepareTransactionPayloadFixture(BasicGateway::class, []);
        $fixture['order']->shouldNotReceive('get_items')->with('pw_gift_card');
        $fixture['order']->shouldNotReceive('get_data_store');

        $transaction = new BasicTransaction($fixture['gateway'], $fixture['order'], ['gift_card' => 10.0, 'payable' => 50.0]);
        $payload = LegacyPayloadSerializer::preference($transaction->transaction);

        $this->assertSame([51.0, 18.0, 6.0], array_column($payload['items'], 'unit_price'));
        $this->assertSame([66.0, 18.0, 6.0], array_column($payload['additional_info']['items'], 'unit_price'));
    }

    /**
     * @dataProvider basicConstructorOptionsProvider
     */
    public function testConstructorBuildsPreferencePayload(
        array $fixtureOptions,
        array $paymentMethods,
        array $backUrls,
        ?string $autoReturn,
        string $checkoutType
    ): void {
        $fixture = $this->prepareTransactionPayloadFixture(BasicGateway::class, $fixtureOptions);
        if ($fixtureOptions['gateway_options']['success_url'] === '') {
            WP_Mock::userFunction('esc_url')
                ->with('https://shop.example.test/return?order=101&#038;key=synthetic')
                ->twice()
                ->andReturn('https://shop.example.test/sanitized-return?order=101&#038;key=synthetic');
            WP_Mock::userFunction('esc_url')
                ->with('https://shop.example.test/cancel?order=101&#038;key=synthetic')
                ->once()
                ->andReturn('https://shop.example.test/sanitized-cancel?order=101&#038;key=synthetic');
        }

        $transaction = new BasicTransaction($fixture['gateway'], $fixture['order'], null);
        $payload = $transaction->transaction;

        $this->assertTransactionPayloadItems($payload, 'BRL', true);
        $this->assertTransactionPayloadMetadata($payload, 'smart', $checkoutType);
        $this->assertTransactionPreferenceDetails($payload);
        $this->assertSame('', $payload['metadata']['test_mode']);
        $this->assertSame($paymentMethods, $payload['payment_methods']);
        $this->assertSame($backUrls, $payload['back_urls']);
        $this->assertSame('https://notify.example.test/hooks?wc-api=WC_WooMercadoPago_Basic_Gateway&source_news=ipn', $payload['notification_url']);
        $this->assertSame(123456, $payload['sponsor_id']);
        if ($autoReturn === null) {
            $this->assertArrayNotHasKey('auto_return', $payload);
        } else {
            $this->assertSame($autoReturn, $payload['auto_return']);
        }
        $this->assertArrayNotHasKey('purpose', $payload);
    }

    public function basicConstructorOptionsProvider(): array
    {
        return [
            'configured installments, exclusions and return URLs' => [
                [
                    'gateway_options' => [
                        'method' => 'modal',
                        'installments' => '6',
                        'auto_return' => 'yes',
                        'success_url' => 'https://merchant.example.test/success',
                        'failure_url' => 'https://merchant.example.test/failure',
                        'pending_url' => 'https://merchant.example.test/pending',
                    ],
                    'ex_payments' => ['visa', 'master'],
                ],
                [
                    'excluded_payment_methods' => [['id' => 'visa'], ['id' => 'master']],
                    'installments' => 6,
                ],
                [
                    'success' => 'https://merchant.example.test/success',
                    'failure' => 'https://merchant.example.test/failure',
                    'pending' => 'https://merchant.example.test/pending',
                ],
                'approved',
                'modal',
            ],
            'zero installments and sanitized fallback URLs' => [
                [
                    'gateway_options' => [
                        'installments' => '0',
                        'auto_return' => 'no',
                        'success_url' => '',
                        'failure_url' => '',
                        'pending_url' => '',
                    ],
                    'ex_payments' => [],
                ],
                ['excluded_payment_methods' => [], 'installments' => 12],
                [
                    'success' => 'https://shop.example.test/sanitized-return?order=101&key=synthetic',
                    'failure' => 'https://shop.example.test/sanitized-cancel?order=101&key=synthetic',
                    'pending' => 'https://shop.example.test/sanitized-return?order=101&key=synthetic',
                ],
                null,
                'redirect',
            ],
        ];
    }

    public function testExtendInternalMetadata(): void
    {
        $this->transaction->mercadopago->hooks->options
            ->expects()
            ->getGatewayOption($this->transaction->gateway, 'method', 'redirect')
            ->andReturn($method = random()->word());

        $this->transaction->extendInternalMetadata(
            $metadata = new PaymentMetadata()
        );

        $this->assertObjectSchema([
            'checkout' => IsType::TYPE_STRING,
            'checkout_type' => $this->equalTo($method)
        ], $metadata);
    }

    public function testSetInstallmentsTransaction()
    {
        $expectedInstallments = 6;
        $basic = Mockery::mock(BasicTransaction::class)->makePartial();

        $mercadopagoMock = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        $mercadopagoMock
            ->hooks
            ->options
            ->shouldReceive('getGatewayOption')
            ->andReturn($expectedInstallments);
        $basic->mercadopago = $mercadopagoMock;

        $basic->transaction = ['payment_methods' => ['excluded_payment_methods' => []]];
        $basic->gateway = Mockery::mock(BasicGateway::class)->makePartial();

        $basic->setInstallmentsTransaction();
        $this->assertEquals($expectedInstallments, $basic->transaction['payment_methods']['installments']);
    }

    public function testSetExcludedPaymentMethodsTransaction()
    {
        $basic = Mockery::mock(BasicTransaction::class)->makePartial();

        $mercadopagoMock = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        $mercadopagoMock
            ->sellerConfig
            ->shouldReceive('getExPayments')
            ->andReturn(['visa', 'master', 'cabal']);
        $basic->mercadopago = $mercadopagoMock;

        $basic->transaction = ['payment_methods' => ['excluded_payment_methods' => []]];

        $basic->gateway = Mockery::mock(BasicGateway::class)->makePartial();
        $this->assertNull($basic->setExcludedPaymentMethodsTransaction());
        $this->assertSame([
            ['id' => 'visa'],
            ['id' => 'master'],
            ['id' => 'cabal'],
        ], $basic->transaction['payment_methods']['excluded_payment_methods']);
    }

    public function testSetPaymentMethodsTransaction()
    {
        $basic = Mockery::mock(BasicTransaction::class)->makePartial();
        $basic->shouldReceive('setInstallmentsTransaction')->once()->andReturnNull();
        $basic->shouldReceive('setExcludedPaymentMethodsTransaction')->once()->andReturnNull();

        $this->assertNull($basic->setPaymentMethodsTransaction());
    }
}
