<?php

namespace MercadoPago\Woocommerce;

if (!defined('ABSPATH')) {
    exit;
}

use MercadoPago\Woocommerce\Api\Core\CoreApi;
use MercadoPago\Woocommerce\Api\Core\CoreApiClient;
use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Api\Http\WordPressHttpClient;
use MercadoPago\Woocommerce\Admin\Settings;
use MercadoPago\Woocommerce\Configs\Metadata;
use MercadoPago\Woocommerce\Endpoints\IntegrationWebhook;
use MercadoPago\Woocommerce\Funnel\Funnel;
use MercadoPago\Woocommerce\Helpers\Actions;
use MercadoPago\Woocommerce\Helpers\AutomaticPaymentsClient;
use MercadoPago\Woocommerce\Helpers\SubscriptionsCredentialsValidator;
use MercadoPago\Woocommerce\Helpers\Cart;
use MercadoPago\Woocommerce\Helpers\ErrorMessages;
use MercadoPago\Woocommerce\Helpers\SubscriptionsHelper;
use MercadoPago\Woocommerce\Helpers\I18n;
use MercadoPago\Woocommerce\Helpers\Images;
use MercadoPago\Woocommerce\Helpers\Session;
use MercadoPago\Woocommerce\Hooks\Blocks;
use MercadoPago\Woocommerce\Order\OrderBilling;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Endpoints\CheckoutCustom;
use MercadoPago\Woocommerce\Endpoints\CheckoutValidation;
use MercadoPago\Woocommerce\Helpers\Cache;
use MercadoPago\Woocommerce\Helpers\Country;
use MercadoPago\Woocommerce\Helpers\CredentialsStates;
use MercadoPago\Woocommerce\Helpers\Intervals;
use MercadoPago\Woocommerce\Helpers\Cron;
use MercadoPago\Woocommerce\Helpers\Currency;
use MercadoPago\Woocommerce\Helpers\CurrentUser;
use MercadoPago\Woocommerce\Helpers\Gateways;
use MercadoPago\Woocommerce\Helpers\Links;
use MercadoPago\Woocommerce\Helpers\Nonce;
use MercadoPago\Woocommerce\Helpers\Notices;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Helpers\Strings;
use MercadoPago\Woocommerce\Helpers\Url;
use MercadoPago\Woocommerce\Helpers\PaymentMethods;
use MercadoPago\Woocommerce\Helpers\CreditsEnabled;
use MercadoPago\Woocommerce\Hooks\Admin;
use MercadoPago\Woocommerce\Hooks\Checkout;
use MercadoPago\Woocommerce\Hooks\Endpoints;
use MercadoPago\Woocommerce\Hooks\Gateway;
use MercadoPago\Woocommerce\Hooks\Options;
use MercadoPago\Woocommerce\Hooks\Order;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Hooks\Plugin;
use MercadoPago\Woocommerce\Hooks\Product;
use MercadoPago\Woocommerce\Hooks\Scripts;
use MercadoPago\Woocommerce\Hooks\Subscriptions as SubscriptionsHook;
use MercadoPago\Woocommerce\Hooks\Template;
use MercadoPago\Woocommerce\HealthMonitor\ScriptHealthMonitor;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Libraries\Logs\Transports\File;
use MercadoPago\Woocommerce\Libraries\Logs\Transports\Remote;
use MercadoPago\Woocommerce\Order\CancellationObservationStore;
use MercadoPago\Woocommerce\Order\OrderCancellationTelemetry;
use MercadoPago\Woocommerce\Order\OrderShipping;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\PixStatusRetry;
use MercadoPago\Woocommerce\Order\PaymentReconciliation;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Translations\AdminTranslations;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use MercadoPago\Woocommerce\IO\Downloader;
use MercadoPago\Woocommerce\SuperToken\SuperTokenPaymentProcessor;
use MercadoPago\Woocommerce\SuperToken\SuperTokenValidator;
use MercadoPago\Woocommerce\SuperToken\Adapters\OrdersTransactionResultAdapter;
use MercadoPago\Woocommerce\SuperToken\OrdersTransactionProcessor;
use MercadoPago\Woocommerce\SuperToken\TransactionCheckoutResultHandler;
use MercadoPago\Woocommerce\SuperToken\TransactionRequestBuilder;
use WooCommerce;

class Dependencies
{
    public WooCommerce $woocommerce;

    public Hooks $hooks;

