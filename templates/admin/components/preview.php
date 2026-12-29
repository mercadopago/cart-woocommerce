<?php

/**
 * @var array $settings
 *
 * @see \MercadoPago\Woocommerce\Gateways\AbstractGateway
 */

if (!defined('ABSPATH')) {
    exit;
}

?>

<div class="mp-preview">
    <p class="description">
        <?php echo esc_html($settings['description']); ?>
    </p>
    <img class="mp-preview-image" src="<?php echo esc_url($settings['url']); ?>" alt="Preview image">
</div>
