<?php

namespace MercadoPago\Woocommerce\Hooks;

use Exception;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Gateways\AbstractGateway;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Helpers\Form;
use MercadoPago\Woocommerce\Helpers\Url;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use MercadoPago\Woocommerce\Funnel\Funnel;

if (!defined('ABSPATH')) {
    exit;
}

class Gateway
{
    public const GATEWAY_ICON_FILTER = 'woo_mercado_pago_icon';

    private Options $options;

    private Template $template;

    private Store $store;

    private Checkout $checkout;

    private StoreTranslations $translations;

    private Url $url;

    private Funnel $funnel;

    private bool $nativeToggleSyncRegistered = false;

    /**
     * Gateway constructor
     *
     * @param Options $options
     * @param Template $template
     * @param Store $store
     * @param Checkout $checkout
     * @param StoreTranslations $translations
     * @param Url $url
     * @param Funnel $funnel
     */
    public function __construct(
        Options $options,
        Template $template,
        Store $store,
        Checkout $checkout,
        StoreTranslations $translations,
        Url $url,
        Funnel $funnel
    ) {
        $this->options      = $options;
        $this->template     = $template;
        $this->store        = $store;
        $this->checkout     = $checkout;
        $this->translations = $translations;
        $this->url          = $url;
        $this->funnel       = $funnel;
    }

    /**
     * Verify if gateway is enabled and available
     *
     * @param AbstractGateway $gateway
     *
     * @return bool
     */
    public function isEnabled(AbstractGateway $gateway): bool
    {
        return $gateway->is_available();
    }

    /**
     * Register gateway on Woocommerce if it is valid
     *
     * @param string $gatewayClass
     *
     * @return void
     */
    public function registerGateway(string $gatewayClass): void
    {
        if ($gatewayClass::isAvailable()) {
            $this->store->addAvailablePaymentGateway($gatewayClass);

            add_filter('woocommerce_payment_gateways', function ($methods) use ($gatewayClass) {
                $methods[] = $gatewayClass;
                return $methods;
            });
        }
    }

    /**
     * Register gateway title
     *
     * @param AbstractGateway $gateway
     *
     * @return void
     * @throws Exception
     */
    public function registerGatewayTitle(AbstractGateway $gateway): void
    {
        add_filter('woocommerce_gateway_title', function ($title, $id) use ($gateway) {
            if (!preg_match('/woo-mercado-pago/', $id)) {
                return $title;
            }

            if ($gateway->id !== $id) {
                return $title;
            }

            if (!$this->checkout->isCheckout() && !(defined('DOING_AJAX') && DOING_AJAX)) {
                return $title;
            }

            if ($gateway->commission <= 0 && $gateway->discount <= 0) {
                return $title;
            }

            if ($this->isInvalidFeePercentage($gateway->discount)) {
                return $title;
            }

            if ($this->isInvalidFeePercentage($gateway->commission)) {
                return $title;
            }

            global $mercadopago;

            $discount   = $mercadopago->helpers->cart->calculateSubtotalWithDiscount($gateway);
            $commission = $mercadopago->helpers->cart->calculateSubtotalWithCommission($gateway);

            $title .= $this->buildTitleWithDiscountAndCommission(
                $discount,
                $commission,
                $this->translations->commonCheckout['discount_title'],
                $this->translations->commonCheckout['fee_title']
            );

            return $title;
        }, 10, 2);
    }

    /** @param mixed $percentage */
    private function isInvalidFeePercentage($percentage): bool
    {
        return !is_numeric($percentage) || $percentage > 99;
    }

    /**
     * Register available payment gateways
     *
     * @return void
     */
    public function registerAvailablePaymentGateway(): void
    {
        add_filter('woocommerce_available_payment_gateways', function ($methods) {
            return $methods;
        });
    }

