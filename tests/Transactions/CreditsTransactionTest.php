<?php

namespace MercadoPago\Woocommerce\Tests\Transactions;

use MercadoPago\Woocommerce\Tests\Traits\TransactionMock;
use MercadoPago\Woocommerce\Tests\Traits\TransactionPayloadFixture;
use MercadoPago\Woocommerce\Gateways\CreditsGateway;
use Mockery\MockInterface;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\TestCase;
use MercadoPago\Woocommerce\Transactions\CreditsTransaction;
use MercadoPago\Woocommerce\Entities\Metadata\PaymentMetadata;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CreditsTransactionTest extends TestCase
{
    use TransactionMock;
    use TransactionPayloadFixture;

    private string $transactionClass = CreditsTransaction::class;

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var MockInterface|CreditsTransaction
     */
    private $transaction;

    /**
     * @dataProvider creditsConstructorSellerProvider
     */
    public function testConstructorBuildsCreditsPreference(bool $testUser): void
    {
        $fixture = $this->prepareTransactionPayloadFixture(CreditsGateway::class, [
            'gateway_options' => ['auto_return' => 'yes'],
            'test_user' => $testUser,
        ]);

        $transaction = new CreditsTransaction($fixture['gateway'], $fixture['order']);
        $payload = $transaction->transaction;

        $this->assertTransactionPayloadItems($payload, 'BRL', true);
        $this->assertTransactionPayloadMetadata($payload, 'pro', 'credits');
        $this->assertTransactionPreferenceDetails($payload);
        $this->assertSame('', $payload['metadata']['test_mode']);
        $this->assertSame('onboarding_credits', $payload['purpose']);
        $this->assertSame('approved', $payload['auto_return']);
        $this->assertSame(['excluded_payment_methods' => []], $payload['payment_methods']);
        $this->assertSame([
            'success' => 'https://shop.example.test/return?order=101&key=synthetic',
            'failure' => 'https://shop.example.test/cancel?order=101&key=synthetic',
            'pending' => 'https://shop.example.test/return?order=101&key=synthetic',
        ], $payload['back_urls']);
        $this->assertSame('https://notify.example.test/hooks?wc-api=WC_WooMercadoPago_Credits_Gateway&source_news=ipn', $payload['notification_url']);
        $this->assertSame('123456', $payload['metadata']['sponsor_id']);
        if ($testUser) {
            $this->assertArrayNotHasKey('sponsor_id', $payload);
        } else {
            $this->assertSame(123456, $payload['sponsor_id']);
        }
    }

    public function creditsConstructorSellerProvider(): array
    {
        return [
            'production seller receives the top-level sponsor' => [false],
            'test seller keeps the sponsor only in metadata' => [true],
        ];
    }

    public function testConfirmedGiftCardAdjustsTheChargeItems(): void
    {
        $fixture = $this->prepareTransactionPayloadFixture(CreditsGateway::class);
        $transaction = new CreditsTransaction($fixture['gateway'], $fixture['order'], [
            'gift_card' => 30.0,
            'payable' => 70.0,
        ]);
        $payload = $transaction->transaction;

        $this->assertSame(105.0, array_sum(array_map(
            static fn (array $item): float => $item['quantity'] * $item['unit_price'],
            $payload['items']
        )));
        $this->assertSame('onboarding_credits', $payload['purpose']);
    }

    public function testExtendInternalMetadata(): void
    {
        $this->transaction->extendInternalMetadata(
            $metadata = new PaymentMetadata()
        );

        $this->assertObjectSchema([
            'checkout' => IsType::TYPE_STRING,
            'checkout_type' => $this->equalTo(CreditsTransaction::ID)
        ], $metadata);
    }
}
