<?php

namespace MercadoPago\Woocommerce\Tests\Transactions;

use MercadoPago\Woocommerce\Entities\Metadata\PaymentMetadata;
use MercadoPago\Woocommerce\Gateways\YapeGateway;
use MercadoPago\Woocommerce\Tests\Traits\TransactionMock;
use MercadoPago\Woocommerce\Tests\Traits\TransactionPayloadFixture;
use MercadoPago\Woocommerce\Transactions\YapeTransaction;
use Mockery\MockInterface;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class YapeTransactionTest extends TestCase
{
    use TransactionMock;
    use TransactionPayloadFixture;

    private string $transactionClass = YapeTransaction::class;

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var MockInterface|YapeTransaction
     */
    private $transaction;

    /**
     * @testWith [{"token": "yape-synthetic-token"}, true, "yape-synthetic-token"]
     *           [[], false, null]
     *           [{"token": null}, true, null]
     */
    public function testConstructorPreservesTokenPresence(array $checkout, bool $hasToken, ?string $expectedToken): void
    {
        $fixture = $this->prepareTransactionPayloadFixture(YapeGateway::class, [
            'site_id' => 'MPE', 'currency' => 'PEN', 'country' => 'PE',
        ]);

        $transaction = new YapeTransaction($fixture['gateway'], $fixture['order'], $checkout);
        $payload = $transaction->transaction;

        $this->assertTransactionPayloadItems($payload, 'PEN');
        $this->assertTransactionPayloadMetadata($payload, 'custom', 'yape', 'mpe');
        $this->assertSame('yape', $payload['payment_method_id']);
        $this->assertSame(1, $payload['installments']);
        $this->assertSame(['transaction_data' => []], $payload['point_of_interaction']);
        $this->assertSame([], $payload['transaction_details']);
        $this->assertArrayNotHasKey('date_of_expiration', $payload);
        $this->assertSame(
            'https://notify.example.test/hooks?wc-api=WC_WooMercadoPago_Yape_Gateway&source_news=webhooks',
            $payload['notification_url']
        );
        $this->assertSame([
            'address' => [
                'city' => 'Sao Paulo', 'federal_unit' => 'SP', 'zip_code' => '12345-678',
                'street_name' => 'Rua do Teste 42 / Sala 2 - Sao Paulo - SP - PE',
            ],
            'identification' => [], 'phone' => [],
            'email' => 'buyer@example.test', 'first_name' => 'Test', 'last_name' => 'Buyer',
        ], $payload['payer']);
        if ($hasToken) {
            $this->assertArrayHasKey('token', $payload);
            $this->assertSame($expectedToken, $payload['token']);
        } else {
            $this->assertArrayNotHasKey('token', $payload);
        }
    }

    public function testExtendInternalMetadata(): void
    {
        $this->transaction->extendInternalMetadata(
            $metadata = new PaymentMetadata()
        );

        $this->assertObjectSchema([
            'checkout' => IsType::TYPE_STRING,
            'checkout_type' => $this->equalTo(YapeTransaction::ID)
        ], $metadata);
    }

    /**
     * @testWith [{"token": "random"}]
     *           [[]]
     */
    public function testSetTokenTransaction(array $expected): void
    {
        $this->setNotAccessibleProperty($this->transaction, 'checkout', $expected);

        $this->transaction->transaction = [];

        $this->transaction->setTokenTransaction();

        $this->assertSame($expected, $this->transaction->transaction);
    }
}
