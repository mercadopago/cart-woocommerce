<?php

namespace MercadoPago\Woocommerce\Hooks;

use MercadoPago\Woocommerce\Helpers\Arrays;
use Exception;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Exceptions\OrderStatusLockException;
use MercadoPago\Woocommerce\Exceptions\TransactionLockBusyException;
use MercadoPago\Woocommerce\Exceptions\PixCompletionException;
use MercadoPago\Woocommerce\Gateways\BasicGateway;
use MercadoPago\Woocommerce\Gateways\CreditsGateway;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Gateways\PixGateway;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Helpers\Cron;
use MercadoPago\Woocommerce\Helpers\CurrentUser;
use MercadoPago\Woocommerce\Helpers\Form;
use MercadoPago\Woocommerce\Helpers\Nonce;
use MercadoPago\Woocommerce\Helpers\PaymentStatus;
use MercadoPago\Woocommerce\Helpers\Requester;
use MercadoPago\Woocommerce\Helpers\Url;
use MercadoPago\Woocommerce\Order\OrderCancellationTelemetry;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\PaymentReconciliation;
use MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderSync;
use MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor;
use MercadoPago\Woocommerce\Translations\AdminTranslations;
use MercadoPago\Woocommerce\Translations\StoreTranslations;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use WC_Order;
use WC_Order_Refund;
use WP_Post;

if (!defined('ABSPATH')) {
    exit;
}

class Order
{
    private Template $template;

    private OrderMetadata $orderMetadata;

    private OrderStatus $orderStatus;

    private PaymentReconciliation $paymentReconciliation;

    private StoreTranslations $storeTranslations;

    private AdminTranslations $adminTranslations;

    private Store $store;

    private Scripts $scripts;

    private Url $url;

    private Nonce $nonce;

    private Endpoints $endpoints;

    private Cron $cron;

    private CurrentUser $currentUser;

    private Logs $logs;

    private Datadog $datadog;

    private ?SmartPixOrderSync $smartPixOrderSync = null;
    private ?OrdersPostPaymentProcessor $fastPayments = null;

    public function setFastPaymentsPostPayment(OrdersPostPaymentProcessor $processor): void
    {
        $this->fastPayments = $processor;
        $this->paymentReconciliation->setFastPaymentsPostPayment($processor);
    }

    /**
     * @const
     */
    public const RETURNED_PREFERENCE_MAX_RETRIES = 2;
    public const RETURNED_PREFERENCE_HOOK = 'mercadopago_sync_returned_preference';

    private const NONCE_ID = 'MP_ORDER_NONCE';

    private const CONFIRMED_REFUND_NOTE_ID = '_mp_confirmed_refund_note_id';