    public Helpers $helpers;

    public Settings $settings;

    public Metadata $metadataConfig;

    public Seller $sellerConfig;

    public Store $storeConfig;

    public CheckoutCustom $checkoutCustomEndpoints;

    public CheckoutValidation $checkoutValidationEndpoints;

    public Admin $adminHook;

    public Blocks $blocksHook;

    public Hooks\Cart $cartHook;

    public Checkout $checkoutHook;

    public Endpoints $endpointsHook;

    public Gateway $gatewayHook;

    public Options $optionsHook;

    public Order $orderHook;

    public OrderMeta $orderMetaHook;

    public Plugin $pluginHook;

    public Product $productHook;

    public Scripts $scriptsHook;

    public ScriptHealthMonitor $scriptHealthMonitor;

    public Template $templateHook;

    public Actions $actionsHelper;

    public Cache $cacheHelper;

    public Cart $cartHelper;

    public Country $countryHelper;

    public CredentialsStates $credentialsStatesHelper;

    public CreditsEnabled $creditsEnabledHelper;

    public Cron $cronHelper;

    public Currency $currencyHelper;

    public CurrentUser $currentUserHelper;

    public ErrorMessages $errorMessagesHelper;

    public SubscriptionsHelper $subscriptionsHelper;

    public AutomaticPaymentsClient $automaticPaymentsClient;

    public SubscriptionsCredentialsValidator $subscriptionsCredentialsValidator;

    public SubscriptionsHook $subscriptionsHook;

    public Gateways $gatewaysHelper;

    public Images $imagesHelper;

    public Links $linksHelper;

    public Nonce $nonceHelper;

    public Notices $noticesHelper;

    public PaymentMethods $paymentMethodsHelper;

    public Requester $requesterHelper;

    public HttpClientInterface $httpClient;

    public CoreApi $coreApi;

    public Session $sessionHelper;

    public Strings $stringsHelper;

    public Url $urlHelper;

    public Logs $logs;

    public OrderBilling $orderBilling;

    public OrderMetadata $orderMetadata;

    public OrderShipping $orderShipping;

    public OrderStatus $orderStatus;

    private OrderCancellationTelemetry $cancellationTelemetry;

    public PixStatusRetry $pixStatusRetry;

    public PaymentReconciliation $paymentReconciliation;

    public \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderOperations $smartPixOperations;

    public \MercadoPago\Woocommerce\SmartPix\Adapters\WooCommerce\SmartPixNativeEffects $smartPixNativeEffects;

    public \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderSync $smartPixOrderSync;

    public AdminTranslations $adminTranslations;

    public StoreTranslations $storeTranslations;

    public Downloader $downloader;

    public Funnel $funnel;

    public Intervals $intervalsHelper;

    public IntegrationWebhook $integrationWebhook;

    public SuperTokenPaymentProcessor $superTokenPaymentProcessor;

