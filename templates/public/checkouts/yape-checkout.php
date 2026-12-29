<?php

/**
 * @var bool $test_mode
 * @var string $test_mode_title
 * @var string $test_mode_description
 * @var string $terms_and_conditions_description
 * @var string $terms_and_conditions_link_text
 * @var string $terms_and_conditions_link_src
 * @var string $checkout_notice_icon_one
 * @var string $checkout_notice_icon_two
 * @var string $checkout_notice_message
 * @var string $input_field_label
 * @var string $input_code_icon
 * @var string $yape_title
 * @var string $yape_subtitle
 * @var string $input_code_label
 * @var string $footer_text
 * @var string $yape_tooltip_text
 * @var string $yape_input_code_error_message1
 * @var string $yape_input_code_error_message2
 * @var string $yape_phone_number_error_message1
 * @var string $yape_phone_number_error_message2
 *
 * @see \MercadoPago\Woocommerce\Gateways\YapeGateway
 */

if (! defined('ABSPATH')) {
    exit;
}

?>

<div class="mp-checkout-container">
    <div id="mp-checkout-yape-root" class="mp-checkout-yape-container">
        <div class="mp-checkout-yape-content">
                <?php if ($test_mode) : ?>
                    <div class="mp-checkout-yape-test-mode">
                        <test-mode
                            title="<?php echo esc_html($test_mode_title) ?>"
                            description="<?php echo esc_html($test_mode_description) ?>"
                            link-text="<?php echo esc_html($terms_and_conditions_link_text) ?>"
                            link-src="<?php echo esc_html($terms_and_conditions_link_src) ?>">
                        </test-mode>
                    </div>
                <?php endif; ?>

            <div class="mp-checkout-yape-title-container">
                <h1 class="mp-checkout-yape-title"><?php echo esc_html($yape_title) ?></h1>
                <p class="mp-checkout-yape-subtitle"><?php echo esc_html($yape_subtitle) ?></p>
            </div>
            <div class="mp-checkout-yape-inputs">
                <input-field label-message="<?php echo esc_html($input_field_label) ?>"
                             empty-error-message="<?php echo esc_html($yape_phone_number_error_message1) ?>"
                             invalid-error-message="<?php echo esc_html($yape_phone_number_error_message2) ?>"></input-field>
                <input-code label="<?php echo esc_html($input_code_label) ?>"
                            src="<?php echo esc_html($input_code_icon) ?>"
                            empty-error-message="<?php echo esc_html($yape_input_code_error_message1) ?>"
                            invalid-error-message="<?php echo esc_html($yape_input_code_error_message2) ?>"
                            tooltip-text="<?php echo esc_html($yape_tooltip_text) ?>"
                ></input-code>
            </div>
            <checkout-notice
                message="<?php echo esc_html($checkout_notice_message) ?>"
                src="<?php echo esc_html($checkout_notice_icon_one) ?>"
                icon="<?php echo esc_html($checkout_notice_icon_two) ?>"
                footer-text="<?php echo esc_html($footer_text) ?>"
            ></checkout-notice>
        </div>

        <div class="mp-checkout-yape-terms-and-conditions">
            <terms-and-conditions
                description="<?php echo esc_html($terms_and_conditions_description) ?>"
                link-text="<?php echo esc_html($terms_and_conditions_link_text) ?>"
                link-src="<?php echo esc_html($terms_and_conditions_link_src) ?>">
            </terms-and-conditions>
        </div>
    </div>

</div>

<div id="mercadopago-utilities" style="display:none;">
    <input type="hidden" id="yapeToken" name="mercadopago_yape[token]" />
</div>

<script type="text/javascript">
    if (typeof MPCheckoutFieldsDispatcher !== 'undefined') {
        MPCheckoutFieldsDispatcher?.addEventListenerDispatcher(
            document.getElementById("checkout__yapePhoneNumber"),
            "focusout",
            "yape_phone_number_filled",
            {
                dispatchOnlyIf: (e) => e?.target?.value.length
            }
        );
    }
</script>
