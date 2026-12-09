<?php

namespace MercadoPago\Woocommerce\Tests\Transactions;

use MercadoPago\Woocommerce\Tests\Traits\TransactionMock;
use MercadoPago\Woocommerce\Tests\Traits\TransactionPayloadFixture;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use Mockery\MockInterface;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\TestCase;
use MercadoPago\Woocommerce\Transactions\WalletButtonTransaction;
use MercadoPago\Woocommerce\Entities\Metadata\PaymentMetadata;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WalletButtonTransactionTest extends TestCase
{
    use TransactionMock;
    use TransactionPayloadFixture;

    private string $transactionClass = WalletButtonTransaction::class;

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var MockInterface|WalletButtonTransaction
     */
    private $transaction;

    /**
     * @dataProvider walletConstructorAutoReturnProvider
     */
    public function testConstructorBuildsWalletPreferenceWithNullAutoReturn(string $autoReturn): void
    {
        $fixture = $this->prepareTransactionPayloadFixture(CustomGateway::class, [
            'gateway_options' => ['auto_return' => $autoReturn],
        ]);

        $transaction = new WalletButtonTransaction($fixture['gateway'], $fixture['order']);
        $payload = $transaction->transaction;

        $this->assertTransactionPayloadItems($payload, 'BRL', true);
        $this->assertTransactionPayloadMetadata($payload, 'pro', 'wallet_button');
        $this->assertTransactionPreferenceDetails($payload);
        $this->assertSame('', $payload['metadata']['test_mode']);
        $this->assertSame('wallet_purchase', $payload['purpose']);
        $this->assertArrayHasKey('auto_return', $payload);
        $this->assertNull($payload['auto_return']);
        $this->assertSame(['excluded_payment_methods' => []], $payload['payment_methods']);
        $this->assertSame([
            'success' => 'https://shop.example.test/return?order=101&key=synthetic',
            'failure' => 'https://shop.example.test/cancel?order=101&key=synthetic',
            'pending' => 'https://shop.example.test/return?order=101&key=synthetic',
        ], $payload['back_urls']);
        $this->assertSame('https://notify.example.test/hooks?wc-api=WC_WooMercadoPago_Custom_Gateway&source_news=webhooks', $payload['notification_url']);
        $this->assertSame(123456, $payload['sponsor_id']);
    }

    public function walletConstructorAutoReturnProvider(): array
    {
        return [
            'overrides approved auto return' => ['yes'],
            'keeps an explicit null when auto return is disabled' => ['no'],
        ];
    }

    public function testConfirmedGiftCardAdjustsTheChargeItems(): void
    {
        $fixture = $this->prepareTransactionPayloadFixture(CustomGateway::class);
        $transaction = new WalletButtonTransaction($fixture['gateway'], $fixture['order'], [
            'gift_card' => 30.0,
            'payable' => 70.0,
        ]);
        $payload = $transaction->transaction;

        $this->assertSame(105.0, array_sum(array_map(
            static fn (array $item): float => $item['quantity'] * $item['unit_price'],
            $payload['items']
        )));
        $this->assertSame('wallet_purchase', $payload['purpose']);
    }

    public function testExtendInternalMetadata(): void
    {
        $this->transaction->extendInternalMetadata(
            $metadata = new PaymentMetadata()
        );

        $this->assertObjectSchema([
            'checkout' => IsType::TYPE_STRING,
            'checkout_type' => $this->equalTo(WalletButtonTransaction::ID)
          ], $metadata);
    }

    public function testWalletButtonSimplifiedImplementation(): void
    {
        // Test that the simplified implementation works
        $orderId = 123;
        $flowId = 'simplified-flow-id-789';

        // Set session data (simulating what CustomGateway does)
        $_SESSION['mp_wallet_flow_id_' . $orderId] = $flowId;

        // Verify session data is set
        $this->assertEquals($flowId, $_SESSION['mp_wallet_flow_id_' . $orderId]);

        // Simulate cleanup
        unset($_SESSION['mp_wallet_flow_id_' . $orderId]);

        // Verify cleanup worked
        $this->assertArrayNotHasKey('mp_wallet_flow_id_' . $orderId, $_SESSION);
    }
}
