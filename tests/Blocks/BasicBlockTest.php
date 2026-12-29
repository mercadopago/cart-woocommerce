<?php

namespace MercadoPago\Woocommerce\Tests\Blocks;

use MercadoPago\Woocommerce\Blocks\BasicBlock;
use MercadoPago\Woocommerce\Gateways\BasicGateway;
use MercadoPago\Woocommerce\Helpers\Template;
use MercadoPago\Woocommerce\Tests\Traits\SetNotAccessibleProperty;
use WP_Mock;

if (!defined('ABSPATH')) {
    exit;
}

class BasicBlockTest extends BlockTestCase
{
    use SetNotAccessibleProperty;

    protected string $blockClass = BasicBlock::class;
    protected string $gatewayClass = BasicGateway::class;
    protected string $siteId = 'MLB';

    public function testConstructedBlockSelectsBasicGatewayAndRendersItsConfiguredData(): void
    {
        $params = $this->assertIdentityAndDataEnvelope('woo-mercado-pago-basic');
        $this->assertSame('https://fixture.test/method.svg', $params['icon']);
        $this->assertStringContainsString('id="mp-checkout-pro-root"', $params['content']);
        $this->assertStringContainsString('mp-checkout-pro-redirect-title', $params['content']);
        $this->assertStringContainsString('payment-methods/pix.svg', $params['content']);
        $this->assertStringNotContainsString('<test-mode', $params['content']);
        $this->assertTemplateUsed('/public/checkouts/basic-checkout-container.php');
    }

    /**
     * Without the card gateway (Super Token runtime) the block stays as today.
     */
    public function testFastPaymentsIsDisabledInTheBlockParamsWithoutTheCardGateway(): void
    {
        $this->assertSame(['enabled' => false], $this->block->getScriptParams()['fast_payments']);
    }

    /**
     * Classic and Order Pay: the row renders its own Super Token list only when the card row is not on
     * the page, hidden and outside WooCommerce's `payment_box` (shown by checkout.js in a store with a
     * single payment method).
     *
     * @testWith [true]
     *           [false]
     */
    public function testRowRendersItsOwnHiddenListOnlyWithoutTheCardRow(bool $withoutCard): void
    {
        $html = Template::html('public/checkouts/basic-checkout-container', array_merge($this->gateway->getPaymentFieldsParams(), [
            'fast_payments'      => true,
            'fast_payments_host' => $withoutCard
                ? ['amount' => 100.5, 'currency_ratio' => 0.5, 'fast_payments_order_pay_amount' => '50.25'] : null,
        ]));

        $this->assertStringContainsString('mp-fp-cho-pro-loader', $html);
        $expected = $withoutCard ? 1 : 0;
        $this->assertSame($expected, substr_count($html, '<div data-fp-cho-pro-host style="display:none;">'));
        $this->assertSame($expected, substr_count($html, '<div id="mp-checkout-super-token-root" style="display:none;">'));
        $this->assertSame($expected, substr_count($html, 'id="mp-amount"'));
        $this->assertSame($expected, substr_count($html, 'data-mp-fast-payments-order-pay-amount="50.25"'));
        $this->assertStringNotContainsString('payment_box', $html);
    }

    public function testBasicScriptUsesItsOwnAssetAndWooCommerceDependencies(): void
    {
        WP_Mock::expectActionAdded('wp_enqueue_scripts', [$this->gateway, 'registerFastPaymentsScriptsWithoutCard'], 1);
        // The validation store (wc-blocks-data-store, wp-data) backs the Fast Payments finalization.
        $this->assertScriptContract('wc_mercadopago_basic_blocks', 'basic.block.js', 'basic.block.asset.php', [
            'wc-blocks-checkout', 'wc-blocks-data-store', 'wc-blocks-registry', 'wc-settings', 'wp-data',
            'wp-element', 'wp-html-entities',
        ]);
    }

    public function testGatewayWithCredentialsIsActive(): void
    {
        $this->assertTrue($this->block->is_active());
    }

    public function testMissingGatewayDoesNotRegisterScript(): void
    {
        $this->assertGatewayAbsenceDisablesBlock();
    }

    /** @dataProvider credentialProvider */
    public function testMissingCredentialDisablesBasic(string $option, bool $testMode): void
    {
        $this->assertMissingCredentialDisablesBlock($option, $testMode);
    }

    public function testInitializeUsesEmptyDefaultsWhenSettingsAreAbsent(): void
    {
        unset($this->options['woocommerce_woo-mercado-pago-basic_settings']);
        $this->block->initialize();
        $data = $this->block->get_payment_method_data();
        $this->assertSame('', $data['title']);
        $this->assertSame('', $data['description']);
    }

    public function testModalConfigurationDoesNotRenderRedirectCopy(): void
    {
        $this->gateway->settings['method'] = 'modal';
        $params = $this->block->getScriptParams();
        $this->assertStringContainsString('id="mp-checkout-pro-root"', $params['content']);
        $this->assertStringNotContainsString('mp-checkout-pro-redirect-title', $params['content']);
    }

    /** @dataProvider creditsBenefitProvider */
    public function testEnglishBenefitIsPreservedAcrossSites(string $site, string $expected): void
    {
        $this->setSite($site);
        $this->setNotAccessibleProperty($this->gateway, 'countryConfigs', $this->plugin->helpers->country->getCountryConfigs());
        $params = $this->gateway->getPaymentFieldsParams();
        $this->assertSame($expected, $params['i18n']['second_benefit_description']);
        $this->assertStringContainsString($expected, $this->block->getScriptParams()['content']);
    }

    public function creditsBenefitProvider(): array
    {
        $generic = '<b>Buy safely</b> with your preferred payment method.';
        return [
            'MLB in English' => ['MLB', $generic],
            'MLA' => ['MLA', $generic],
            'MLM' => ['MLM', $generic],
            'MLC' => ['MLC', $generic],
        ];
    }
}
