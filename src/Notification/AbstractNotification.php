<?php

namespace MercadoPago\Woocommerce\Notification;

use MercadoPago\Woocommerce\Helpers\Arrays;
use Exception;
use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Exceptions\OrderStatusLockException;
use MercadoPago\Woocommerce\Exceptions\PaymentEvidenceUnavailableException;
use MercadoPago\Woocommerce\Exceptions\PixCompletionException;
use MercadoPago\Woocommerce\Exceptions\TransactionLockBusyException;
use MercadoPago\Woocommerce\Interfaces\NotificationInterface;
use MercadoPago\Woocommerce\Libraries\Logs\Logs;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\PaymentAttempt;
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

    /** Refund classification certified by the provider for the notification being processed. */
    private ?bool $verifiedRefund = null;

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
            $this->verifiedRefund = null;

            $data = Arrays::fromJsonObject((array) $data);
            $order_key = $data['external_reference'] ?? '';

            if (!is_string($order_key) || $order_key === '') {
                $message = 'external_reference not found';
                $this->logs->file->error($message, __CLASS__, $data);
                $this->setResponse(422, $message);
                return;
            }

            $invoice_prefix = get_option('_mp_store_identificator', 'WC-');
            $orderNumber = substr($order_key, strlen($invoice_prefix));
            $id = null;
            $order = null;
            if (($invoice_prefix === '' || strpos($order_key, $invoice_prefix) === 0) && ctype_digit($orderNumber) && (string) (int) $orderNumber === $orderNumber) {
                $id = (int) $orderNumber;
                $order = wc_get_order($id);
                if (!$order instanceof WC_Order) {
                    // A changed prefix can point at a refund object: resolve the recorded attempt instead.
                    $order = null;
                }
            }
            $resolvedByPrefix = (bool) $order;
            if (!$order) {
                $order = PaymentAttempt::findOrderForNotification($data);
                $id = $order ? $order->get_id() : null;
            }

            if (!$order) {
                $message = 'Order is invalid';
                $this->logs->file->error($message, __CLASS__, $data);
                $this->setResponse(422, $message);
                return;
            }

            if ($order->get_id() !== $id) {
                $message = 'Order error';
                $this->logs->file->error($message, __CLASS__, $order);
                $this->setResponse(422, $message);
                return;
            }

            try {
                if (!$this->verifyLegacyOrder($order, $data, $resolvedByPrefix)) {
                    return;
                }
            } catch (\DomainException $mismatch) {
                $original = $resolvedByPrefix ? PaymentAttempt::findOrderForNotification($data) : null;
                if (!$original || $original->get_id() === $id) {
                    if ($this->orderStatus->isOwnedBySmartPixOrders($order)) {
                        $this->setResponse(200, 'Notification ignored');
                        return;
                    }
                    throw $mismatch;
                }
                $order = $original;
                if (!$this->verifyLegacyOrder($order, $data)) {
                    return;
                }
            }
            $this->logs->file->info('Updating metadata and status with data', __CLASS__, $data);

            $this->handleSuccessfulRequestInternal($data, $order);
        } catch (OrderStatusLockException | PixCompletionException $e) {
            // Pix update not applied: persist a retry first, then answer with a recoverable error
            // so the sender redelivers. Never report success for something that was not processed.
            $this->logs->file->warning($e->getMessage(), static::class);
            $this->queuePixRetry($order ?? null, $data);
            $this->setResponse(503, 'Order is being processed, try again');
        } catch (TransactionLockBusyException $e) {
            $this->logs->file->warning($e->getMessage(), static::class);
            $this->setResponse(503, 'Order is being processed, try again');
        } catch (Exception $e) {
            $this->logs->file->error($e->getMessage(), static::class, $this->rejectedNotificationContext((array) $data));
            $this->setResponse(422, 'Notification could not be processed');
        }
    }

    private function verifyLegacyOrder(WC_Order $order, array $data, bool $checkPrefixCollision = false): bool
    {
        if ($this->orderStatus->isOwnedBySmartPixOrders($order)) {
            $this->logs->file->info('Legacy notification ignored for a Smart Pix Orders contract', __CLASS__);
            // Keep a trace of an approved payment of another method without changing the order.
            try {
                $this->orderStatus->verifyNotification($order, $data, true);
            } catch (\DomainException $mismatch) {
                if ($checkPrefixCollision) {
                    throw $mismatch;
                }
                $this->setResponse(200, 'Notification ignored');
                return false;
            } catch (\Exception $unverified) {
                $this->setResponse(200, 'Notification ignored');
                return false;
            }
            try {
                $this->smartPixLegacyPaymentNotice()->record($order, $data, 'notification');
                $this->orderStatus->recordApprovedPaymentsOnSmartPixOrder($order, $data);
            } catch (\Exception $unverified) {
                // The Orders receiver still owns this order. Only a verified
                // additional Payments charge may become a merchant-facing note.
            }
            $this->setResponse(200, 'Notification ignored');
            return false;
        }
        try {
            $this->verifiedRefund = $this->orderStatus->verifyNotification($order, $data);
            return true;
        } catch (PaymentEvidenceUnavailableException $unavailable) {
            $this->setResponse(503, 'Payment verification temporarily unavailable');
            return false;
        }
    }

    /** Keep rejected webhook logs identifiable without including payer or payment instrument data. */
    private function rejectedNotificationContext(array $data): array
    {
        $context = [];
        foreach (['external_reference', 'status'] as $field) {
            $value = $data[$field] ?? null;
            if (is_string($value) && preg_match('/^[^\p{C}]{1,256}$/uD', $value)) {
                $context[$field] = $value;
            }
        }

        $payments = $data['payments_details'] ?? $data['payments'] ?? [$data];
        foreach (array_slice((array) $payments, 0, 10) as $entry) {
            $id = ((array) $entry)['id'] ?? null;
            if ((is_int($id) || is_string($id)) && preg_match('/^[0-9]{1,32}$/D', (string) $id)) {
                $context['payment_ids'][] = (string) $id;
            }
        }
        return $context;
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
        if ($this->verifiedRefund ?? OrderStatus::isRefundEvidence((array) $data)) {
            $processedStatus = 'refunded';
        } elseif (
            $processedStatus === 'approved' && isset($data['payments'])
            && !in_array('approved', array_column($data['payments'], 'status'), true)
        ) {
            throw new \DomainException('Merchant order has no confirmed approval');
        }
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
        if ($key === \MercadoPago\Woocommerce\Helpers\PaymentMetadata::PAYMENT_IDS_META_KEY) {
            $value = \MercadoPago\Woocommerce\Helpers\PaymentMetadata::preserveOrderPaymentIds($order->get_meta($key, false), $value);
        }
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
