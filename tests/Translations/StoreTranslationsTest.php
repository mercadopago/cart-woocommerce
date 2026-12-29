<?php

namespace MercadoPago\Woocommerce\Tests\Translations;

use MercadoPago\Woocommerce\Helpers\Links;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class StoreTranslationsTest extends TestCase
{
    private const SUPER_TOKEN_CONTEXT = 'super token';

    private const CARD_CHECKOUT_CONTEXT = 'card checkout';

    public function setUp(): void
    {
        WP_Mock::setUp();
        WP_Mock::userFunction('__')->andReturnArg(0);
        WP_Mock::userFunction('_x')->andReturnUsing(function ($text, $context) {
            return strpos($context, 'credits ') === 0 ? $text : "$context|$text";
        });
        WP_Mock::userFunction('get_locale')->andReturn('es_CO');
        WP_Mock::onFilter('plugin_locale')->with('es_CO', 'woocommerce-mercadopago')->reply('es_CO');
    }

    public function tearDown(): void
    {
        WP_Mock::tearDown();
        Mockery::close();
    }

    public function testGivenStoreTranslationsWhenBuiltThenEverySuperTokenCopyUsesTheSuperTokenContext(): void
    {
        $translations = $this->buildStoreTranslations();

        $this->assertNotEmpty($translations->superTokenCheckout);
        foreach ($translations->superTokenCheckout as $key => $value) {
            $this->assertStringStartsWith(self::SUPER_TOKEN_CONTEXT, $value, "'$key' must be translated with a Super Token context");
        }
    }

    public function testGivenStoreTranslationsWhenBuiltThenSuperTokenV21CopyIsAvailable(): void
    {
        $translations = $this->buildStoreTranslations();

        foreach (['saved_cards_title', 'saved_card_title', 'mp_methods_title', 'account_money_balance_text', 'saved_payment_method_title'] as $key) {
            $this->assertArrayHasKey($key, $translations->superTokenCheckout);
        }
    }

    public function testGivenStoreTranslationsWhenBuiltThenCardCheckoutCopyUsesTheCardCheckoutContext(): void
    {
        $translations = $this->buildStoreTranslations();

        $this->assertSame(
            '<strong>' . self::CARD_CHECKOUT_CONTEXT . '|Choose the number of installments to complete the payment</strong>',
            $translations->checkoutErrorMessages['installments_required']
        );
        $cardCheckoutCopy = array_merge(
            [
                $translations->customCheckout['card_installments_label'],
                $translations->customCheckout['interest_free_option_text'],
                $translations->customCheckout['mercadopago_privacy_policy'],
                $translations->commonMessages['cho_form_error'],
                $translations->buyerRefusedMessages['buyer_cc_rejected_invalid_installments'],
            ],
            array_values(array_diff_key($translations->checkoutErrorMessages, ['installments_required' => true])),
            array_values($translations->checkoutErrorMessagesV2)
        );

        foreach ($cardCheckoutCopy as $value) {
            $this->assertStringStartsWith(self::CARD_CHECKOUT_CONTEXT, $value);
        }
        $this->assertStringStartsNotWith(self::CARD_CHECKOUT_CONTEXT, $translations->buyerRefusedMessages['buyer_yape_default']);
    }

    public function testGivenSpanishStoreLocaleWhenBuiltThenSdkLocaleFollowsTheStoreRegion(): void
    {
        $translations = $this->buildStoreTranslations();

        $this->assertSame('es-CO', $translations->customCheckout['locale']);
    }

    public function testSmartPixUsesTheOpenFinanceNameAndDedicatedThankYouMessages(): void
    {
        $translations = $this->buildStoreTranslations();
        $this->assertSame('Pix via Open Finance', $translations->orderStatus['smart_transfer']);
        $this->assertSame('Your payment was approved', $translations->pixCheckout['smart_pix_status_approved_title']);
        $this->assertSame('Your payment was cancelled', $translations->pixCheckout['smart_pix_status_cancelled_title']);
        $this->assertSame('The order was cancelled. Check your orders on the website or contact the store.', $translations->pixCheckout['smart_pix_status_cancelled_description']);
        $this->assertSame('Insufficient balance', $translations->pixCheckout['smart_pix_status_insufficient_title']);
        $this->assertSame('Pix limit reached', $translations->pixCheckout['smart_pix_status_limit_title']);
        $this->assertSame('Make a new purchase', $translations->pixCheckout['smart_pix_status_new_purchase']);
        $this->assertSame('Your payment is still being processed', $translations->pixCheckout['smart_pix_status_waiting_description']);
        $this->assertSame("Confirmation may take up to 15 minutes. Check the status in the store's orders.", $translations->pixCheckout['smart_pix_status_long_wait_description']);
    }

    public function testGivenAnExistingPixWhenResolvingTheCheckoutMessageThenItExplainsThePendingPayment(): void
    {
        $this->assertSame(
            'There is already a pending payment for this order. To change the payment method, contact the store.',
            $this->buildStoreTranslations()->commonMessages['smart_pix_existing_pix']
        );
    }

    public function testEnglishCheckoutProBenefitDoesNotRepeatTheCreditsName(): void
    {
        $translations = $this->buildStoreTranslations();

        $this->assertSame(
            '<b>Buy safely</b> with your preferred payment method.',
            $translations->basicCheckout['second_benefit_credits_description']
        );
    }

    public function testFastPaymentsOtherOptionExplainsTheCheckoutProContinuation(): void
    {
        $this->assertSame(
            "checkout pro fast payments|We'll take you to Mercado Pago to pay.",
            $this->buildStoreTranslations()->basicCheckout['fast_payments_other_description']
        );
    }

    public function testEnglishSecondCreditsBannerChangesWithoutChangingOtherOptions(): void
    {
        $copy = $this->buildStoreTranslations()->creditsCheckout;

        $this->assertSame('<b>Buy now, pay later</b> with Mercado Pago', $copy['tooltip_component_option2']);
        $this->assertSame('<b>Up to 12 installments</b> through {credits_name}.', $copy['tooltip_component_option1']);
        $this->assertSame('With {credits_name}, <b>get it now and pay month by month</b>.', $copy['tooltip_component_option3']);
        $this->assertSame('<b>Pay in up to 12 installments</b> without credit card.', $copy['tooltip_component_option4']);
    }

    private function buildStoreTranslations(): StoreTranslations
    {
        $links = Mockery::mock(Links::class);
        $links->shouldReceive('getLinks')->andReturn([]);

        return new StoreTranslations($links);
    }
}