    /**
     * Order constructor
     *
     * @param Template $template
     * @param OrderMetadata $orderMetadata
     * @param OrderStatus $orderStatus
     * @param PaymentReconciliation $paymentReconciliation
     * @param AdminTranslations $adminTranslations
     * @param StoreTranslations $storeTranslations
     * @param Store $store
     * @param Seller $seller
     * @param Scripts $scripts
     * @param Url $url
     * @param Nonce $nonce
     * @param Endpoints $endpoints
     * @param Cron $cron
     * @param CurrentUser $currentUser
     * @param Requester $requester
     * @param Logs $logs
     */
    public function __construct(
        Template $template,
        OrderMetadata $orderMetadata,
        OrderStatus $orderStatus,
        PaymentReconciliation $paymentReconciliation,
        AdminTranslations $adminTranslations,
        StoreTranslations $storeTranslations,
        Store $store,
        Seller $seller,
        Scripts $scripts,
        Url $url,
        Nonce $nonce,
        Endpoints $endpoints,
        Cron $cron,
        CurrentUser $currentUser,
        Requester $requester,
        Logs $logs,
        ?\MercadoPago\Woocommerce\SmartPix\UseCases\SmartPixOrderOperations $smartPixOperations = null,
        ?SmartPixOrderSync $smartPixOrderSync = null,
        ?OrderCancellationTelemetry $cancellationTelemetry = null
    ) {
        $this->template          = $template;
        $this->orderMetadata     = $orderMetadata;
        $this->orderStatus       = $orderStatus;
        $this->paymentReconciliation = $paymentReconciliation;
        $this->adminTranslations = $adminTranslations;
        $this->storeTranslations = $storeTranslations;
        $this->store             = $store;
        $this->scripts           = $scripts;
        $this->url               = $url;
        $this->nonce             = $nonce;
        $this->endpoints         = $endpoints;
        $this->cron              = $cron;
        $this->currentUser       = $currentUser;
        $this->logs              = $logs;
        $this->datadog           = Datadog::getInstance();
        $this->smartPixOrderSync = $smartPixOrderSync;
        // Retain constructor compatibility without storing dependencies this hook no longer uses.
        unset($seller, $requester);

        $this->registerMetaBox([$this, 'addStatusSyncMetabox']);
        $this->registerSyncPendingStatusOrdersAction();
        if ($smartPixOperations !== null) {
            add_action('woocommerce_create_refund', [$smartPixOperations->getRefundContext(), 'capture'], 10, 2);
            add_action('woocommerce_before_order_object_save', [$smartPixOperations, 'beforeSave'], 10, 1);
        }
        add_filter(
            'woocommerce_cancel_unpaid_order',
            [$this, 'reconcileUnpaidOrderCancellation'],
            10,
            2
        );
        $this->endpoints->registerAjaxEndpoint('mp_sync_payment_status', [$this, 'paymentStatusSync']);
        add_filter('woocommerce_order_get_payment_method_title', [$this, 'paymentMethodTitle'], 10, 2);
        add_filter('woocommerce_gateway_title', [$this, 'adminPaymentMethodTitle'], 20, 2);
        add_action('woocommerce_before_order_object_save', [$this->orderMetadata, 'prepareSmartPixOrderIdCustomField']);
        add_action('woocommerce_order_status_changed', [$this->orderStatus, 'clearPixMediationMarker'], 10, 4);
        add_action('woocommerce_order_status_changed', [$this->orderStatus, 'clearFastPaymentsMediationMarker'], 10, 4);
        add_action('woocommerce_refund_created', [$this, 'addConfirmedCardRefundNote'], 10, 2);
        if ($cancellationTelemetry !== null) {
            add_action('woocommerce_before_order_object_save', [$cancellationTelemetry, 'beforeOrderSave'], PHP_INT_MAX, 1);
            // A nested save from an update callback can dispatch the status hooks.
            add_action('woocommerce_update_order', static function ($orderId, $order = null) use ($cancellationTelemetry): void {
                if ($order instanceof WC_Order && $order->get_id() === (int) $orderId) {
                    $cancellationTelemetry->afterOrderSave($order);
                }
            }, PHP_INT_MIN, 2);
            add_action('woocommerce_after_order_object_save', [$cancellationTelemetry, 'afterOrderSave'], PHP_INT_MIN, 1);
            add_action('woocommerce_cancel_unpaid_orders', [$cancellationTelemetry, 'clearCronCandidates'], PHP_INT_MAX, 0);
            add_action('woocommerce_delete_order', [$cancellationTelemetry, 'deleteOrder']);
            add_action('wp_scheduled_delete', [$cancellationTelemetry, 'cleanupExpiredObservations'], 10, 0);
            add_action(OrderCancellationTelemetry::CLEANUP_HOOK, [$cancellationTelemetry, 'cleanupExpiredObservations'], 10, 0);
        }
    }

    /** @param array<string, mixed> $args Arguments passed to wc_create_refund(). */
    public function addConfirmedCardRefundNote(int $refundId, array $args): void
    {
        if (empty($args['refund_payment'])) {
            return;
        }

        try {
            $refund = wc_get_order($refundId);
            if (
                !$refund instanceof WC_Order_Refund || !$refund->get_refunded_payment()
                || $refund->get_meta(self::CONFIRMED_REFUND_NOTE_ID)
            ) {
                return;
            }

            $order = wc_get_order($refund->get_parent_id());
            if (!$order instanceof WC_Order || $order->get_payment_method() !== CustomGateway::ID) {
                return;
            }

            $amount = wp_strip_all_tags(wc_price($refund->get_amount(), ['currency' => $refund->get_currency()]));
            $noteId = $order->add_order_note(sprintf(
                /* translators: %1$d: WooCommerce refund number, %2$s: refund amount. */
                __('Mercado Pago: refund #%1$d confirmed for %2$s.', 'woocommerce-mercadopago'),
                $refundId,
                $amount
            ));

            if ($noteId > 0) {
                $refund->update_meta_data(self::CONFIRMED_REFUND_NOTE_ID, $noteId);
                $refund->save_meta_data();
            }
        } catch (\Throwable $failure) {
            $this->logs->file->error('Could not record the note for confirmed refund #' . $refundId, __CLASS__);
        }
    }

