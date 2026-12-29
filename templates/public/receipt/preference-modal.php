<?php

/**
 * @var string $public_key
 * @var string $preference_id
 * @var string $pay_with_mp_title
 * @var string $cancel_url
 * @var string $cancel_url_text
 *
 * @see \MercadoPago\Woocommerce\Gateways\BasicGateway
 * @see \MercadoPago\Woocommerce\Gateways\CustomGateway
 */

if (!defined('ABSPATH')) {
    exit;
}

?>

<script>
    window.addEventListener('load', function() {
        window.mp = new MercadoPago('<?php echo esc_html($public_key); ?>');
        window.checkout = window.mp.checkout({
            preference: {
                id: '<?php echo esc_html($preference_id); ?>'
            },
            autoOpen: true,
        });
    });
</script>

<div style="margin-bottom: 24px">
    <a id="submit-payment" href="#" onclick="checkout.open()" class="button alt">
        <?php echo esc_html($pay_with_mp_title); ?>
    </a>

    <a class="button cancel" href="<?php echo esc_url($cancel_url); ?>">
        <?php echo esc_html($cancel_url_text); ?>
    </a>
</div>