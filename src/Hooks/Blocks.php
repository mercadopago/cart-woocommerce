<?php

namespace MercadoPago\Woocommerce\Hooks;

use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use MercadoPago\Woocommerce\Gateways\BasicGateway;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Helpers\Numbers;

if (!defined('ABSPATH')) {
    exit;
}

class Blocks
{
    public function registerFastPaymentsCartAmount(): void
    {
        if (!function_exists('woocommerce_store_api_register_endpoint_data') || !class_exists(CartSchema::class)) {
            return;
        }

        woocommerce_store_api_register_endpoint_data([
            'endpoint' => CartSchema::IDENTIFIER,
            'namespace' => 'mercadopago_fast_payments',
            'data_callback' => [$this, 'fastPaymentsCartAmount'],
            'schema_callback' => static function (): array {
                return [
                    'cart_total' => ['type' => 'string', 'readonly' => true],
                    'amount' => ['type' => 'string', 'readonly' => true],
                ];
            },
        ]);
    }

    public function fastPaymentsCartAmount(): array
    {
        $cart = WC()->cart;
        $gateways = WC()->payment_gateways()->payment_gateways();
        $gateway = $gateways[CustomGateway::ID] ?? null;
        if (!$gateway instanceof CustomGateway || !$this->canShowFastPayments($gateway, $gateways[BasicGateway::ID] ?? null)) {
            return [];
        }

        $currency = $gateway->mercadopago->helpers->currency;
        try {
            $ratio = $currency->getRatio($gateway);
            $code = $currency->getCurrencyCode($gateway);
        } catch (\Exception $failure) {
            return [];
        }
        if (!is_finite($ratio) || $ratio <= 0) {
            return [];
        }

        $total = (float) $cart->get_total('edit');
        return [
            'cart_total' => (string) wc_add_number_precision($total),
            'amount' => Numbers::formatByCurrency($code, Numbers::calculateByCurrency($code, $total, $ratio)),
        ];
    }

    /**
     * The saved methods show in the card row or, with that row off, in the Checkout Pro row.
     *
     * @param mixed $basicGateway
     */
    private function canShowFastPayments(CustomGateway $customGateway, $basicGateway): bool
    {
        if ($customGateway->is_available()) {
            return $customGateway->isSuperTokenAvailable() && !$customGateway->isMissingCredentials();
        }

        return $basicGateway instanceof BasicGateway && $basicGateway->is_available() && $basicGateway->isFastPaymentsEnabled();
    }

    /**
     * Register cart block update event
     *
     * @param mixed $callback
     *
     * @return void
     */
    public function registerBlocksEnqueueCheckoutScriptsBefore($callback): void
    {
        add_action('woocommerce_blocks_enqueue_checkout_block_scripts_before', $callback);
    }

    /**
     * Register cart block update event
     *
     * @param string $namespace
     * @param mixed $callback
     *
     * @return void
     */
    public function registerBlocksUpdated(string $namespace, $callback): void
    {
        woocommerce_store_api_register_update_callback([
            'namespace' => $namespace,
            'callback'  => $callback,
        ]);
    }
}
