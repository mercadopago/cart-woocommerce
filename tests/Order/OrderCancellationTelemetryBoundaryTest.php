<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Order\CancellationObservationStore;
use MercadoPago\Woocommerce\Order\OrderCancellationTelemetry;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class OrderCancellationTelemetryBoundaryTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    private $previousDatabase;
    private $database;
    private Store $store;
    private OrderCancellationTelemetry $telemetry;

    protected function setUp(): void
    {
        WP_Mock::setUp();
        $this->previousDatabase = $GLOBALS['wpdb'] ?? null;
        $this->database = Mockery::mock(\wpdb::class);
        $this->database->options = 'wp_options';
        $this->database->shouldReceive('suppress_errors')->with(true)->andReturn(false)->byDefault();
        $this->database->shouldReceive('suppress_errors')->with(false)->byDefault();
        $GLOBALS['wpdb'] = $this->database;
        $this->store = Mockery::mock(Store::class);
        $this->telemetry = new OrderCancellationTelemetry($this->store, Mockery::mock(Seller::class),
            new OrderMetadata(new OrderMeta(), Mockery::mock(Logs::class)), new CancellationObservationStore());
        WP_Mock::userFunction('wp_remote_post')->times(0);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->previousDatabase;
        WP_Mock::tearDown();
        Mockery::close();
    }

    public function testUnsavedOrderDoesNotStartAnEvaluation(): void
    {
        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('get_id')->once()->andReturn(0);
        $order->shouldNotReceive('get_status');
        $this->database->shouldNotReceive('prepare', 'get_var', 'query');

        self::assertNull($this->telemetry->begin($order, 'cron'));
    }

    public function testFailedWooCommerceStatusReadDoesNotStartAnEvaluation(): void
    {
        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('get_id')->twice()->andReturn(42);
        $order->shouldReceive('get_status')->once()->with('edit')->andThrow(new \RuntimeException('WooCommerce read failed'));

        self::assertNull($this->telemetry->begin($order, 'cron'));
    }

    public function testFailedWooCommerceAmountReadCannotMarkAFullApproval(): void
    {
        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(42);
        $order->shouldReceive('get_status')->with('edit')->andReturn('pending');
        $order->shouldReceive('get_currency')->once()->with('edit')->andThrow(new \RuntimeException('WooCommerce currency read failed'));
        $order->shouldNotReceive('payment_complete', 'update_status');
        $evaluation = $this->telemetry->begin($order, 'cron');
        self::assertNotNull($evaluation);

        $this->telemetry->markFullApproval($evaluation, ['currency_id' => 'BRL', 'transaction_amount' => 100, 'transaction_amount_refunded' => 0]);

        self::assertFalse($evaluation->applyingFullApproval);
        self::assertFalse($evaluation->paidTransition);
    }

    /** @dataProvider payloadsWithoutApproval */
    public function testPayloadWithoutApprovalDoesNotReadHistoryOrEmitAnEvent(array $payload): void
    {
        $order = Mockery::mock(\WC_Order::class);
        $order->shouldNotReceive('get_id', 'payment_complete', 'update_status');
        $this->database->shouldNotReceive('get_var', 'query', 'prepare');
        $this->store->shouldNotReceive('getStoreId');

        $this->telemetry->observePayments($order, $payload);

    }

    public static function payloadsWithoutApproval(): array
    {
        return [
            'non-array details' => [['payments_details' => 'invalid']],
            'empty details' => [['payments_details' => []]],
            'non-payment elements' => [['payments_details' => [null, 'approved', 81]]],
            'only pending' => [['payments_details' => [['id' => 81, 'status' => 'pending']]]],
            'no state' => [['id' => 81]],
        ];
    }

    public function testFailedObservationReadDoesNotInterruptTheCallerOrInventAResult(): void
    {
        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(42);
        $order->shouldReceive('get_status')->with('edit')->andReturn('pending');
        $order->shouldNotReceive('payment_complete', 'update_status');
        $this->store->shouldReceive('getStoreId')->once()->andReturn('WC-');
        $this->database->shouldReceive('prepare')->once()->with(
            'SELECT option_value FROM wp_options WHERE option_name = %s', '_mp_cancel_observation_42'
        )->andReturn('read observation');
        $reads = 0;
        $this->database->shouldReceive('get_var')->once()->with('read observation')->andReturnUsing(static function () use (&$reads) {
            $reads++;
            throw new \RuntimeException('database unavailable');
        });
        $this->database->shouldNotReceive('query');

        $this->telemetry->observePayments($order, ['id' => 81, 'status' => 'approved']);

        self::assertSame(1, $reads);
        self::assertNotNull($this->telemetry->begin($order, 'cron'));
    }

    public function testCleanupReadFailureDoesNotScheduleOrEmitAnything(): void
    {
        $this->database->shouldReceive('esc_like')->once()->with('_mp_cancel_observation_')->andReturn('escaped-prefix');
        $this->database->shouldReceive('prepare')->once()->andReturn('select expired');
        $reads = 0;
        $this->database->shouldReceive('get_results')->once()->with('select expired', 'ARRAY_A')
            ->andReturnUsing(static function () use (&$reads) {
                $reads++;
                throw new \RuntimeException('database unavailable');
            });
        $this->database->shouldNotReceive('query');
        WP_Mock::userFunction('wp_next_scheduled')->times(0);
        WP_Mock::userFunction('wp_schedule_single_event')->times(0);

        $this->telemetry->cleanupExpiredObservations();

        self::assertSame(1, $reads);
    }
}
