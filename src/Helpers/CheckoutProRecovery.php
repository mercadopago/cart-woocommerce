<?php

namespace MercadoPago\Woocommerce\Helpers;

use MercadoPago\Woocommerce\Exceptions\InvalidCheckoutDataException;
use Exception;
use MercadoPago\Woocommerce\Gateways\BasicGateway;
use MercadoPago\Woocommerce\Gateways\CreditsGateway;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use MercadoPago\Woocommerce\Order\CheckoutProGiftCardAmounts;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use Throwable;
use WC_Checkout;
use WC_Order;
use WC_Session;

if (!defined('ABSPATH')) {
    exit;
}

final class CheckoutProRecovery
{
    /**
     * Let WooCommerce create a fresh Classic order when PW has credited back the previous attempt.
     *
     * @param int|null $orderId A prior filter can supply the order instead of native creation.
     * @return int|null
     */
    public static function beforeClassicOrderCreation($orderId, WC_Checkout $checkout)
    {
        if ($orderId) {
            return $orderId;
        }

        /** @var \WC_Session|null $session */
        $session = WC()->session;
        /** @var \WC_Cart|null $cart */
        $cart = WC()->cart;
        if (!$session || !$cart || !self::isPreferenceSubmission($checkout, $session)) {
            return $orderId;
        }

        $previousOrderId = $session->get('order_awaiting_payment');
        if (!is_numeric($previousOrderId) || (int) $previousOrderId <= 0) {
            return $orderId;
        }

        $order = wc_get_order((int) $previousOrderId);
        if (
            !$order instanceof WC_Order
            || !$order->has_status('failed')
            || !$order->has_cart_hash($cart->get_cart_hash())
        ) {
            return $orderId;
        }

        if (CheckoutProGiftCardAmounts::retryDebitState($order) === CheckoutProGiftCardAmounts::DEBIT_UNCONFIRMED) {
            $session->set('order_awaiting_payment', null);
        }

        return $orderId;
    }

    public static function guardClassicOrderResume(int $orderId): void
    {
        /** @var WC_Session|null $session */
        $session = WC()->session;
        if (!$session || !self::isPreferenceSubmission(WC()->checkout(), $session)) {
            return;
        }

        $order = wc_get_order($orderId);
        if (!$order instanceof WC_Order || !$order->has_status('failed')) {
            return;
        }

        $debitState = CheckoutProGiftCardAmounts::retryDebitState($order);
        if ($debitState === CheckoutProGiftCardAmounts::DEBIT_NONE) {
            return;
        }

        try {
            wc_get_logger()->warning(
                sprintf('Classic checkout retry blocked by PW gift card recovery (order_id=%d, debit_state=%s).', $orderId, $debitState),
                ['source' => 'mercadopago-checkout-pro-recovery']
            );
            Datadog::getInstance()->sendEvent('woo_classic_pw_gift_card_retry_blocked', 1, null, null, [
                'debit_state' => $debitState,
            ]);
        } catch (Throwable $telemetryFailure) {
            // Preserve the checkout error if optional telemetry fails.
        }

        // WooCommerce catches the exception before removing the existing order items.
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce renders the translated preference recovery message through its notice template.
        throw new Exception(StoreTranslations::preferenceUnavailableMessage());
    }

    private static function isPreferenceSubmission(WC_Checkout $checkout, WC_Session $session): bool
    {
        // Classic checkout stores the effective selection after filtering the submitted data.
        $method = $session->get('chosen_payment_method') ?? $checkout->get_value('payment_method');

        return in_array($method, [BasicGateway::ID, CreditsGateway::ID], true)
            || ($method === CustomGateway::ID && self::isWalletButtonSubmission());
    }

    private static function isWalletButtonSubmission(): bool
    {
        if (!isset($_POST['mercadopago_custom']['checkout_type']) || !is_string($_POST['mercadopago_custom']['checkout_type'])) {
            return false;
        }

        $checkoutType = sanitize_text_field(wp_unslash($_POST['mercadopago_custom']['checkout_type']));

        return $checkoutType === CustomGateway::WALLET_BUTTON_CHECKOUT_TYPE;
    }

    public static function errorMessageKey(Exception $error): string
    {
        if ($error instanceof InvalidCheckoutDataException) {
            $reason = $error->getDetails()['preference_gift_card_reason'] ?? null;
            if (in_array($reason, ['unavailable_redemption', 'unconfirmed_redemption'], true)) {
                return 'buyer_gift_card_redemption_unavailable';
            }
            if (in_array($reason, ['balance_mismatch', 'amount_not_payable', 'no_charge_items', 'invalid_redemption'], true)) {
                return 'buyer_checkout_pro_preference_unavailable';
            }
        }

        return 'buyer_default';
    }

    public static function notice(string $message, string $messageKey, WC_Order $order, array $translations): string
    {
        if ($messageKey === 'buyer_checkout_pro_preference_unavailable') {
            // Order Pay can offer a direct payment method that does not account for the PW debit.
            return $message;
        }

        $backToCart = $messageKey === 'buyer_gift_card_redemption_unavailable';
        $url = esc_url($backToCart ? wc_get_cart_url() : $order->get_checkout_payment_url());
        if ($url === '') {
            return $message;
        }

        $label = esc_html($translations[$backToCart ? 'recovery_cart' : 'recovery_order']);
        return $message . sprintf(' <a href="%s">%s</a>', $url, $label);
    }
}
