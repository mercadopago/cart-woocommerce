<?php

use MercadoPago\Woocommerce\Helpers\Template;

/**
 * @var bool $test_mode
 * @var string $test_mode_title
 * @var string $test_mode_description
 * @var string $test_mode_link_text
 * @var string $test_mode_link_src
 * @var string $wallet_button
 * @var string $wallet_button_image
 * @var string $wallet_button_title
 * @var string $site_id
 * @var string $card_number_input_label
 * @var string $card_number_input_helper
 * @var string $card_holder_name_input_label
 * @var string $card_holder_name_input_helper
 * @var string $placeholders_cardholder_name
 * @var string $card_expiration_input_label
 * @var string $card_expiration_input_helper
 * @var string $card_security_code_input_label
 * @var string $card_security_code_input_helper
 * @var string $card_document_input_label
 * @var string $card_input_document_helper_empty
 * @var string $card_input_document_helper_invalid
 * @var string $card_input_document_helper_wrong
 * @var string $card_issuer_input_label
 * @var string $card_installments_label
 * @var string $amount
 * @var string $fast_payments_order_pay_amount
 * @var bool $is_cit_initial_context
 * @var string $currency_ratio
 * @var string $message_error_amount
 * @var string $security_code_tooltip_text_3_digits
 * @var string $mercadopago_privacy_policy
 * @var string $installments_required_message
 * @var string $interest_free_option_text
 * @var string $bank_interest_hint_text
 * @var bool $wallet_button_enabled
 * @var string $card_holder_input_helper_info
 * @var string $accepted_cards_label
 * @var string $card_document_instruction_range
 * @var string $card_document_instruction_fixed
 * @var array $cardFlags list of ['url' => string, 'name' => string]
 *
 * @see \MercadoPago\Woocommerce\Gateways\CustomGateway
 */

if (!defined('ABSPATH')) {
    exit;
}

