<?php

namespace MercadoPago\Woocommerce\Gateways;

use Exception;
use MercadoPago\Woocommerce\Order\CheckoutProGiftCardAmounts;
use MercadoPago\Woocommerce\Helpers\CheckoutProRecovery;
use MercadoPago\Woocommerce\Exceptions\InvalidCheckoutDataException;
use MercadoPago\Woocommerce\Helpers\Country;
use MercadoPago\Woocommerce\Helpers\CreditsPresentation;
use MercadoPago\Woocommerce\Helpers\Form;
use MercadoPago\Woocommerce\Hooks\Scripts;
use MercadoPago\Woocommerce\SmartPix\Adapters\Telemetry\SmartPixEnvironment;
use MercadoPago\Woocommerce\Transactions\BasicTransaction;

if (!defined('ABSPATH')) {
    exit;
}

class BasicGateway extends AbstractGateway
{
    /**
     * @const
     */
    public const ID = 'woo-mercado-pago-basic';

    /**
     * @const
     */
    public const WEBHOOK_API_NAME = 'WC_WooMercadoPago_Basic_Gateway';

    /**
     * @const
     */
    public const LOG_SOURCE = 'MercadoPago_BasicGateway';

    /**
     * Value of `mercadopago_custom[fast_payments_origin]`, posted only for a saved-method payment
     * chosen in this row (see getFastPaymentsSubmissionGateway()).
     */
    public const FAST_PAYMENTS_ORIGIN = 'cho_pro';

    /**
     * Order meta that tells a Fast Payments order paid from this row from one paid in the card row:
     * both end up under the Custom gateway with `checkout_type=super_token`.
     */
    public const FAST_PAYMENTS_ORIGIN_META = '_mp_fast_payments_origin';

    /**
     * BasicGateway constructor
     * @throws Exception
     */
    public function __construct()
    {
        parent::__construct();

        if (!$this->mercadopago->booted()) {
            return;
        }

        $this->adminTranslations = $this->mercadopago->adminTranslations->basicGatewaySettings;
        $this->storeTranslations = $this->mercadopago->storeTranslations->basicCheckout;

        $this->id        = self::ID;
        $this->icon      = $this->mercadopago->hooks->gateway->getGatewayIcon('icon-mp');
        $this->iconAdmin = $this->icon;
        $this->title     = $this->mercadopago->storeConfig->getGatewayTitle($this, $this->adminTranslations['gateway_title']);

        $this->init_form_fields();
        $this->payment_scripts($this->id);

        $this->description        = $this->adminTranslations['gateway_description'];
        $this->method_title       = $this->adminTranslations['gateway_method_title'];
        $this->method_description = $this->adminTranslations['gateway_method_description'];
        $this->discount           = (float) $this->getActionableValue('gateway_discount', 0);
        $this->commission         = (float) $this->getActionableValue('commission', 0);

        $this->mercadopago->hooks->gateway->registerUpdateOptions($this);
        $this->mercadopago->hooks->gateway->registerGatewayTitle($this);
        $this->mercadopago->hooks->gateway->registerThankyouPage($this->id, [$this, 'reconcileReturnedPreference']);

        $this->mercadopago->hooks->checkout->registerReceipt($this->id, [$this, 'renderOrderForm']);
        $this->mercadopago->hooks->endpoints->registerApiEndpoint(self::WEBHOOK_API_NAME, [$this, 'webhook']);

        $this->mercadopago->hooks->cart->registerCartCalculateFees([$this, 'registerDiscountAndCommissionFeesOnCart']);

        $this->mercadopago->helpers->currency->handleCurrencyNotices($this);
        $this->paymentMethodName = self::ID;
    }

    public function getCheckoutName(): string
    {
        return 'checkout-basic';
    }

