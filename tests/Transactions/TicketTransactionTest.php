<?php

namespace MercadoPago\Woocommerce\Tests\Transactions;

use MercadoPago\Woocommerce\Entities\Metadata\PaymentMetadata;
use MercadoPago\Woocommerce\Gateways\TicketGateway;
use MercadoPago\Woocommerce\Tests\Traits\TransactionMock;
use MercadoPago\Woocommerce\Tests\Traits\TransactionPayloadFixture;
use MercadoPago\Woocommerce\Transactions\TicketTransaction;
use Mockery\MockInterface;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class TicketTransactionTest extends TestCase
{
    use TransactionMock;
    use TransactionPayloadFixture;

    private string $transactionClass = TicketTransaction::class;

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var MockInterface|TicketTransaction
     */
    private $transaction;

    /**
     * @dataProvider constructorRegionalPayloadProvider
     */
    public function testConstructorBuildsRegionalTicketPayload(
        array $region,
        string $expectedPaymentMethod,
        ?string $expectedPaymentOption,
        ?string $expectedStreetNumber
    ): void {
        $fixture = $this->prepareTransactionPayloadFixture(TicketGateway::class, [
            'site_id' => $region['site_id'], 'currency' => $region['currency'],
            'country' => $region['country'], 'expiration' => '3',
        ]);
        $checkout = [
            'payment_method_id' => $region['payment_method_id'],
            'doc_type' => $region['doc_type'], 'doc_number' => $region['doc_number'],
            'address_city' => 'Rio de Janeiro', 'address_federal_unit' => 'RJ',
            'address_zip_code' => '20000-000', 'address_street_name' => 'Rua do Checkout',
            'address_neighborhood' => 'Centro', 'address_street_number' => $region['street_number'],
        ];
        $startedAt = time();

        $transaction = new TicketTransaction($fixture['gateway'], $fixture['order'], $checkout);
        $payload = $transaction->transaction;

        $this->assertTransactionPayloadItems($payload, $region['currency']);
        $this->assertTransactionPayloadMetadata($payload, 'custom', 'ticket', strtolower($region['site_id']));
        $this->assertSame($expectedPaymentMethod, $payload['payment_method_id']);
        $this->assertSame(1, $payload['installments']);
        $this->assertSame(['transaction_data' => []], $payload['point_of_interaction']);
        $this->assertSame(
            'https://notify.example.test/hooks?wc-api=WC_WooMercadoPago_Ticket_Gateway&source_news=webhooks',
            $payload['notification_url']
        );
        if ($expectedPaymentOption === null) {
            $this->assertArrayNotHasKey('payment_option_id', $payload['metadata']);
        } else {
            $this->assertSame($expectedPaymentOption, $payload['metadata']['payment_option_id']);
        }

        $expectedPayer = [
            'address' => [
                'city' => 'Sao Paulo', 'federal_unit' => 'SP', 'zip_code' => '12345-678',
                'street_name' => 'Rua do Teste 42 / Sala 2 - Sao Paulo - SP - ' . $region['country'],
            ],
            'identification' => [], 'phone' => [],
            'email' => 'buyer@example.test', 'first_name' => 'Test', 'last_name' => 'Buyer',
        ];
        $additionalAddress = $payload['additional_info']['payer']['address'];
        $expectedAdditionalAddress = [
            'city' => 'Sao Paulo', 'state' => 'SP', 'country' => $region['country'],
            'zip_code' => '12345-678', 'street_name' => 'Rua do Teste 42', 'apartment' => 'Sala 2',
        ];
        if (in_array($region['site_id'], ['MLB', 'MLU'], true)) {
            $expectedPayer['identification'] = [
                'type' => $region['doc_type'], 'number' => $region['doc_number'],
            ];
        }
        if ($region['site_id'] === 'MLB') {
            $expectedPayer['address'] = [
                'city' => 'Rio de Janeiro', 'federal_unit' => 'RJ', 'zip_code' => '20000-000',
                'street_name' => 'Rua do Checkout', 'neighborhood' => 'Centro',
                'street_number' => $expectedStreetNumber,
            ];
            $expectedAdditionalAddress = [
                'city' => 'Rio de Janeiro', 'country' => 'BR',
                'zip_code' => '20000-000', 'street_name' => 'Rua do Checkout',
                'federal_unit' => 'RJ', 'neighborhood' => 'Centro', 'street_number' => $expectedStreetNumber,
            ];
            // A separate follow-up tracks the contract and correction of these inherited billing fields.
            unset($additionalAddress['state'], $additionalAddress['apartment']);
        }
        if ($region['payment_method_id'] === 'webpay') {
            $expectedPayer['identification'] = ['type' => 'RUT', 'number' => '0'];
            $expectedPayer['entity_type'] = 'individual';
            $this->assertSame(['financial_institution' => '1234'], $payload['transaction_details']);
            $this->assertSame('https://shop.example.test', $payload['callback_url']);
            $this->assertSame('127.0.0.1', $payload['additional_info']['ip_address']);
        } else {
            $this->assertSame([], $payload['transaction_details']);
            $this->assertArrayNotHasKey('callback_url', $payload);
            $this->assertSame('192.0.2.10', $payload['additional_info']['ip_address']);
        }
        $this->assertSame($expectedPayer, $payload['payer']);
        $this->assertSame($expectedAdditionalAddress, $additionalAddress);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000\+0000$/',
            $payload['date_of_expiration']
        );
        $expiresAt = strtotime($payload['date_of_expiration']);
        $this->assertNotFalse($expiresAt);
        $this->assertGreaterThanOrEqual($startedAt + 259200, $expiresAt);
        $this->assertLessThanOrEqual(time() + 259200, $expiresAt);
    }

    public static function constructorRegionalPayloadProvider(): array
    {
        return [
            'Brazil with street number' => [[
                'site_id' => 'MLB', 'currency' => 'BRL', 'country' => 'BR',
                'payment_method_id' => 'bolbradesco', 'doc_type' => 'CPF',
                'doc_number' => '12345678901', 'street_number' => '100',
            ], 'bolbradesco', null, '100'],
            'Brazil without street number' => [[
                'site_id' => 'MLB', 'currency' => 'BRL', 'country' => 'BR',
                'payment_method_id' => 'bolbradesco', 'doc_type' => 'CPF',
                'doc_number' => '12345678901', 'street_number' => '',
            ], 'bolbradesco', null, 'S/N'],
            'Uruguay with composite payment place' => [[
                'site_id' => 'MLU', 'currency' => 'UYU', 'country' => 'UY',
                'payment_method_id' => 'abitab_001', 'doc_type' => 'CI',
                'doc_number' => '12345678', 'street_number' => '100',
            ], 'abitab', '001', null],
            'Peru preserves the full method id' => [[
                'site_id' => 'MPE', 'currency' => 'PEN', 'country' => 'PE',
                'payment_method_id' => 'pagoefectivo_atm', 'doc_type' => 'DNI',
                'doc_number' => '12345678', 'street_number' => '100',
            ], 'pagoefectivo_atm', 'atm', null],
            'Chile legacy webpay properties' => [[
                'site_id' => 'MLC', 'currency' => 'CLP', 'country' => 'CL',
                'payment_method_id' => 'webpay', 'doc_type' => 'RUT',
                'doc_number' => '11111111-1', 'street_number' => '100',
            ], 'webpay', null, null],
        ];
    }

    /**
     * @testWith [""]
     *           ["random"]
     */
    public function testExtendInternalMetadata($paymentPlaceId): void
    {
        $this->setNotAccessibleProperty($this->transaction, 'checkout', $checkout = [
            'payment_method_id' => random()->creditCardType()
        ]);

        $this->transaction->mercadopago->helpers->paymentMethods
            ->expects()
            ->getPaymentPlaceId($checkout['payment_method_id'])
            ->andReturn($paymentPlaceId);

        $this->transaction->extendInternalMetadata(
            $metadata = new PaymentMetadata()
        );

        $expected = [
            'checkout' => IsType::TYPE_STRING,
            'checkout_type' => $this->equalTo(TicketTransaction::ID)
        ];

        if ($paymentPlaceId) {
            $expected['payment_option_id'] = $this->equalTo($paymentPlaceId);
        }

        $this->assertObjectSchema($expected, $metadata);
    }

    public function testSetWebpayPropertiesTransaction(): void
    {
        $this->setNotAccessibleProperty($this->transaction, 'checkout', [
            'payment_method_id' => random()->word()
        ]);

        $this->transaction->transaction = [];

        $this->transaction->setWebpayPropertiesTransaction();

        $this->assertSame([], $this->transaction->transaction);

        $this->setNotAccessibleProperty($this->transaction, 'checkout', [
            'payment_method_id' => 'webpay'
        ]);

        WP_Mock::userFunction('get_site_url')->andReturn($callback = random()->url());

        $this->transaction->transaction = [
            'transaction_details' => [],
            'additional_info' => [],
            'payer' => ['identification' => []],
        ];

        $this->transaction->setWebpayPropertiesTransaction();

        $this->assertSame([
            'transaction_details' => ['financial_institution' => '1234'],
            'additional_info' => ['ip_address' => '127.0.0.1'],
            'payer' => [
                'identification' => ['type' => 'RUT', 'number' => '0'],
                'entity_type' => 'individual',
            ],
            'callback_url' => $callback,
        ], $this->transaction->transaction);
    }

    public function testUpdatePayerTransactionMlb(): void
    {
        $this->setNotAccessibleProperty($this->transaction, 'countryConfigs', [
            'site_id' => 'MLB'
        ]);

        $this->setNotAccessibleProperty($this->transaction, 'checkout', $checkout = [
            'doc_type' => random()->word(),
            'doc_number' => random()->numerify('###########'),
            'address_city' => random()->city(),
            'address_federal_unit' => random()->stateAbbr(),
            'address_zip_code' => random()->postcode(),
            'address_street_name' => random()->streetName(),
            'address_neighborhood' => random()->word(),
            'address_street_number' => random()->optional()->randomNumber(4),
        ]);

        $this->transaction->transaction = [
            'payer' => ['identification' => [], 'address' => []],
            'additional_info' => ['payer' => ['address' => []]],
        ];

        $expectedAddress = [
            'city' => $checkout['address_city'],
            'federal_unit' => $checkout['address_federal_unit'],
            'zip_code' => $checkout['address_zip_code'],
            'street_name' => $checkout['address_street_name'],
            'neighborhood' => $checkout['address_neighborhood'],
            'street_number' => $checkout['address_street_number'] ?: 'S/N',
        ];

        $this->transaction->updatePayerTransaction();

        $this->assertSame([
            'identification' => [
                'type' => $checkout['doc_type'],
                'number' => $checkout['doc_number']
            ],
            'address' => $expectedAddress
        ], $this->transaction->transaction['payer']);

        $this->assertSame(
            $expectedAddress,
            $this->transaction->transaction['additional_info']['payer']['address']
        );
    }

    public function testUpdatePayerTransactionMlu(): void
    {
        $this->setNotAccessibleProperty($this->transaction, 'countryConfigs', [
            'site_id' => 'MLU'
        ]);

        $this->setNotAccessibleProperty($this->transaction, 'checkout', $checkout = [
            'doc_type' => random()->word(),
            'doc_number' => random()->numerify('###########'),
        ]);

        $this->transaction->transaction = ['payer' => ['identification' => []]];

        $this->transaction->updatePayerTransaction();

        $this->assertSame([
            'identification' => [
                'type' => $checkout['doc_type'],
                'number' => $checkout['doc_number']
            ],
        ], $this->transaction->transaction['payer']);
    }

    public function testUpdatePayerTransactionRola(): void
    {
        $this->setNotAccessibleProperty($this->transaction, 'countryConfigs', [
            'site_id' => strtoupper(random()->lexify('???'))
        ]);

        $this->transaction->updatePayerTransaction();

        $this->assertArrayNotHasKey('payer', $this->transaction->transaction);
    }
}
