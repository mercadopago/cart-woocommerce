<?php

namespace MercadoPago\Woocommerce\Notification;

use Exception;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Exceptions\OrderStatusLockException;
use MercadoPago\Woocommerce\Exceptions\PixCompletionException;
use MercadoPago\Woocommerce\Interfaces\NotificationInterface;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\SmartPix\Adapters\WooCommerce\SmartPixLegacyPaymentNotice;
use MercadoPago\Woocommerce\Interfaces\MercadoPagoGatewayInterface;
use WC_Order;
use WC_Order_Refund;

if (!defined('ABSPATH')) {
    exit;
}

abstract class AbstractNotification implements NotificationInterface
{
    public MercadoPagoGatewayInterface $gateway;

    public Logs $logs;

    public OrderStatus $orderStatus;

    public Seller $seller;

    public Store $store;

    /**
     * AbstractNotification constructor
     *
     * @param MercadoPagoGatewayInterface $gateway
     * @param Logs $logs
     * @param OrderStatus $orderStatus
     * @param Seller $seller
     * @param Store $store
     */
    public function __construct(
        MercadoPagoGatewayInterface $gateway,
        Logs $logs,
        OrderStatus $orderStatus,
        Seller $seller,
        Store $store
    ) {
        $this->gateway     = $gateway;
        $this->logs        = $logs;
        $this->orderStatus = $orderStatus;
        $this->seller      = $seller;
        $this->store       = $store;
    }

    /**
     * Handle Notification Request
     *
     * @param mixed $data
     *
     * @return void
     */
    public function handleReceivedNotification($data)
    {
        $this->logs->file->info('Received data content', __CLASS__, $data);
    }

    public function handleSuccessfulRequest($data): void
    {
        try {
            $this->logs->file->info('Starting to process update...', __CLASS__);

            $order_key = $data['external_reference'];

            if (empty($order_key)) {
                $message = 'external_reference not found';
                $this->logs->file->error($message, __CLASS__, $data);
                $this->setResponse(422, $message);
            }

            $invoice_prefix = get_option('_mp_store_identificator', 'WC-');
            $id = (int) str_replace($invoice_prefix, '', $order_key);
            $order = wc_get_order($id);

            if (!$order) {
                $message = 'Order is invalid';
                $this->logs->file->error($message, __CLASS__, $data);
                $this->setResponse(422, $message);
            }

            if ($order->get_id() !== $id) {
                $message = 'Order error';
                $this->logs->file->error($message, __CLASS__, $order);
                $this->setResponse(422, $message);
            }

            // Smart Pix Orders state is applied only by its own receiver; acknowledge the legacy
            // notification without status effects. Only the extra-payment traces below are written.
            if ($this->orderStatus->isOwnedBySmartPixOrders($order)) {
                $this->logs->file->info('Legacy notification ignored for a Smart Pix Orders contract', __CLASS__);
                // Keep a trace of an approved payment of another method without changing the order.
                $this->smartPixLegacyPaymentNotice()->record($order, $data, 'notification');
                // Lists it for the multiple approved payments metric; counted with the confirmed Smart Pix approval.
                $this->orderStatus->recordApprovedPaymentsOnSmartPixOrder($order, $data);
                $this->setResponse(200, 'Notification ignored');
                return;
            }

            $this->logs->file->info('Updating metadata and status with data', __CLASS__, $data);

            $this->handleSuccessfulRequestInternal($data, $order);
        } catch (OrderStatusLockException | PixCompletionException $e) {
            // Pix update not applied: persist a retry first, then answer with a recoverable error
            // so the sender redelivers. Never report success for something that was not processed.
            $this->logs->file->warning($e->getMessage(), static::class);
            $this->queuePixRetry($order ?? null, $data);
            $this->setResponse(503, 'Order is being processed, try again');
        } catch (Exception $e) {
            $this->setResponse(422, $e->getMessage());
            $this->logs->file->error($e->getMessage(), static::class, $data);
        }
    }

    /**
     * @param WC_Order|false|null $order
     * @param mixed $data
     */
    private function queuePixRetry($order, $data): void
    {
        global $mercadopago;

        if (!$order instanceof WC_Order || !isset($mercadopago->pixStatusRetry)) {
            return;
        }

        $reference = is_array($data) ? (string) ($data['id'] ?? '') : '';
        $mercadopago->pixStatusRetry->enqueue((int) $order->get_id(), $this->retrySource(), $reference);
    }

    /**
     * Channel name stored with the retry: core | webhook | ipn.
     */
    protected function retrySource(): string
    {
        return 'core';
    }

    /**
     * @param array $data
     * @param WC_Order|WC_Order_Refund $order
     **/
    abstract public function handleSuccessfulRequestInternal($data, $order): void;

    /** Composition seam for the Smart Pix legacy payment trace; tests replace it. */
    protected function smartPixLegacyPaymentNotice(): SmartPixLegacyPaymentNotice
    {
        return SmartPixLegacyPaymentNotice::fromPlugin();
    }

    /**
     * Process order status
     *
     * @param string $processedStatus
     * @param WC_Order $order
     * @param mixed $data
     *
     * @return bool true when the status was applied; false when a refund failed to be created
     * @throws Exception
     */
    public function processStatus(string $processedStatus, WC_Order $order, $data): bool
    {
        return $this->orderStatus->processStatus($processedStatus, $data, $order, get_class($this->gateway), $this->retrySource());
    }

    /**
     * Update order meta
     *
     * @param WC_Order $order
     * @param string $key
     * @param mixed $value
     *
     * @return void
     */
    public function updateMeta(WC_Order $order, string $key, $value): void
    {
            $order->update_meta_data($key, $value);
    }

    /**
     * Set response
     *
     * @param int $status
     * @param string $message
     *
     * @return void
     */
    public function setResponse(int $status, string $message): void
    {
        $response = [
            'status'  => $status,
            'message' => $message,
        ];

        wp_send_json($response, $status);
    }
}