    /**
     * Dependencies constructor
     */
    public function __construct()
    {
        global $woocommerce;

        $this->woocommerce             = $woocommerce;
        $this->adminHook               = new Admin();
        $this->cartHook                = new Hooks\Cart();
        $this->blocksHook              = new Blocks();
        $this->endpointsHook           = new Endpoints();
        $this->optionsHook             = new Options();
        $this->orderMetaHook           = new OrderMeta();
        $this->productHook             = new Product();
        $this->templateHook            = new Template();
        $this->pluginHook              = new Plugin();
        $this->checkoutHook            = new Checkout();
        $this->actionsHelper           = new Actions();
        $this->cacheHelper             = new Cache();
        $this->imagesHelper            = new Images();
        $this->sessionHelper           = new Session();
        $this->stringsHelper           = new Strings();
        $this->orderBilling            = new OrderBilling();
        $this->orderShipping           = new OrderShipping();
        $this->httpClient              = new WordPressHttpClient(Requester::BASEURL_MP);
        $this->coreApi                 = new CoreApi(new CoreApiClient($this->httpClient));
        $this->requesterHelper         = $this->setRequester();
        $this->storeConfig             = $this->setStore();
        $this->logs                    = $this->setLogs();
        $this->orderMetadata           = $this->setOrderMetadata();
        $this->superTokenPaymentProcessor = $this->setSuperTokenPaymentProcessor();
        $this->sellerConfig            = $this->setSeller();
        $this->countryHelper           = $this->setCountry();
        $this->urlHelper               = $this->setUrl();
        $this->linksHelper             = $this->setLinks();
        $this->paymentMethodsHelper    = $this->setPaymentMethods();
        $this->scriptHealthMonitor     = new ScriptHealthMonitor();
        $this->scriptsHook             = $this->setScripts();
        $this->adminTranslations       = $this->setAdminTranslations();
        $this->storeTranslations       = $this->setStoreTranslations();
        $this->credentialsStatesHelper = $this->setCredentialsStatesHelper();
        $this->gatewaysHelper          = $this->setGatewaysHelper();
        $this->funnel                  = $this->setFunnel();
        $this->gatewayHook             = $this->setGateway();
        $this->nonceHelper             = $this->setNonce();
        $this->cancellationTelemetry   = new OrderCancellationTelemetry(
            $this->storeConfig,
            $this->sellerConfig,
            $this->orderMetadata,
            new CancellationObservationStore()
        );
        $this->orderStatus             = $this->setOrderStatus();
        $this->pixStatusRetry          = new PixStatusRetry(
            $this->orderStatus,
            $this->logs
        );
        $this->smartPixNativeEffects   = new \MercadoPago\Woocommerce\SmartPix\Adapters\WooCommerce\SmartPixNativeEffects();
        $this->smartPixOrderSync       = $this->setSmartPixOrderSync();
        $this->smartPixOperations      = $this->setSmartPixOperations();
        $this->paymentReconciliation   = $this->setPaymentReconciliation();
        $this->cronHelper              = $this->setCronHelper();
        $this->currentUserHelper       = $this->setCurrentUser();
        $this->orderHook               = $this->setOrder();
        $this->noticesHelper           = $this->setNotices();
        $this->metadataConfig          = $this->setMetadataConfig();
        $this->currencyHelper          = $this->setCurrency();
        $this->downloader              = $this->setDownloader();
        $this->intervalsHelper         = $this->setIntervals();
        $this->settings                = $this->setSettings();
        $this->creditsEnabledHelper    = $this->setCreditsEnabled();
        $this->checkoutCustomEndpoints = $this->setCustomCheckoutEndpoints();
        $this->checkoutValidationEndpoints = $this->setCheckoutValidationEndpoints();
        $this->cartHelper              = $this->setCart();
        $this->errorMessagesHelper     = $this->setErrorMessages();
        $this->subscriptionsHelper              = $this->setSubscriptionsHelper();
        $this->automaticPaymentsClient          = $this->setAutomaticPaymentsClient();
        $this->subscriptionsCredentialsValidator = $this->setSubscriptionsCredentialsValidator();
        $this->integrationWebhook      = $this->setIntegrationWebhook();
        $this->hooks                   = $this->setHooks();
        $this->helpers                 = $this->setHelpers();
        $this->subscriptionsHook                = $this->setSubscriptionsHook();

        I18n::boot($this->adminTranslations, $this->storeTranslations);
    }

    /**
     * @return OrderMetadata
     */
    private function setOrderMetadata(): OrderMetadata
    {
        return new OrderMetadata($this->orderMetaHook, $this->logs);
    }

    /**
     * @return SuperTokenPaymentProcessor
     */
    private function setSuperTokenPaymentProcessor(): SuperTokenPaymentProcessor
    {
        return new SuperTokenPaymentProcessor(
            new SuperTokenValidator(),
            new OrdersTransactionProcessor(
                new TransactionAttemptRepository(),
                new TransactionRequestBuilder(),
                new OrdersTransactionResultAdapter(),
                new TransactionCheckoutResultHandler(),
                $this->httpClient
            )
        );
    }

    /**
     * @return Requester
     */
    private function setRequester(): Requester
    {
        return new Requester($this->httpClient);
    }

    /**
     * @return Seller
     */
    private function setSeller(): Seller
    {
        return new Seller($this->cacheHelper, $this->optionsHook, $this->requesterHelper, $this->storeConfig, $this->logs);
    }

    /**
     * @return Country
     */
    private function setCountry(): Country
    {
        return new Country($this->sellerConfig);
    }

    /**
     * @return Url
     */
    private function setUrl(): Url
    {
        return new Url($this->stringsHelper);
    }

    /**
     * @return Links
     */
    private function setLinks(): Links
    {
        return new Links($this->countryHelper, $this->urlHelper);
    }

