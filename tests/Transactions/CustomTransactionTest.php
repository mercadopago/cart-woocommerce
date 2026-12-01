<?php

namespace MercadoPago\Woocommerce\Tests\Transactions;

use MercadoPago\Woocommerce\Entities\Metadata\PaymentMetadata;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Tests\Traits\TransactionMock;
use MercadoPago\Woocommerce\Tests\Traits\TransactionPayloadFixture;
use Mockery\MockInterface;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\TestCase;
use MercadoPago\Woocommerce\Transactions\CustomTransaction;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CustomTransactionTest extends TestCase
{
    use TransactionMock;
    use TransactionPayloadFixture;

    private string $transactionClass = CustomTransaction::class;

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var MockInterface|CustomTransaction
     */
    private $transaction;

    /**
     * @dataProvider constructorPayloadProvider
     */
    public function testConstructorPayload(string $token): void
    {
        $fixture = $this->prepareTransactionPayloadFixture(CustomGateway::class);
        $transaction = new CustomTransaction($fixture['gateway'], $fixture['order'], [
            'payment_method_id' => 'master', 'installments' => '3', 'token' => $token,
            'customer_id' => 'customer-synthetic', 'issuer' => 'issuer-synthetic',
            'doc_type' => 'CPF', 'doc_number' => '00000000000',
        ]);

        $payload = $transaction->transaction;
        $this->assertTransactionPayloadItems($payload);
        $this->assertTransactionPayloadMetadata($payload, 'custom', 'credit_card');
        $this->assertSame('', $payload['metadata']['test_mode']);
        $this->assertSame('https://notify.example.test/hooks?wc-api=WC_WooMercadoPago_Custom_Gateway&source_news=webhooks', $payload['notification_url']);
        $this->assertSame('master', $payload['payment_method_id']);
        $this->assertSame(3, $payload['installments']);
        $this->assertSame('optional', $payload['three_d_secure_mode']);
        $this->assertSame(['type' => 'CPF', 'number' => '00000000000'], $payload['payer']['identification']);
        $this->assertSame('buyer@example.test', $payload['payer']['email']);
        $this->assertSame('Test', $payload['payer']['first_name']);
        $this->assertSame('Buyer', $payload['payer']['last_name']);
        $this->assertSame([
            'city' => 'Sao Paulo', 'federal_unit' => 'SP', 'zip_code' => '12345-678',
            'street_name' => 'Rua do Teste 42 / Sala 2 - Sao Paulo - SP - BR',
        ], $payload['payer']['address']);
        $this->assertArrayNotHasKey('date_of_expiration', $payload);
        if ($token !== '') {
            $this->assertSame($token, $payload['token']);
            $this->assertSame('customer-synthetic', $payload['payer']['id']);
            $this->assertSame('issuer-synthetic', $payload['issuer_id']);
        } else {
            $this->assertArrayNotHasKey('token', $payload);
            $this->assertArrayNotHasKey('id', $payload['payer']);
            $this->assertArrayNotHasKey('issuer_id', $payload);
        }
    }

    public function constructorPayloadProvider(): array
    {
        return [
            'token supplied' => ['token-synthetic'],
            'empty token omits dependent fields' => [''],
        ];
    }

    public function testExtendInternalMetadata(): void
    {
        $this->transaction->extendInternalMetadata(
            $metadata = new PaymentMetadata()
        );

        $this->assertObjectSchema([
            'checkout' => IsType::TYPE_STRING,
            'checkout_type' => $this->equalTo(CustomTransaction::ID)
        ], $metadata);
    }

    /**
     * @dataProvider setTokenTransactionProvider
     */
    public function testSetTokenTransaction(array $checkout, array $expected = []): void
    {
        $expected = array_merge([
            'token' => null,
            'customer_id' => null,
            'issuer_id' => null,
        ], $checkout, $expected);

        $this->transaction->transaction = ['payer' => []];

        $this->setNotAccessibleProperty($this->transaction, 'checkout', $checkout);

        $this->transaction->setTokenTransaction();

        $this->assertEquals($expected['token'] ?? null, $this->transaction->transaction['token'] ?? null);
        $this->assertEquals($expected['customer_id'] ?? null, $this->transaction->transaction['payer']['id'] ?? null);
        $this->assertEquals($expected['issuer'] ?? null, $this->transaction->transaction['issuer_id'] ?? null);
    }

    public function setTokenTransactionProvider()
    {
        return [
            [
                [
                    'token' => random()->uuid(),
                    'customer_id' => random()->uuid(),
                    'issuer_id' => random()->numberBetween(),
                ],
            ],
            [
                [
                    'token' => '',
                    'customer_id' => random()->uuid(),
                    'issuer_id' => random()->numberBetween(),
                ],
                [
                    'customer_id' => null,
                    'issuer_id' => null,
                ],
            ],
            [
                [
                    'customer_id' => random()->uuid(),
                    'issuer_id' => random()->numberBetween(),
                ],
                [
                    'token' => null,
                    'customer_id' => null,
                    'issuer_id' => null,
                ],
            ],
            [
                [
                    'token' => random()->uuid(),
                    'customer_id' => random()->uuid(),
                ],
            ],
            [
                [
                    'token' => random()->uuid(),
                    'issuer_id' => random()->numberBetween(),
                ],
            ],
        ];
    }
}