    public function formFieldsMainSection(): array
    {
        $successUrl = $this->mercadopago->hooks->options->getGatewayOption($this, 'success_url');
        $failureUrl = $this->mercadopago->hooks->options->getGatewayOption($this, 'failure_url');
        $pendingUrl = $this->mercadopago->hooks->options->getGatewayOption($this, 'pending_url');

        return [
            'currency_conversion' => [
                'type'         => 'mp_toggle_switch',
                'title'        => $this->adminTranslations['currency_conversion_title'],
                'subtitle'     => $this->adminTranslations['currency_conversion_subtitle'],
                'default'      => 'no',
                'descriptions' => [
                    'enabled'  => $this->adminTranslations['currency_conversion_descriptions_enabled'],
                    'disabled' => $this->adminTranslations['currency_conversion_descriptions_disabled'],
                ],
            ],
            'ex_payments'  => $this->generateExPaymentsFields(),
            'installments' => [
                'type'        => 'select',
                'title'       => $this->adminTranslations['installments_title'],
                'description' => $this->adminTranslations['installments_description'],
                'default'     => '24',
                'options'     => [
                    '1'  => $this->adminTranslations['installments_options_1'],
                    '2'  => $this->adminTranslations['installments_options_2'],
                    '3'  => $this->adminTranslations['installments_options_3'],
                    '4'  => $this->adminTranslations['installments_options_4'],
                    '5'  => $this->adminTranslations['installments_options_5'],
                    '6'  => $this->adminTranslations['installments_options_6'],
                    '10' => $this->adminTranslations['installments_options_10'],
                    '12' => $this->adminTranslations['installments_options_12'],
                    '15' => $this->adminTranslations['installments_options_15'],
                    '18' => $this->adminTranslations['installments_options_18'],
                    '24' => $this->adminTranslations['installments_options_24'],
                ],
            ],
            'advanced_configuration_title' => [
                'type'  => 'title',
                'title' => $this->adminTranslations['advanced_configuration_title'],
                'class' => 'mp-subtitle-body',
            ],
            'advanced_configuration_description' => [
                'type'  => 'title',
                'title' => $this->adminTranslations['advanced_configuration_description'],
                'class' => 'mp-small-text',
            ],
            'method' => [
                'type'        => 'select',
                'title'       => $this->adminTranslations['method_title'],
                'description' => $this->adminTranslations['method_description'],
                'default'     => 'redirect',
                'options'     => [
                    'redirect' => $this->adminTranslations['method_options_redirect'],
                    'modal'    => $this->adminTranslations['method_options_modal'],
                ],
            ],
            'auto_return' => [
                'type'         => 'mp_toggle_switch',
                'title'        => $this->adminTranslations['auto_return_title'],
                'subtitle'     => $this->adminTranslations['auto_return_subtitle'],
                'default'      => 'yes',
                'descriptions' => [
                    'enabled'  => $this->adminTranslations['auto_return_descriptions_enabled'],
                    'disabled' => $this->adminTranslations['auto_return_descriptions_disabled'],
                ],
            ],
            'success_url' => [
                'type'        => 'text',
                'title'       => $this->adminTranslations['success_url_title'],
                'description' => $this->validateBackUrl($successUrl, $this->adminTranslations['success_url_description']),
            ],
            'failure_url' => [
                'type'        => 'text',
                'title'       => $this->adminTranslations['failure_url_title'],
                'description' => $this->validateBackUrl($failureUrl, $this->adminTranslations['failure_url_description']),
            ],
            'pending_url' => [
                'type'        => 'text',
                'title'       => $this->adminTranslations['pending_url_title'],
                'description' => $this->validateBackUrl($pendingUrl, $this->adminTranslations['pending_url_description']),
            ],
            'binary_mode' => [
                'type'         => 'mp_toggle_switch',
                'title'        => $this->adminTranslations['binary_mode_title'],
                'subtitle'     => $this->adminTranslations['binary_mode_subtitle'],
                'default'      => $this->adminTranslations['binary_mode_default'],
                'descriptions' => [
                    'enabled'  => $this->adminTranslations['binary_mode_descriptions_enabled'],
                    'disabled' => $this->adminTranslations['binary_mode_descriptions_disabled'],
                ],
            ],
        ];
    }