    /**
     * WooCommerce's order header reads the gateway title instead of the order title.
     * Hooked for every gateway: another plugin may pass a null title or a non-string ID, so
     * values are untyped and returned unchanged unless this is the Pix gateway's string title.
     *
     * @param mixed $title
     * @param mixed $gatewayId
     * @return mixed
     */
    public function adminPaymentMethodTitle($title, $gatewayId = null)
    {
        if (
            !is_string($title) || $gatewayId !== PixGateway::ID
            || !is_admin() || wp_doing_ajax() || !function_exists('get_current_screen')
        ) {
            return $title;
        }
        $screen = get_current_screen();
        // Read WooCommerce's authorized editor context, never an order ID supplied in the URL.
        $order = $GLOBALS['theorder'] ?? null;
        if (
            !in_array($screen->id ?? '', ['shop_order', 'woocommerce_page_wc-orders'], true)
            || !$order instanceof WC_Order || $order->get_id() <= 0
        ) {
            return $title;
        }
        return $this->paymentMethodTitle($title, $order);
    }

    /**
     * Filters every order's title, so a third-party null title or non-order object passes through.
     *
     * @param mixed $title
     * @param mixed $order
     * @return mixed
     */
    public function paymentMethodTitle($title, $order = null)
    {
        if (
            is_string($title) && $order instanceof WC_Order
            && $order->get_payment_method('edit') === PixGateway::ID
            && $this->orderMetadata->getPaymentContract($order) === OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1
        ) {
            return $this->storeTranslations->orderStatus['smart_transfer'];
        }
        return $title;
    }

    /**
     * Reconcile Mercado Pago attempts before WooCommerce cancels an unpaid order.
     *
     * @param mixed $shouldCancel
     * @param mixed $order
     *
     * @return bool
     */
    public function reconcileUnpaidOrderCancellation($shouldCancel, $order): bool
    {
        if (!$shouldCancel || !$order instanceof WC_Order) {
            return (bool) $shouldCancel;
        }

        $usedGateway = (string) $this->orderMetadata->getUsedGatewayData($order);
        $paymentMethod = (string) $order->get_payment_method();
        if (
            !$this->isMercadoPagoGateway($usedGateway)
            && !$this->isMercadoPagoGateway($paymentMethod)
        ) {
            return true;
        }

        $expectedExternalReference = $this->store->getStoreId() . $order->get_id();

        return $this->paymentReconciliation->canCancelOrder(
            $order,
            $expectedExternalReference,
            $usedGateway ?: $paymentMethod
        );
    }

    private function isMercadoPagoGateway(string $gateway): bool
    {
        return strpos($gateway, 'woo-mercado-pago-') === 0
            || strpos($gateway, 'WC_WooMercadoPago_') === 0
            || strpos($gateway, 'MercadoPago\\Woocommerce\\Gateways\\') === 0;
    }

    /** Registers the status sync metabox on both order storage screens. */
    public function addStatusSyncMetabox($postOrOrderObject): void
    {
        $order = ($postOrOrderObject instanceof WP_Post) ? wc_get_order($postOrOrderObject->ID) : $postOrOrderObject;

        if (!$order instanceof WC_Order) {
            return;
        }

        $paymentMethod     = $this->orderMetadata->getUsedGatewayData($order);
        $isMpPaymentMethod = array_filter($this->store->getAvailablePaymentGateways(), function ($gateway) use ($paymentMethod) {
            return $gateway::ID === $paymentMethod || $gateway::WEBHOOK_API_NAME === $paymentMethod;
        });

        if (!$isMpPaymentMethod && !$this->usesSmartPixSync($order)) {
            return;
        }

        $metaboxData = $this->getMetaboxData($order);

        if (empty($metaboxData)) {
            return;
        }

        $this->loadScripts($order);

        $this->addMetaBox(
            'mp_payment_status_sync',
            $this->adminTranslations->statusSync['metabox_title'],
            'admin/order/payment-status-metabox-content.php',
            $metaboxData
        );
    }

    /**
     * Load the Status Sync Metabox script and style
     *
     * @param WC_Order $order
     */
    private function loadScripts(WC_Order $order): void
    {
        $this->scripts->registerStoreScript(
            'mp_payment_status_sync',
            $this->url->getJsAsset('admin/order/payment-status-sync'),
            [
                'order_id' => $order->get_id(),
                'nonce' => $this->nonce->generateNonce(self::NONCE_ID),
            ]
        );

        $this->scripts->registerStoreStyle(
            'mp_payment_status_sync',
            $this->url->getCssAsset('admin/order/payment-status-sync')
        );
    }

