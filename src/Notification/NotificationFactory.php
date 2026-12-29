<?php

namespace MercadoPago\Woocommerce\Notification;

use MercadoPago\Woocommerce\Interfaces\MercadoPagoGatewayInterface;
use MercadoPago\Woocommerce\Interfaces\NotificationInterface;
use MercadoPago\Woocommerce\Order\TransactionReferences;

if (!defined('ABSPATH')) {
    exit;
}

class NotificationFactory
{
    /**
     * Create a notification handler based on $data
     *
     * @param array $data data from $_GET
     *
     * @return NotificationInterface
     */
    public function createNotificationHandler(MercadoPagoGatewayInterface $gateway, array $data): NotificationInterface
    {
        global $mercadopago;

        $topic  = $data['topic'] ?? '';
        $type   = $data['type'] ?? '';
        $source = $data['source_news'] ?? '';
        $orders = TransactionReferences::isOrderId($data['pporder_id'] ?? $data['pporder.id'] ?? null);

        if (!$orders && $type === 'payment' && $source === 'webhooks') {
            return new WebhookNotification(
                $gateway,
                $mercadopago->logs,
                $mercadopago->orderStatus,
                $mercadopago->sellerConfig,
                $mercadopago->storeConfig,
                $mercadopago->helpers->requester
            );
        }

        if (!$orders && $topic === 'merchant_order' && $source === 'ipn') {
            return new IpnNotification(
                $gateway,
                $mercadopago->logs,
                $mercadopago->orderStatus,
                $mercadopago->sellerConfig,
                $mercadopago->storeConfig,
                $mercadopago->helpers->requester
            );
        }

        return new CoreNotification(
            $gateway,
            $mercadopago->logs,
            $mercadopago->orderStatus,
            $mercadopago->sellerConfig,
            $mercadopago->storeConfig,
            $mercadopago->coreApi->notifications
        );
    }
}