    /**
     * Register checkout scripts
     *
     * @return void
     */
    public function registerCheckoutScripts(): void
    {
        parent::registerCheckoutScripts();

        $this->mercadopago->hooks->scripts->registerCheckoutScript(
            'wc_mercadopago_sdk',
            $this->mercadopago->helpers->url->getMercadoPagoSdkUrl()
        );

        $this->registerFastPaymentsScripts();
    }

    /**
     * Fast Payments inside the Checkout Pro row: script for Classic and Order Pay, stylesheet for
     * those and the Blocks checkout (basic.block.js bundles its own controller).
     *
     * There is no plugin flag: the A/B bundle of the scripts repository decides whether an eligible
     * buyer sees the list, and without it the row stays as today. The bundle comes from the same CDN
     * environment as the Super Token bundle (CustomGateway::registerSuperTokenBundleScripts). The
     * script stays inert unless payment_fields() rendered the decision loader, so the Blocks checkout
     * and every context rejected by isFastPaymentsEnabled() keep the regular Checkout Pro row.
     */
    private function registerFastPaymentsScripts(): void
    {
        $url = $this->mercadopago->helpers->url;

        $this->mercadopago->hooks->scripts->registerCheckoutStyle(
            'wc_mercadopago_checkout_pro_fast_payments',
            $url->getCssAsset('checkouts/basic/mp-checkout-pro-fast-payments')
        );

        $this->mercadopago->hooks->scripts->registerCheckoutScript(
            'wc_mercadopago_checkout_pro_fast_payments',
            $url->getJsAsset('checkouts/basic/mp-checkout-pro-fast-payments'),
            $this->getFastPaymentsOptionParams(),
            ['jquery']
        );

        $this->mercadopago->hooks->scripts->registerCheckoutProFastPaymentsAbAssets(
            SmartPixEnvironment::resolve($this->mercadopago->storeConfig) === SmartPixEnvironment::HOMOLOGATION
                ? Scripts::SMART_PIX_ENV_HOMOLOGATION : Scripts::SMART_PIX_ENV_PRODUCTION
        );

        add_action('wp_enqueue_scripts', [$this, 'registerFastPaymentsScriptsWithoutCard'], 1);
    }

    /**
     * Copy and icon of the "Other payment methods" option, shared by the Classic script and the block.
     */
    private function getFastPaymentsOptionParams(): array
    {
        return [
            'other_title'           => $this->storeTranslations['fast_payments_other_title'],
            'other_description'     => $this->storeTranslations['fast_payments_other_description'],
            'mp_icon'               => $this->mercadopago->helpers->url->getImageAsset('icons/icon-other-payment-methods.svg'),
            'default_error_message' => $this->mercadopago->storeTranslations->customCheckout['default_error_message'],
            // Read by the Super Token runtime's CDN mitigation: this plugin keeps the
            // hosted list on screen by itself, so that mitigation must not act.
            'host_guard'            => '1',
        ];
    }

    /**
     * Whether Fast Payments may be offered inside the Checkout Pro row (Classic and Order Pay render,
     * Blocks params) and processed from it (process_payment()).
     *
     * The Super Token runtime and the saved-method payment belong to the Custom gateway, so it must
     * be registered and not in a subscription context (where Super Token is dequeued; on Order Pay the
     * decision follows the order being paid). The seller does not need to offer the card row: see
     * canProcessFastPaymentsWithoutCard(). Discount and commission may differ between the two
     * gateways: the saved-method payment is posted with this gateway chosen, so the order and the
     * authorized amount both carry this gateway's discount/commission before the delegation.
     */
    public function isFastPaymentsEnabled(): bool
    {
        $customGateway = $this->getCustomGateway();

        return $customGateway
            && ($customGateway->is_available() || $this->canProcessFastPaymentsWithoutCard($customGateway))
            && $customGateway->isSuperTokenAvailable();
    }

