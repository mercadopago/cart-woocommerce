<?php

/**
 * @var string $type
 * @var string $minilogo
 * @var string $message
 * @var bool $isDismissible
 *
 * @see \MercadoPago\Woocommerce\Helpers\Notices
 */

if (!defined('ABSPATH')) {
    exit;
}

?>

<div id="message" class="notice <?php echo esc_attr($type) ?> <?php echo esc_attr($isDismissible) ?>">
    <div class="mp-alert-frame">
        <div class="mp-left-alert">
            <img src="<?php echo esc_url($minilogo) ?>" alt="Mercado Pago mini logo" />
        </div>

        <div class="mp-right-alert">
            <p><?php echo wp_kses_post($message) ?></p>
        </div>
    </div>
</div>