    /**
     * @return PaymentMethods
     */
    private function setPaymentMethods(): PaymentMethods
    {
        return new PaymentMethods($this->urlHelper);
    }

    /**
     * @return Store
     */
    private function setStore(): Store
    {
        return new Store($this->optionsHook);
    }

    /**
     * @return Scripts
     */
    private function setScripts(): Scripts
    {
        return new Scripts($this->urlHelper, $this->sellerConfig, $this->paymentMethodsHelper, $this->scriptHealthMonitor);
    }

    /**
     * @return Gateway
     */
    private function setGateway(): Gateway
    {
        return new Gateway(
            $this->optionsHook,
            $this->templateHook,
            $this->storeConfig,
            $this->checkoutHook,
            $this->storeTranslations,
            $this->urlHelper,
            $this->funnel
        );
    }

    /**
     * @return Logs
     */
    private function setLogs(): Logs
    {
        $file   = new File($this->storeConfig);
        $remote = new Remote($this->storeConfig, $this->requesterHelper);

        return new Logs($file, $remote);
    }

    /**
     * @return Nonce
     */
    private function setNonce(): Nonce
    {
        return new Nonce($this->logs, $this->storeConfig);
    }

    /**
     * @return OrderStatus
     */
    private function setOrderStatus(): OrderStatus
    {
        return new OrderStatus(
            $this->storeTranslations,
            $this->orderMetadata,
            $this->sellerConfig,
            $this->requesterHelper,
            $this->logs,
            null,
            null,
            null,
            $this->cancellationTelemetry
        );
    }

    private function setSmartPixOperations(): \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderOperations
    {
        global $wpdb;

        $context = new \MercadoPago\Woocommerce\SmartPix\Adapters\Telemetry\SmartPixMetricContext();
        $telemetry = \MercadoPago\Woocommerce\SmartPix\Adapters\Telemetry\SmartPixTelemetry::fromPlugin($this, $context);

        $applicator = new \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixStateApplicator(
            $this->orderMetadata,
            new \MercadoPago\Woocommerce\SmartPix\Core\SmartPixStateReducer(),
            $this->sellerConfig,
            new \MercadoPago\Woocommerce\SmartPix\Adapters\Persistence\SmartPixEffectOwnership($wpdb),
            $telemetry,
            $this->smartPixNativeEffects,
            [$this->orderStatus, 'addSmartPixStatusNotes'],
            null,
            [$this->orderStatus, 'recordConfirmedSmartPixApproval']
        );
        $processor = new \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixMutationProcessor(
            new \MercadoPago\Woocommerce\SmartPix\Adapters\Http\RealSmartPixOrderClient(
                new WordPressHttpClient('https://api.mercadopago.com', 10),
                $this->sellerConfig,
                $this->storeConfig,
                $telemetry,
                'pending_query',
                null,
                true
            ),
            $this->orderMetadata,
            $this->sellerConfig,
            new \MercadoPago\Woocommerce\SmartPix\Adapters\Persistence\SmartPixOperationRepository(),
            static function (string $event, $value, ?string $message): void {
                // Compatibility callback for standalone mutation harnesses. Production uses the semantic sink.
            },
            [$applicator, 'apply'],
            $telemetry
        );
        return new \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderOperations(
            $this->orderMetadata,
            $processor,
            new \MercadoPago\Woocommerce\SmartPix\Adapters\WooCommerce\SmartPixRefundContext($this->orderMetadata),
            null,
            $this->smartPixNativeEffects
        );
    }

    private function setPaymentReconciliation(): PaymentReconciliation
    {
        return new PaymentReconciliation(
            $this->orderMetadata,
            $this->orderStatus,
            $this->requesterHelper,
            $this->logs,
            $this->smartPixOperations,
            $this->cancellationTelemetry
        );
    }