    /**
     * Whether the Custom gateway can process a saved-method payment while the seller keeps the card
     * row off. It charges with its own currency conversion setting, which that seller may
     * never have configured: when the two settings would produce different amounts, the row stays as
     * the regular Checkout Pro.
     */
    private function canProcessFastPaymentsWithoutCard(CustomGateway $customGateway): bool
    {
        if ($customGateway->isMissingCredentials()) {
            return false;
        }

        $currency = $this->mercadopago->helpers->currency;

        return $currency->validateConversion()
            || $currency->isConversionEnabled($this) === $currency->isConversionEnabled($customGateway);
    }

    /**
     * Loads the card and Super Token scripts for this row when the Custom gateway did not register
     * them itself because the card row is off. Runs before the default priority of wp_enqueue_scripts,
     * when the cart, the order being paid and the gateways are known, so subscriptions and every other
     * context rejected by isFastPaymentsEnabled() load nothing. The Blocks checkout registers the
     * scripts of this gateway even when the seller keeps it off, so its own availability counts too.
     */
    public function registerFastPaymentsScriptsWithoutCard(): void
    {
        $scripts       = $this->mercadopago->hooks->scripts;
        $customGateway = $this->getCustomGateway();

        if (
            !$customGateway || $customGateway->is_available() || !$this->is_available()
            || !$scripts->isPaymentFormPage() || !$this->isFastPaymentsEnabled()
        ) {
            return;
        }

        $scripts->useSuperTokenWithoutCard();
        $customGateway->registerCheckoutScripts();
    }

    /**
     * Fast Payments chosen in the Mercado Pago row are processed exactly like Fast Payments from the
     * card row: by the Custom gateway (Super Token payment, the order recorded under that gateway).
     * Every checkout (Classic, Order Pay and Blocks) submits with this gateway active, so the order
     * keeps this row's discount/commission and the delegation happens here.
     *
     * The Custom gateway would describe the order with its own discount/commission (the title
     * through the woocommerce_gateway_title filter, and the "Mercado Pago: discount/commission"
     * metadata); the order carries this row's fees, so both use this gateway's. The metadata is
     * written by the Custom gateway itself (describeFeesWith): on Order Pay it answers with die(),
     * so nothing would run after it.
     *
     * @param int $order_id
     */
    public function process_payment($order_id): array
    {
        $customGateway = $this->getFastPaymentsSubmissionGateway();
        if (!$customGateway) {
            return parent::process_payment($order_id);
        }

        $this->mercadopago->logs->file->info(
            "Fast Payments in the Checkout Pro row: order $order_id processed by the Custom gateway.",
            self::LOG_SOURCE
        );

        $order = wc_get_order($order_id);
        if ($order) {
            $order->set_payment_method($customGateway->id);
            $order->set_payment_method_title($customGateway->title . $this->getFeeTitle());
            // Written once: a retry of the same order keeps the first origin.
            if (!$order->get_meta(self::FAST_PAYMENTS_ORIGIN_META, true)) {
                $order->update_meta_data(self::FAST_PAYMENTS_ORIGIN_META, self::FAST_PAYMENTS_ORIGIN);
            }
            $order->save();
        }

        $customGateway->describeFeesWith($this);

        return $customGateway->process_payment($order_id);
    }

