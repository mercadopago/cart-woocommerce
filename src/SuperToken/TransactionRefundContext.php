<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Helpers\Numbers;
use WC_Order;
use WC_Order_Refund;

if (!defined('ABSPATH')) {
    exit;
}

/** Captures the actual native refund object before WooCommerce calls the gateway. */
final class TransactionRefundContext
{
    /** Marks a refund whose request carried line items, saved or not. */
    public const LINE_ITEMS_REQUESTED_META = '_mp_fast_payments_refund_line_items';

    private ?WC_Order_Refund $refund = null;

    public function capture(WC_Order_Refund $refund, array $args): void
    {
        $this->refund = !empty($args['refund_payment']) ? $refund : null;
        // WooCommerce judges a partial refund by the requested line items, which zeroed panel rows leave
        // unsaved. WooCommerce saves the refund after this hook, so the marker keeps that input.
        if (!empty($args['line_items'])) {
            $order = wc_get_order($args['order_id'] ?? 0);
            if ($order instanceof WC_Order && $order->get_payment_method() === CustomGateway::ID) {
                $refund->update_meta_data(self::LINE_ITEMS_REQUESTED_META, 'yes');
            }
        }
    }

    public function resolve(WC_Order $order, float $amount): WC_Order_Refund
    {
        $refund = $this->refund;
        if ($refund === null || $refund->get_id() <= 0 || $refund->get_parent_id('edit') !== $order->get_id()
            || $refund->get_currency('edit') !== $order->get_currency() || !is_finite($amount) || $amount <= 0
            || Numbers::formatByCurrency($order->get_currency(), -(float) $refund->get_total('edit'))
                !== Numbers::formatByCurrency($order->get_currency(), $amount)) {
            throw new TransactionException('invalid_refund_context');
        }
        return $refund;
    }
}