    /**
     * Register update options
     *
     * @param AbstractGateway $gateway
     *
     * @return void
     */
    public function registerUpdateOptions(AbstractGateway $gateway): void
    {
        add_action('woocommerce_update_options_payment_gateways_' . $gateway->id, function () use ($gateway) {
            $gateway->init_settings();

            $postData   = $gateway->get_post_data();
            $formFields = $this->getCustomFormFields($gateway);

            foreach ($formFields as $key => $field) {
                if ($gateway->get_field_type($field) !== 'config_title') {
                    $gateway->settings[$key] = $gateway->get_field_value($key, $field, $postData);
                }
            }

            $optionKey       = $gateway->get_option_key();
            $sanitizedFields = apply_filters('woocommerce_settings_api_sanitized_fields_' . $gateway->id, $gateway->settings);

            $this->options->set($optionKey, $sanitizedFields);
            $this->emitPersistedPaymentMethodsSnapshot($gateway);
        });
    }

    /**
     * The native toggle emits this global action after its update_option attempt.
     * Other WooCommerce callers do not share that ordering, so scope it to the handler.
     */
    public function registerNativeTogglePaymentMethodsSync(): void
    {
        if ($this->nativeToggleSyncRegistered) {
            return;
        }

        $this->nativeToggleSyncRegistered = true;
        add_action('woocommerce_update_options', function () {
            $gatewayId = $this->getNativeToggleGatewayId();
            if ($gatewayId === null) {
                return;
            }

            // The native handler has already initialized this registry before updating.
            foreach (WC()->payment_gateways()->payment_gateways() as $gateway) {
                if ($gateway instanceof AbstractGateway && $this->matchesNativeToggleGateway($gateway, $gatewayId)) {
                    $this->emitPersistedPaymentMethodsSnapshot($gateway);
                    return;
                }
            }
        }, 10, 0);
    }

    /**
     * Custom's validation filter runs before persistence. Defer only when one of
     * our UI callbacks will report the final settings; preserve other callers.
     */
    public function shouldDeferPaymentMethodsUpdate(AbstractGateway $gateway): bool
    {
        if (doing_action('woocommerce_update_options_payment_gateways_' . $gateway->id)) {
            return true;
        }

        if (!$this->nativeToggleSyncRegistered) {
            return false;
        }

        $gatewayId = $this->getNativeToggleGatewayId();
        return $gatewayId !== null && $this->matchesNativeToggleGateway($gateway, $gatewayId);
    }

    private function getNativeToggleGatewayId(): ?string
    {
        if (!wp_doing_ajax() || !doing_action('wp_ajax_woocommerce_toggle_gateway_enabled')) {
            return null;
        }

        $fields = Form::sanitizedPostFields();
        if (
            ($fields['action'] ?? null) !== 'woocommerce_toggle_gateway_enabled'
            || !isset($fields['gateway_id'])
            || !is_string($fields['gateway_id'])
        ) {
            return null;
        }

        return $fields['gateway_id'];
    }

    private function matchesNativeToggleGateway(AbstractGateway $gateway, string $gatewayId): bool
    {
        return in_array($gatewayId, [$gateway->id, sanitize_title(get_class($gateway))], true);
    }

    private function emitPersistedPaymentMethodsSnapshot(AbstractGateway $gateway): void
    {
        $isSubscriptionEnabled = null;
        if ($gateway instanceof CustomGateway) {
            $settings = $this->options->get($gateway->get_option_key(), []);
            // This metadata describes the configured flag, independently of gateway/WCS availability.
            $isSubscriptionEnabled = is_array($settings) && ($settings['subscriptions_enabled'] ?? 'no') === 'yes';
        }

        $this->funnel->updateStepPaymentMethods($isSubscriptionEnabled);
    }

    /**
     * Add action for checkout tab on settings in woocommerce
     *
     * @return void
     */
    public function registerSaveCheckoutSettings(): void
    {
        if (empty($this->url->getCurrentSection())) {
            add_action('woocommerce_settings_save_checkout', function () {
                $this->funnel->updateStepPaymentMethods();
            });
        }
    }

    /**
     * Handles custom components for better integration with native hooks
     *
     * @param $gateway
     *
     * @return array
     */
    public function getCustomFormFields($gateway): array
    {
        $formFields = $gateway->get_form_fields();

        foreach ($formFields as $key => $field) {
            if ('mp_checkbox_list' === $field['type']) {
                $formFields += $this->separateCheckboxes($formFields[$key]);
                unset($formFields[$key]);
            }

            if ('mp_actionable_input' === $field['type'] && !isset($formFields[$key . '_checkbox'])) {
                $formFields[$key . '_checkbox'] = ['type' => 'checkbox'];
            }

            if ('mp_toggle_switch' === $field['type']) {
                $formFields[$key]['type'] = 'checkbox';
            }
        }

        return $formFields;
    }