    /**
     * The Custom gateway when this submit is a saved-method payment chosen in this row and Fast
     * Payments may run here; null for every regular Checkout Pro submit.
     *
     * The runtime sets `checkout_type=super_token` whenever it renders the list, so the type alone
     * cannot tell a saved method from "Other payment methods": the row script also posts
     * `fast_payments_origin`, and only for a saved-method payment.
     */
    protected function getFastPaymentsSubmissionGateway(): ?CustomGateway
    {
        // Classic and Order Pay post the hosted Custom fields as `mercadopago_custom[...]`; Blocks
        // flattens the payment data keys (e.g. `mercadopago_customcheckout_type`).
        $postData = (array) Form::sanitizedPostData();
        $checkout = is_array($postData['mercadopago_custom'] ?? null)
            ? $postData['mercadopago_custom']
            : $this->processBlocksCheckoutData('mercadopago_custom', $postData);

        if (
            ($checkout['checkout_type'] ?? '') !== 'super_token'
            || ($checkout['fast_payments_origin'] ?? '') !== self::FAST_PAYMENTS_ORIGIN
            || !$this->isFastPaymentsEnabled()
        ) {
            return null;
        }

        return $this->getCustomGateway();
    }

    /**
     * Blocks params for Fast Payments in the Mercado Pago row; `enabled` false keeps the block as today.
     */
    public function getFastPaymentsBlockParams(): array
    {
        if (!$this->isFastPaymentsEnabled()) {
            return ['enabled' => false];
        }

        // The saved-method payment is charged by the Custom gateway, so the list shows its amount and
        // currency ratio (as the card block does), even if currency conversion differs per gateway.
        $customGateway     = $this->getCustomGateway();
        $amountAndCurrency = $customGateway ? $customGateway->getAmountAndCurrency() : $this->getAmountAndCurrency();

        return array_merge($this->getFastPaymentsOptionParams(), [
            'enabled'          => true,
            'host'             => $this->mercadopago->hooks->template->getWoocommerceTemplateHtml(
                'public/checkouts/fast-payments-host.php',
                [
                    'amount'         => $amountAndCurrency['amount'] ?? '',
                    'currency_ratio' => $amountAndCurrency['currencyRatio'] ?? 1,
                ]
            ),
            'currency_ratio'   => $amountAndCurrency['currencyRatio'] ?? 1,
            'loading_text'     => $this->storeTranslations['fast_payments_loading_text'],
        ]);
    }

    /**
     * @return CustomGateway|null
     */
    protected function getCustomGateway(): ?CustomGateway
    {
        $woocommerce = function_exists('WC') ? WC() : null;
        $gateways    = $woocommerce ? $woocommerce->payment_gateways() : null;
        if (!$gateways) {
            return null;
        }

        $gateway = $gateways->payment_gateways()[CustomGateway::ID] ?? null;

        return $gateway instanceof CustomGateway ? $gateway : null;
    }

    /**
     * Render gateway checkout template
     *
     * @return void
     */
    public function payment_fields(): void
    {
        // Classic only: BasicBlock renders the same template through getPaymentFieldsParams().
        $fastPayments = $this->isFastPaymentsEnabled();
        $this->mercadopago->hooks->template->getWoocommerceTemplate(
            'public/checkouts/basic-checkout.php',
            array_merge($this->getPaymentFieldsParams(), [
                'fast_payments'      => $fastPayments,
                'fast_payments_host' => $fastPayments ? $this->getFastPaymentsHostParams() : null,
            ])
        );
    }

    /**
     * Fields of the row's own Super Token host on Classic and Order Pay; null when the card row is on
     * the page, since its payment box is the host then and the field ids must stay unique. It follows
     * the gateways WooCommerce lists, so a card row removed by another plugin counts as absent.
     */
    private function getFastPaymentsHostParams(): ?array
    {
        $customGateway = $this->getCustomGateway();
        if (!$customGateway || isset(WC()->payment_gateways()->get_available_payment_gateways()[CustomGateway::ID])) {
            return null;
        }

        return $customGateway->getSuperTokenFieldParams();
    }

