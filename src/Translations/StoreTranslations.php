<?php

namespace MercadoPago\Woocommerce\Translations;

use ArrayAccess;
use MercadoPago\Woocommerce\Helpers\Links;
use MercadoPago\Woocommerce\Helpers\SdkLocale;

if (!defined('ABSPATH')) {
    exit;
}

class StoreTranslations
{
    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $commonCheckout = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $basicCheckout = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $creditsCheckout = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $customCheckout = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * Super Token interface copy. Its own gettext context keeps these entries apart from the
     * Custom checkout ones, so a catalog can translate the Super Token block differently.
     *
     * @var array|ArrayAccess
     */
    public $superTokenCheckout = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $pixCheckout = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $ticketCheckout = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $pseCheckout = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $yapeCheckout = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $orderStatus = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $commonMessages = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $buyerRefusedMessages = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $checkoutErrorMessages = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $checkoutErrorMessagesV2 = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * Subscription-related buyer-facing error messages.
     *
     * Keys match the symbolic `error` field returned by Core P&P
     * (technical spec §4.7 — 13 documented codes) plus a few stable
     * codes (`CPP_TAAP_*`) and HTTP-status fallbacks. Empty strings are
     * intentional silent-success cases (caller should not surface them).
     *
     * @var array|ArrayAccess|null
     */
    public $subscriptionsErrorMessages = [];

    // TODO(PHP8.2): Change type hint from phpdoc to native
    /**
     * @var array|ArrayAccess
     */
    public $threeDsTranslations;

    /**
     * Maps ag-transaction CPP_AT error codes to localized buyer-facing messages.
     * Keys are CPP_AT codes (e.g. 'CPP_AT_0103004'); values are translated strings.
     *
     * @var array<string, string>
     */
    public $superTokenApiErrors = [];

    /**
     * Maps codes found in original_message to localized buyer-facing messages.
     * Used for errors that arrive embedded in the raw error chain (not in the top-level error field).
     * Keys are substrings to search for in original_message; values are translated strings.
     *
     * @var array<string, string>
     */
    public array $superTokenOriginalMessageErrors = [];

    public array $links;

    /**
     * Translations constructor
     *
     * @param Links $links
     */
    public function __construct(Links $links)
    {
        $this->links = $links->getLinks();

        $this->setCommonCheckoutTranslations();
        $this->setBasicCheckoutTranslations();
        $this->setCreditsCheckoutTranslations();
        $this->setCustomCheckoutTranslations();
        $this->setSuperTokenCheckoutTranslations();
        $this->setTicketCheckoutTranslations();
        $this->setPixCheckoutTranslations();
        $this->setPseCheckoutTranslations();
        $this->setYapeCheckoutTranslations();
        $this->setOrderStatusTranslations();
        $this->setCommonMessagesTranslations();
        $this->setbuyerRefusedMessagesTranslations();
        $this->setCheckoutErrorMessagesTranslations();
        $this->setCheckoutErrorMessagesTranslationsV2();
        $this->setSuperTokenApiErrorTranslations();
        $this->setSuperTokenOriginalMessageErrorTranslations();
        $this->setSubscriptionsErrorMessagesTranslations();
        $this->setCitErrorTranslations();
        $this->set3dsTranslations();
    }