?>
    <div class="mp-checkout-custom-load">
        <svg class="spinner-card-form" viewBox="0 0 50 50">
            <circle class="spinner-path" cx="25" cy="25" r="20" fill="none" stroke-width="3"></circle>
        </svg>
    </div>
    <div id="mp-checkout-custom-root" class='mp-checkout-container mp-hidden mp-display-none'>
    <?php if ($amount === null) : ?>
        <?php Template::render('public/checkouts/alert-message', ['message' => $message_error_amount]) ?>
    <?php else : ?>
        <div class="mp-checkout-custom-container">
            <div class="mp-checkout-custom-card-flags" role="group" aria-labelledby="mp-accepted-cards-label">
                <span id="mp-accepted-cards-label" class="mp-sr-only"><?php echo esc_html($accepted_cards_label); ?></span>
                <ul class="mp-checkout-custom-card-flags-list">
                    <?php foreach ($cardFlags as $mercadopago_card_flag) : ?>
                        <li><img src="<?php echo esc_url($mercadopago_card_flag['url']); ?>" alt="<?php echo esc_attr($mercadopago_card_flag['name']); ?>"></li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <?php // The brand icon is a CSS background, invisible to screen readers. ?>
            <span id="mp-detected-card-announcement" class="mp-sr-only" aria-live="polite"></span>
            <?php if ($test_mode) : ?>
                <test-mode
                    title="<?php echo esc_html($test_mode_title) ?>"
                    description="<?php echo esc_html($test_mode_description) ?>"
                    link-text="<?php echo esc_html($test_mode_link_text) ?>"
                    link-src="<?php echo esc_html($test_mode_link_src) ?>"
                >
                </test-mode>
            <?php endif; ?>

            <?php if ($wallet_button_enabled) : ?>
                <div class="mp-wallet-button-container-wrapper">
                    <div class='mp-wallet-button-container'>
                        <div class='mp-wallet-button-title'>
                            <span><?php echo wp_kses_post($wallet_button_title); ?></span>
                        </div>
                        <div class='mp-wallet-button-button'>
                            <button id="mp-wallet-button"
                                style="background: var(--andes-brand-color);
                                border: 1px solid #ab9300 !important;
                                border-radius: 6px !important;
                                cursor: pointer !important;
                                display: flex !important;
                                flex-direction: row !important;
                                font-size: 14px !important;
                                font-weight: 700 !important;
                                height: 48px !important;
                                justify-content: center !important;
                                line-height: 16px !important;
                                max-width: 377px !important;
                                padding: 10px 12px !important;
                                text-align: center !important;
                                transition: all .3ms ease-in-out !important;
                                width: 100% !important;">
                                <img src="<?php echo esc_url($wallet_button_image); ?>" style="width: auto !important;">
                            </button>
                        </div>

                        <footer class='mp-privacy-policy-footer'>
                            <span><?php echo wp_kses_post($mercadopago_privacy_policy); ?></span>
                        </footer>
                    </div>
                </div>
            <?php endif; ?>

            <div id="mp-custom-checkout-form-container">
                <div class='mp-checkout-custom-card-form'>
                    <div class='mp-checkout-custom-card-row'>
                        <input-label
                            isOptinal=false
                            message="<?php echo esc_html($card_number_input_label); ?>"
                            id='mp-card-number-label'
                        >
                        </input-label>

                        <div class="mp-checkout-custom-card-input" id="form-checkout__cardNumber-container" aria-labelledby="mp-card-number-label"></div>

                        <input-helper
                            isVisible=false
                            type="error"
                            message="<?php echo esc_html($card_number_input_helper); ?>"
                            input-id="mp-card-number-helper"
                        >
                        </input-helper>
                    </div>

                    <div class='mp-checkout-custom-card-row' id="mp-card-holder-div">
                        <input-label
                            message="<?php echo esc_html($card_holder_name_input_label); ?>"
                            isOptinal=false
                            for='form-checkout__cardholderName'
                        >
                        </input-label>

                        <input
                            class="mp-checkout-custom-card-input mp-card-holder-name"
                            placeholder="<?php echo esc_html($placeholders_cardholder_name); ?>"
                            id="form-checkout__cardholderName"
                            name="mp-card-holder-name"
                            data-checkout="cardholderName"
                            aria-describedby="mp-card-holder-name-helper-info mp-card-holder-name-example"
                            aria-required="true"
                        />

                        <?php // aria-describedby displaces the placeholder — see traps.md. ?>
                        <span id="mp-card-holder-name-example" class="mp-sr-only"><?php echo esc_html($placeholders_cardholder_name); ?></span>

                        <input-helper
                            isVisible=true
                            type="info"
                            message="<?php echo esc_html($card_holder_input_helper_info); ?>"
                            input-id="mp-card-holder-name-helper-info"
                        >
                        </input-helper>
                        <input-helper
                            isVisible=false
                            type="error"
                            message="<?php echo esc_html($card_holder_name_input_helper); ?>"
                            input-id="mp-card-holder-name-helper"
                            data-main="mp-card-holder-name"
                        >
                        </input-helper>
                    </div>

                    <div class='mp-checkout-custom-card-row mp-checkout-custom-dual-column-row'>
                        <div class='mp-checkout-custom-card-column'>
                            <input-label
                                message="<?php echo esc_html($card_expiration_input_label); ?>"
                                isOptinal=false
                                id='mp-expiration-date-label'
                            >
                            </input-label>

                            <div
                                id="form-checkout__expirationDate-container"
                                class="mp-checkout-custom-card-input mp-checkout-custom-left-card-input"
                                aria-labelledby="mp-expiration-date-label"
                            >
                            </div>

                            <input-helper
                                isVisible=false
                                type="error"
                                message="<?php echo esc_html($card_expiration_input_helper); ?>"
                                input-id="mp-expiration-date-helper"
                            >
                            </input-helper>
                        </div>

                        <div class='mp-checkout-custom-card-column'>
                            <input-label
                                message="<?php echo esc_html($card_security_code_input_label); ?>"
                                isOptinal=false
                                id='mp-security-code-label'
                            >
                            </input-label>

                            <div class="mp-checkout-custom-security-code-container">
                                <div id="form-checkout__securityCode-container" class="mp-checkout-custom-security-code-input" aria-labelledby="mp-security-code-label"></div>
                                <span
                                    id="mp-security-code-info"
                                    tabindex="0"
                                    aria-label="<?php echo esc_html($security_code_tooltip_text_3_digits); ?>"
                                    class="mp-checkout-custom-security-code-tooltip"
                                    role="tooltip"
                                    data-tooltip="<?php echo esc_html($security_code_tooltip_text_3_digits); ?>"
                                >?</span>
                            </div>

                            <input-helper
                                isVisible=false
                                type="error"
                                input-id="mp-security-code-helper"
                            >
                            </input-helper>
                        </div>
                    </div>

                    <div id="mp-doc-div" class="mp-checkout-custom-input-document" style="display: none;">
                        <input-document
                            label-message="<?php echo esc_html($card_document_input_label); ?>"
                            helper-invalid="<?php echo esc_html($card_input_document_helper_invalid); ?>"
                            helper-empty="<?php echo esc_html($card_input_document_helper_empty); ?>"
                            helper-wrong="<?php echo esc_html($card_input_document_helper_wrong); ?>"
                            input-name="identificationNumber"
                            hidden-id="form-checkout__identificationNumber"
                            input-data-checkout="doc_number"
                            select-id="form-checkout__identificationType"
                            select-name="identificationType"
                            select-data-checkout="doc_type"
                            flag-error="docNumberError"
                            site-id="<?php echo esc_attr($site_id); ?>"
                            instruction-range="<?php echo esc_attr($card_document_instruction_range); ?>"
                            instruction-fixed="<?php echo esc_attr($card_document_instruction_fixed); ?>"
                        >
                        </input-document>
                    </div>
                </div>

                <div id="mp-checkout-custom-installments-card" class="mp-checkout-custom-installments-display-none">
                    <div id="mp-checkout-custom-issuers-container" class="mp-checkout-custom-issuers-container-display-none">
                        <div class='mp-checkout-custom-card-row'>
                            <input-label
                                isOptinal=false
                                message="<?php echo esc_html($card_issuer_input_label); ?>"
                                for='form-checkout__issuer'
                            >
                            </input-label>
                        </div>

                        <div class="mp-input-select-input">
                            <select name="issuer" id="form-checkout__issuer" class="mp-custom-checkout-select-input" aria-required="true"></select>
                        </div>
                    </div>

                    <div id="mp-checkout-custom-installments-container" class="mp-checkout-custom-installments-container"></div>

                    <div class="mp-checkout-custom-installments-select-container">
                        <label for="form-checkout__installments" class="mp-input-label">
                            <span><?php echo esc_html($card_installments_label); ?><b style="color: red;">*</b></span>
                        </label>
                        <select
                            data-checkout="installments"
                            name="installments"
                            id="form-checkout__installments"
                            class="mp-custom-checkout-select-input"
                            aria-required="true"
                        >
                        </select>
                        <input-helper
                            isVisible=false
                            type="error"
                            message="<?php echo esc_html($installments_required_message); ?>"
                            input-id="mp-installments-error"
                        >
                        </input-helper>
                        <div id="mp-installments-tax-info" class="mp-installments-tax-info" style="display: none;"></div>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<div id="mercadopago-utilities" style="display:none;">
    <input type="hidden" id="mp-amount" value='<?php echo esc_textarea($amount); ?>' name="mercadopago_custom[amount]" data-mp-cit-initial-context="<?php echo esc_attr(!empty($is_cit_initial_context) ? 'true' : 'false'); ?>" data-mp-fast-payments-order-pay-amount="<?php echo esc_attr($fast_payments_order_pay_amount ?? ''); ?>"/>
    <input type="hidden" id="currency_ratio" value='<?php echo esc_textarea($currency_ratio); ?>' name="mercadopago_custom[currency_ratio]"/>
    <input type="hidden" id="paymentMethodId" name="mercadopago_custom[payment_method_id]"/>
    <input type="hidden" id="mp_checkout_type" name="mercadopago_custom[checkout_type]" value="custom"/>
    <input type="hidden" id="cardExpirationMonth" data-checkout="cardExpirationMonth"/>
    <input type="hidden" id="cardExpirationYear" data-checkout="cardExpirationYear"/>
    <input type="hidden" id="cardTokenId" name="mercadopago_custom[token]"/>
    <input type="hidden" id="cardInstallments" name="mercadopago_custom[installments]" value="1"/>
    <input type="hidden" id="mpCardSessionId" name="mercadopago_custom[session_id]" />
    <input type="hidden" id="paymentTypeId" name="mercadopago_custom[payment_type_id]"/>
    <input type="hidden" id="payerDocNumber" name="mercadopago_custom[doc_number]" />
    <input type="hidden" id="payerDocType" name="mercadopago_custom[doc_type]" />
    <input type="hidden" id="super_token_validation" name="mercadopago_custom[super_token_validation]" value="false" />
    <input type="hidden" id="authorized_pseudotoken" name="mercadopago_custom[authorized_pseudotoken]" />
</div>

<script type="text/javascript">
    function submitWalletButton(event) {
        event.preventDefault();

        jQuery('#mp_checkout_type').val('wallet_button');
        jQuery('form.checkout, form#order_review').submit();
    }

    document.getElementById('mp-wallet-button')?.addEventListener('click', submitWalletButton);
</script>
