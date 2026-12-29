<?php

use MercadoPago\Woocommerce\Helpers\Template;

/**
 * @var bool $test_mode
 * @var string[] $i18n
 * @var string $test_mode_link_src
 * @var string $checkout_redirect_src
 * @var string $amount
 *
 * @see \MercadoPago\Woocommerce\Gateways\CreditsGateway
 */

if (!defined('ABSPATH')) {
    exit;
}

if ($amount === null) {
    Template::render('public/checkouts/alert-message', ['message' => $i18n['currency_conversion_error']]);
    return;
}

$mercadopago_tab_index = 1;

?>

<div class='mp-checkout-container'>
    <div id="mp-checkout-credits-root" class="mp-checkout-credits-container">
            <?php if ($test_mode) : ?>
                <test-mode title="<?php echo esc_attr($i18n['test_mode_title']) ?>"
                    description="<?php echo esc_attr($i18n['test_mode_description']) ?>"
                    link-text="<?php echo esc_attr($i18n['test_mode_link_text']) ?>"
                    link-src="<?php echo esc_url($test_mode_link_src) ?>">
                </test-mode>
            <?php endif; ?>

            <div class="mp-credits-checkout-benefits">
                <div class="mp-checkout-benefits-list-container">
                    <p class="mp-checkout-benefits-list-title" tabindex="<?php echo esc_attr($mercadopago_tab_index++) ?>">
                        <?php echo wp_kses_post($i18n['checkout_benefits_title']) ?>
                    </p>
                    <div class="mp-checkout-benefits-list">
                        <?php foreach (['one', 'two', 'three'] as $mercadopago_index => $mercadopago_step) : ?>
                            <div class="mp-checkout-benefits-list-item">
                                <p class="mp-checkout-benefits-list-count-list-item">
                                    <?php echo wp_kses_post($mercadopago_index + 1) ?>.
                                </p>
                                <span tabindex="<?php echo esc_attr($mercadopago_tab_index++) ?>">
                                    <?php echo wp_kses_post($i18n["checkout_step_$mercadopago_step"]) ?>
                                </span>
                            </div>
                        <?php endforeach ?>
                    </div>
                </div>
            </div>

            <div class="mp-checkout-credits-redirect">
                <div class="mp-checkout-redirect-v3-container" data-cy="checkout-redirect-v3-container">
                    <div class="mp-checkout-redirect-v3-title-container">
                        <img class="mp-checkout-redirect-v3-mp-logo-image" aria-hidden="true"
                            src="<?php echo esc_url($checkout_redirect_src) ?>" alt="<?php echo esc_attr($i18n['checkout_redirect_alt']) ?>">
                        <p class="mp-checkout-redirect-v3-title" tabindex="<?php echo esc_attr($mercadopago_tab_index++) ?>">
                            <?php echo wp_kses_post($i18n['checkout_redirect_title']) ?>
                        </p>
                    </div>
                    <p class="mp-checkout-redirect-v3-description" tabindex="<?php echo esc_attr($mercadopago_tab_index++) ?>">
                        <?php echo wp_kses_post($i18n['checkout_redirect_description']) ?>
                    </p>
                </div>
            </div>
    </div>
</div>
