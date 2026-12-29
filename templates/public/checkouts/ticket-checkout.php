<?php

use MercadoPago\Woocommerce\Helpers\Template;

/**
 * @var bool $test_mode
 * @var string $test_mode_title
 * @var string $test_mode_description
 * @var string $test_mode_link_text
 * @var string $test_mode_link_src
 * @var string $site_id
 * @var string $input_document_label
 * @var string $input_document_helper_empty
 * @var string $input_document_helper_invalid
 * @var string $input_document_helper_wrong
 * @var string $ticket_text_label
 * @var string $input_table_button
 * @var string $payment_methods
 * @var string $input_helper_label
 * @var string $amount
 * @var string $currency_ratio
 * @var string $terms_and_conditions_description
 * @var string $terms_and_conditions_link_text
 * @var string $terms_and_conditions_link_src
 * @var string $amount
 * @var string $message_error_amount
 * @see \MercadoPago\Woocommerce\Gateways\TicketGateway
 */

if (!defined('ABSPATH')) {
    exit;
}

$mercadopago_has_multiple_payment_methods = is_array($payment_methods) && count($payment_methods) > 1;
$mercadopago_container_state_class = $mercadopago_has_multiple_payment_methods
    ? 'mp-checkout-ticket-has-multiple'
    : 'mp-checkout-ticket-single';
?>

<div class="mp-checkout-container">
    <?php if ($amount === null) : ?>
        <?php Template::render('public/checkouts/alert-message', ['message' => $message_error_amount]) ?>
    <?php else : ?>
        <div id="mp-checkout-ticket-root" class="mp-checkout-ticket-container   <?php echo esc_attr($mercadopago_container_state_class); ?>">
            <div class="mp-checkout-ticket-content">
                <?php if ($test_mode) : ?>
                    <test-mode
                        title="<?php echo esc_html($test_mode_title); ?>"
                        description="<?php echo esc_html($test_mode_description); ?>"
                        link-text="<?php echo esc_html($test_mode_link_text); ?>"
                        link-src="<?php echo esc_html($test_mode_link_src); ?>">
                    </test-mode>
                <?php endif; ?>

                <?php if ($site_id === 'MLU') : ?>
                    <div class="mp-checkout-ticket-input-document">
                        <input-document
                            input-id="mp-ticket-gateway-document-input"
                            label-message="<?php echo esc_html($input_document_label); ?>"
                            helper-invalid="<?php echo esc_html($input_document_helper_invalid); ?>"
                            helper-empty="<?php echo esc_html($input_document_helper_empty); ?>"
                            helper-wrong="<?php echo esc_html($input_document_helper_wrong); ?>"
                            input-name='mercadopago_ticket[doc_number]'
                            select-name='mercadopago_ticket[doc_type]'
                            select-id='doc_type'
                            flag-error='mercadopago_ticket[docNumberError]'
                            documents='["CI","OTRO"]'
                            site-id="<?php echo esc_attr($site_id); ?>"
                            validate=true>
                        </input-document>
                    </div>
                <?php endif; ?>

                <?php if ($mercadopago_has_multiple_payment_methods) : ?>
                    <p class="mp-checkout-ticket-text" data-cy="checkout-ticket-text">
                        <?php echo esc_html($ticket_text_label); ?>
                    </p>

                    <input-table
                        name="mercadopago_ticket[payment_method_id]"
                        button-name=<?php echo esc_html($input_table_button); ?>
                        columns='<?php echo esc_attr(json_encode($payment_methods)); ?>'>
                    </input-table>
                <?php else : ?>
                    <?php if (!empty($payment_methods)) : ?>
                        <input
                            type="hidden"
                            name="mercadopago_ticket[payment_method_id]"
                            value="<?php echo esc_attr($payment_methods[0]['value']); ?>"
                        />
                    <?php endif; ?>
                <?php endif; ?>

                <input-helper
                    isVisible=false
                    type="error"
                    message="<?php echo esc_html($input_helper_label); ?>"
                    input-id="mp-payment-method-helper"
                    id="payment-method-helper">
                </input-helper>

                <?php if ($site_id === 'MLB') : ?>
                    <?php Template::render('public/checkouts/ticket-address-container', $args); ?>
                <?php endif; ?>

                <!-- NOT DELETE LOADING-->
                <div id="mp-box-loading"></div>

                <!-- utilities -->
                <div id="mercadopago-utilities" style="display:none;">
                    <input type="hidden" id="site_id" value="<?php echo esc_textarea($site_id); ?>" name="mercadopago_ticket[site_id]" />
                    <input type="hidden" id="ticket_amount" value="<?php echo esc_textarea($amount); ?>" name="mercadopago_ticket[amount]" />
                    <input type="hidden" id="ticket_currency_ratio" value="<?php echo esc_textarea($currency_ratio); ?>" name="mercadopago_ticket[currency_ratio]" />
                    <input type="hidden" id="ticket_campaign_id" name="mercadopago_ticket[campaign_id]" />
                    <input type="hidden" id="ticket_campaign" name="mercadopago_ticket[campaign]" />
                    <input type="hidden" id="ticket_discount" name="mercadopago_ticket[discount]" />
                </div>
            </div>

            <div class="mp-checkout-ticket-terms-and-conditions">
                <terms-and-conditions
                    description="<?php echo esc_html($terms_and_conditions_description); ?>"
                    link-text="<?php echo esc_html($terms_and_conditions_link_text); ?>"
                    link-src="<?php echo esc_html($terms_and_conditions_link_src); ?>">
                </terms-and-conditions>
            </div>
        </div>
    <?php endif; ?>
</div>

<script type="text/javascript">
    if (typeof MPCheckoutFieldsDispatcher !== 'undefined') {
        MPCheckoutFieldsDispatcher?.addEventListenerDispatcher(
            document.getElementById("mp-ticket-gateway-document-input"),
            "focusout",
            "ticket_document_filled",
            {
                dispatchOnlyIf: (e) => e?.target?.value.length
            }
        );
    }
</script>