    /**
     * Get the data to be renreded on the Status Sync Metabox
     *
     * @param WC_Order $order
     *
     * @return array
     */
    private function getMetaboxData(WC_Order $order): array
    {
        try {
            $allPaymentsData = $this->paymentsForDisplay($order);
            $lastPayment = $this->getLastPaymentInfo($order, $allPaymentsData);
        } catch (Exception $e) {
            $this->logs->file->error('Mercado Pago: Error getting payments data for metabox: ' . $e->getMessage(), __CLASS__);
            return [];
        }

        if (!$lastPayment || empty($allPaymentsData)) {
            return [];
        }

        $isCreditCard = $lastPayment['payment_type_id'] === 'credit_card';
        $paymentStatusType = PaymentStatus::getStatusType($lastPayment['status']);

        $cardContent = PaymentStatus::getCardDescription(
            $this->adminTranslations->statusSync,
            $lastPayment['status_detail'],
            $isCreditCard
        );

        if ($this->hasMultiplePayments($allPaymentsData) && $this->hasRefundedPayments($allPaymentsData)) {
            $refundedStatusDetail = $this->orderStatus->getRefundedStatusDetail($allPaymentsData, true);

            $paymentStatusType = PaymentStatus::getStatusType($refundedStatusDetail['title']);
            $cardContent = PaymentStatus::getCardDescription(
                $this->adminTranslations->statusSync,
                $refundedStatusDetail['description'],
                $isCreditCard
            );
        }

        switch ($paymentStatusType) {
            case 'success':
                return [
                    'card_title'        => $this->adminTranslations->statusSync['card_title'],
                    'img_src'           => $this->url->getImageAsset('icons/icon-success'),
                    'alert_title'       => $cardContent['alert_title'],
                    'alert_description' => $cardContent['description'],
                    'link'              => 'https://www.mercadopago.com',
                    'border_left_color' => '#00A650',
                    'link_description'  => $this->adminTranslations->statusSync['link_description_success'],
                    'sync_button_text'  => $this->adminTranslations->statusSync['sync_button_success'],
                ];

            case 'pending':
                return [
                    'card_title'        => $this->adminTranslations->statusSync['card_title'],
                    'img_src'           => $this->url->getImageAsset('icons/icon-alert'),
                    'alert_title'       => $cardContent['alert_title'],
                    'alert_description' => $cardContent['description'],
                    'link'              => 'https://www.mercadopago.com',
                    'border_left_color' => '#f73',
                    'link_description'  => $this->adminTranslations->statusSync['link_description_pending'],
                    'sync_button_text'  => $this->adminTranslations->statusSync['sync_button_pending'],
                ];

            case 'rejected':
            case 'refunded':
            case 'charged_back':
                return [
                    'card_title'        => $this->adminTranslations->statusSync['card_title'],
                    'img_src'           => $this->url->getImageAsset('icons/icon-warning'),
                    'alert_title'       => $cardContent['alert_title'],
                    'alert_description' => $cardContent['description'],
                    'link'              => $this->adminTranslations->links['reasons_refusals'],
                    'border_left_color' => '#F23D4F',
                    'link_description'  => $this->adminTranslations->statusSync['link_description_failure'],
                    'sync_button_text'  => $this->adminTranslations->statusSync['sync_button_failure'],
                ];

            default:
                return [];
        }
    }