    /**
     * Set common checkout translations
     *
     * @return void
     */
    private function setCommonCheckoutTranslations(): void
    {
        $this->commonCheckout = [
            'discount_title'                   => __('discount of', 'woocommerce-mercadopago'),
            'fee_title'                        => __('fee of', 'woocommerce-mercadopago'),
            'text_concatenation'               => __('and', 'woocommerce-mercadopago'),
            'shipping_title'                   => __('Shipping service used by the store.', 'woocommerce-mercadopago'),
            'store_discount'                   => __('Discount provided by store', 'woocommerce-mercadopago'),
            'cart_discount'                    => __('Mercado Pago Discount', 'woocommerce-mercadopago'),
            'cart_commission'                  => __('Mercado Pago Commission', 'woocommerce-mercadopago'),
            'currency_conversion_error'        => __('There was an error. Please try again in a few minutes.', 'woocommerce-mercadopago'),
            'terms_and_conditions_description' => __('By continuing, you agree to our', 'woocommerce-mercadopago'),
            'terms_and_conditions_link_text'   => __('Terms and conditions', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Set basic checkout translations
     *
     * @return void
     */
    private function setBasicCheckoutTranslations(): void
    {
        $this->basicCheckout = [
            'test_mode_title'            => __('Checkout Pro in Test Mode', 'woocommerce-mercadopago'),
            'test_mode_description'      => __('Use Mercado Pago\'s payment methods without real charges. ', 'woocommerce-mercadopago'),
            'test_mode_link_text'        => __('See the rules for the test mode.', 'woocommerce-mercadopago'),
            'pay_with_mp_title'          => __('Pay with Mercado Pago', 'woocommerce-mercadopago'),
            'cancel_url_text'            => __('Cancel order', 'woocommerce-mercadopago'),
            'recovery_cart'              => __('View cart', 'woocommerce-mercadopago'),
            'recovery_order'             => __('Pay for order', 'woocommerce-mercadopago'),
            'benefits_title'             => __('Discover how practical Mercado&nbsp;Pago is', 'woocommerce-mercadopago'),
            'first_benefit_description'  => __('<b>Pay with your saved cards</b> or account money without filling out personal details.', 'woocommerce-mercadopago'),
            'second_benefit_description' => __('<b>Buy safely</b> with your preferred payment method.', 'woocommerce-mercadopago'),
            'second_benefit_credits_description' => _x('<b>Buy safely</b> with your preferred payment method.', 'credits checkout pro', 'woocommerce-mercadopago'),
            'redirect_title'             => __('We\'ll take you to Mercado&nbsp;Pago', 'woocommerce-mercadopago'),
            'redirect_description'       => __('If you don\'t have an account, you can use your email.', 'woocommerce-mercadopago'),
            'account_money'              => __('Account money', 'woocommerce-mercadopago'),
            // Fast Payments inside the Checkout Pro row.
            'fast_payments_other_title'       => _x('Other payment methods', 'checkout pro fast payments', 'woocommerce-mercadopago'),
            'fast_payments_other_description' => _x("We'll take you to Mercado Pago to pay.", 'checkout pro fast payments', 'woocommerce-mercadopago'),
            'fast_payments_loading_text'      => _x('Loading your payment methods', 'checkout pro fast payments', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Set credits checkout translations
     *
     * @return void
     */
    private function setCreditsCheckoutTranslations(): void
    {
        $this->creditsCheckout = [
            'test_mode_title'                           => __('No card installments in Test Mode', 'woocommerce-mercadopago'),
            'test_mode_description'                     => __('Use Mercado Pago\'s payment methods without real charges. ', 'woocommerce-mercadopago'),
            'test_mode_link_text'                       => __('See the rules for the test mode.', 'woocommerce-mercadopago'),
            'checkout_benefits_title'                   => __('Buy in up to 12 installments without credit cards', 'woocommerce-mercadopago'),
            'checkout_redirect_title'                   => __('We will take you to Mercado Pago', 'woocommerce-mercadopago'),
            'checkout_redirect_description'             => __('If you don\'t have a credits line yet, active it when paying.', 'woocommerce-mercadopago'),
            'checkout_redirect_alt'                     => __('Checkout Pro redirect info image', 'woocommerce-mercadopago'),
            'terms_and_conditions_description'          => __('By continuing, you agree to our', 'woocommerce-mercadopago'),
            'terms_and_conditions_link_text'            => __('Terms and conditions', 'woocommerce-mercadopago'),
            'tooltip_link'                              => __('Learn more', 'woocommerce-mercadopago'),
            'modal_title'                               => __('Buy through Mercado Pago without cards and pay month by month', 'woocommerce-mercadopago'),
            'modal_step_1'                              => __('Add your product to the cart and, for the payment, select “{credits_name}”.', 'woocommerce-mercadopago'),
            'modal_step_2'                              => __('Log in to Mercado Pago.', 'woocommerce-mercadopago'),
            'modal_step_3'                              => __('Choose the amount of installments that best suit you and you’re all set!', 'woocommerce-mercadopago'),
            'modal_footer'                              => __('Any Questions? Check our ', 'woocommerce-mercadopago'),
            'modal_footer_link'                         => __('Help', 'woocommerce-mercadopago'),
            'modal_footer_init'                         => __('Credit subject to approval.', 'woocommerce-mercadopago'),
            'message_error_amount'                      => __('There was an error. Please try again in a few minutes.', 'woocommerce-mercadopago'),
        ];
        $this->creditsCheckout = array_merge($this->creditsCheckout, $this->setCreditsStepsTranslations());
        $this->creditsCheckout = array_merge($this->creditsCheckout, $this->setCreditsTooltipTranslations());
    }

    /**
     * Set credits steps translations
     *
     * @return array
     */
    private function setCreditsStepsTranslations(): array
    {
        $checkoutStepOne = sprintf(
            '<b>%s</b> %s <b>%s</b>.',
            __('Find out the available limit', 'woocommerce-mercadopago'),
            __('of your Línea de Crédito and', 'woocommerce-mercadopago'),
            __('choose the number of installments', 'woocommerce-mercadopago')
        );

        $checkoutStepTwo = sprintf(
            '<b>%s</b> %s.',
            __('Confirm your payment,', 'woocommerce-mercadopago'),
            __('which is credited right away and is 100% protected', 'woocommerce-mercadopago')
        );

        $checkoutStepThree = sprintf(
            '<b>%s</b> %s.',
            __('Pay month by month', 'woocommerce-mercadopago'),
            __('from the Mercado Pago app with your preferred payment method', 'woocommerce-mercadopago')
        );

        return [
            'checkout_step_one'   => $checkoutStepOne,
            'checkout_step_two'   => $checkoutStepTwo,
            'checkout_step_three' => $checkoutStepThree,
        ];
    }

    /**
     * Set credits tooltip translations
     *
     * @return array
     */
    private function setCreditsTooltipTranslations(): array
    {
        $tooltipComponentOption1 = sprintf(
            '<b>%s</b> %s.',
            _x('Up to 12 installments', 'credits banner', 'woocommerce-mercadopago'),
            _x('through {credits_name}', 'credits buyer banner', 'woocommerce-mercadopago')
        );

        $tooltipComponentOption2 = sprintf(
            '<b>%s</b> %s',
            _x('Buy now, pay later', 'credits buyer banner', 'woocommerce-mercadopago'),
            _x('with Mercado Pago', 'credits buyer banner', 'woocommerce-mercadopago')
        );

        $tooltipComponentOption3 = sprintf(
            '%s <b>%s</b>.',
            _x('With {credits_name},', 'credits buyer banner', 'woocommerce-mercadopago'),
            _x('get it now and pay month by month', 'credits banner', 'woocommerce-mercadopago')
        );

        $tooltipComponentOption4 = sprintf(
            '<b>%s</b> %s.',
            _x('Pay in up to 12 installments', 'credits banner', 'woocommerce-mercadopago'),
            _x('without credit card', 'credits buyer banner', 'woocommerce-mercadopago')
        );

        return [
            'tooltip_component_option1'                 => $tooltipComponentOption1,
            'tooltip_component_option2'                 => $tooltipComponentOption2,
            'tooltip_component_option3'                 => $tooltipComponentOption3,
            'tooltip_component_option4'                 => $tooltipComponentOption4,
        ];
    }

    /**
     * Set custom checkout translations
     *
     * @return void
     */
    private function setCustomCheckoutTranslations(): void
    {
        $this->customCheckout = [
            'test_mode_title'                                     => __('Checkout Custom in Test Mode', 'woocommerce-mercadopago'),
            'test_mode_description'                               => __('Use Mercado Pago\'s payment methods without real charges. ', 'woocommerce-mercadopago'),
            'test_mode_link_text'                                 => __('See the rules for the test mode.', 'woocommerce-mercadopago'),
            'wallet_button_title'                                 => __('Pay in one tap<br>with your saved cards', 'woocommerce-mercadopago'),
            'card_number_input_label'                             => __('Card number', 'woocommerce-mercadopago'),
            'card_number_input_helper'                            => __('Fill out this field.', 'woocommerce-mercadopago'),
            'card_holder_name_input_label'                        => __('Holder name', 'woocommerce-mercadopago'),
            'card_holder_name_input_helper'                       => __('Fill it out as it appears on the card.', 'woocommerce-mercadopago'),
            'card_expiration_input_label'                         => __('Expiration', 'woocommerce-mercadopago'),
            'card_expiration_input_helper'                        => __('Fill out this field.', 'woocommerce-mercadopago'),
            'card_security_code_input_label'                      => __('Security Code', 'woocommerce-mercadopago'),
            'card_security_code_input_helper'                     => __('Fill out this field.', 'woocommerce-mercadopago'),
            'card_document_input_label'                           => __('Holder ID', 'woocommerce-mercadopago'),
            'card_document_input_helper_empty'                    => __('Fill out this field.', 'woocommerce-mercadopago'),
            'card_document_input_helper_invalid'                  => __('Type in the complete ID number.', 'woocommerce-mercadopago'),
            'card_document_input_helper_wrong'                    => __('Type in a valid ID.', 'woocommerce-mercadopago'),
            'card_installments_label'                             => _x('Installments', 'card checkout', 'woocommerce-mercadopago'),
            'card_issuer_input_label'                             => __('Issuer', 'woocommerce-mercadopago'),
            'card_installments_interest_text'                     => __('If there is any interest, it will be applied and charged by your bank.', 'woocommerce-mercadopago'),
            'placeholders_installments'                           => __('Select an option', 'woocommerce-mercadopago'),
            'placeholders_card_expiration_date'                   => __('MM/YY', 'woocommerce-mercadopago'),
            'placeholders_issuer'                                 => __('Issuer', 'woocommerce-mercadopago'),
            'cvv_hint_back'                                       => __('on the back', 'woocommerce-mercadopago'),
            'cvv_hint_front'                                      => __('on the front', 'woocommerce-mercadopago'),
            'cvv_text'                                            => __('digits', 'woocommerce-mercadopago'),
            'input_helper_message_invalid_type'                   => __('Fill out this field.', 'woocommerce-mercadopago'),
            'input_helper_message_invalid_length'                 => __('Type in the entire number.', 'woocommerce-mercadopago'),
            'input_helper_message_invalid_value'                  => __('Type in a valid number.', 'woocommerce-mercadopago'),
            'input_helper_message_card_holder_name_221'           => __('Fill it out as it appears on the card.', 'woocommerce-mercadopago'),
            'input_helper_message_card_holder_name_316'           => __('Enter only letters and numbers.', 'woocommerce-mercadopago'),
            'input_helper_message_expiration_date_invalid_type'   => __('Fill out this field.', 'woocommerce-mercadopago'),
            'input_helper_message_expiration_date_invalid_length' => __('Type in the complete date.', 'woocommerce-mercadopago'),
            'input_helper_message_expiration_date_invalid_value'  => __('Type in a valid date.', 'woocommerce-mercadopago'),
            'input_helper_message_security_code_invalid_type'     => __('Fill out this field.', 'woocommerce-mercadopago'),
            'input_helper_message_security_code_invalid_length'   => __('Type in the complete code.', 'woocommerce-mercadopago'),
            'title_installment_cost'                              => __('Cost of installments', 'woocommerce-mercadopago'),
            'title_installment_total'                             => __('Total with installments', 'woocommerce-mercadopago'),
            'text_installments'                                   => __('installments of', 'woocommerce-mercadopago'),
            'wallet_button_order_receipt_title'                   => __('Pay with Mercado Pago', 'woocommerce-mercadopago'),
            'cancel_url_text'                                     => __('Cancel order', 'woocommerce-mercadopago'),
            'message_error_amount'                                => __('There was an error. Please try again in a few minutes.', 'woocommerce-mercadopago'),
            'installments_error_invalid_amount'                   => __('This amount does not allow payments by credit card, we recommend paying with another method or changing the contents of your cart.', 'woocommerce-mercadopago'),
            'default_error_message'                               => __('Something went wrong, we recommend trying again or paying with another method.', 'woocommerce-mercadopago'),
            'interest_free_option_text'                           => _x('interest-free installments', 'card checkout installment option', 'woocommerce-mercadopago'),
            'installments_required'                               => __('Select an option.', 'woocommerce-mercadopago'),
            'security_code_placeholder_text_3_digits'             => __('E.g.: 123', 'woocommerce-mercadopago'),
            'security_code_placeholder_text_4_digits'             => __('E.g.: 1234', 'woocommerce-mercadopago'),
            'security_code_tooltip_text_3_digits'                 => __('It’s a 3 digit number. You can find it on the back of your card or on the app of your bank or digital wallet.', 'woocommerce-mercadopago'),
            'security_code_tooltip_text_4_digits'                 => __('It’s a 4 digit number. You can find it on the front of your card or on the app of your bank or digital wallet.', 'woocommerce-mercadopago'),
            'placeholders_cardholder_name'                        => __('E.g.: Mary Jackson', 'woocommerce-mercadopago'),
            'account_money_text'                                  => __('Account Money', 'woocommerce-mercadopago'),
            'mercado_pago_card_name'                              => __('Mercado Pago Prepaid Card', 'woocommerce-mercadopago'),
            'mercado_pago_credit_card_name'                       => __('Mercado Pago Credit Card', 'woocommerce-mercadopago'),
            'card_number_validation_error'                        => __('Invalid card number. Please check the information provided.', 'woocommerce-mercadopago'),
            'locale'                                              => SdkLocale::fromStoreLocale(apply_filters('plugin_locale', get_locale(), 'woocommerce-mercadopago')),
            'card_holder_input_helper_info'                       => __('As it spelled on the card.', 'woocommerce-mercadopago'),
            'accepted_cards_label'                                => __('You can pay with card', 'woocommerce-mercadopago'),
            'detected_card_label'                                 => __('Card', 'woocommerce-mercadopago'),
            'card_number_instruction'                             => __('Enter the {digits} numbers on your card.', 'woocommerce-mercadopago'),
            'card_expiration_instruction'                         => __('Enter two digits for the month and two digits for the year.', 'woocommerce-mercadopago'),
            'security_code_instruction'                           => __('Enter your {digits} digit code.', 'woocommerce-mercadopago'),
            'card_document_instruction_range'                     => __('Enter between {min} and {max} digits for your ID number.', 'woocommerce-mercadopago'),
            'card_document_instruction_fixed'                     => __('Enter the {digits} digits of your ID number.', 'woocommerce-mercadopago'),
            'months_abbreviated' => [
                'jan' => __('Jan', 'woocommerce-mercadopago'),
                'feb' => __('Feb', 'woocommerce-mercadopago'),
                'mar' => __('Mar', 'woocommerce-mercadopago'),
                'apr' => __('Apr', 'woocommerce-mercadopago'),
                'may' => __('May', 'woocommerce-mercadopago'),
                'jun' => __('June', 'woocommerce-mercadopago'),
                'jul' => __('July', 'woocommerce-mercadopago'),
                'aug' => __('Aug', 'woocommerce-mercadopago'),
                'sep' => __('Sept', 'woocommerce-mercadopago'),
                'oct' => __('Oct', 'woocommerce-mercadopago'),
                'nov' => __('Nov', 'woocommerce-mercadopago'),
                'dec' => __('Dec', 'woocommerce-mercadopago'),
            ],
            'mlb_installment_debit_auto_text' => __('The payment will be debited automatically from your Mercado Pago account. Make sure to have available balance on the due date.', 'woocommerce-mercadopago'),
            'interest_rate_mlb_text' => __('Interest rate', 'woocommerce-mercadopago'),
            'per_month' => __('per month and', 'woocommerce-mercadopago'),
            'per_year' => __('per year', 'woocommerce-mercadopago'),
            'effective_total_cost_mlb_text' => __('Total effective cost', 'woocommerce-mercadopago'),
            'iof_mlb_text' => __('Tax on Financial Transactions (IOF)', 'woocommerce-mercadopago'),
            'borrowed_amount_mlb_text' => __('Total amount borrowed', 'woocommerce-mercadopago'),
            'cat_mlm_text' => __('APR', 'woocommerce-mercadopago'),
            'no_iva_text' => __('excluding VAT', 'woocommerce-mercadopago'),
            'tna_mlm_text' => __('Annual interest rate', 'woocommerce-mercadopago'),
            'system_amortization_mlm_text' => __('French amortization system with a fixed final monthly installment', 'woocommerce-mercadopago'),
            'cftea_mla_text' => __('EIR', 'woocommerce-mercadopago'),
            'tna_mla_text' => __('NAR', 'woocommerce-mercadopago'),
            'tea_mla_text' => __('EAR', 'woocommerce-mercadopago'),
            'fixed_rate_text' => __('Fixed rate', 'woocommerce-mercadopago'),
            'mercadopago_privacy_policy'                          => _x('Learn more about&nbsp;<a href="{link}" target="_blank">how we protect your privacy</a>.', 'card checkout', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Set Super Token checkout translations
     *
     * @return void
     */
    private function setSuperTokenCheckoutTranslations(): void
    {
        $this->superTokenCheckout = [
            'payment_methods_list_text'                         => _x('Saved payment methods', 'super token', 'woocommerce-mercadopago'),
            'payment_methods_list_alt_text'                     => _x('Saved payment methods in your Mercado Pago account.', 'super token', 'woocommerce-mercadopago'),
            'last_digits_text'                                  => _x('ending in', 'super token', 'woocommerce-mercadopago'),
            'new_card_text'                                     => _x('New card', 'super token', 'woocommerce-mercadopago'),
            'saved_cards_title'                                 => _x('Saved cards', 'super token', 'woocommerce-mercadopago'),
            'saved_card_title'                                  => _x('Saved card', 'super token', 'woocommerce-mercadopago'),
            'mp_methods_title'                                  => _x('You can also use', 'super token', 'woocommerce-mercadopago'),
            'account_money_balance_text'                        => _x('Enough to pay for this purchase.', 'super token', 'woocommerce-mercadopago'),
            'saved_payment_method_title'                        => _x('Saved payment method', 'super token', 'woocommerce-mercadopago'),
            'account_money_wallet_with_investment_text'         => _x('Balance in Mercado Pago Wallet + Generating returns in GBM', 'super token', 'woocommerce-mercadopago'),
            'account_money_wallet_text'                         => _x('Balance in Mercado Pago Wallet', 'super token', 'woocommerce-mercadopago'),
            'account_money_investment_text'                     => _x('Balance generating returns in GBM through Mercado Pago', 'super token', 'woocommerce-mercadopago'),
            'account_money_available_text'                      => _x('Money available at Mercado Pago', 'super token', 'woocommerce-mercadopago'),
            'interest_free_part_one_text'                       => _x('Up to', 'super token', 'woocommerce-mercadopago'),
            'interest_free_part_two_text'                       => _x('interest-free installments', 'super token', 'woocommerce-mercadopago'),
            'interest_free_option_text'                         => _x('interest-free installments', 'super token installment option', 'woocommerce-mercadopago'),
            'installments_required'                             => _x('Select an option.', 'super token', 'woocommerce-mercadopago'),
            'card_installments_label'                           => _x('Installments', 'super token', 'woocommerce-mercadopago'),
            'card_installments_interest_text'                   => _x('If there is any interest, it will be applied and charged by your bank.', 'super token', 'woocommerce-mercadopago'),
            'placeholders_issuer'                               => _x('Issuer', 'super token', 'woocommerce-mercadopago'),
            'placeholders_installments'                         => _x('Select an option', 'super token', 'woocommerce-mercadopago'),
            'placeholders_card_expiration_date'                 => _x('MM/YY', 'super token', 'woocommerce-mercadopago'),
            'security_code_input_title_text'                    => _x('Security code', 'super token', 'woocommerce-mercadopago'),
            'security_code_placeholder_text_3_digits'           => _x('E.g.: 123', 'super token', 'woocommerce-mercadopago'),
            'security_code_placeholder_text_4_digits'           => _x('E.g.: 1234', 'super token', 'woocommerce-mercadopago'),
            'security_code_tooltip_text_3_digits'               => _x('It’s a 3 digit number. You can find it on the back of your card or on the app of your bank or digital wallet.', 'super token', 'woocommerce-mercadopago'),
            'security_code_tooltip_text_4_digits'               => _x('It’s a 4 digit number. You can find it on the front of your card or on the app of your bank or digital wallet.', 'super token', 'woocommerce-mercadopago'),
            'security_code_error_message_text'                  => _x('Security code is required', 'super token', 'woocommerce-mercadopago'),
            'input_helper_message_security_code_invalid_type'   => _x('Fill out this field.', 'super token', 'woocommerce-mercadopago'),
            'input_helper_message_security_code_invalid_length' => _x('Type in the complete code.', 'super token', 'woocommerce-mercadopago'),
            'consumer_credits_due_date'                         => _x('The first installment <b>is due on</b>', 'super token', 'woocommerce-mercadopago'),
            'cae_mlc_text'                                      => _x('CAE', 'super token', 'woocommerce-mercadopago'),
            'interest_rate_mlc_text'                            => _x('Monthly interest rate', 'super token', 'woocommerce-mercadopago'),
            'total_cost_mlc_text'                               => _x('Total cost of credit', 'super token', 'woocommerce-mercadopago'),
            'mercadopago_privacy_policy'                        => _x('Learn more about&nbsp;<a href="{link}" target="_blank" rel="noopener noreferrer">how we protect your privacy</a>.', 'super token', 'woocommerce-mercadopago'),
            'update_security_code_with_retry_error_text'        => _x('The payment could not be completed. Please try again or pay with another method.', 'super token', 'woocommerce-mercadopago'),
            'update_security_code_no_retry_error_text'          => _x('The payment could not be completed. Please pay with another method.', 'super token', 'woocommerce-mercadopago'),
            'authorize_payment_method_with_retry_error_text'    => _x('It was not possible to validate your identity. Please try again or pay with another method.', 'super token', 'woocommerce-mercadopago'),
            'authorize_payment_method_no_retry_error_text'      => _x('It was not possible to validate your identity. Please pay with another method.', 'super token', 'woocommerce-mercadopago'),
            'select_payment_method_error_text'                  => _x('Select a payment method to complete your purchase.', 'super token', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Set pix checkout translations
     *
     * @return void
     */
    private function setPixCheckoutTranslations(): void
    {
        $this->pixCheckout = [
            'test_mode_title'                  => __('Pix in Test Mode', 'woocommerce-mercadopago'),
            'test_mode_description'            => __('You can test the flow to generate a code, but you cannot finalize the payment.', 'woocommerce-mercadopago'),
            'pix_template_title'               => __('Pay instantly', 'woocommerce-mercadopago'),
            'pix_template_subtitle'            => __('By confirming your purchase, we will show you a code to make the payment.', 'woocommerce-mercadopago'),
            'pix_template_alt'                 => __('Pix logo', 'woocommerce-mercadopago'),
            'terms_and_conditions_description' => __('By continuing, you agree to our', 'woocommerce-mercadopago'),
            'terms_and_conditions_link_text'   => __('Terms and conditions', 'woocommerce-mercadopago'),
            'smart_pix_selected_account_text'  => __('Sufficient balance for this purchase.', 'woocommerce-mercadopago'),
            'smart_pix_processing_message'     => __('We are processing your Pix via Open Finance payment. Your order remains pending until the payment is confirmed.', 'woocommerce-mercadopago'),
            'expiration_date_text'             => __('Code valid for ', 'woocommerce-mercadopago'),
            'title_purchase_pix'               => __('Now you just need to pay with Pix to finalize your purchase', 'woocommerce-mercadopago'),
            'title_how_to_pay'                 => __('How to pay with Pix:', 'woocommerce-mercadopago'),
            'step_one'                         => __('Go to your bank\'s app or website', 'woocommerce-mercadopago'),
            'step_two'                         => __('Search for the option to pay with Pix', 'woocommerce-mercadopago'),
            'step_three'                       => __('Scan the QR code or Pix code', 'woocommerce-mercadopago'),
            'step_four'                        => __('Done! You will see the payment confirmation', 'woocommerce-mercadopago'),
            'text_amount'                      => __('Value: ', 'woocommerce-mercadopago'),
            'text_scan_qr'                     => __('Scan the QR code:', 'woocommerce-mercadopago'),
            'text_time_qr_one'                 => __('Code valid for ', 'woocommerce-mercadopago'),
            'text_description_qr'              => __('If you prefer, you can pay by copying and pasting the following code', 'woocommerce-mercadopago'),
            'text_button'                      => __('Copy code', 'woocommerce-mercadopago'),
            'customer_not_paid'                => __('Mercado Pago: The customer has not paid yet.', 'woocommerce-mercadopago'),
            'congrats_title'                   => __('Mercado Pago: Now you just need to pay with Pix to finalize your purchase.', 'woocommerce-mercadopago'),
            'congrats_subtitle'                => __('Scan the QR code below or copy and paste the code into your bank\'s application.', 'woocommerce-mercadopago'),
            'message_error_amount'             => __('There was an error. Please try again in a few minutes.', 'woocommerce-mercadopago'),
            'approved_template_title'          => __('Payment Approved', 'woocommerce-mercadopago'),
            'approved_template_description'    => __('Your payment with PIX has been successfully approved.', 'woocommerce-mercadopago'),
            'smart_pix_status_processing_title'              => __('We are processing your payment', 'woocommerce-mercadopago'),
            'smart_pix_status_processing_description'        => __('This may take a few seconds', 'woocommerce-mercadopago'),
            'smart_pix_status_finalizing_description'        => __('Finalizing your payment', 'woocommerce-mercadopago'),
            'smart_pix_status_delayed_description'           => __('We are still processing your payment', 'woocommerce-mercadopago'),
            'smart_pix_status_waiting_description'           => __('Your payment is still being processed', 'woocommerce-mercadopago'),
            'smart_pix_status_long_wait_description'         => __('Confirmation may take up to 15 minutes. Check the status in the store\'s orders.', 'woocommerce-mercadopago'),
            'smart_pix_status_timeout_description'           => __('Your payment is still being processed. Check your order status again later.', 'woocommerce-mercadopago'),
            'smart_pix_status_approved_title'                => __('Your payment was approved', 'woocommerce-mercadopago'),
            'smart_pix_status_approved_description'          => __('We have updated your order status.', 'woocommerce-mercadopago'),
            'smart_pix_status_rejected_title'                => __('We could not process your payment', 'woocommerce-mercadopago'),
            'smart_pix_status_rejected_description'          => __('Make a new purchase with another payment method.', 'woocommerce-mercadopago'),
            'smart_pix_status_insufficient_title'            => __('Insufficient balance', 'woocommerce-mercadopago'),
            'smart_pix_status_limit_title'                   => __('Pix limit reached', 'woocommerce-mercadopago'),
            'smart_pix_status_alternative_description'       => __('Make a new purchase with another account or payment method.', 'woocommerce-mercadopago'),
            'smart_pix_status_new_purchase'                  => __('Make a new purchase', 'woocommerce-mercadopago'),
            'smart_pix_status_cancelled_title'               => __('Your payment was cancelled', 'woocommerce-mercadopago'),
            'smart_pix_status_cancelled_description'         => __('The order was cancelled. Check your orders on the website or contact the store.', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Set pix checkout translations
     *
     * @return void
     */
    private function setYapeCheckoutTranslations(): void
    {
        $this->yapeCheckout = [
            'test_mode_title'                  => __('Yape in Test Mode', 'woocommerce-mercadopago'),
            'test_mode_link_text'              => __('See the rules for the test mode.', 'woocommerce-mercadopago'),
            'test_mode_description'            => __('You can test the flow to generate a code, but you cannot finalize the payment.', 'woocommerce-mercadopago'),
            'terms_and_conditions_description' => __('By continuing, you agree to our', 'woocommerce-mercadopago'),
            'yape_input_field_label'           => __('Cell phone linked to Yape', 'woocommerce-mercadopago'),
            'terms_and_conditions_link_text'   => __('Terms and conditions', 'woocommerce-mercadopago'),
            'checkout_notice_message'          => __('Verify in Yape that the option "Compra por internet" is activated and that the daily limit is enough.', 'woocommerce-mercadopago'),
            'yape_title'                       => __('Pay with Yape in a few minutes', 'woocommerce-mercadopago'),
            'yape_subtitle'                    => __('Fill out the following details and confirm your purchase.', 'woocommerce-mercadopago'),
            'input_code_label'                 => __('Approval code', 'woocommerce-mercadopago'),
            'footer_text'                      => __('Processed by Mercado Pago', 'woocommerce-mercadopago'),
            'yape_tooltip_text'                => __('The code is available in the Yape app menu.', 'woocommerce-mercadopago'),
            'yape_input_code_error_message1'   => __('Enter the entire number.', 'woocommerce-mercadopago'),
            'yape_input_code_error_message2'   => __('Fill out this field.', 'woocommerce-mercadopago'),
            'yape_phone_number_error_message1' => __('Enter the entire number.', 'woocommerce-mercadopago'),
            'yape_phone_number_error_message2' => __('Fill out this field.', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Set pix checkout translations
     *
     * @return void
     */
    private function setOrderStatusTranslations(): void
    {
        $this->orderStatus = [
            'smart_transfer' => __('Pix via Open Finance', 'woocommerce-mercadopago'),
            'payment_approved' => __('Payment approved.', 'woocommerce-mercadopago'),
            'pending_pix'      => __('Waiting for the Pix payment.', 'woocommerce-mercadopago'),
            'pending_ticket'   => __('Waiting for the ticket payment.', 'woocommerce-mercadopago'),
            'pending'          => __('The customer has not made the payment yet.', 'woocommerce-mercadopago'),
            'in_process'       => __('Payment is pending review.', 'woocommerce-mercadopago'),
            'rejected'         => __('Payment was declined. The customer can try again.', 'woocommerce-mercadopago'),
            'refunded'         => __('Payment was returned to the customer.', 'woocommerce-mercadopago'),
            'partial_refunded' => __('The payment was partially returned to the customer. the amount refunded was : ', 'woocommerce-mercadopago'),
            'cancelled'        => __('Payment was canceled.', 'woocommerce-mercadopago'),
            'in_mediation'     => __('The payment is in mediation or the purchase was unknown by the customer.', 'woocommerce-mercadopago'),
            'charged_back'     => __('The payment is in mediation or the purchase was unknown by the customer.', 'woocommerce-mercadopago'),
            'validate_order_1' => __('The payment', 'woocommerce-mercadopago'),
            'validate_order_2' => __('was notified by Mercado Pago with status', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Set checkout ticket translations
     *
     * @return void
     */
    private function setTicketCheckoutTranslations(): void
    {
        $this->ticketCheckout = [
            'test_mode_title'                         => __('Offline Methods in Test Mode', 'woocommerce-mercadopago'),
            'test_mode_description'                   => __('You can test the flow to generate an invoice, but you cannot finalize the payment.', 'woocommerce-mercadopago'),
            'test_mode_link_text'                     => __('See the rules for the test mode.', 'woocommerce-mercadopago'),
            'input_document_label'                    => __('Holder ID', 'woocommerce-mercadopago'),
            'input_document_helper_empty'             => __('Please complete this field.', 'woocommerce-mercadopago'),
            'input_document_helper_invalid'           => __('Please enter the full ID number.', 'woocommerce-mercadopago'),
            'input_document_helper_wrong'             => __('Please enter a valid ID.', 'woocommerce-mercadopago'),
            'ticket_text_label'                       => __('Select your payment method', 'woocommerce-mercadopago'),
            'input_table_button'                      => __('more options', 'woocommerce-mercadopago'),
            'input_helper_label'                      => __('Select a payment method.', 'woocommerce-mercadopago'),
            'terms_and_conditions_description'        => __('By continuing, you agree to our', 'woocommerce-mercadopago'),
            'terms_and_conditions_link_text'          => __('Terms and conditions', 'woocommerce-mercadopago'),
            'print_ticket_label'                      => __('Great, we processed your purchase order. Complete the payment with ticket so that we finish approving it.', 'woocommerce-mercadopago'),
            'print_ticket_link'                       => __('Print ticket', 'woocommerce-mercadopago'),
            'paycash_concatenator'                    => __(' and ', 'woocommerce-mercadopago'),
            'congrats_title'                          => __('To print the ticket again click', 'woocommerce-mercadopago'),
            'congrats_subtitle'                       => __('here', 'woocommerce-mercadopago'),
            'customer_not_paid'                       => __('Mercado Pago: The customer has not paid yet.', 'woocommerce-mercadopago'),
            'message_error_amount'                    => __('There was an error. Please try again in a few minutes.', 'woocommerce-mercadopago'),
            'billing_data_title'                      => __('Enter payment details', 'woocommerce-mercadopago'),
            'billing_data_checkbox_label'             => __('Use delivery details.', 'woocommerce-mercadopago'),
            'billing_data_postalcode_label'           => __('ZIP code', 'woocommerce-mercadopago'),
            'billing_data_postalcode_placeholder'     => __('E.g.: 01310-200', 'woocommerce-mercadopago'),
            'billing_data_postalcode_error_empty'     => __('Please complete this field.', 'woocommerce-mercadopago'),
            'billing_data_postalcode_error_partial'   => __('Please enter the full ZIP code.', 'woocommerce-mercadopago'),
            'billing_data_postalcode_error_invalid'   => __('Please enter a valid ZIP code.', 'woocommerce-mercadopago'),
            'billing_data_state_label'                => __('State', 'woocommerce-mercadopago'),
            'billing_data_state_placeholder'          => __('Select a state', 'woocommerce-mercadopago'),
            'billing_data_state_error_unselected'     => __('Please select an option.', 'woocommerce-mercadopago'),
            'billing_data_city_label'                 => __('City', 'woocommerce-mercadopago'),
            'billing_data_city_placeholder'           => __('E.g.: São Paulo', 'woocommerce-mercadopago'),
            'billing_data_city_error_empty'           => __('Please complete this field.', 'woocommerce-mercadopago'),
            'billing_data_city_error_invalid'         => __('Please enter the full name of the city.', 'woocommerce-mercadopago'),
            'billing_data_neighborhood_label'         => __('Neighborhood', 'woocommerce-mercadopago'),
            'billing_data_neighborhood_placeholder'   => __('E.g.: Jardim das flores', 'woocommerce-mercadopago'),
            'billing_data_neighborhood_error_empty'   => __('Please complete this field.', 'woocommerce-mercadopago'),
            'billing_data_neighborhood_error_invalid' => __('Please enter the full neighborhood name.', 'woocommerce-mercadopago'),
            'billing_data_address_label'              => __('Address', 'woocommerce-mercadopago'),
            'billing_data_address_placeholder'        => __('E.g.: Avenida das Flores', 'woocommerce-mercadopago'),
            'billing_data_address_error_empty'        => __('Please complete this field.', 'woocommerce-mercadopago'),
            'billing_data_address_error_invalid'      => __('Please enter the full address.', 'woocommerce-mercadopago'),
            'billing_data_address_comp_label'         => __('Complement (optional)', 'woocommerce-mercadopago'),
            'billing_data_address_comp_placeholder'   => __('E.g.: Apartament 52 block C', 'woocommerce-mercadopago'),
            'billing_data_number_label'               => __('Number', 'woocommerce-mercadopago'),
            'billing_data_number_placeholder'         => __('E.g.: 148', 'woocommerce-mercadopago'),
            'billing_data_number_toggle_label'        => __('No number', 'woocommerce-mercadopago'),
            'billing_data_number_error_empty'         => __('Please complete this field.', 'woocommerce-mercadopago'),
            'billing_data_number_error_invalid'       => __('Please enter a valid number.', 'woocommerce-mercadopago'),
        ];
    }


    /**
     * Set checkout pse translations
     *
     * @return void
     */
    private function setPseCheckoutTranslations(): void
    {
        $this->pseCheckout = [
            'test_mode_title'                  => __('Checkout PSE in Test Mode', 'woocommerce-mercadopago'),
            'test_mode_description'            => __('You can test the flow to generate a payment with PSE', 'woocommerce-mercadopago'),
            'test_mode_link_text'              => __('See the rules for the test mode.', 'woocommerce-mercadopago'),
            'input_document_label'             => __('Holder ID', 'woocommerce-mercadopago'),
            'input_document_helper_empty'      => __('Please complete this field.', 'woocommerce-mercadopago'),
            'input_document_helper_invalid'    => __('Please enter the full ID number.', 'woocommerce-mercadopago'),
            'input_document_helper_wrong'      => __('Please enter a valid ID.', 'woocommerce-mercadopago'),
            'pse_text_label'                   => __('Select where you want to pay', 'woocommerce-mercadopago'),
            'input_table_button'               => __('more options', 'woocommerce-mercadopago'),
            'person_type_label'                => __('Person type ', 'woocommerce-mercadopago'),
            'financial_institutions_label'     => __('Financial institution', 'woocommerce-mercadopago'),
            'financial_institutions_helper'    => __('Select the financial institution', 'woocommerce-mercadopago'),
            'financial_placeholder'            => __('Select the institution', 'woocommerce-mercadopago'),
            'customer_not_paid'                => __('Mercado Pago: The customer has not paid yet.', 'woocommerce-mercadopago'),
            'terms_and_conditions_description' => __('By continuing, you agree to our', 'woocommerce-mercadopago'),
            'terms_and_conditions_link_text'   => __('Terms and conditions', 'woocommerce-mercadopago'),
            'message_error_amount'             => __('There was an error. Please try again in a few minutes.', 'woocommerce-mercadopago'),

        ];
    }

    /**
     * Set common messages translations
     *
     * @return void
     */
    private function setCommonMessagesTranslations(): void
    {
        $this->commonMessages = [
            'cho_default_error'                        => __('A problem was occurred when processing your payment. Please, try again.', 'woocommerce-mercadopago'),
            'cho_form_error'                           => _x('<strong>Your payment was declined because something went wrong</strong><br>Please make sure all the information was entered correctly.', 'card checkout', 'woocommerce-mercadopago'),
            'missing_credentials_at_payment'           => __('This payment method is temporarily unavailable. Please choose another option or contact the store.', 'woocommerce-mercadopago'),
            'smart_pix_unavailable'                    => __('Pix via Open Finance is temporarily unavailable. Please choose another payment option.', 'woocommerce-mercadopago'),
            'smart_pix_processing_failed'              => __('We could not process your payment. Try again or use another payment method.', 'woocommerce-mercadopago'),
            'smart_pix_existing_pix'                   => __('There is already a pending payment for this order. To change the payment method, contact the store.', 'woocommerce-mercadopago'),
            'smart_pix_rejected'                       => __('We could not complete the payment. Choose another payment method.', 'woocommerce-mercadopago'),
            'smart_pix_insufficient_balance'           => __('Insufficient balance in this account. Choose another account or payment method.', 'woocommerce-mercadopago'),
            'smart_pix_limit_exceeded'                 => __('This amount exceeds the daily limit. Choose another account or payment method.', 'woocommerce-mercadopago'),
            'cho_see_order_form'                       => __('See your order form', 'woocommerce-mercadopago'),
            'cho_payment_declined'                     => __('Your payment was declined. You can try again.', 'woocommerce-mercadopago'),
            'cho_button_try_again'                     => __('Click to try again', 'woocommerce-mercadopago'),
            'cho_accredited'                           => __('That\'s it, payment accepted!', 'woocommerce-mercadopago'),
            'cho_payment_processing_check_status'     => __('Your payment is still being processed. Check your order status again later.', 'woocommerce-mercadopago'),
            'cho_pending_contingency'                  => __('We are processing your payment. In less than an hour we will send you the result by email.', 'woocommerce-mercadopago'),
            'cho_pending_review_manual'                => __('We are processing your payment. In less than 2 days we will send you by email if the payment has been approved or if additional information is needed.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_bad_filled_card_number'   => __('Check the card number.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_bad_filled_date'          => __('Check the expiration date.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_bad_filled_other'         => __('Check the information provided.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_bad_filled_security_code' => __('Check the informed security code.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_card_error'               => __('Your payment cannot be processed.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_blacklist'                => __('Your payment cannot be processed.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_call_for_authorize'       => __('You must authorize payments for your orders.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_card_disabled'            => __('Contact your card issuer to activate it. The phone is on the back of your card.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_duplicated_payment'       => __('You have already made a payment of this amount. If you have to pay again, use another card or other method of payment.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_high_risk'                => __('Your payment was declined. Please select another payment method. It is recommended in cash.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_insufficient_amount'      => __('Your payment does not have sufficient funds.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_invalid_installments'     => __('Payment cannot process the selected fee.', 'woocommerce-mercadopago'),
            'cho_cc_rejected_max_attempts'             => __('You have reached the limit of allowed attempts. Choose another card or other payment method.', 'woocommerce-mercadopago'),
            'cho_default'                              => __('This payment method cannot process your payment.', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Set rejected payment messages translations for buyer
     *
     * @return void
     */
    private function setbuyerRefusedMessagesTranslations(): void
    {
        $this->buyerRefusedMessages = [
            'buyer_cc_rejected_call_for_authorize'          => _x('<strong>Your bank needs you to authorize the payment</strong><br>Please call the telephone number on your card or pay with another method.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_high_risk'                   => _x('<strong>For safety reasons, your payment was declined</strong><br>We recommended paying with your usual payment method and device for online purchases.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_rejected_high_risk'                      => _x('<strong>For safety reasons, your payment was declined</strong><br>We recommended paying with your usual payment method and device for online purchases.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_bad_filled_other'            => _x('<strong>One or more card details were entered incorrectly</strong><br>Please enter them again as they appear on the card to complete the payment.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_bad_filled_security_code'    => _x('<strong>One or more card details were entered incorrectly</strong><br>Please enter them again as they appear on the card to complete the payment.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_bad_filled_date'             => _x('<strong>One or more card details were entered incorrectly</strong><br>Please enter them again as they appear on the card to complete the payment.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_bad_filled_card_number'      => _x('<strong>One or more card details were entered incorrectly</strong><br>Please enter them again as they appear on the card to complete the payment.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_insufficient_amount'         => _x('<strong>Your credit card has no available limit</strong><br>Please pay using another card or choose another payment method.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_insufficient_amount'                     => _x('<strong>Your debit card has insufficient funds</strong><br>Please pay using another card or choose another payment method.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_invalid_installments'        => _x('<strong>Your card does not accept the number of installments selected</strong><br>Please choose a different number of installments or use a different payment method.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_card_disabled'               => _x('<strong>You need to activate your card</strong><br>Please contact your bank by calling the number on the back of your card or choose another payment method.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_max_attempts'                => _x('<strong>You reached the limit of payment attempts with this card</strong><br>Please pay using another card or choose another payment method.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_duplicated_payment'          => _x('<strong>Your payment was declined because you already paid for this purchase</strong><br>Check your card transactions to verify it.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_bank_error'                              => _x('<strong>The card issuing bank declined the payment</strong><br>We recommended paying with another payment method or contact your bank.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_other_reason'                => _x('<strong>The card issuing bank declined the payment</strong><br>We recommended paying with another payment method or contact your bank.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_rejected_by_bank'                        => _x('<strong>The card issuing bank declined the payment</strong><br>We recommended paying with another payment method or contact your bank.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_cc_rejected_blacklist'                   => _x('<strong>For safety reasons, the card issuing bank declined the payment</strong><br>We recommended paying with your usual payment method and device for online purchases.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_default'                                 => _x('<strong>Your payment was declined because something went wrong</strong><br>We recommended trying again or paying with another method.', 'card checkout', 'woocommerce-mercadopago'),
            'buyer_checkout_pro_preference_unavailable'     => self::preferenceUnavailableMessage(),
            'buyer_gift_card_redemption_unavailable'        => __('The gift card redemption could not be confirmed. Apply your gift card again at checkout or contact the store.', 'woocommerce-mercadopago'),
            'buyer_yape_default'                            => __('<strong>Yape declined your payment</strong><br>Your payment could not be processed. Please try again or choose another payment method.', 'woocommerce-mercadopago'),
            'buyer_yape_cc_rejected_call_for_authorize'     => __('<strong>Yape declined your payment</strong><br>Your payment could not be processed. You can contact Yape to find out why or try again with this or another payment method.', 'woocommerce-mercadopago'),
            'buyer_yape_cc_unsupported_unsupported'         => __('<strong>Yape declined your payment</strong><br>Your payment was rejected because something went wrong. We recommend trying again or paying with another method.', 'woocommerce-mercadopago'),
            'buyer_yape_cc_amount_rate_limit_exceeded'      => __('<strong>Yape declined your payment</strong><br>This payment exceeds your daily limit for online purchases with Yape. We recommend paying with another method or trying again tomorrow.', 'woocommerce-mercadopago'),
            'buyer_yape_cc_rejected_max_attempts'           => __('<strong>Yape declined your payment</strong><br>After three incorrect approval codes, the payment can\'t be done with Yape for your safety. Pay with another method or try again in 24 hours.', 'woocommerce-mercadopago'),
        ];
    }

    public static function preferenceUnavailableMessage(): string
    {
        return __('We could not prepare your payment. Please try again or contact the store.', 'woocommerce-mercadopago');
    }

    /**
     * Set checkout error messages translations
     *
     * @return void
     */
    private function setCheckoutErrorMessagesTranslations(): void
    {
        $this->checkoutErrorMessages = [
            'installments_required'                    => '<strong>' . _x('Choose the number of installments to complete the payment', 'card checkout', 'woocommerce-mercadopago') . '</strong>',
            'user_identification_invalid'              => _x('<strong>One or more of the buyer details were entered incorrectly</strong><br>Please check the identification number and try again.', 'card checkout', 'woocommerce-mercadopago'),
            'card_details_incorrect'                   => _x('<strong>One or more card details were entered incorrectly</strong><br>Please enter them again exactly as they appear on the card to complete the payment.', 'card checkout', 'woocommerce-mercadopago'),
            'card_not_whitelisted'                     => _x('<strong>For safety reasons, the card issuing bank declined the payment</strong><br>We recommend paying with your usual payment method and device for online purchases.', 'card checkout', 'woocommerce-mercadopago'),
            'invalid_transaction_amount'               => _x('<strong>The amount to be paid is outside the allowed limit for this payment method</strong><br>Enter an amount within the limits or use another payment method.', 'card checkout', 'woocommerce-mercadopago'),
            'coupon_invalid'                           => _x('<strong>The discount code is not valid</strong><br>Check the code you entered and try again.', 'card checkout', 'woocommerce-mercadopago'),
            'coupon_not_numeric'                       => _x('<strong>The discount amount must be a number</strong><br>Enter a valid value to continue.', 'card checkout', 'woocommerce-mercadopago'),
            'invalid_users'                            => _x('<strong>Credentials don’t match the environment</strong><br>Enter the correct test or production keys to complete the payment.', 'card checkout', 'woocommerce-mercadopago'),
            'payer_email_too_long'                     => _x('<strong>The e-mail is incorrect</strong><br>Make sure to enter it correctly to complete the payment.', 'card checkout', 'woocommerce-mercadopago'),
            'payer_email_invalid'                      => _x('<strong>The e-mail isn\'t valid for payment</strong><br>Enter another e-mail to complete the payment.', 'card checkout', 'woocommerce-mercadopago'),
            'payment_method_unavailable'               => _x('<strong>The payment method you selected is not available</strong><br>Choose another method to complete your purchase.', 'card checkout', 'woocommerce-mercadopago'),
            'api_fail'                                 => _x('<strong>Your payment was declined because something went wrong</strong><br>We recommend trying again or paying with another method.', 'card checkout', 'woocommerce-mercadopago'),
            'caller_resource_unauthorized'             => _x('<strong>Your payment was declined by the store</strong><br>Try another payment method or contact the seller.', 'card checkout', 'woocommerce-mercadopago'),
            'invalid_installments'                     => _x('<strong>Your card does not accept the number of installments selected</strong><br>Please choose a different number of installments or use a different payment method.', 'card checkout', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Set checkout error messages translations V2
     *
     * @return void
     */
    private function setCheckoutErrorMessagesTranslationsV2(): void
    {
        $this->checkoutErrorMessagesV2 = [
            'payment_generic_error'                     => _x('<strong>Your payment was declined because something went wrong</strong><br>We recommend trying again or paying with another method.', 'card checkout', 'woocommerce-mercadopago'),
            'communication_error_retry'                 => _x('<strong>Your payment was declined because something went wrong</strong><br>We recommend trying again or paying with another method.', 'card checkout', 'woocommerce-mercadopago'),
            'store_setup_error'                         => _x('<strong>Your payment was declined by the store</strong><br>Try another payment method or contact the seller.', 'card checkout', 'woocommerce-mercadopago'),
            'duplicate_payment'                         => _x('<strong>Your payment was declined because you already paid for this purchase</strong><br>Please check your card transactions to verify it.', 'card checkout', 'woocommerce-mercadopago'),
            'payment_declined_device'                   => _x('<strong>For safety reasons, your payment was declined</strong><br>We recommend paying with your usual payment method and device for online purchases.', 'card checkout', 'woocommerce-mercadopago'),
            'bank_declined_safety'                      => _x('<strong>For safety reasons, the card issuing bank declined the payment</strong><br>We recommend paying with your usual payment method and device for online purchases.', 'card checkout', 'woocommerce-mercadopago'),
            'payment_declined_safety'                   => _x('<strong>For safety reasons, your payment was declined</strong><br>We recommend paying with your usual payment method and device for online purchases. ', 'card checkout', 'woocommerce-mercadopago'),
            'payment_not_completed'                     => _x('<strong>It was not possible to complete the payment</strong><br>Please use another method to complete the purchase.', 'card checkout', 'woocommerce-mercadopago'),
            'card_no_limit'                             => _x('<strong>Your credit card has no available limit</strong><br>Choose another payment method.', 'card checkout', 'woocommerce-mercadopago'),
            'card_activation_required'                  => _x('<strong>You have to activate your card</strong><br>Please contact your bank by calling the number on the back of your card or choose another payment method.', 'card checkout', 'woocommerce-mercadopago'),
            'max_attempts_reached'                      => _x('<strong>You reached the limit of payment attempts with this card</strong><br>Please pay with another card or choose another payment method.', 'card checkout', 'woocommerce-mercadopago'),
            'bank_authorization_required'               => _x('<strong>Your bank needs you to authorize the payment</strong><br>Please call the telephone number on your card or pay with another method.', 'card checkout', 'woocommerce-mercadopago'),
            'bank_declined_payment'                     => _x('<strong>The card issuing bank declined the payment</strong><br>We recommend using another payment method or contacting your bank.', 'card checkout', 'woocommerce-mercadopago'),
            'payment_method_not_available'              => _x('<strong>The payment method you selected is not available</strong><br>Choose another method to complete your purchase.', 'card checkout', 'woocommerce-mercadopago'),
            'invalid_test_email'                        => _x('<strong>The test e-mail you entered is not valid</strong><br>Enter a valid email to complete the payment.', 'card checkout', 'woocommerce-mercadopago'),
            'invalid_email'                             => _x('<strong>The email you entered is not valid</strong><br>Enter a valid email to complete the payment.', 'card checkout', 'woocommerce-mercadopago'),
            'incorrect_card_details'                    => _x('<strong>One or more card details were entered incorrectly</strong><br>Please enter them again exactly as they appear on the card to complete the payment.', 'card checkout', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Set Super Token API error translations
     *
     * Maps ag-transaction CPP_AT error codes to localized buyer-facing messages.
     * To add a new message: add the CPP_AT key and its translation here — no other file needs to change.
     *
     * @return void
     */
    private function setSuperTokenApiErrorTranslations(): void
    {
        $this->superTokenApiErrors = [
            'CPP_AT_0103004' => _x('<strong>It wasn\'t possible to validate the payment</strong><br>Try again in a moment. If the issue persists, please contact the seller for next steps.', 'super token', 'woocommerce-mercadopago'),
            'CPP_AT_0103006' => _x('<strong>Your payment was declined due to an error</strong><br>Please try again or use a different payment method.', 'super token', 'woocommerce-mercadopago'),
            'CPP_AT_0103016' => _x('<strong>This payment method isn\'t available</strong><br>Please use a different payment method to complete your purchase.', 'super token', 'woocommerce-mercadopago'),
            'CPP_AT_0103019' => _x('<strong>Something went wrong while processing your payment</strong><br>Check if the charge appears on your card. If not, please try again or use a different payment method.', 'super token', 'woocommerce-mercadopago'),
            'CPP_AT_0103020' => _x('<strong>It wasn\'t possible to validate your card</strong><br>Check if you have available credit or use a different payment method.', 'super token', 'woocommerce-mercadopago'),
            'CPP_AT_0103021' => _x('<strong>For security reasons, your payment was declined</strong><br>We recommend using your usual payment method and device for online purchases.', 'super token', 'woocommerce-mercadopago'),
            'CPP_AT_0103045' => _x('<strong>For security reasons, your payment was declined</strong><br>We recommend using your usual payment method and device for online purchases.', 'super token', 'woocommerce-mercadopago'),
            'CPP_AT_0103058' => _x('<strong>The purchase amount exceeds the limit for this payment method</strong><br>Please use a different payment method to complete your purchase.', 'super token', 'woocommerce-mercadopago'),
            'CPP_AT_0800001' => _x('<strong>Some card details are incorrect</strong><br>Please review the information entered to complete the payment.', 'super token', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Maps codes found in the raw error chain (original_message) to localized buyer-facing messages.
     * To add a new error: add the substring key and its translation here — no other file needs to change.
     *
     * @return void
     */
    private function setSuperTokenOriginalMessageErrorTranslations(): void
    {
        $this->superTokenOriginalMessageErrors = [
            'pseudotoken_payment_method_gone' => _x('<strong>Your payment session has expired</strong><br>Please try again to complete your purchase.', 'super token', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Set credits checkout translations
     *
     * @return void
     */
    private function setCitErrorTranslations(): void
    {
        // Buyer-facing strings used by the CIT (initial subscription payment) flow.
        // Source language (en-US) here is what gettext picks up; pt-BR and es-MX
        // are filled via i18n/languages/woocommerce-mercadopago-pt.po and -es_MX.po.
        $citStrings = [
            'wcs_cit_failed_generic'   => _x('We could not activate your subscription. Please try again.', 'card checkout', 'woocommerce-mercadopago'),
            'wcs_cit_no_credential'    => __('Recurring payments credential is not configured. Please contact the store.', 'woocommerce-mercadopago'),
            'wcs_cit_missing_card'     => _x('Card data is incomplete. Please review and try again.', 'card checkout', 'woocommerce-mercadopago'),
            'wcs_cit_admin_no_token'   => __('Pre-approval access token is not configured.', 'woocommerce-mercadopago'),
            'wcs_cit_admin_bad_card'   => __('Card data is incomplete.', 'woocommerce-mercadopago'),
        ];

        // Merge into customCheckout so $this->storeTranslations consumed by CustomGateway sees them.
        $this->customCheckout = array_merge($this->customCheckout, $citStrings);
    }

    private function set3dsTranslations(): void
    {
        $this->threeDsTranslations = [
            'title_loading_3ds_frame'    => __('We are taking you to validate the card', 'woocommerce-mercadopago'),
            'title_loading_3ds_frame2'   => __('with your bank', 'woocommerce-mercadopago'),
            'text_loading_3ds_frame'     => __('We need to confirm that you are the cardholder.', 'woocommerce-mercadopago'),
            'title_loading_3ds_response' => __('We are receiving the response from your bank', 'woocommerce-mercadopago'),
            'title_3ds_frame'            => __('Complete the bank validation so your payment can be approved', 'woocommerce-mercadopago'),
            'tooltip_3ds_frame'          => __('Please keep this page open. If you close it, you will not be able to resume the validation.', 'woocommerce-mercadopago'),
            'message_3ds_declined'       => __('<b>For safety reasons, your payment was declined</b><br>We recommend paying with your usual payment method and device for online purchases.', 'woocommerce-mercadopago'),
        ];
    }

    /**
     * Subscription-related buyer-facing error messages.
     *
     * Keys are the symbolic `error` field values returned by Core P&P
     * (technical spec §4.7), plus a stable code (`CPP_TAAP_*`) and HTTP
     * fallback keys. Empty strings are intentional silent-success cases
     * (caller logs internally and shows nothing to the buyer).
     *
     * @return void
     */
    private function setSubscriptionsErrorMessagesTranslations(): void
    {
        $this->subscriptionsErrorMessages = [
            // 13 symbolic error names (spec §4.7)
            'InvalidToken'           => __('We could not process this card. Please try again.', 'woocommerce-mercadopago'),
            'PaymentRejected'        => __('Payment was declined by the card issuer.', 'woocommerce-mercadopago'),
            'ThreeDsFailed'          => __('3D Secure authentication failed. Please try another card.', 'woocommerce-mercadopago'),
            'CardCustomerMismatch'   => __('A technical error occurred. Please contact support.', 'woocommerce-mercadopago'),
            'CardExpired'            => __('The card linked to this subscription has expired. Please update the card.', 'woocommerce-mercadopago'),
            'CustomerNotFound'       => __('A technical error occurred. Please contact support.', 'woocommerce-mercadopago'),
            'SubscriptionNotFound'   => __('A technical error occurred. Please contact support.', 'woocommerce-mercadopago'),
            'PaymentMethodNotFound'  => '',
            'LastPaymentMethod'      => '',
            'CannotRemoveDefault'    => '',
            'AlreadyDefault'         => '',
            'SaveCardFailed'         => __('We could not save the card. Please try again.', 'woocommerce-mercadopago'),
            'IdempotencyKeyReused'   => __('A technical error occurred. Please contact support.', 'woocommerce-mercadopago'),

            // Stable Core P&P codes (spec §4.7 - "Códigos estáveis")
            'CPP_TAAP_0000001'       => __('We could not process this card. Please try again.', 'woocommerce-mercadopago'),
            'CPP_TAAP_0602002'       => __('We could not complete the operation. Please try another card.', 'woocommerce-mercadopago'),

            // HTTP-level fallbacks
            'http_unavailable'       => __('Service temporarily unavailable. Please try again in a moment.', 'woocommerce-mercadopago'),

            // Generic catch-all
            'generic'                => __('A technical error occurred. Please contact support.', 'woocommerce-mercadopago'),
        ];
    }
}