    /**
     * Separates multiple exPayments checkbox into an array
     *
     * @param array $exPayments
     *
     * @return array
     */
    public function separateCheckboxes(array $exPayments): array
    {
        $paymentMethods = [];

        foreach ($exPayments['payment_method_types'] as $paymentMethodsType) {
            $paymentMethods += $this->separateCheckboxesList($paymentMethodsType['list']);
        }

        return $paymentMethods;
    }

    /**
     * Separates multiple exPayments checkbox into an array
     *
     * @param array $exPaymentsList
     *
     * @return array
     */
    public function separateCheckboxesList(array $exPaymentsList): array
    {
        $paymentMethods = [];

        foreach ($exPaymentsList as $payment) {
            $paymentMethods[$payment['id']] = $payment;
        }

        return $paymentMethods;
    }

    /**
     * Register thank you page
     *
     * @param string $id
     * @param mixed $callback
     *
     * @return void
     */
    public function registerThankYouPage(string $id, $callback): void
    {
        add_action('woocommerce_thankyou_' . $id, $callback);
    }

    /**
     * Register before thank you page
     *
     * @param mixed $callback
     *
     * @return void
     */
    public function registerBeforeThankYou($callback): void
    {
        // Static flag: all gateways share the same callback logic via getAvailablePaymentGateways(),
        // so a single registration covers all of them. Prevents 7x duplicate hook registrations.
        static $registered = false;
        if ($registered) {
            return;
        }

        // Classic themes: hook fires within the thank-you PHP template.
        // Block-based themes (e.g. Twenty Twenty-Five): woocommerce_before_thankyou is not fired.
        // Detection on wp action (query vars resolved); registration at wp_enqueue_scripts
        // priority 20 runs after prioritizeMelidataStoreScriptEarly (priority 10) so
        // wp_localize_script overwrites /checkout with /thankyou.
        add_action('woocommerce_before_thankyou', $callback);
        add_action('wp', function () use ($callback) {
            if (!is_wc_endpoint_url('order-received')) {
                return;
            }
            $orderId = absint(get_query_var('order-received'));
            if (!$orderId) {
                return;
            }
            add_action('wp_enqueue_scripts', function () use ($callback, $orderId) {
                $callback($orderId);
            }, 20);
        });

        $registered = true;
    }

    /**
     * Register after settings checkout
     *
     * @param string $name
     * @param array $args
     *
     * @return void
     */
    public function registerAfterSettingsCheckout(string $name, array $args): void
    {
        add_action('woocommerce_after_settings_checkout', function () use ($name, $args) {
            foreach ($args as $arg) {
                $this->template->getWoocommerceTemplate($name, $arg);
            }
        });
    }

    /**
     * Get gateway icon
     */
    public function getGatewayIcon(string $iconName): string
    {
        $path = $this->url->getImageAsset("icons/$iconName");
        return apply_filters(self::GATEWAY_ICON_FILTER, $path);
    }

    /**
     * Build title for gateways with discount and commission
     *
     * @param float $discount
     * @param float $commission
     * @param string $strDiscount
     * @param string $strCommission
     *
     * @return string
     */
    public function buildTitleWithDiscountAndCommission(float $discount, float $commission, string $strDiscount, string $strCommission): string
    {
        $treatedDiscount   = wp_strip_all_tags(wc_price($discount));
        $treatedCommission = wp_strip_all_tags(wc_price($commission));
        $textConcatenation = $this->translations->commonCheckout['text_concatenation'];

        if ($discount > 0 && $commission > 0) {
            return " ($strDiscount $treatedDiscount $textConcatenation $strCommission $treatedCommission)";
        }

        if ($discount > 0) {
            return " ($strDiscount $treatedDiscount)";
        }

        if ($commission > 0) {
            return " ($strCommission $treatedCommission)";
        }

        return '';
    }
}