    /**
     * Get Payment Fields params
     *
     * @return array
     */
    public function getPaymentFieldsParams(): array
    {
        $i18n = array_merge($this->mercadopago->storeTranslations->commonCheckout, $this->storeTranslations);
        if (($this->countryConfigs['site_id'] ?? '') === Country::SITE_ID_MLB && isset($i18n['second_benefit_credits_description'])) {
            $name = CreditsPresentation::productName();
            $i18n['second_benefit_description'] = strtr($i18n['second_benefit_credits_description'], ['{credits_name}' => $name]);
        }

        return [
            'url'             => $this->mercadopago->helpers->url,
            'i18n'            => $i18n,
            'links'           => $this->links,
            'method'          => $this->mercadopago->hooks->options->getGatewayOption($this, 'method', 'redirect'),
            'amount'          => $this->getAmountAndCurrency('amount'),
            'site_id'         => $this->countryConfigs['site_id'],
            'test_mode'       => $this->mercadopago->storeConfig->isTestMode(),
            'payment_methods' => $this->getPaymentMethods(),
        ];
    }

    public function proccessPaymentInternal($order): array
    {
        try {
            $this->mercadopago->orderMetadata->markPaymentAsBlocks(
                $order,
                isset($_POST['wc-woo-mercado-pago-basic-new-payment-method']) ? "yes" : "no"
            );

            $method = $this->mercadopago->hooks->options->getGatewayOption($this, 'method', 'redirect');
            if ($method === 'modal') {
                $this->mercadopago->logs->file->info('Preparing to render Checkout Pro view.', self::LOG_SOURCE);
                return [
                    'result'   => 'success',
                    'redirect' => $order->get_checkout_payment_url(true),
                ];
            }

            $this->transaction = new BasicTransaction($this, $order, CheckoutProGiftCardAmounts::read($order));
            $preference = $this->createPreferenceForOrder($order);
            $this->persistPreferenceId($order, $preference);
            $this->mercadopago->logs->file->info('Customer being redirected to Mercado Pago.', self::LOG_SOURCE);
            return [
                'result'   => 'success',
                'redirect' => $this->mercadopago->storeConfig->isTestMode() ? $preference['sandbox_init_point'] : $preference['init_point'],
            ];
        } catch (Exception $e) {
            return $this->processReturnFail(
                $e,
                CheckoutProRecovery::errorMessageKey($e),
                self::LOG_SOURCE,
                (array) $order,
                true
            );
        }
    }

    /**
     * Validate Back URL and return error message or default string
     *
     * @param $url
     * @param $default
     *
     * @return string
     */
    private function validateBackUrl($url, $default): string
    {
        if (!empty($url) && filter_var($url, FILTER_VALIDATE_URL) === false) {
            $icon = $this->mercadopago->helpers->url->getImageAsset('icons/icon-warning');
            return "<img width='14' height='14' style='vertical-align: middle' src='$icon' /> " . $this->adminTranslations['invalid_back_url'];
        }

        return $default;
    }

    /**
     * Get payment methods
     *
     * @return array
     */
    private function getPaymentMethods(): array
    {
        $options = [
            'MLM' => [
                'visa',
                'master',
                'amex',
                'oxxo',
                'clabe',
                'bancomer',
                'account-money',
            ],
            'MLU' => [
                'visa',
                'oca',
                'master',
                'amex',
                'lider',
                'account-money',
            ],
            'MLB' => [
                'pix',
                'master',
                'visa',
                'elo',
                'amex',
                'hipercard',
                'account-money',
            ],
            'ROLA' => [
                'visa',
                'master',
                'amex',
                'naranja',
                'maestro',
                'cabal',
                'account-money',
            ],
        ];

        return array_filter(
            $options[$this->countryConfigs['site_id']] ?? $options['ROLA'],
            fn($method): bool => in_array($method, ['pix', 'account-money']) || $this->mercadopago->hooks->options->getGatewayOption($this, "ex_payments_$method") === 'yes'
        );
    }

    /**
     * Mount payment_methods fields
     *
     * @return array
     */
    private function generateExPaymentsFields(): array
    {
        $exPaymentsFields = [
            'type'                 => 'mp_checkbox_list',
            'title'                => $this->adminTranslations['ex_payments_title'],
            'description'          => $this->adminTranslations['ex_payments_description'],
            'payment_method_types' => $this->setupPaymentMethodTypesList(),
        ];

        return $exPaymentsFields;
    }

