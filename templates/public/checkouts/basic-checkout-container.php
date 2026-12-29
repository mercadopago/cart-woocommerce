<?php

use MercadoPago\Woocommerce\Helpers\Template;

/**
 * @var bool $test_mode
 * @var array $i18n
 * @var string $site_id
 * @var array $payment_methods
 * @var ?float $amount
 * @var \MercadoPago\Woocommerce\Helpers\Url $url
 * @var bool $fast_payments
 * @var ?array $fast_payments_host Super Token fields when the card row is not on the page
 *
 * @see \MercadoPago\Woocommerce\Gateways\BasicGateway
 */

if (!defined('ABSPATH')) {
    exit;
}

if ($amount === null) {
    Template::render('public/checkouts/alert-message', ['message' => $i18n['currency_conversion_error']]);
    return;
}

?>

<?php if (!empty($fast_payments)) : ?>
    <?php // Same loader as the card row while the Fast Payments decision is made (see mp-checkout-pro-fast-payments.js). ?>
    <?php // Hidden unless a buyer already in the A/B treatment arm decides again (see the stylesheet). ?>
    <div class="mp-fp-cho-pro-loader" role="status" aria-live="polite">
        <svg class="spinner-card-form" viewBox="0 0 50 50" aria-hidden="true">
            <circle class="spinner-path" cx="25" cy="25" r="20" fill="none" stroke-width="3"></circle>
        </svg>
        <span class="mp-fp-cho-pro-loader__text"><?php echo esc_html($i18n['fast_payments_loading_text'] ?? '') ?></span>
    </div>
    <?php if (!empty($fast_payments_host)) : ?>
        <?php // Without the card row's payment box, the saved methods render here. Not a `payment_box`: WooCommerce shows every one of those when the store has a single payment method. ?>
        <div data-fp-cho-pro-host style="display:none;">
            <div id="mp-checkout-super-token-root" style="display:none;">
                <?php Template::render('public/checkouts/fast-payments-host', $fast_payments_host) ?>
            </div>
        </div>
    <?php endif ?>
<?php endif ?>

<div class='mp-checkout-container'>
    <div id="mp-checkout-pro-root" class="mp-checkout-pro-container">
        <div class="mp-checkout-pro-content">

        <?php if ($test_mode) : ?>
                <test-mode title="<?php echo esc_attr($i18n['test_mode_title']) ?>" description="<?php echo esc_attr($i18n['test_mode_description']) ?>"
                    link-text="<?php echo esc_attr($i18n['test_mode_link_text']) ?>" link-src="<?php echo esc_url($links['docs_integration_test']) ?>">
                </test-mode>
        <?php endif ?>

            <h4 class="mp-checkout-pro-benefits-title">
                <?php echo wp_kses_post($i18n['benefits_title']) ?>
            </h4>
            <div class="mp-checkout-pro-benefits">
                <?php foreach (['first' => ['MLB' => 'shield', 'ROLA' => 'wallet'], 'second' => ['MLB' => 'dollar-sign', 'ROLA' => 'shield']] as $mercadopago_benefit => $mercadopago_icons) : ?>
                    <div class="mp-checkout-pro-benefit">
                        <img src="<?php echo esc_url($url->getImageAsset('checkouts/basic/' . ($mercadopago_icons[$site_id] ?? $mercadopago_icons['ROLA']) . '.svg')) ?>"
                            class="mp-checkout-pro-benefit-icon">
                        <p class="mp-checkout-pro-benefit-description">
                            <?php echo wp_kses_post($i18n["{$mercadopago_benefit}_benefit_description"]) ?>
                        </p>
                    </div>
                <?php endforeach ?>
            </div>
            <div class="mp-checkout-pro-payment-methods">
                <?php $mercadopago_payment_method_labels = [
                    'amex' => 'American Express',
                    'clabe' => 'SPEI',
                    'master' => 'Mastercard',
                    'naranja' => 'Naranja X',
                    'bancomer' => 'BBVA',
                    'account-money' => $i18n['account_money']
                ]; ?>
                <?php foreach ($payment_methods as $mercadopago_payment_method) : ?>
                    <img src="<?php echo esc_url($url->getImageAsset("checkouts/basic/payment-methods/$mercadopago_payment_method.svg")) ?>"
                        alt="<?php echo esc_attr($mercadopago_payment_method_labels[$mercadopago_payment_method] ?? ucfirst($mercadopago_payment_method)) ?>"
                        class="mp-checkout-pro-payment-method-icon">
                <?php endforeach ?>
            </div>
            <?php if ($method === 'redirect') : ?>
                <div class="mp-checkout-pro-redirect">
                    <p class="mp-checkout-pro-redirect-title">
                        <img src="<?php echo esc_url($url->getImageAsset("checkouts/basic/redirect-logo.svg")) ?>"
                            class="mp-checkout-pro-redirect-icon">
                        <?php echo esc_html($i18n['redirect_title']) ?>
                    </p>
                    <p class="mp-checkout-pro-redirect-description">
                        <?php echo esc_html($i18n['redirect_description']) ?>
                    </p>
                </div>
            <?php endif ?>
        </div>
    </div>
</div>
