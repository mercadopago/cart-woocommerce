<?php

/**
 * Fast Payments host for the Mercado Pago (Checkout Pro) row: on the Blocks checkout, and on Classic
 * and Order Pay when the card row is not on the page (basic-checkout-container.php).
 *
 * The Super Token runtime renders the saved methods into #mp-checkout-super-token-root and writes the
 * selected method into the same hidden fields as the card row (custom-checkout.php,
 * #mercadopago-utilities); basic.block.js sends them as the Super Token payment data and the other
 * checkouts post them with the form.
 *
 * @var string $amount
 * @var string|float $currency_ratio
 * @var string $fast_payments_order_pay_amount Order Pay only: the converted amount of the order
 *
 * @see \MercadoPago\Woocommerce\Gateways\BasicGateway::getFastPaymentsBlockParams()
 * @see \MercadoPago\Woocommerce\Gateways\BasicGateway::payment_fields()
 */

if (!defined('ABSPATH')) {
    exit;
}

?>
<div id="mercadopago-utilities" style="display:none;">
    <input type="hidden" id="mp-amount" value='<?php echo esc_textarea($amount); ?>' name="mercadopago_custom[amount]" data-mp-fast-payments-order-pay-amount="<?php echo esc_attr($fast_payments_order_pay_amount ?? ''); ?>"/>
    <input type="hidden" id="currency_ratio" value='<?php echo esc_textarea($currency_ratio); ?>' name="mercadopago_custom[currency_ratio]"/>
    <input type="hidden" id="paymentMethodId" name="mercadopago_custom[payment_method_id]"/>
    <input type="hidden" id="mp_checkout_type" name="mercadopago_custom[checkout_type]" value="custom"/>
    <input type="hidden" id="cardTokenId" name="mercadopago_custom[token]"/>
    <input type="hidden" id="cardInstallments" name="mercadopago_custom[installments]" value="1"/>
    <input type="hidden" id="mpCardSessionId" name="mercadopago_custom[session_id]" />
    <input type="hidden" id="paymentTypeId" name="mercadopago_custom[payment_type_id]"/>
    <input type="hidden" id="super_token_validation" name="mercadopago_custom[super_token_validation]" value="false" />
    <input type="hidden" id="authorized_pseudotoken" name="mercadopago_custom[authorized_pseudotoken]" />
</div>