    /**
     * Mounts the payment method types list for CHO-PRO config page
     *
     * @return array
     */
    private function setupPaymentMethodTypesList(): array
    {
        $sellerPaymentMethods = $this->mercadopago->hooks->options->get('_checkout_payments_methods');
        if (empty($sellerPaymentMethods)) {
            return [];
        }

        $paymentMethodTypesList = [
            'credit_card' => [
                'list'  => [],
                'label' => $this->adminTranslations['ex_payments_type_credit_card_label'],
            ],
            'debit_card' => [
                'list'  => [],
                'label' => $this->adminTranslations['ex_payments_type_debit_card_label'],
            ],
            'other' => [
                'list'  => [],
                'label' => $this->adminTranslations['ex_payments_type_other_label'],
            ],
        ];

        foreach ($sellerPaymentMethods as $paymentMethod) {
            // We use it to put yape in other because it is not a card payment method,
            // and at the beginning of the list because UX said so.
            if (in_array($paymentMethod['name'], ["yape"])) {
                array_unshift($paymentMethodTypesList['other']['list'], $this->serializePaymentMethod($paymentMethod));
                break;
            }

            switch ($paymentMethod['type']) {
                case 'credit_card':
                    $paymentMethodTypesList['credit_card']['list'][] = $this->serializePaymentMethod($paymentMethod);
                    break;
                case 'debit_card':
                case 'prepaid_card':
                    $paymentMethodTypesList['debit_card']['list'][] = $this->serializePaymentMethod($paymentMethod);
                    break;
                default:
                    $paymentMethodTypesList['other']['list'][] = $this->serializePaymentMethod($paymentMethod);
                    break;
            }
        }

        return $paymentMethodTypesList;
    }

    /**
     * Serialize payment_methods to mount settings fields
     *
     * @param mixed $paymentMethod
     *
     * @return array
     */
    private function serializePaymentMethod($paymentMethod): array
    {
        return [
            'id'        => 'ex_payments_' . $paymentMethod['id'],
            'type'      => 'checkbox',
            'label'     => ucfirst($paymentMethod['name']),
            'value'     => $this->mercadopago->hooks->options->getGatewayOption($this, 'ex_payments_' . $paymentMethod['id'], 'yes'),
            'field_key' => $this->get_field_key('ex_payments_' . $paymentMethod['id']),
        ];
    }

    /**
     * Render order form
     *
     * @param $order_id
     * @throws Exception
     */
    public function renderOrderForm($order_id): void
    {
        $order = wc_get_order($order_id);
        try {
            $this->transaction = new BasicTransaction($this, $order, CheckoutProGiftCardAmounts::read($order));
            $preference = $this->createPreferenceForOrder($order);
        } catch (InvalidCheckoutDataException $e) {
            $messageKey = CheckoutProRecovery::errorMessageKey($e);
            $failure = $this->processReturnFail($e, $messageKey, self::LOG_SOURCE);
            $message = CheckoutProRecovery::notice($failure['message'], $messageKey, $order, $this->storeTranslations);
            wc_print_notice($message, 'error');
            return;
        }

        $this->persistPreferenceId($order, $preference);

        $this->mercadopago->hooks->template->getWoocommerceTemplate(
            'public/receipt/preference-modal.php',
            [
                'public_key'          => $this->mercadopago->sellerConfig->getCredentialsPublicKey(),
                'preference_id'       => $preference['id'],
                'pay_with_mp_title'   => $this->storeTranslations['pay_with_mp_title'],
                'cancel_url'          => $order->get_cancel_order_url(),
                'cancel_url_text'     => $this->storeTranslations['cancel_url_text'],
            ]
        );
    }

    private function persistPreferenceId($order, array $preference): void
    {
        if (!isset($preference['id'])) {
            return;
        }

        $this->mercadopago->orderMetadata->addPreferenceId($order, $preference['id']);
    }
}