    /**
     * Get the last order payment info
     *
     * @param WC_Order $order
     *
     * @return array|false
     */
    private function getLastPaymentInfo(WC_Order $order, ?array $paymentsData = null)
    {
        try {
            $paymentsData = $paymentsData ?? $this->paymentsForDisplay($order);
            if (empty($paymentsData)) {
                return false;
            }

            $data = reset($paymentsData);
            foreach ($paymentsData as $payment) {
                if (($payment['status'] ?? '') === 'approved') {
                    $data = $payment;
                    break;
                }
            }

            if (
                count($paymentsData) === 1 &&
                isset($data['status'], $data['status_detail']) &&
                $data['status'] === 'refunded' &&
                $data['status_detail'] === 'by_admin'
            ) {
                $data['status_detail'] = 'refunded';
            }

            return $data;
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Check if the order has multiple payments
     *
     * @param array $paymentsData
     *
     * @return bool
     */
    private function hasMultiplePayments(array $paymentsData): bool
    {
        return count($paymentsData) > 1;
    }

    private function usesSmartPixSync(WC_Order $order): bool
    {
        return $this->smartPixOrderSync !== null
            && $this->orderMetadata->getPaymentContract($order) === OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1;
    }

    private function paymentsForDisplay(WC_Order $order): array
    {
        if ($this->fastPayments !== null && $this->fastPayments->handles($order)) {
            return $this->fastPayments->paymentData($order);
        }
        return $this->usesSmartPixSync($order)
            ? $this->smartPixOrderSync->paymentData($order)
            : $this->orderStatus->getAllPaymentsData($order);
    }

    /**
     * Check if the order has refunded payments
     *
     * @param array $paymentsData
     *
     * @return bool
     */
    private function hasRefundedPayments(array $paymentsData): bool
    {
        foreach ($paymentsData as $payment) {
            if (($payment['status'] === 'refunded') || ($payment['status_detail'] === 'partially_refunded')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param WC_Order|false|null $order
     */
    private function queuePixRetry($order, string $source): void
    {
        global $mercadopago;

        if ($order instanceof WC_Order && isset($mercadopago->pixStatusRetry)) {
            $mercadopago->pixStatusRetry->enqueue((int) $order->get_id(), $source, (string) $order->get_id());
        }
    }

    /**
     * Updates the order based on current payment status from API
     *
     */
    public function paymentStatusSync(): void
    {
        $order = null;

        try {
            $this->nonce->validateNonce(self::NONCE_ID, Form::sanitizedPostData('nonce'));
            $this->currentUser->validateUserNeededPermissions();

            $orderId = Form::sanitizedPostData('order_id');
            $order = wc_get_order($orderId);
            if (!$order instanceof WC_Order) {
                throw new \InvalidArgumentException('Invalid order for payment synchronization.');
            }
            $status = $this->syncOrderStatus($order);
            if ($status !== OrdersPostPaymentProcessor::SYNC_COMPLETED) {
                $pending = $status === OrdersPostPaymentProcessor::SYNC_PENDING;
                $messages = $this->adminTranslations->statusSync;
                $message = $pending ? $messages['response_pending'] : $messages['response_error'] . ' ' . $messages['response_retry'];
                wp_send_json_error($message, $pending ? 503 : 500);
                return;
            }

            wp_send_json_success(
                $this->adminTranslations->statusSync['response_success']
            );
        } catch (OrderStatusLockException | PixCompletionException $e) {
            // Pix update contended or not confirmed: register the retry and report a recoverable
            // error. A sync must never be announced as successful when nothing was processed.
            $this->logs->file->warning("Pix status sync was not applied: {$e->getMessage()}", __CLASS__);
            $this->queuePixRetry($order, 'sync');

            wp_send_json_error(
                $this->adminTranslations->statusSync['response_error'] . ' ' . $e->getMessage(),
                503
            );
        } catch (Exception $e) {
            $this->logs->file->error(
                "Mercado pago gave error in payment status Sync: {$e->getMessage()}",
                __CLASS__
            );

            wp_send_json_error(
                $this->adminTranslations->statusSync['response_error'] . ' ' . $e->getMessage(),
                500
            );
        }
    }

    /**
     * Syncs the order in woocommerce to mercadopago
     *
     * @param WC_Order $order
     *
     * @return string Orders synchronization status for the admin response
     */
    public function syncOrderStatus(WC_Order $order): string
    {
        if ($this->usesSmartPixSync($order)) {
            $this->smartPixOrderSync->synchronize($order);
            return OrdersPostPaymentProcessor::SYNC_COMPLETED;
        }
        $status = OrdersPostPaymentProcessor::SYNC_COMPLETED;
        $hasOrders = false;
        try {
            $hasOrders = $this->fastPayments !== null && $this->fastPayments->handles($order);
            if ($hasOrders) {
                $status = $this->fastPayments->synchronizeWithStatus($order);
                $fresh = wc_get_order($order->get_id());
                if (!$fresh instanceof WC_Order) {
                    return OrdersPostPaymentProcessor::SYNC_FAILED;
                }
                $order = $fresh;
                if (!$this->orderMetadata->getPaymentIds($order) && !$this->orderMetadata->getPreferenceIds($order)) {
                    return $status;
                }
            }

            $sync = $this->orderStatus->forOrderSync();
            $verified = false;
            foreach ($sync->getLastNotification($order) as $entry) {
                $notification = Arrays::fromJsonObject((array) $entry);
                if (!$notification) {
                    continue;
                }
                try {
                    if ($sync->verifyNotification($order, $notification)) {
                        $notification['status'] = 'refunded';
                    }
                } catch (\DomainException $mismatch) {
                    // Independent provider reads can certify another attempt for this order.
                    continue;
                }
                $this->processSyncData($order, $notification, $sync);
                $verified = true;
            }
            if ($verified) {
                return $status;
            }

            $this->logs->file->info(
                'Mercado Pago: Notification not found via KVS, falling back to payment API for sync order status',
                __CLASS__
            );

            $payments = $sync->getAllPaymentsData($order, true);
            if ($hasOrders) {
                foreach ($payments as $payment) {
                    if (($payment['status'] ?? null) !== 'refunded') {
                        $this->processSyncData($order, $payment, $sync, $payments);
                    }
                }
                return $status;
            }
            $lastPaymentInfo = $this->getLastPaymentInfo($order, $payments);
            if (empty($lastPaymentInfo)) {
                throw new \DomainException('No verified payment for synchronization');
            }
            if ($lastPaymentInfo['status'] === 'refunded') {
                throw new \DomainException('Refund synchronization requires a verified notification');
            }

            $this->processSyncData($order, (array) $lastPaymentInfo, $sync, $payments);
        } catch (OrderStatusLockException | PixCompletionException $e) {
            // Pix orders: let the caller see the contention instead of swallowing it.
            throw $e;
        } catch (TransactionLockBusyException $e) {
            // Another worker owns the order: nothing was applied, so the sync must not report success.
            $this->logs->file->warning("Order {$order->get_id()} busy during status sync", __CLASS__);
            return $status === OrdersPostPaymentProcessor::SYNC_COMPLETED ? OrdersPostPaymentProcessor::SYNC_FAILED : $status;
        } catch (Exception $e) {
            $this->logs->file->error('Mercado Pago: Error in sync order status: ' . $e->getMessage(), __CLASS__);
            if ($hasOrders) {
                return $status === OrdersPostPaymentProcessor::SYNC_COMPLETED ? OrdersPostPaymentProcessor::SYNC_FAILED : $status;
            }
            throw $e;
        }
        return $status;
    }

    /**
     * Process sync data for order status update
     *
     * @param WC_Order $order
     * @param array $notification
     *
     * @return void
     */
    private function processSyncData(WC_Order $order, array $notification, OrderStatus $sync, ?array $payments = null): void
    {
        if (\MercadoPago\Woocommerce\Order\TransactionResolver::hasOrdersContext($order)
            && $order->get_meta(\MercadoPago\Woocommerce\SuperToken\TransactionStateApplicator::PAID_REFERENCE) !== '') {
            $this->orderStatus->recordPaymentsApprovals($order, $notification);
            return;
        }
        $this->updateMetadataIfStatusChanged($order, $notification['status'], $sync, $payments);

        $applied = $this->orderStatus->processStatus(
            $notification['status'],
            $notification,
            $order,
            $this->orderMetadata->getUsedGatewayData($order)
        );
        if (!$applied) {
            throw new \DomainException('Payment status was not applied');
        }
    }

    /**
     * Check if refund metadata is up to date with payment refund amounts
     *
     * @param WC_Order $order
     * @param array $paymentsData
     * @return bool
     */
    private function isRefundMetadataUpToDate(WC_Order $order, array $paymentsData): bool
    {
        try {
            foreach ($paymentsData as $payment) {
                $paymentId = $payment['id'];
                $paymentRefundAmount = (float) ($payment['transaction_amount_refunded'] ?? 0);
                $paymentMetaKey = 'Mercado Pago - Payment ' . $paymentId;

                if (!$this->orderMetadata->hasMetadataField($order, $paymentMetaKey, '[Refund')) {
                    return false;
                }

                $fieldValue = $this->orderMetadata->getMetadataFieldValue($order, $paymentMetaKey, 'Refund');
                if (!$fieldValue) {
                    return false;
                }

                $metadataRefundAmount = (float) $fieldValue;

                if (abs($paymentRefundAmount - $metadataRefundAmount) > 0) {
                    return false;
                }
            }

            return true;
        } catch (Exception $e) {
            $this->logs->file->error('Mercado Pago: Error checking refund metadata: ' . $e->getMessage(), __CLASS__);
            return false;
        }
    }

    /**
     * Update order metadata if needed (create on first time, update only if status changed)
     *
     * @param WC_Order $order
     * @param string $newStatus
     * @return void
     */
    private function updateMetadataIfStatusChanged(WC_Order $order, string $newStatus, OrderStatus $sync, ?array $paymentsData = null): void
    {
        try {
            $currentStatus = $order->get_status();

            if ($currentStatus === 'completed' && $newStatus === 'approved') {
                return;
            }

            $mappedNewStatus = $this->orderStatus->mapMpStatusToWoocommerceStatus($newStatus);

            $paymentsData = $paymentsData ?? $sync->getAllPaymentsData($order);

            if ($newStatus === 'refunded') {
                $refundMetadataUpToDate = $this->isRefundMetadataUpToDate($order, $paymentsData);
                if (!$refundMetadataUpToDate) {
                    $this->orderMetadata->updateOrderCustomFieldsAfterSync($order, $paymentsData);
                }
                return;
            }

            $paymentMetadataComplete = false;

            foreach ($paymentsData as $payment) {
                $paymentMetaKey = 'Mercado Pago - Payment ' . $payment['id'];
                $existingMetadata = $order->get_meta($paymentMetaKey);

                if (!empty($existingMetadata)) {
                    $requiredFields = [
                        '[Amount',
                        '[Payment Type',
                        '[Payment Method',
                        '[Paid',
                        '[Coupon',
                        '[Refund'
                    ];

                    $allFieldsPresent = true;
                    foreach ($requiredFields as $field) {
                        if (!$this->orderMetadata->hasMetadataField($order, $paymentMetaKey, $field)) {
                            $allFieldsPresent = false;
                            break;
                        }
                    }

                    if ($allFieldsPresent) {
                        $paymentMetadataComplete = true;
                        break;
                    }
                }
            }

            if (!$paymentMetadataComplete || $currentStatus !== $mappedNewStatus) {
                $this->orderMetadata->updateOrderCustomFieldsAfterSync($order, $paymentsData);
            }
        } catch (Exception $e) {
            $this->logs->file->error('Mercado Pago: Error updating metadata if status changed: ' . $e->getMessage(), __CLASS__);
        }
    }

    /**
     * Register action that sync orders with pending status with corresponding status in mercadopago
     *
     * @return void
     */
    public function registerSyncPendingStatusOrdersAction(): void
    {
        add_action(self::RETURNED_PREFERENCE_HOOK, [$this, 'syncReturnedPreference'], 10, 2);
        add_action('mercadopago_sync_pending_status_order_action', [$this, 'syncPendingStatusOrders']);
    }

    public function syncReturnedPreference(int $orderId, int $retry = 0): void
    {
        $order = wc_get_order($orderId);
        if (
            !$order instanceof WC_Order || !$order->needs_payment()
            || !in_array($order->get_payment_method(), [BasicGateway::ID, CreditsGateway::ID], true)
        ) {
            return;
        }
        try {
            $this->syncOrderStatus($order);
        } catch (\DomainException $unconfirmed) {
            // A successful provider lookup found no applicable payment. A later notification can settle it.
            $this->logs->file->info('Checkout return awaits a confirmed payment', __CLASS__);
        } catch (Exception $unavailable) {
            if ($retry >= self::RETURNED_PREFERENCE_MAX_RETRIES) {
                $this->logs->file->warning('Checkout return reconciliation exhausted its retries', __CLASS__);
                return;
            }
            wp_schedule_single_event(time() + 3600, self::RETURNED_PREFERENCE_HOOK, [$orderId, $retry + 1]);
            $this->logs->file->warning('Checkout return reconciliation will retry', __CLASS__);
        }
    }

    public function syncPendingStatusOrders(): void
    {
        try {
            $orders = wc_get_orders(array(
                'limit'    => -1,
                'status'   => 'pending',
                'meta_query' => array(
                    'relation' => 'AND',
                    array(
                        'key' => 'is_production_mode',
                        'compare' => 'EXISTS'
                    ),
                    array(
                        'key' => 'blocks_payment',
                        'compare' => 'EXISTS'
                    ),
                    array(
                        'relation' => 'OR',
                        array(
                            'key' => '_Mercado_Pago_Payment_IDs',
                            'value' => '',
                            'compare' => '!='
                        ),
                        array(
                            'relation' => 'AND',
                            array(
                                'key' => '_mp_payment_contract',
                                'value' => OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1,
                                'compare' => '='
                            ),
                            array('key' => '_mp_pp_order_id', 'value' => '', 'compare' => '!=')
                        )
                    )
                )
            ));

            foreach ($orders as $order) {
                try {
                    if ($this->orderStatus->isProcessingStatusInCurrentRequest((int) $order->get_id())) {
                        continue;
                    }
                    $failures = $this->orderMetadata->getSyncCronErrorCount($order);
                    if ($failures >= 3 && $this->orderMetadata->syncRetryDelayed($order)) {
                        continue;
                    }

                    $status = $this->syncOrderStatus($order);
                    if ($status === OrdersPostPaymentProcessor::SYNC_COMPLETED && $failures > 0) {
                        $this->orderMetadata->clearSyncCronErrors($order);
                    }
                } catch (OrderStatusLockException $ex) {
                    if ($ex->getReason() === OrderStatusLockException::REASON_BUSY) {
                        // Contention is not a sync failure: another worker owns the order, try next run.
                        $this->logs->file->warning("Order {$order->get_id()} busy during sync cron", __CLASS__);
                        continue;
                    }

                    // The lock could not be provided or kept (unavailable/lost): that can be persistent, so it
                    // counts toward the retry cooldown.
                    $this->orderMetadata->incrementSyncCronErrorCount($order);
                    $this->logs->file->error(
                        "Unable to update order {$order->get_id()} on action got error: {$ex->getMessage()}",
                        __CLASS__
                    );
                } catch (Exception $ex) {
                    // Includes PixCompletionException: a completion that keeps failing (payment_complete()
                    // swallowed, checkpoint not saved) enters the cooldown instead of repeating the full
                    // approval flow on every run.
                    $this->orderMetadata->incrementSyncCronErrorCount($order);
                    $error_message = "Unable to update order {$order->get_id()} on action got error: {$ex->getMessage()}";

                    $this->logs->file->error(
                        $error_message,
                        __CLASS__
                    );
                }
            }

            $this->sendEventOnAction('success');
        } catch (Exception $ex) {
            $error_message = "Unable to update batch of orders on action got error: {$ex->getMessage()}";

            $this->logs->file->error(
                $error_message,
                __CLASS__
            );
            $this->sendEventOnAction('error', $error_message);
        }
    }

    /**
     * Register/Unregister cron job that sync pending orders
     *
     * @param string $value
     *
     * @return void
     */
    public function selectSyncPendingStatusOrdersCron(string $value): void
    {
        $action = 'mercadopago_sync_pending_status_order_action';

        if ($value !== 'no') {
            $this->cron->registerScheduledEvent($value, $action);
        } else {
            $this->cron->unregisterScheduledEvent($action);
        }

        $this->sendEventOnSelect($value);
    }

    /**
     * Register meta box addition on order page
     *
     * @param mixed $callback
     *
     * @return void
     */
    public function registerMetaBox($callback): void
    {
        add_action('add_meta_boxes_shop_order', $callback);
        add_action('add_meta_boxes_woocommerce_page_wc-orders', $callback);
    }

    /**
     * Add a meta box to screen
     *
     * @param string $id
     * @param string $title
     * @param string $name
     * @param array $args
     *
     * @return void
     */
    public function addMetaBox(string $id, string $title, string $name, array $args): void
    {
        add_meta_box($id, $title, function () use ($name, $args) {
            $this->template->getWoocommerceTemplate($name, $args);
        });
    }

    /**
     * Register order details after order table
     *
     * @param mixed $callback
     *
     * @return void
     */
    public function registerOrderDetailsAfterOrderTable($callback): void
    {
        add_action('woocommerce_order_details_after_order_table', $callback);
    }

    /**
     * Register email before order table
     *
     * @param mixed $callback
     *
     * @return void
     */
    public function registerEmailBeforeOrderTable($callback): void
    {
        add_action('woocommerce_email_before_order_table', $callback);
    }

    /**
     * Register total line after WooCommerce order totals callback
     *
     * @param mixed $callback
     *
     * @return void
     */
    public function registerAdminOrderTotalsAfterTotal($callback): void
    {
        add_action('woocommerce_admin_order_totals_after_total', $callback);
    }

    /**
     * Add order note
     *
     * @param WC_Order $order
     * @param string $description
     * @param int $isCustomerNote
     * @param bool $addedByUser
     *
     * @return void
     */
    public function addOrderNote(WC_Order $order, string $description, int $isCustomerNote = 0, bool $addedByUser = false)
    {
        $order->add_order_note($description, $isCustomerNote, $addedByUser);
    }

    /**
     * Set ticket metadata in the order
     *
     * @param WC_Order $order
     * @param $data
     *
     * @return void
     */
    public function setTicketMetadata(WC_Order $order, $data): void
    {
        $externalResourceUrl = $data['transaction_details']['external_resource_url'];
        $this->orderMetadata->setTicketTransactionDetailsData($order, $externalResourceUrl);
        $order->save();
    }

    public function setPixMetadata(PixGateway $gateway, WC_Order $order, $data): void
    {
        $transactionAmount = $data['transaction_amount'];
        $qrCodeBase64      = $data['point_of_interaction']['transaction_data']['qr_code_base64'];
        $qrCode            = $data['point_of_interaction']['transaction_data']['qr_code'];

        $this->orderMetadata->setTransactionAmountData($order, $transactionAmount);
        $this->orderMetadata->setPixQrBase64Data($order, $qrCodeBase64);
        $this->orderMetadata->setPixQrCodeData($order, $qrCode);
        $this->orderMetadata->setPixExpirationDateData($order, $gateway->getCheckoutExpirationDate());
        $this->orderMetadata->setPixOnData($order, 1);

        $order->save();
    }

    /**
     * Send an datadog event inside the sync order status action on fail and success
     */
    private function sendEventOnAction($value, $message = null)
    {
        $this->datadog->sendEvent('order_sync_status_action', $value, $message);
    }

    /**
     * Send an datadog event when an seller toggles (activating or deactivating) the cron button
     */
    private function sendEventOnSelect($value)
    {
        $this->datadog->sendEvent('order_toggle_cron', $value);
    }
}
