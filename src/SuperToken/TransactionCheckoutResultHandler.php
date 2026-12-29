<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

use MercadoPago\Woocommerce\Gateways\AbstractGateway;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

final class TransactionCheckoutResultHandler
{
    public function persist(AbstractGateway $gateway, WC_Order $order, TransactionResult $result, array $context): void
    {
        if (!$order->is_paid()) {
            $gateway->mercadopago->orderMetadata->setFastPaymentsTransactionData($order, $result->toArray(), $context['ratio']);
        }
        if ($result->state() === 'confirmed') {
            $gateway->mercadopago->orderStatus->setOrderStatus($order, 'failed', 'pending');
        }
    }

    public function present(AbstractGateway $gateway, WC_Order $order, TransactionResult $result): array
    {
        if ($result->state() === 'confirmed') {
            $message = $gateway->mercadopago->orderStatus->getOrderStatusMessage('accredited');
            $gateway->mercadopago->helpers->notices->storeApprovedStatusNotice($message);
        }
        if (in_array($result->state(), ['confirmed', 'processing', 'under_review'], true)) {
            return $this->continueCheckout($gateway, $order);
        }
        throw new TransactionException($result->state() === 'declined' ? 'declined' : 'unresolved_transaction');
    }

    public function continueCheckout(AbstractGateway $gateway, WC_Order $order): array
    {
        $gateway->mercadopago->helpers->cart->emptyCart();
        return ['result' => 'success', 'redirect' => $order->get_checkout_order_received_url()];
    }
}
