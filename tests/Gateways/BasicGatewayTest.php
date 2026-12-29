<?php

namespace MercadoPago\Woocommerce\Tests\Gateways;

use MercadoPago\Woocommerce\Exceptions\InvalidCheckoutDataException;
use MercadoPago\Woocommerce\Tests\Traits\GatewayMock;
use Mockery\Exception\BadMethodCallException;
use PHPUnit\Framework\TestCase;
use MercadoPago\Woocommerce\Gateways\BasicGateway;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Hooks\Scripts;
use MercadoPago\Woocommerce\Tests\Mocks\MercadoPagoMock;
use MercadoPago\Woocommerce\Transactions\BasicTransaction;
use Mockery;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class BasicGatewayTest extends TestCase
{
    use GatewayMock;

    private string $gatewayClass = BasicGateway::class;

    /**
     * @var \Mockery\MockInterface|BasicGateway
     */
    private $gateway;

    private function orderWithoutGiftCard($order): void
    {
        $order->allows('get_items')->with('pw_gift_card')->andReturn([]);
        $dataStore = Mockery::mock('WC_Data_Store');
        $dataStore->allows('read_items')->with($order, 'pw_gift_card')->andReturn([]);
        $order->allows('get_data_store')->andReturn($dataStore);
    }

    private function orderWithUnconfirmedGiftCard($order, bool $failed): void
    {
        $gift = Mockery::mock('WC_Order_Item_PW_Gift_Card');
        $gift->allows('get_type')->andReturn('pw_gift_card');
        $gift->allows('get_amount')->andReturn('30');
        $gift->allows('get_id')->andReturn(101);
        WP_Mock::userFunction('wc_get_order_item_meta')->with(101, '_pw_gift_card_debited', true)->andReturn('');
        $order->allows('get_items')->with('pw_gift_card')->andReturn([$gift]);
        $order->allows('has_status')->with('failed')->andReturn($failed);
        WP_Mock::onFilter('pwgc_to_order_currency')->with('30', $order)->reply('30');
    }

    private function processPaymentMock(bool $isBlocks): void
    {
        $this->abstractGatewayProcessPaymentMock($isBlocks);

        $_POST['wc-woo-mercado-pago-basic-new-payment-method'] = $isBlocks ? 1 : null;
    }

    /**
     * @testWith [true]
     *           [false]
     */
    public function testProcessPaymentModal(bool $isBlocks)
    {
        $this->processPaymentMock($isBlocks);

        // Mock get_id() specifically for this test
        $this->order->shouldReceive('get_id')
            ->andReturn(1)
            ->byDefault();

        $this->order->shouldReceive('get_checkout_payment_url')
            ->once()
            ->andReturn('http://localhost');

        $this->gateway->mercadopago->hooks->options->shouldReceive('getGatewayOption')
            ->once()
            ->andReturn('modal');

        $result = $this->gateway->process_payment(1);
        $this->assertEquals([
            'result' => 'success',
            'redirect' => 'http://localhost',
        ], $result);
    }

    /**
     * @testWith [true]
     *           [false]
     */
    public function testProcessPaymentRedirect(bool $isBlocks)
    {
        $this->processPaymentMock($isBlocks);
        $this->orderWithoutGiftCard($this->order);

        // Mock get_id() specifically for this test
        $this->order->shouldReceive('get_id')
            ->andReturn(1)
            ->byDefault();

        $this->gateway->mercadopago->hooks->options->shouldReceive('getGatewayOption')
            ->once()
            ->andReturn('redirect');
        $this->gateway->mercadopago->storeConfig->shouldReceive('isTestMode')
            ->once()
            ->andReturn(false);

        Mockery::mock('overload:' . BasicTransaction::class)
            ->shouldReceive('createPreference')
            ->andReturn([
                'id' => '123456789-test-preference',
                'init_point' => 'http://localhost',
            ]);

        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('addPreferenceId')
            ->once()
            ->with($this->order, '123456789-test-preference')
            ->andReturn(true);

        $result = $this->gateway->process_payment(1);
        $this->assertEquals([
            'result' => 'success',
            'redirect' => 'http://localhost',
        ], $result);
    }

    public function testProcessPaymentDoesNotPersistPreferenceWhenCreationFails(): void
    {
        $this->processPaymentMock(false);
        $this->orderWithoutGiftCard($this->order);

        $this->order->shouldReceive('get_id')
            ->andReturn(1)
            ->byDefault();
        $this->gateway->mercadopago->hooks->options->shouldReceive('getGatewayOption')
            ->once()
            ->andReturn('redirect');
        $this->gateway->mercadopago->orderMetadata->shouldNotReceive('addPreferenceId');

        Mockery::mock('overload:' . BasicTransaction::class)
            ->shouldReceive('createPreference')
            ->once()
            ->andThrow(new \Exception('Preference creation failed'));

        $this->gateway->shouldReceive('processReturnFail')
            ->once()
            ->andReturn([
                'result' => 'fail',
                'redirect' => '',
                'message' => 'error',
            ]);

        $this->assertSame('fail', $this->gateway->process_payment(1)['result']);
    }

    /**
     * @testWith [true]
     *           [false]
     */
    public function testRedirectBlocksUnconfirmedGiftCardBeforePreferenceCreation(bool $failed): void
    {
        $order = Mockery::mock('WC_Order');
        $this->orderWithUnconfirmedGiftCard($order, $failed);
        $this->gateway->mercadopago->orderMetadata->shouldReceive('markPaymentAsBlocks')->once();
        $this->gateway->mercadopago->orderMetadata->shouldNotReceive('addPreferenceId');
        $this->gateway->mercadopago->hooks->options->shouldReceive('getGatewayOption')->andReturn('redirect');
        Mockery::mock('overload:' . BasicTransaction::class)->shouldNotReceive('createPreference');
        $this->gateway->shouldReceive('processReturnFail')
            ->with(Mockery::type(InvalidCheckoutDataException::class), 'buyer_gift_card_redemption_unavailable', BasicGateway::LOG_SOURCE, Mockery::type('array'), true)
            ->andReturn(['result' => 'fail']);

        $this->assertSame('fail', $this->gateway->proccessPaymentInternal($order)['result']);
    }

    public function testProcessPaymentFail()
    {
        WP_Mock::userFunction('wc_get_order');

        $this->gateway
            ->expects()
            ->processReturnFail(
                Mockery::type(BadMethodCallException::class),
                Mockery::type('string'),
                BasicGateway::LOG_SOURCE,
                [],
                true
            )->andReturn($return = [
                'result' => 'fail',
                'redirect' => '',
                'message' => 'error',
            ]);

        $this->assertEquals(
            $return,
            $this->gateway->process_payment(1)
        );
    }

    /**
     * Test process_payment when exception occurs - executes processReturnFail directly
     * This increases coverage by executing the actual processReturnFail code path
     */
    public function testProcessPaymentExceptionExecutesProcessReturnFail(): void
    {
        WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(1)
            ->andReturn($order = Mockery::mock('WC_Order'));

        $order->shouldReceive('get_id')->andReturn(1);
        $order->shouldReceive('get_total')->andReturn(100.0);

        // Set paymentMethodName to match BasicGateway constructor
        $this->setNotAccessibleProperty($this->gateway, 'paymentMethodName', BasicGateway::ID);

        // Initialize discount and commission properties
        $this->gateway->discount = 0;
        $this->gateway->commission = 0;

        // Mock cart calculations
        $this->gateway->mercadopago->helpers->cart
            ->shouldReceive('calculateSubtotalWithDiscount')
            ->once()
            ->andReturn(0);
        $this->gateway->mercadopago->helpers->cart
            ->shouldReceive('calculateSubtotalWithCommission')
            ->once()
            ->andReturn(0);

        // Mock store config
        $this->gateway->mercadopago->storeConfig
            ->shouldReceive('getProductionMode')
            ->once()
            ->andReturn('yes');

        // Mock order metadata
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setIsProductionModeData')
            ->once()
            ->andReturnSelf();
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('setUsedGatewayData')
            ->once()
            ->andReturnSelf();
        $this->gateway->mercadopago->orderMetadata
            ->shouldReceive('markPaymentAsBlocks')
            ->once()
            ->with($order, 'no')
            ->andReturnSelf();

        // Mock hooks->options to throw exception (simulating error)
        $this->gateway->mercadopago->hooks->options
            ->shouldReceive('getGatewayOption')
            ->once()
            ->andThrow(new \Exception('Test exception'));

        // Create a fresh logs->file mock without byDefault() to avoid conflicts
        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock
            ->shouldReceive('error')
            ->once()
            ->with(Mockery::type('string'), BasicGateway::LOG_SOURCE, Mockery::type('array'))
            ->andReturnNull();
        $this->gateway->mercadopago->logs->file = $logsFileMock;

        // Mock errorMessages helper
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with('buyer_default')
            ->andReturn('Translated error message');

        // Mock datadog->sendEvent
        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with('woo_checkout_error', 'Translated error message', Mockery::type('string'), BasicGateway::ID, ['cust_id' => 'test-cust-id', 'device' => 'unknown']);

        // Mock notices
        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with('Translated error message', 'error');

        $result = $this->gateway->process_payment(1);

        $this->assertEquals('fail', $result['result']);
        $this->assertEquals('', $result['redirect']);
        $this->assertEquals('Translated error message', $result['message']);
    }

    public function testRenderOrderFormShowsOnlyTheNoticeWhenGiftCardAmountsAreInconsistent(): void
    {
        $order = Mockery::mock('WC_Order');
        $gift = Mockery::mock('WC_Order_Item_PW_Gift_Card');
        $gift->expects()->get_type()->andReturn('pw_gift_card');
        $gift->expects()->get_amount()->andReturn('30');
        $gift->expects()->get_id()->andReturn(101);
        WP_Mock::onFilter('pwgc_to_order_currency')->with('30', $order)->reply('30');
        WP_Mock::userFunction('wc_get_order_item_meta')->with(101, '_pw_gift_card_debited', true)->andReturn('1');
        WP_Mock::userFunction('wc_get_price_decimals')->andReturn(2);
        $order->expects()->get_items('pw_gift_card')->andReturn([$gift]);
        $order->expects()->has_status('failed')->andReturn(false);
        $order->expects()->get_total()->andReturn('75');
        $order->expects()->get_items()->withNoArgs()->andReturn([]);
        $order->expects()->get_fees()->andReturn([]);
        $order->expects()->get_shipping_total()->andReturn('100');
        $order->expects()->get_cart_tax()->andReturn('0');
        $order->expects()->get_shipping_tax()->andReturn('0');
        $order->shouldNotReceive('get_checkout_payment_url');
        WP_Mock::userFunction('wc_get_cart_url')->never();
        $this->gateway->storeTranslations = [];
        WP_Mock::userFunction('wc_get_order')->with(1)->andReturn($order);
        $printedNotice = null;
        WP_Mock::userFunction('wc_print_notice')->andReturnUsing(static function (string $message, string $type) use (&$printedNotice) {
            $printedNotice = [$message, $type];
        });

        Mockery::mock('overload:' . BasicTransaction::class)->shouldNotReceive('createPreference');
        $this->gateway->shouldReceive('processReturnFail')
            ->with(Mockery::type(InvalidCheckoutDataException::class), 'buyer_checkout_pro_preference_unavailable', BasicGateway::LOG_SOURCE)
            ->andReturn(['message' => 'We could not prepare your payment.'])
            ->once();
        $this->gateway->mercadopago->hooks->template->shouldNotReceive('getWoocommerceTemplate');
        $this->gateway->mercadopago->orderMetadata->shouldNotReceive('addPreferenceId');

        $this->gateway->renderOrderForm(1);

        $this->assertSame([
            'We could not prepare your payment.',
            'error',
        ], $printedNotice);
    }

    /**
     * @testWith [true]
     *           [false]
     */
    public function testRenderOrderFormPointsToCartWhenGiftCardRedemptionNeedsConfirmation(bool $failed): void
    {
        $order = Mockery::mock('WC_Order');
        $this->orderWithUnconfirmedGiftCard($order, $failed);
        $order->shouldNotReceive('get_checkout_payment_url');
        WP_Mock::userFunction('wc_get_order')->with(1)->andReturn($order);
        WP_Mock::userFunction('wc_get_cart_url')->andReturn('https://shop.example/cart/');
        WP_Mock::userFunction('esc_url')->with('https://shop.example/cart/')->andReturnArg(0);
        WP_Mock::userFunction('esc_html')->with('View cart')->andReturn('View cart');
        $this->gateway->storeTranslations = ['recovery_cart' => 'View cart'];
        $printedNotice = null;
        WP_Mock::userFunction('wc_print_notice')->andReturnUsing(static function (string $message, string $type) use (&$printedNotice) {
            $printedNotice = [$message, $type];
        });

        Mockery::mock('overload:' . BasicTransaction::class)->shouldNotReceive('createPreference');
        $this->gateway->allows('processReturnFail')
            ->with(Mockery::type(InvalidCheckoutDataException::class), 'buyer_gift_card_redemption_unavailable', BasicGateway::LOG_SOURCE)
            ->andReturn(['message' => 'The gift card redemption could not be confirmed.']);
        $this->gateway->mercadopago->hooks->template->shouldNotReceive('getWoocommerceTemplate');
        $this->gateway->mercadopago->orderMetadata->shouldNotReceive('addPreferenceId');

        $this->gateway->renderOrderForm(1);

        $this->assertSame([
            'The gift card redemption could not be confirmed. <a href="https://shop.example/cart/">View cart</a>',
            'error',
        ], $printedNotice);
    }

    public function testRenderOrderForm()
    {
        $preferenceId = 123;
        $publicKey = 'expected_public_key';
        $payWithMpTitle = 'expected_pay_with_mp_title';
        $cancelUrlText = 'expected_cancel_url_text';
        $cancelOrderUrl = 'http://localhost';
        $gateway = Mockery::mock(BasicGateway::class)->makePartial()->shouldAllowMockingProtectedMethods();

        $order = Mockery::mock('WC_Order');
        $this->orderWithoutGiftCard($order);
        $order->shouldReceive('get_cancel_order_url')
            ->once()
            ->andReturn($cancelOrderUrl);
        WP_Mock::userFunction('wc_get_order')
            ->once()
            ->with(1)
            ->andReturn($order);

        $mercadopagoMock = MercadoPagoMock::getWoocommerceMercadoPagoMock();
        $mercadopagoMock->sellerConfig
            ->shouldReceive('getCredentialsPublicKey')
            ->once()
            ->andReturn($publicKey);
        $mercadopagoMock->orderMetadata
            ->shouldReceive('addPreferenceId')
            ->once()
            ->with($order, (string) $preferenceId)
            ->andReturn(true);
        $mercadopagoMock->hooks->template->shouldReceive('getWoocommerceTemplate')
            ->once()
            ->with('public/receipt/preference-modal.php', [
                'public_key'          => $publicKey,
                'preference_id'       => $preferenceId,
                'pay_with_mp_title'   => $payWithMpTitle,
                'cancel_url'          => $cancelOrderUrl,
                'cancel_url_text'     => $cancelUrlText,
            ])
            ->andReturn('template');
        $gateway->mercadopago = $mercadopagoMock;
        $gateway->storeTranslations = array();
        $gateway->storeTranslations['pay_with_mp_title'] = $payWithMpTitle;
        $gateway->storeTranslations['cancel_url_text'] = $cancelUrlText;

        $basicTransactionMock = Mockery::mock('overload:' . BasicTransaction::class);
        $basicTransactionMock->shouldReceive('createPreference')
            ->andReturn([
                'id' => $preferenceId,
            ]);

        $result = $gateway->renderOrderForm(1);
        $this->assertNull($result);
    }

    public function testGetCheckoutName(): void
    {
        $gateway = Mockery::mock(BasicGateway::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $this->assertSame($gateway->getCheckoutName(), 'checkout-basic');
    }

    /**
     * Test processReturnFail execution to increase coverage
     * This test ensures processReturnFail is actually executed (not mocked) to cover all lines
     */
    public function testProcessReturnFailExecution(): void
    {
        // Set paymentMethodName to match BasicGateway constructor
        $this->setNotAccessibleProperty($this->gateway, 'paymentMethodName', BasicGateway::ID);

        $errorMessage = 'buyer_default';
        $translatedMessage = 'Translated error message';

        // Create a fresh logs->file mock without byDefault() to avoid conflicts
        $logsFileMock = Mockery::mock(\MercadoPago\Woocommerce\Libraries\Logs\Transports\File::class);
        $logsFileMock
            ->shouldReceive('error')
            ->once()
            ->with(Mockery::type('string'), BasicGateway::LOG_SOURCE, Mockery::type('array'))
            ->andReturnNull();
        $this->gateway->mercadopago->logs->file = $logsFileMock;

        // Mock errorMessages helper
        $this->gateway->mercadopago->helpers->errorMessages
            ->shouldReceive('findErrorMessage')
            ->once()
            ->with($errorMessage)
            ->andReturn($translatedMessage);

        // Mock datadog->sendEvent
        $this->gateway->datadog
            ->shouldReceive('sendEvent')
            ->once()
            ->with('woo_checkout_error', $translatedMessage, Mockery::type('string'), BasicGateway::ID, ['cust_id' => 'test-cust-id', 'device' => 'unknown']);

        // Mock notices
        $this->gateway->mercadopago->helpers->notices
            ->shouldReceive('storeNotice')
            ->once()
            ->with($translatedMessage, 'error');

        $exception = new \Exception('Test exception');

        $result = $this->gateway->processReturnFail(
            $exception,
            $errorMessage,
            BasicGateway::LOG_SOURCE,
            [],
            true
        );

        $this->assertEquals('fail', $result['result']);
        $this->assertEquals('', $result['redirect']);
        $this->assertEquals($translatedMessage, $result['message']);
    }

    public function testConstructorReturnsEarlyWhenNotBooted(): void
    {
        global $mercadopago;
        $mercadopago = Mockery::mock(\MercadoPago\Woocommerce\WoocommerceMercadoPago::class);
        $mercadopago->shouldReceive('booted')->andReturn(false);

        $gateway = new BasicGateway();

        $this->assertFalse(isset($gateway->adminTranslations));
    }

    /**
     * Guards the PSW-4036 regression at the assignment point: the real source
     * string "0.5" returned by getActionableValue() must land as float 0.5 on the
     * typed property (it used to be truncated to int(0) when discount/commission
     * were typed int). Exercises the real getActionableValue reading the mocked
     * option, instead of a float literal.
     */
    public function testDiscountAndCommissionCoerceDecimalStringFromActionableValue(): void
    {
        $options = $this->gateway->mercadopago->hooks->options;
        $options->shouldReceive('getGatewayOption')
            ->with($this->gateway, 'gateway_discount_checkbox')->andReturn('yes');
        $options->shouldReceive('getGatewayOption')
            ->with($this->gateway, 'gateway_discount', 0)->andReturn('0.5');
        $options->shouldReceive('getGatewayOption')
            ->with($this->gateway, 'commission_checkbox')->andReturn('yes');
        $options->shouldReceive('getGatewayOption')
            ->with($this->gateway, 'commission', 0)->andReturn('1.5');

        $this->assertSame('0.5', $this->gateway->getActionableValue('gateway_discount', 0));
        $this->assertSame('1.5', $this->gateway->getActionableValue('commission', 0));

        $this->gateway->discount   = $this->gateway->getActionableValue('gateway_discount', 0);
        $this->gateway->commission = $this->gateway->getActionableValue('commission', 0);

        $this->assertSame(0.5, $this->gateway->discount);
        $this->assertSame(1.5, $this->gateway->commission);
    }

    /* ───────────────────── Fast Payments in the Checkout Pro row ───────────────────── */

    private const FAST_PAYMENTS_HANDLE = 'wc_mercadopago_checkout_pro_fast_payments';

    private const FAST_PAYMENTS_ASSET = 'checkouts/basic/mp-checkout-pro-fast-payments';

    /**
     * @return \Mockery\MockInterface|CustomGateway
     */
    private function customGatewayMock(
        bool $available = true,
        bool $superTokenAvailable = true,
        float $discount = 0.0,
        float $commission = 0.0
    ) {
        $customGateway = Mockery::mock(CustomGateway::class);
        $customGateway->shouldReceive('is_available')->andReturn($available);
        $customGateway->shouldReceive('isSuperTokenAvailable')->andReturn($superTokenAvailable);
        $customGateway->discount = $discount;
        $customGateway->commission = $commission;

        return $customGateway;
    }

    /**
     * @param \Mockery\MockInterface|CustomGateway|null $customGateway
     */
    private function mockFastPaymentsContext($customGateway, bool $isOrderPay = false): void
    {
        WP_Mock::userFunction('is_checkout_pay_page')->andReturn($isOrderPay);

        $this->gateway->shouldAllowMockingProtectedMethods()
            ->shouldReceive('getCustomGateway')
            ->andReturn($customGateway);

        $this->gateway->discount = 0.0;
        $this->gateway->commission = 0.0;
    }

    /**
     * There is no plugin flag: the A/B bundle decides in the browser. A store whose wp-config still
     * defines the removed constant (any value) follows the card gateway like every other store.
     *
     * @testWith [false]
     *           [true]
     */
    public function testIsFastPaymentsEnabledIgnoresTheRemovedFlagConstant(bool $flag): void
    {
        define('MP_FAST_PAYMENTS_CHECKOUT_PRO', $flag);
        $this->mockFastPaymentsContext($this->customGatewayMock());

        $this->assertTrue($this->gateway->isFastPaymentsEnabled());
    }

    /**
     * Order Pay is supported: the decision follows the Custom gateway (its Super Token availability
     * already reflects the order being paid), not the page.
     */
    public function testIsFastPaymentsEnabledReturnsTrueOnOrderPay(): void
    {
        $this->mockFastPaymentsContext($this->customGatewayMock(), true);

        $this->assertTrue($this->gateway->isFastPaymentsEnabled());
    }

    public function testIsFastPaymentsEnabledReturnsFalseWhenCustomGatewayIsMissing(): void
    {
        $this->mockFastPaymentsContext(null);

        $this->assertFalse($this->gateway->isFastPaymentsEnabled());
    }

    /**
     * The card row is off: the Custom gateway still processes the saved methods, unless it
     * has no credentials or would convert the amount differently from this row.
     *
     * @return array<string, array{bool, bool, bool, bool, bool, bool}>
     */
    public static function fastPaymentsWithoutCardProvider(): array
    {
        // missing credentials, Super Token available, same currency, row converts, card converts, expected
        return [
            'store in the account currency'            => [false, true, true, false, false, true],
            'same currency ignores the settings'       => [false, true, true, true, false, true],
            'both gateways convert'                    => [false, true, false, true, true, true],
            'neither gateway converts'                 => [false, true, false, false, false, true],
            'only this row converts'                   => [false, true, false, true, false, false],
            'only the card converts'                   => [false, true, false, false, true, false],
            'missing credentials'                      => [true, true, true, false, false, false],
            'subscription context'                     => [false, false, true, false, false, false],
        ];
    }

    /**
     * @dataProvider fastPaymentsWithoutCardProvider
     */
    public function testIsFastPaymentsEnabledWithoutTheCardRow(
        bool $missingCredentials,
        bool $superTokenAvailable,
        bool $sameCurrency,
        bool $rowConverts,
        bool $cardConverts,
        bool $expected
    ): void {
        $customGateway = $this->customGatewayWithoutCard($superTokenAvailable, $missingCredentials);
        $currency = $this->gateway->mercadopago->helpers->currency;
        $currency->shouldReceive('validateConversion')->andReturn($sameCurrency);
        $currency->shouldReceive('isConversionEnabled')->with($this->gateway)->andReturn($rowConverts);
        $currency->shouldReceive('isConversionEnabled')->with($customGateway)->andReturn($cardConverts);
        $this->mockFastPaymentsContext($customGateway);

        $this->assertSame($expected, $this->gateway->isFastPaymentsEnabled());
    }

    /**
     * @return \Mockery\MockInterface|CustomGateway
     */
    private function customGatewayWithoutCard(bool $superTokenAvailable = true, bool $missingCredentials = false)
    {
        $customGateway = $this->customGatewayMock(false, $superTokenAvailable);
        $customGateway->shouldReceive('isMissingCredentials')->andReturn($missingCredentials);

        return $customGateway;
    }

    /**
     * The Blocks checkout registers this gateway's scripts even when the seller keeps it off: then the
     * card scripts and the shared Smart Pix session must not load (last row).
     *
     * @testWith [false, true, true, true, true]
     *           [false, true, false, true, false]
     *           [false, false, true, true, false]
     *           [true, true, true, true, false]
     *           [false, true, true, false, false]
     */
    public function testCardScriptsLoadForThisRowOnlyWhenTheCardRowDidNotRegisterThem(
        bool $cardAvailable,
        bool $paymentForm,
        bool $superTokenAvailable,
        bool $rowAvailable,
        bool $expected
    ): void {
        $this->gateway->shouldReceive('is_available')->andReturn($rowAvailable);
        $customGateway = $cardAvailable
            ? $this->customGatewayMock(true, $superTokenAvailable) : $this->customGatewayWithoutCard($superTokenAvailable);
        $registrations = 0;
        $customGateway->shouldReceive('registerCheckoutScripts')->andReturnUsing(static function () use (&$registrations): void {
            $registrations++;
        });
        $this->gateway->mercadopago->helpers->currency->shouldReceive('validateConversion')->andReturn(true);
        $this->mockFastPaymentsContext($customGateway);
        $scripts = $this->gateway->mercadopago->hooks->scripts;
        $scripts->shouldReceive('isPaymentFormPage')->andReturn($paymentForm);
        $scripts->shouldReceive('useSuperTokenWithoutCard')->times($expected ? 1 : 0);

        $this->gateway->registerFastPaymentsScriptsWithoutCard();

        $this->assertSame($expected ? 1 : 0, $registrations);
    }

    public function testCardScriptsAreNotLoadedWhenTheCustomGatewayIsNotRegistered(): void
    {
        $this->mockFastPaymentsContext(null);
        $this->gateway->mercadopago->hooks->scripts->shouldNotReceive('useSuperTokenWithoutCard');

        $this->gateway->registerFastPaymentsScriptsWithoutCard();
        $this->addToAssertionCount(1);
    }

    public function testFastPaymentsSubmissionGatewayIsTheCustomGatewayWithoutTheCardRow(): void
    {
        $customGateway = $this->customGatewayWithoutCard();
        $this->gateway->mercadopago->helpers->currency->shouldReceive('validateConversion')->andReturn(true);
        $this->mockFastPaymentsContext($customGateway);
        $_POST['mercadopago_custom'] = ['checkout_type' => 'super_token', 'fast_payments_origin' => 'cho_pro'];

        $this->assertSame($customGateway, $this->invokeFastPaymentsSubmissionGateway());
    }

    public function testIsFastPaymentsEnabledReturnsFalseWhenSuperTokenIsUnavailable(): void
    {
        $this->mockFastPaymentsContext($this->customGatewayMock(true, false));

        $this->assertFalse($this->gateway->isFastPaymentsEnabled());
    }

    /**
     * The saved-method payment is posted with this gateway chosen, so the order and the authorized
     * amount carry this row's discount/commission: different configurations keep the feature on.
     *
     * @testWith [0.0, 0.0, 0.0, 0.0]
     *           [10.0, 0.0, 0.0, 10.0]
     *           [0.0, 5.0, 0.0, 0.0]
     *           [5.0, 0.0, 2.5, 0.0]
     *           [10.0, 10.0, 2.5, 2.5]
     */
    public function testIsFastPaymentsEnabledReturnsTrueWhateverTheDiscountAndCommission(
        float $basicDiscount,
        float $customDiscount,
        float $basicCommission,
        float $customCommission
    ): void {
        $this->mockFastPaymentsContext($this->customGatewayMock(true, true, $customDiscount, $customCommission));
        $this->gateway->discount = $basicDiscount;
        $this->gateway->commission = $basicCommission;

        $this->assertTrue($this->gateway->isFastPaymentsEnabled());
    }

    public function testGetCustomGatewayReturnsCustomGatewayFromWoocommerce(): void
    {
        $customGateway = Mockery::mock(CustomGateway::class);
        $this->mockWoocommercePaymentGateways([CustomGateway::ID => $customGateway]);

        $this->assertSame($customGateway, $this->invokeGetCustomGateway());
    }

    /**
     * @testWith [false]
     *           [true]
     */
    public function testGetCustomGatewayReturnsNullWhenCustomGatewayIsNotRegistered(bool $registeredWithOtherClass): void
    {
        $this->mockWoocommercePaymentGateways(
            $registeredWithOtherClass ? [CustomGateway::ID => Mockery::mock(BasicGateway::class)] : []
        );

        $this->assertNull($this->invokeGetCustomGateway());
    }

    public function testGetCustomGatewayReturnsNullWithoutWoocommercePaymentGateways(): void
    {
        $woocommerce = Mockery::mock();
        $woocommerce->shouldReceive('payment_gateways')->andReturn(null);
        WP_Mock::userFunction('WC')->andReturn($woocommerce);

        $this->assertNull($this->invokeGetCustomGateway());
    }

    private function mockWoocommercePaymentGateways(array $gateways): void
    {
        $paymentGateways = Mockery::mock();
        $paymentGateways->shouldReceive('payment_gateways')->andReturn($gateways);
        $woocommerce = Mockery::mock();
        $woocommerce->shouldReceive('payment_gateways')->andReturn($paymentGateways);
        WP_Mock::userFunction('WC')->andReturn($woocommerce);
    }

    /**
     * @return mixed
     */
    private function invokeGetCustomGateway()
    {
        $method = new \ReflectionMethod(BasicGateway::class, 'getCustomGateway');
        $method->setAccessible(true);

        return $method->invoke($this->gateway);
    }

    /**
     * Classic checkout only: the decision is merged into the template params, while
     * getPaymentFieldsParams() (shared with BasicBlock) stays untouched.
     *
     * With the card row on the page its payment box hosts the list; without it (off, or removed from
     * the list by another plugin) the row gets its own fields.
     *
     * @testWith [true, true]
     *           [true, false]
     *           [false, false]
     */
    public function testPaymentFieldsPassesFastPaymentsDecisionToTemplate(bool $fastPayments, bool $cardListed): void
    {
        $fields = ['amount' => 100.0, 'currency_ratio' => 1, 'fast_payments_order_pay_amount' => ''];
        $customGateway = Mockery::mock(CustomGateway::class);
        $customGateway->shouldReceive('getSuperTokenFieldParams')->andReturn($fields);
        $this->mockFastPaymentsContext($customGateway);
        $paymentGateways = Mockery::mock();
        $paymentGateways->shouldReceive('get_available_payment_gateways')
            ->andReturn($cardListed ? [CustomGateway::ID => $customGateway] : []);
        $woocommerce = Mockery::mock();
        $woocommerce->shouldReceive('payment_gateways')->andReturn($paymentGateways);
        WP_Mock::userFunction('WC')->andReturn($woocommerce);
        $params = ['method' => 'redirect', 'site_id' => 'MLB'];
        $this->gateway->shouldReceive('getPaymentFieldsParams')->once()->andReturn($params);
        $this->gateway->shouldReceive('isFastPaymentsEnabled')->once()->andReturn($fastPayments);

        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplate')
            ->once()
            ->with('public/checkouts/basic-checkout.php', [
                'method'        => 'redirect',
                'site_id'       => 'MLB',
                'fast_payments' => $fastPayments,
                'fast_payments_host' => $fastPayments && !$cardListed ? $fields : null,
            ]);

        $this->gateway->payment_fields();
        $this->addToAssertionCount(1);
    }

    public function testPaymentFieldsKeepsFastPaymentsOffWithoutTheCardGateway(): void
    {
        $this->gateway->shouldReceive('getPaymentFieldsParams')->once()->andReturn(['method' => 'redirect']);
        $this->mockFastPaymentsContext(null);

        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplate')
            ->once()
            ->with('public/checkouts/basic-checkout.php', ['method' => 'redirect', 'fast_payments' => false, 'fast_payments_host' => null]);

        $this->gateway->payment_fields();
        $this->addToAssertionCount(1);
    }

    /**
     * Mocks the shared AbstractGateway::registerCheckoutScripts() dependencies and returns the
     * registered scripts/styles keyed by handle, so tests can assert on a single handle.
     *
     * @return \ArrayObject ArrayObject{scripts: array<string, array>, styles: array<string, array>}
     */
    private function captureRegisteredCheckoutAssets(): \ArrayObject
    {
        WP_Mock::userFunction('get_stylesheet')->andReturn('test-theme');
        $this->gateway->mercadopago->woocommerce->version = '8.0.0';
        $this->setNotAccessibleProperty($this->gateway, 'countryConfigs', ['site_id' => 'MLB', 'currency' => 'BRL']);
        $this->gateway->storeTranslations = [
            'fast_payments_other_title'       => 'Other payment methods',
            'fast_payments_other_description' => 'You will continue your purchase on Mercado Pago.',
        ];
        $this->gateway->mercadopago->storeTranslations->customCheckout['default_error_message'] = 'Shared translated payment error';

        $url = $this->gateway->mercadopago->helpers->url;
        $url->shouldReceive('getCssAsset')->andReturnUsing(fn($file) => "https://store.test/assets/css/$file.min.css");
        $url->shouldReceive('getJsAsset')->andReturnUsing(fn($file) => "https://store.test/assets/js/$file.min.js");
        $url->shouldReceive('getImageAsset')->andReturnUsing(fn($file) => "https://store.test/assets/images/$file");
        $url->shouldReceive('getMercadoPagoSdkUrl')->andReturn('https://sdk.mercadopago.com/js/v2');

        $registered = new \ArrayObject(['scripts' => [], 'styles' => [], 'ab' => []]);
        $scripts = $this->gateway->mercadopago->hooks->scripts;
        $scripts->shouldReceive('registerCheckoutScript')->andReturnUsing(
            function (string $handle, ...$args) use ($registered) {
                $registered['scripts'] = $registered['scripts'] + [$handle => $args];
            }
        );
        $scripts->shouldReceive('registerCheckoutStyle')->andReturnUsing(
            function (string $handle, ...$args) use ($registered) {
                $registered['styles'] = $registered['styles'] + [$handle => $args];
            }
        );
        $scripts->shouldReceive('registerCheckoutProFastPaymentsAbAssets')->andReturnUsing(
            function (string $environment) use ($registered) {
                $registered['ab'] = array_merge($registered['ab'], [$environment]);
            }
        );

        return $registered;
    }

    public function testRegisterCheckoutScriptsRegistersFastPaymentsAssets(): void
    {
        $registered = $this->captureRegisteredCheckoutAssets();
        // Before the default priority, where every registered script is enqueued.
        WP_Mock::expectActionAdded('wp_enqueue_scripts', [$this->gateway, 'registerFastPaymentsScriptsWithoutCard'], 1);

        $this->gateway->registerCheckoutScripts();

        $this->assertSame(
            ['https://store.test/assets/css/' . self::FAST_PAYMENTS_ASSET . '.min.css'],
            $registered['styles'][self::FAST_PAYMENTS_HANDLE]
        );
        $this->assertSame(
            [
                'https://store.test/assets/js/' . self::FAST_PAYMENTS_ASSET . '.min.js',
                [
                    'other_title'           => 'Other payment methods',
                    'other_description'     => 'You will continue your purchase on Mercado Pago.',
                    'mp_icon'               => 'https://store.test/assets/images/icons/icon-other-payment-methods.svg',
                    'default_error_message' => 'Shared translated payment error',
                    'host_guard'            => '1',
                ],
                ['jquery'],
            ],
            $registered['scripts'][self::FAST_PAYMENTS_HANDLE]
        );
        // The A/B bundle comes from the Super Token CDN environment (production without MP_SMART_PIX_ENV).
        $this->assertSame([Scripts::SMART_PIX_ENV_PRODUCTION], $registered['ab']);
        // The regular Checkout Pro SDK registration is kept.
        $this->assertArrayHasKey('wc_mercadopago_sdk', $registered['scripts']);
    }

    /**
     * The registered handle points to .min assets resolved by Url::getCssAsset()/getJsAsset();
     * both the sources and the minified builds must ship with the plugin.
     */
    public function testFastPaymentsAssetsExistInPlugin(): void
    {
        $root = dirname(__DIR__, 2) . '/assets';

        $this->assertFileExists($root . '/css/' . self::FAST_PAYMENTS_ASSET . '.min.css');
        $this->assertFileExists($root . '/js/' . self::FAST_PAYMENTS_ASSET . '.min.js');
        $this->assertFileExists($root . '/images/logos/new-mp-logo.png');
    }

    /**
     * @return mixed
     */
    private function invokeFastPaymentsSubmissionGateway()
    {
        $method = new \ReflectionMethod(BasicGateway::class, 'getFastPaymentsSubmissionGateway');
        $method->setAccessible(true);

        return $method->invoke($this->gateway);
    }

    /**
     * Blocks flattens the payment data keys (`mercadopago_custom[checkout_type]` →
     * `mercadopago_customcheckout_type`).
     */
    public function testFastPaymentsSubmissionGatewayIsTheCustomGatewayForBlocksSavedMethod(): void
    {
        $customGateway = $this->customGatewayMock();
        $this->mockFastPaymentsContext($customGateway);
        $_POST = [
            'mercadopago_customcheckout_type'        => 'super_token',
            'mercadopago_customfast_payments_origin' => BasicGateway::FAST_PAYMENTS_ORIGIN,
            'mercadopago_customtoken'                => 'pseudotoken',
        ];

        $this->assertSame($customGateway, $this->invokeFastPaymentsSubmissionGateway());
    }

    /**
     * Classic and Order Pay post with this gateway active too, so the order keeps this row's
     * discount/commission; the hosted Custom fields arrive as `mercadopago_custom[...]`.
     */
    public function testFastPaymentsSubmissionGatewayIsTheCustomGatewayForClassicSavedMethod(): void
    {
        $customGateway = $this->customGatewayMock();
        $this->mockFastPaymentsContext($customGateway);
        $_POST = ['mercadopago_custom' => [
            'checkout_type'        => 'super_token',
            'fast_payments_origin' => BasicGateway::FAST_PAYMENTS_ORIGIN,
            'token'                => 'pseudotoken',
        ]];

        $this->assertSame($customGateway, $this->invokeFastPaymentsSubmissionGateway());
    }

    /**
     * The runtime leaves `checkout_type=super_token` whenever it renders the list: without the
     * origin marker the post is "Other payment methods" (or no choice), i.e. the Checkout Pro redirect.
     */
    public function testFastPaymentsSubmissionGatewayIsNullWithoutTheOriginMarker(): void
    {
        $this->mockFastPaymentsContext($this->customGatewayMock());

        $_POST = ['mercadopago_custom' => ['checkout_type' => 'super_token', 'token' => 'pseudotoken']];
        $this->assertNull($this->invokeFastPaymentsSubmissionGateway());

        $_POST = ['mercadopago_customcheckout_type' => 'super_token', 'mercadopago_customtoken' => 'pseudotoken'];
        $this->assertNull($this->invokeFastPaymentsSubmissionGateway());

        $_POST = ['mercadopago_custom' => ['checkout_type' => 'super_token', 'fast_payments_origin' => 'card']];
        $this->assertNull($this->invokeFastPaymentsSubmissionGateway());
    }

    /**
     * @testWith ["custom"]
     *           [""]
     */
    public function testFastPaymentsSubmissionGatewayIsNullForOtherCheckoutTypes(string $checkoutType): void
    {
        $this->mockFastPaymentsContext($this->customGatewayMock());
        $_POST = [
            'mercadopago_customcheckout_type'        => $checkoutType,
            'mercadopago_customfast_payments_origin' => BasicGateway::FAST_PAYMENTS_ORIGIN,
        ];

        $this->assertNull($this->invokeFastPaymentsSubmissionGateway());
    }

    public function testFastPaymentsSubmissionGatewayIsNullWhenFastPaymentsIsDisabled(): void
    {
        $_POST = ['mercadopago_custom' => [
            'checkout_type'        => 'super_token',
            'fast_payments_origin' => BasicGateway::FAST_PAYMENTS_ORIGIN,
        ]];

        $this->assertNull($this->invokeFastPaymentsSubmissionGateway());
    }

    public function testProcessPaymentDelegatesBlocksFastPaymentsToTheCustomGateway(): void
    {
        $customGateway = $this->delegatedCustomGateway();
        $customGateway->shouldReceive('process_payment')->once()->with(1)
            ->andReturn(['result' => 'success', 'redirect' => 'https://store.test/order-received']);

        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('set_payment_method')->once()->with('woo-mercado-pago-custom');
        $order->shouldReceive('set_payment_method_title')->once()->with('Cartão de crédito ou débito');
        $order->shouldReceive('get_meta')->once()->with('_mp_fast_payments_origin', true)->andReturn('');
        $order->shouldReceive('update_meta_data')->once()->with('_mp_fast_payments_origin', 'cho_pro');
        $order->shouldReceive('save')->once();
        WP_Mock::userFunction('wc_get_order')->once()->with(1)->andReturn($order);

        $this->assertSame(
            ['result' => 'success', 'redirect' => 'https://store.test/order-received'],
            $this->gateway->process_payment(1)
        );
        // Support can tell a delegated order from a Checkout Pro one.
        $this->gateway->mercadopago->logs->file->shouldHaveReceived('info')
            ->with('Fast Payments in the Checkout Pro row: order 1 processed by the Custom gateway.', BasicGateway::LOG_SOURCE)
            ->once();
    }

    /**
     * A retried order (e.g. after a failed saved-method payment) keeps the origin written first.
     */
    public function testProcessPaymentKeepsAnExistingFastPaymentsOrigin(): void
    {
        $customGateway = $this->delegatedCustomGateway();
        $customGateway->shouldReceive('process_payment')->once()->with(1)->andReturn(['result' => 'success']);

        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('set_payment_method')->once();
        $order->shouldReceive('set_payment_method_title')->once();
        $order->shouldReceive('get_meta')->once()->with('_mp_fast_payments_origin', true)->andReturn('cho_pro');
        $order->shouldNotReceive('update_meta_data');
        $order->shouldReceive('save')->once();
        WP_Mock::userFunction('wc_get_order')->once()->with(1)->andReturn($order);

        $this->assertSame(['result' => 'success'], $this->gateway->process_payment(1));
    }

    /**
     * @return \Mockery\MockInterface|CustomGateway
     */
    private function delegatedCustomGateway()
    {
        $customGateway = Mockery::mock(CustomGateway::class);
        $customGateway->id = 'woo-mercado-pago-custom';
        $customGateway->title = 'Cartão de crédito ou débito';
        // Its own title would carry its commission text (woocommerce_gateway_title filter).
        $customGateway->shouldNotReceive('get_title');
        $customGateway->shouldReceive('describeFeesWith')->with($this->gateway)->byDefault();

        $this->gateway->shouldAllowMockingProtectedMethods()
            ->shouldReceive('getFastPaymentsSubmissionGateway')
            ->once()
            ->andReturn($customGateway);
        $this->gateway->discount = 0;
        $this->gateway->commission = 0;
        $this->gateway->shouldReceive('getFeeTitle')->andReturn('')->byDefault();

        return $customGateway;
    }

    /**
     * 10% discount on Checkout Pro, 10% commission on the card gateway: the order carries
     * the discount, so its title says so, and the Custom gateway is told to describe the fees with
     * this row's settings before it processes the order (on Order Pay it ends with die()).
     */
    public function testProcessPaymentDescribesTheDelegatedOrderWithThisRowsFees(): void
    {
        $customGateway = $this->delegatedCustomGateway();
        $this->gateway->shouldReceive('getFeeTitle')->once()->andReturn(' (desconto de R$ 15,33)');

        $described = false;
        $customGateway->shouldReceive('describeFeesWith')->once()->with($this->gateway)
            ->andReturnUsing(function () use (&$described) {
                $described = true;
            });
        $customGateway->shouldReceive('process_payment')->once()->with(1)
            ->andReturnUsing(function () use (&$described) {
                $this->assertTrue($described, 'the fee source must be set before the Custom gateway processes the order');
                return ['result' => 'success'];
            });

        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('set_payment_method')->once()->with('woo-mercado-pago-custom');
        $order->shouldReceive('set_payment_method_title')->once()->with('Cartão de crédito ou débito (desconto de R$ 15,33)');
        $order->shouldReceive('get_meta')->andReturn('cho_pro');
        $order->shouldReceive('save')->once();
        WP_Mock::userFunction('wc_get_order')->once()->with(1)->andReturn($order);

        $this->assertSame(['result' => 'success'], $this->gateway->process_payment(1));
    }

    public function testGetFastPaymentsBlockParamsIsDisabledWhenFastPaymentsIsOff(): void
    {
        $this->gateway->shouldReceive('isFastPaymentsEnabled')->once()->andReturn(false);
        $this->gateway->mercadopago->hooks->template->shouldNotReceive('getWoocommerceTemplateHtml');

        $this->assertSame(['enabled' => false], $this->gateway->getFastPaymentsBlockParams());
    }

    /**
     * The saved-method payment is charged by the Custom gateway, so the host carries its amount and
     * currency ratio, not this gateway's (currency conversion is configured per gateway).
     */
    public function testGetFastPaymentsBlockParamsRendersTheHostWithTheCustomGatewayAmount(): void
    {
        $this->gateway->shouldReceive('isFastPaymentsEnabled')->once()->andReturn(true);
        $this->gateway->shouldAllowMockingProtectedMethods()->shouldNotReceive('getAmountAndCurrency');
        $customGateway = Mockery::mock(CustomGateway::class)->shouldAllowMockingProtectedMethods();
        $customGateway->shouldReceive('getAmountAndCurrency')->once()->andReturn(['amount' => 111.98, 'currencyRatio' => 1]);
        $this->gateway->shouldReceive('getCustomGateway')->andReturn($customGateway);
        $this->gateway->storeTranslations = [
            'fast_payments_other_title'       => 'Other payment methods',
            'fast_payments_other_description' => 'You will continue your purchase on Mercado Pago.',
            'fast_payments_loading_text'      => 'Loading your payment methods',
        ];
        $this->gateway->mercadopago->storeTranslations->customCheckout['default_error_message'] = 'Shared translated payment error';
        $this->gateway->mercadopago->helpers->url
            ->shouldReceive('getImageAsset')->with('icons/icon-other-payment-methods.svg')
            ->andReturn('https://store.test/assets/images/icons/icon-other-payment-methods.svg');
        $this->gateway->mercadopago->hooks->template
            ->shouldReceive('getWoocommerceTemplateHtml')
            ->once()
            ->with('public/checkouts/fast-payments-host.php', ['amount' => 111.98, 'currency_ratio' => 1])
            ->andReturn('<div id="mercadopago-utilities"></div>');

        $this->assertSame([
            'other_title'           => 'Other payment methods',
            'other_description'     => 'You will continue your purchase on Mercado Pago.',
            'mp_icon'               => 'https://store.test/assets/images/icons/icon-other-payment-methods.svg',
            'default_error_message' => 'Shared translated payment error',
            'host_guard'            => '1',
            'enabled'               => true,
            'host'                  => '<div id="mercadopago-utilities"></div>',
            'currency_ratio'        => 1,
            'loading_text'          => 'Loading your payment methods',
        ], $this->gateway->getFastPaymentsBlockParams());
    }

    public function testFastPaymentsHostTemplateShipsTheCustomHiddenFields(): void
    {
        $template = file_get_contents(dirname(__DIR__, 2) . '/templates/public/checkouts/fast-payments-host.php');

        foreach (
            [
                'amount', 'currency_ratio', 'payment_method_id', 'checkout_type', 'token', 'installments',
                'session_id', 'payment_type_id', 'super_token_validation', 'authorized_pseudotoken',
            ] as $field
        ) {
            $this->assertStringContainsString('name="mercadopago_custom[' . $field . ']"', $template);
        }
    }
}
