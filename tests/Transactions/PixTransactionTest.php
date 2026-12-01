<?php

namespace MercadoPago\Woocommerce\Tests\Transactions;

use MercadoPago\Woocommerce\Entities\Metadata\PaymentMetadata;
use MercadoPago\Woocommerce\Gateways\PixGateway;
use MercadoPago\Woocommerce\Helpers\Date;
use MercadoPago\Woocommerce\Tests\Traits\TransactionMock;
use MercadoPago\Woocommerce\Tests\Traits\TransactionPayloadFixture;
use MercadoPago\Woocommerce\Transactions\PixTransaction;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class PixTransactionTest extends TestCase
{
    use TransactionMock;
    use TransactionPayloadFixture;
    use MockeryPHPUnitIntegration;

    private string $transactionClass = PixTransaction::class;

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var MockInterface|PixTransaction
     */
    private $transaction;

    /**
     * @testWith ["30 minutes", 1800]
     *           ["1", 86400]
     */
    public function testConstructorBuildsPixPayloadWithExpiration(string $expiration, int $expectedSeconds): void
    {
        $fixture = $this->prepareTransactionPayloadFixture(PixGateway::class, ['expiration' => $expiration]);
        $startedAt = time();

        $transaction = new PixTransaction($fixture['gateway'], $fixture['order'], []);
        $payload = $transaction->transaction;

        $this->assertTransactionPayloadItems($payload);
        $this->assertTransactionPayloadMetadata($payload, 'custom', 'pix');
        $this->assertSame('pix', $payload['payment_method_id']);
        $this->assertSame(1, $payload['installments']);
        $this->assertSame(['transaction_data' => [], 'type' => 'CHECKOUT'], $payload['point_of_interaction']);
        $this->assertSame([], $payload['transaction_details']);
        $this->assertSame(
            'https://notify.example.test/hooks?wc-api=WC_WooMercadoPago_Pix_Gateway&source_news=webhooks',
            $payload['notification_url']
        );
        $this->assertSame([
            'address' => [
                'city' => 'Sao Paulo', 'federal_unit' => 'SP', 'zip_code' => '12345-678',
                'street_name' => 'Rua do Teste 42 / Sala 2 - Sao Paulo - SP - BR',
            ],
            'identification' => [], 'phone' => [],
            'email' => 'buyer@example.test', 'first_name' => 'Test', 'last_name' => 'Buyer',
        ], $payload['payer']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000\+0000$/',
            $payload['date_of_expiration']
        );
        $expiresAt = strtotime($payload['date_of_expiration']);
        $this->assertNotFalse($expiresAt);
        $this->assertGreaterThanOrEqual($startedAt + $expectedSeconds, $expiresAt);
        $this->assertLessThanOrEqual(time() + $expectedSeconds, $expiresAt);
    }

    public function testExtendInternalMetadata(): void
    {
        $this->transaction->extendInternalMetadata(
            $metadata = new PaymentMetadata()
        );

        $this->assertObjectSchema([
            'checkout' => IsType::TYPE_STRING,
            'checkout_type' => $this->equalTo(PixTransaction::ID)
        ], $metadata);
    }

    /**
     * @testWith ["1"]
     *           ["30 minutes"]
     */
    public function testGetExpirationDate(string $expirationDate): void
    {
        $this->transaction->gateway
            ->expects()
            ->getCheckoutExpirationDate()
            ->andReturn($expirationDate);

        Mockery::mock('alias:' . Date::class)
            ->expects()
            ->sumToNowDate($expirationDate . (strlen($expirationDate) === 1 ? ' days' : ''))
            ->andReturn('');

        $this->transaction->getExpirationDate();
    }
}
