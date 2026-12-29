<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\PaymentEvidence;
use MercadoPago\Woocommerce\Tests\Order\Support\TransactionMetadataStore;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class LegacySubscriptionPaymentEvidenceTest extends TestCase
{
    use UsesPaymentEvidence;

    protected function setUp(): void
    {
        WP_Mock::setUp();
        $this->installOwnershipDatabase();
        WP_Mock::userFunction('get_option')->with('_mp_store_identificator', 'WC-')->andReturn('WC-');
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->previousDatabase;
        WP_Mock::tearDown();
        Mockery::close();
    }

    /** @dataProvider originalModes */
    public function testRenewalWithoutAttemptTermsUsesOnlyTheOriginalSubscriptionCredential(
        $mode,
        bool $testMode,
        string $paymentType = 'credit_card',
        bool $accepted = true
    ): void
    {
        $store = new TransactionMetadataStore();
        $store->seed('_Mercado_Pago_Payment_IDs', '81');
        $store->seed('is_production_mode', $mode);
        $order = $store->order();
        $order->shouldReceive('get_transaction_id')->with('edit')->andReturn('81');
        $order->shouldReceive('get_currency')->andReturn('BRL');
        $order->shouldReceive('get_total')->andReturn('27.00');
        $order->shouldNotReceive('payment_complete', 'update_status', 'save', 'save_meta_data');
        WP_Mock::userFunction('wcs_order_contains_renewal')->once()->with($order)->andReturn(true);
        $calls = [];
        $token = static function (bool $originalTestMode, bool $subscription) use (&$calls): string {
            $calls[] = [$originalTestMode, $subscription];
            return 'subscription-fixture-310';
        };
        $requester = Mockery::mock(Requester::class);
        $payment = [
            'id' => 81, 'external_reference' => 'WC-75', 'currency_id' => 'BRL', 'collector_id' => 310,
            'payment_method_id' => 'visa', 'payment_type_id' => $paymentType, 'status' => 'approved',
            'transaction_amount' => 27, 'transaction_amount_refunded' => 0,
            'transaction_details' => ['total_paid_amount' => 27],
        ];
        $requester->shouldReceive('get')->once()->with('/v1/payments/81', ['Authorization: Bearer subscription-fixture-310'])
            ->andReturn(new HttpResponse(200, [], '', $payment));
        $evidence = new PaymentEvidence(new OrderMetadata(new OrderMeta(), Mockery::mock(Logs::class)), $requester, $token);
        $before = $store->rows;

        if ($accepted) {
            $result = $evidence->payments($order, ['Authorization: Bearer current-fixture-999']);
            self::assertSame([$payment + ['_mp_verified_test_mode' => $testMode, '_mp_subscription' => true]], $result);
        } else {
            try {
                $evidence->payments($order, ['Authorization: Bearer current-fixture-999']);
                self::fail('An incompatible payment type was accepted as a subscription.');
            } catch (\DomainException $failure) {
                self::assertSame('Payment evidence mismatch', $failure->getMessage());
            }
        }
        self::assertSame([[$testMode, true]], $calls);
        self::assertSame($before, $store->rows);
        self::assertSame(0, $store->saves);
    }

    public static function originalModes(): array
    {
        return [
            'test string' => ['no', true], 'production string' => ['yes', false],
            'test numeric string' => ['0', true], 'production numeric string' => ['1', false],
            'test boolean' => [false, true], 'production boolean' => [true, false],
            'test integer' => [0, true], 'production integer' => [1, false],
            'debit card renewal' => ['yes', false, 'debit_card'],
            'prepaid card renewal' => ['yes', false, 'prepaid_card'],
            'ticket is not a subscription card' => ['yes', false, 'ticket', false],
        ];
    }

    /** @dataProvider unavailableModes */
    public function testUnverifiableOriginalModeStopsBeforeCredentialSelectionAndHttp($mode): void
    {
        $store = new TransactionMetadataStore();
        $store->seed('_Mercado_Pago_Payment_IDs', '81');
        $store->seed('is_production_mode', $mode);
        $order = $store->order();
        $order->shouldReceive('get_transaction_id')->with('edit')->andReturn('81');
        $order->shouldNotReceive('payment_complete', 'update_status');
        WP_Mock::userFunction('wcs_order_contains_renewal')->once()->with($order)->andReturn(true);
        $requester = Mockery::mock(Requester::class);
        $requester->shouldNotReceive('get');
        $selected = false;
        $evidence = new PaymentEvidence(new OrderMetadata(new OrderMeta(), Mockery::mock(Logs::class)), $requester,
            static function () use (&$selected): string { $selected = true; return 'unused'; });
        $before = $store->rows;
        try {
            $evidence->payments($order, []);
            self::fail('A renewal without its original mode was accepted.');
        } catch (\DomainException $failure) {
            self::assertSame('Original subscription credential mode unavailable', $failure->getMessage());
            self::assertFalse($selected);
            self::assertSame($before, $store->rows);
            self::assertSame(0, $store->saves);
        }
    }

    public static function unavailableModes(): array
    {
        return ['missing' => [''], 'null' => [null], 'unrecognized string' => ['test'], 'array' => [[]]];
    }
}