    private function setSmartPixOrderSync(): \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderSync
    {
        global $wpdb;

        $telemetry = \MercadoPago\Woocommerce\SmartPix\Adapters\Telemetry\SmartPixTelemetry::fromPlugin($this);
        $query = new \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderQuery(
            new \MercadoPago\Woocommerce\SmartPix\Adapters\Http\RealSmartPixOrderClient(
                new WordPressHttpClient(Requester::BASEURL_MP, 10),
                $this->sellerConfig,
                $this->storeConfig,
                $telemetry
            ),
            $this->orderMetadata,
            $this->sellerConfig,
            $telemetry
        );
        // A native partial refund needs the authenticated refund-history snapshot.
        // Keep ordinary reads for orders without a local refund, including external
        // partial refunds that cannot safely be reconciled by this admin action.
        $partialRefundQuery = new \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderQuery(
            new \MercadoPago\Woocommerce\SmartPix\Adapters\Http\RealSmartPixOrderClient(
                new WordPressHttpClient(Requester::BASEURL_MP, 10),
                $this->sellerConfig,
                $this->storeConfig,
                $telemetry,
                'pending_query',
                null,
                true
            ),
            $this->orderMetadata,
            $this->sellerConfig,
            $telemetry
        );
        $apply = new \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixStateApplicator(
            $this->orderMetadata,
            new \MercadoPago\Woocommerce\SmartPix\Core\SmartPixStateReducer(),
            $this->sellerConfig,
            new \MercadoPago\Woocommerce\SmartPix\Adapters\Persistence\SmartPixEffectOwnership($wpdb),
            $telemetry,
            $this->smartPixNativeEffects,
            [$this->orderStatus, 'addSmartPixStatusNotes'],
            null,
            [$this->orderStatus, 'recordConfirmedSmartPixApproval']
        );
        return new \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderSync(
            $this->orderMetadata,
            static function (\WC_Order $order) use ($query, $partialRefundQuery): array {
                $hasPartialRefund = \MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderSync::hasNativePartialRefund($order);
                return ($hasPartialRefund ? $partialRefundQuery : $query)->query($order, 'server');
            },
            [$apply, 'apply']
        );
    }

    /**
     * @return Cron
     */
    private function setCronHelper(): Cron
    {
        return new Cron($this->logs);
    }

    /**
     * @return CurrentUser
     */
    private function setCurrentUser(): CurrentUser
    {
        return new CurrentUser($this->logs, $this->storeConfig);
    }

    /**
     * @return Gateways
     */
    private function setGatewaysHelper(): Gateways
    {
        return new Gateways($this->storeConfig);
    }

    /**
     * @return AdminTranslations
     */
    private function setAdminTranslations(): AdminTranslations
    {
        return new AdminTranslations($this->linksHelper);
    }

    /**
     * @return StoreTranslations
     */
    private function setStoreTranslations(): StoreTranslations
    {
        return new StoreTranslations($this->linksHelper);
    }

    /**
     * @return Intervals
     */
    private function setIntervals(): Intervals
    {
        return new Intervals($this->adminTranslations);
    }

    /**
     * @return Order
     */
    private function setOrder(): Order
    {
        return new Order(
            $this->templateHook,
            $this->orderMetadata,
            $this->orderStatus,
            $this->paymentReconciliation,
            $this->adminTranslations,
            $this->storeTranslations,
            $this->storeConfig,
            $this->sellerConfig,
            $this->scriptsHook,
            $this->urlHelper,
            $this->nonceHelper,
            $this->endpointsHook,
            $this->cronHelper,
            $this->currentUserHelper,
            $this->requesterHelper,
            $this->logs,
            $this->smartPixOperations,
            $this->smartPixOrderSync,
            $this->cancellationTelemetry
        );
    }

    /**
     * @return Notices
     */
    private function setNotices(): Notices
    {
        return new Notices(
            $this->scriptsHook,
            $this->adminTranslations,
            $this->urlHelper,
            $this->linksHelper,
            $this->currentUserHelper,
            $this->storeConfig,
            $this->nonceHelper,
            $this->endpointsHook,
            $this->sellerConfig
        );
    }

    /**
     * @return Metadata
     */
    private function setMetadataConfig(): Metadata
    {
        return new Metadata($this->optionsHook);
    }

    /**
     * @return Currency
     */
    private function setCurrency(): Currency
    {
        return new Currency(
            $this->adminTranslations,
            $this->cacheHelper,
            $this->countryHelper,
            $this->noticesHelper,
            $this->sellerConfig,
            $this->optionsHook,
            $this->urlHelper,
            $this->storeConfig,
            $this->coreApi->exchange
        );
    }

    /**
     * @return Settings
     */
    private function setSettings(): Settings
    {
        return new Settings(
            $this->adminHook,
            $this->endpointsHook,
            $this->linksHelper,
            $this->orderHook,
            $this->pluginHook,
            $this->scriptsHook,
            $this->sellerConfig,
            $this->storeConfig,
            $this->adminTranslations,
            $this->urlHelper,
            $this->nonceHelper,
            $this->currentUserHelper,
            $this->logs,
            $this->downloader,
            $this->funnel,
            $this->stringsHelper,
            $this->credentialsStatesHelper,
            $this->intervalsHelper
        );
    }

