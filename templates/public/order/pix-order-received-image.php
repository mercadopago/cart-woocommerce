<?php

/**
 * @var string $qr_code
 * @var string $expiration_date
 * @var string $expiration_date_text
 * @var string $qr_code_image
 *
 * @see \MercadoPago\Woocommerce\Gateways\PixGateway
 */

if (!defined('ABSPATH')) {
    exit;
}

?>

<div class="mp-pix-image-container">
    <div>
        <img class="mp-pix-image" src="<?php echo esc_html($qr_code_image) ?>" alt="pix" />
    </div>

    <div class="mp-pix-image-date-expiration">
        <small>
            <?php echo esc_html($expiration_date_text . $expiration_date); ?>
        </small>
    </div>

    <div class="mp-pix-image-qr-code">
        <p>
            <?php echo esc_html($qr_code) ?>
        </p>
    </div>
</div>

