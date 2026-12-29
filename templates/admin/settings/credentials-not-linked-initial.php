<?php

use MercadoPago\Woocommerce\Helpers\I18n;
use MercadoPago\Woocommerce\Helpers\Template;

/**
 * @var string $credentials_state
 * @var string $type
 *
 * @see \MercadoPago\Woocommerce\Admin\Settings
 */

if (!defined('ABSPATH')) {
    exit;
}

$mercadopago_i18n = I18n::get('admin.credentialsLinkComponents');

$mercadopago_next_panel_id = 'mp-settings-credentials-start-panel';

?>

<?php Template::render('admin/settings/credentials-select-country', ['next' => $mercadopago_next_panel_id]); ?>

<div id="<?php echo esc_attr($mercadopago_next_panel_id) ?>" class="mp-hidden">
    <div class="mp-settings-auto-credentials auto-credentials-create-link mp-block">
        <div class="mp-settings-initial-img mp-settings-auto-img-size">
        </div>
        <div class="mp-settings-auto-credentials-create">
            <h1 class="mp-settings-auto-title">
                <?php echo wp_kses_post($mercadopago_i18n['initial_title']) ?>
            </h1>
            <span class="mp-settings-auto-description mp-settings-subtitle-font-size">
                <?php echo wp_kses_post($mercadopago_i18n['initial_description']) ?>
            </span>
            <div>
                <button class="mp-button mp-button-large mp-button-light-blue" id="mp-credentials-change-country">
                    <?php echo wp_kses_post($mercadopago_i18n['change_country']) ?>
                </button>
                <button class="mp-button mp-button-large" id="mp-integration-auth-login">
                    <?php echo wp_kses_post($mercadopago_i18n['initial_button']) ?>
                </button>
            </div>
        </div>
    </div>
</div>
