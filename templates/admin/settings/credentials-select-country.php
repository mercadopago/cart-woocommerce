<?php

use MercadoPago\Woocommerce\Helpers;
use MercadoPago\Woocommerce\Helpers\I18n;

/**
 * @var bool $switch_account
 * @var string $next
 * @var string $current_site_id
 *
 * @see \MercadoPago\Woocommerce\Admin\Settings
 */

if (!defined('ABSPATH')) {
    exit;
}

$mercadopago_i18n = I18n::get('admin.credentialsLinkComponents.select_country');

$mercadopago_switch_account = $switch_account ?? false;
$mercadopago_current_site_id = $current_site_id ?? null;

?>

<div id="mp-settings-credentials-country" class="<?php echo $mercadopago_switch_account ? 'mp-hidden' : '' ?>">
    <div class="mp-settings-auto-credentials auto-credentials-create-link mp-block">
        <div class="mp-settings-country-img mp-settings-auto-img-size">
        </div>
        <div class="mp-settings-auto-credentials-create">
            <h1 class="mp-settings-auto-title">
                <?php echo wp_kses_post($mercadopago_i18n['title']) ?>
            </h1>
            <span class="mp-settings-auto-description mp-settings-subtitle-font-size">
                <?php echo wp_kses_post($mercadopago_i18n['description']) ?>
            </span>
            <div class="mp-input-group">
                <div id="mp-credentials-country-select" class="mp-select" aria-expanded="false">
                    <input type="hidden" id="mp-credentials-country" value="<?php echo esc_attr($mercadopago_current_site_id) ?>">
                    <button role="button" aria-label="<?php echo esc_attr($mercadopago_i18n['placeholder']) ?>">
                        <?php echo wp_kses_post(I18n::get('admin.countries')[$mercadopago_current_site_id] ?? $mercadopago_i18n['placeholder']) ?>
                    </button>
                    <ul role="list" class="mp-hidden" tabindex="-1">
                        <?php foreach (I18n::get('admin.countries') as $mercadopago_site_id => $mercadopago_country) : ?>
                            <li role="option" data-value="<?php echo esc_attr($mercadopago_site_id) ?>" aria-selected="<?php echo esc_attr($mercadopago_site_id === $mercadopago_current_site_id ? 'true' : 'false') ?>">
                                <div class="mp-select-pipe"></div>
                                <?php echo wp_kses_post($mercadopago_country) ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <div class="mp-error-msg" tabindex="-1" aria-label="<?php echo esc_attr($mercadopago_i18n['empty_error']) ?>">
                    <img src="<?php echo esc_url(Helpers::get('url')->getImageAsset('settings/error.svg')) ?>" alt="">
                    <?php echo wp_kses_post($mercadopago_i18n['empty_error']) ?>
                </div>
                <button type="button" id="mp-button-country" class="mp-button mp-button-large" <?php echo $mercadopago_switch_account ? 'data-switch-account="true"' : 'data-next="' . esc_attr('#' . $next) . '" data-success="' . esc_attr($mercadopago_i18n['success']) . '"' ?>>
                    <?php echo wp_kses_post($mercadopago_i18n['continue']) ?>
                </button>

            </div>
        </div>
    </div>
</div>