    /**
     * @return CreditsEnabled
     */
    private function setCreditsEnabled(): CreditsEnabled
    {
        return new CreditsEnabled(
            $this->adminHook,
            $this->logs,
            $this->optionsHook
        );
    }

    /**
     * @return Funnel
     */
    private function setFunnel(): Funnel
    {
        return new Funnel(
            $this->coreApi->funnel,
            $this->storeConfig,
            $this->sellerConfig,
            $this->countryHelper,
            $this->gatewaysHelper
        );
    }

    /**
     * @return CheckoutCustom
     */
    private function setCustomCheckoutEndpoints(): CheckoutCustom
    {
        return new CheckoutCustom(
            $this->endpointsHook,
            $this->logs,
            $this->requesterHelper,
            $this->sessionHelper,
            $this->sellerConfig,
            $this->storeTranslations
        );
    }

    /**
     * @return CheckoutValidation
     */
    private function setCheckoutValidationEndpoints(): CheckoutValidation
    {
        return new CheckoutValidation(
            $this->endpointsHook,
            $this->nonceHelper
        );
    }

    /**
     * @return Cart
     */
    private function setCart(): Cart
    {
        return new Cart($this->countryHelper, $this->currencyHelper, $this->sessionHelper, $this->storeTranslations);
    }

    /**
     * @return Hooks
     */
    private function setHooks(): Hooks
    {
        return new Hooks(
            $this->adminHook,
            $this->blocksHook,
            $this->cartHook,
            $this->checkoutHook,
            $this->endpointsHook,
            $this->gatewayHook,
            $this->optionsHook,
            $this->orderHook,
            $this->orderMetaHook,
            $this->pluginHook,
            $this->productHook,
            $this->scriptsHook,
            $this->templateHook
        );
    }

    private function setHelpers(): Helpers
    {
        return new Helpers(
            $this->actionsHelper,
            $this->cacheHelper,
            $this->cartHelper,
            $this->countryHelper,
            $this->credentialsStatesHelper,
            $this->creditsEnabledHelper,
            $this->currencyHelper,
            $this->currentUserHelper,
            $this->errorMessagesHelper,
            $this->gatewaysHelper,
            $this->imagesHelper,
            $this->linksHelper,
            $this->nonceHelper,
            $this->noticesHelper,
            $this->paymentMethodsHelper,
            $this->requesterHelper,
            $this->sessionHelper,
            $this->stringsHelper,
            $this->urlHelper,
            $this->intervalsHelper
        );
    }

    private function setDownloader(): Downloader
    {
        return new Downloader($this->logs, $this->currentUserHelper);
    }

    /**
     * @return ErrorMessages
     */
    private function setErrorMessages(): ErrorMessages
    {
        return new ErrorMessages($this->storeTranslations);
    }

    private function setSubscriptionsHook(): SubscriptionsHook
    {
        return new SubscriptionsHook(
            $this->automaticPaymentsClient,
            $this->subscriptionsHelper,
            $this->storeConfig,
            $this->logs,
            $this->helpers,
            $this->orderMetadata
        );
    }

    private function setSubscriptionsHelper(): SubscriptionsHelper
    {
        return new SubscriptionsHelper($this->storeTranslations);
    }

    private function setSubscriptionsCredentialsValidator(): SubscriptionsCredentialsValidator
    {
        return new SubscriptionsCredentialsValidator($this->requesterHelper, $this->logs);
    }

    private function setAutomaticPaymentsClient(): AutomaticPaymentsClient
    {
        return new AutomaticPaymentsClient(
            $this->requesterHelper,
            $this->subscriptionsHelper,
            $this->logs,
            $this->storeConfig->isTestMode()
        );
    }

    private function setIntegrationWebhook(): IntegrationWebhook
    {
        return new IntegrationWebhook(
            $this->sellerConfig,
            $this->storeConfig,
            $this->requesterHelper,
            $this->endpointsHook,
            $this->logs,
            $this->pluginHook
        );
    }

    private function setCredentialsStatesHelper(): CredentialsStates
    {
        return new CredentialsStates(
            $this->adminTranslations,
            $this->sellerConfig
        );
    }
}
