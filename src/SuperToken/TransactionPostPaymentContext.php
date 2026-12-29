<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

use MercadoPago\Woocommerce\Api\Core\CoreRequestContext;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Helpers\Device;
use MercadoPago\Woocommerce\Helpers\Numbers;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\Order\TransactionResolver;
use MercadoPago\Woocommerce\WoocommerceMercadoPago;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

/** Correlates server-fetched facts; neither an external reference nor a prefix proves ownership. */
final class TransactionPostPaymentContext
{
    private WoocommerceMercadoPago $plugin;
    private TransactionAttemptRepository $attempts;

    public function __construct(WoocommerceMercadoPago $plugin, TransactionAttemptRepository $attempts)
    {
        $this->plugin = $plugin;
        $this->attempts = $attempts;
    }

    public function candidate(array $notification): WC_Order
    {
        $prefix = $this->plugin->storeConfig->getStoreId();
        $reference = $notification['external_reference'] ?? null;
        if (!is_string($reference) || preg_match('/\A' . preg_quote($prefix, '/') . '([1-9][0-9]{0,18})\z/D', $reference, $match) !== 1
            || (string) (int) $match[1] !== $match[1]) {
            throw new TransactionException('invalid_linkage');
        }
        $order = wc_get_order((int) $match[1]);
        if (!$order instanceof WC_Order || $order->get_id() !== (int) $match[1]) {
            throw new TransactionException('invalid_linkage');
        }
        return $order;
    }

    public function request(WC_Order $order): CoreRequestContext
    {
        $token = $this->plugin->orderStatus->getAccessTokenForOrder($order);
        if ($token === '') {
            throw new TransactionException('authentication');
        }
        return new CoreRequestContext($token, $this->constant('MP_PLATFORM_ID'), Device::getDeviceProductId(), $this->plugin->storeConfig->getIntegratorId());
    }

    public function build(WC_Order $order, string $reference, array $snapshot, ?array $notification = null): array
    {
        if (!TransactionReferences::isOrderId($reference)
            || $this->plugin->orderMetadata->getPaymentContract($order) === OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1) {
            throw new TransactionException('invalid_linkage');
        }
        $attempt = null;
        $binding = (new TransactionResolver($this->plugin->orderMetadata, $this->plugin->logs->file, $this->attempts))->resolve($order, $reference);
        foreach ($this->attempts->all($order) as $record) {
            if ($record['order_reference'] === $reference) {
                $attempt = $record;
                break;
            }
        }
        if ($attempt !== null && ($binding['origin'] !== 'orders' || $binding['product'] !== 'fast_payments')) {
            throw new TransactionException('invalid_linkage');
        }
        // Public GET is seller-scoped (FindOrderById receives the authenticated caller).
        // It does not echo collector/platform as the internal DTO does.
        $headers = $this->request($order)->toHeaders();
        if (preg_match('/([0-9]+)\z/D', $headers['Authorization'], $seller) !== 1) {
            throw new TransactionException('authentication');
        }
        $sellerReference = $seller[1];
        if ($notification !== null && ($notification['platform_id'] ?? null) !== $this->constant('MP_PLATFORM_ID')) {
            throw new TransactionException('invalid_linkage');
        }
        foreach (['collector_id' => $sellerReference, 'platform_id' => $this->constant('MP_PLATFORM_ID')] as $field => $expected) {
            if (isset($snapshot[$field]) && $snapshot[$field] !== $expected) {
                throw new TransactionException('invalid_linkage');
            }
        }
        $ratio = $attempt['currency_ratio'] ?? $order->get_meta(OrderMetadata::CURRENCY_RATIO);
        $missingRatio = $ratio === '' || $ratio === null;
        $ratio = $missingRatio ? 1.0 : (float) $ratio;
        $currency = $attempt['currency'] ?? $order->get_currency();
        $saved = null;
        if ($attempt === null) {
            $payment = $snapshot['payments'][0] ?? [];
            $products = [$this->constant('MP_PRODUCT_ID_DESKTOP')];
            if (defined('MP_PRODUCT_ID_MOBILE')) {
                $products[] = MP_PRODUCT_ID_MOBILE;
            }
            if ($order->get_payment_method() !== CustomGateway::ID
                || (($snapshot['metadata']['checkout_type'] ?? null) !== 'super_token' && ($payment['processed_with_super_token'] ?? null) !== true)
                || !is_string($snapshot['currency'] ?? null) || !in_array($snapshot['product_id'] ?? null, $products, true)
                || ($snapshot['store']['id'] ?? null) !== $this->plugin->storeConfig->getStoreId()
                || !is_string($snapshot['store']['url'] ?? null)
                || rtrim($snapshot['store']['url'], '/') !== rtrim(home_url('/'), '/')) {
                throw new TransactionException('unresolved_linkage');
            }
            $currency = $snapshot['currency'];
            // A recovery reference may carry the attempt's own amount and quote, unaffected by later order edits.
            $saved = TransactionReferences::recoveryContext($order, $reference);
            if ($saved !== null) {
                if ($saved['currency'] !== $currency) {
                    throw new TransactionException('invalid_linkage');
                }
                $ratio = $saved['ratio'];
                $missingRatio = false;
            }
        }
        if ($currency !== $order->get_currency() && $missingRatio) {
            $gateways = $this->plugin->woocommerce->payment_gateways()->payment_gateways();
            $gateway = $gateways[CustomGateway::ID] ?? null;
            if ($gateway instanceof CustomGateway && $this->plugin->helpers->currency->getCurrencyCode($gateway) === $currency) {
                $ratio = $this->plugin->helpers->currency->getRatio($gateway);
            } elseif ($attempt === null) {
                throw new TransactionException('unresolved_linkage');
            } else {
                // Read the stored amount even when no conversion context is available for native effects.
                $ratio = 0.0;
            }
        }
        if (preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1 || ($attempt === null && (!is_finite($ratio) || $ratio <= 0))) {
            throw new TransactionException('invalid_amount');
        }
        // Historical reads use the stored provider total regardless of current order edits.
        $amount = $attempt['amount'] ?? $saved['amount'] ?? Numbers::formatByCurrency($currency,
            Numbers::calculateByCurrency($currency, (float) $order->get_total(), $ratio));
        $externalReference = $attempt['external_reference'] ?? $this->plugin->storeConfig->getStoreId() . $order->get_id();
        if ($attempt !== null && ($attempt['seller_reference'] !== $sellerReference || $attempt['gateway_id'] !== CustomGateway::ID
            || $attempt['environment'] !== 'production')) {
            throw new TransactionException('invalid_linkage');
        }
        return ['order_id' => $order->get_id(), 'gateway_id' => CustomGateway::ID, 'seller_reference' => $sellerReference,
            'environment' => 'production', 'site_id' => $this->plugin->sellerConfig->getSiteId(),
            'external_reference' => $externalReference, 'order_reference' => $reference,
            'payment_reference' => $attempt['payments'][0]['reference'] ?? null, 'attempt_id' => $attempt['attempt_id'] ?? $reference,
            'amount' => $amount, 'currency' => $currency, 'ratio' => $ratio,
            'native_currency' => $attempt['native_currency'] ?? $saved['native_currency'] ?? $order->get_currency(), 'attempt' => $attempt];
    }

    public static function requireCurrentFinancialContext(WC_Order $order, array $context): void
    {
        $ratio = $context['ratio'];
        if (!is_finite($ratio) || $ratio <= 0 || $order->get_currency() !== $context['native_currency']
            || Numbers::formatByCurrency($context['currency'],
                Numbers::calculateByCurrency($context['currency'], (float) $order->get_total(), $ratio)) !== $context['amount']) {
            throw new TransactionException('invalid_linkage');
        }
    }

    private function constant(string $name): string
    {
        return defined($name) ? (string) constant($name) : '';
    }

    public function associate(WC_Order $order, TransactionResult $transaction, array $context): array
    {
        $data = $transaction->toArray();
        $record = $context['attempt'] ?? [
            'schema_version' => 1, 'attempt_id' => $data['attempt_id'], 'order_id' => $order->get_id(),
            'gateway_id' => $context['gateway_id'], 'seller_reference' => $context['seller_reference'],
            'environment' => $context['environment'], 'external_reference' => $context['external_reference'],
            'amount' => $data['amount'], 'currency' => $data['currency'],
            'currency_ratio' => $context['ratio'], 'native_currency' => $context['native_currency'],
            'fingerprint' => hash('sha256', json_encode([$context['gateway_id'], $context['seller_reference'], $context['environment'],
                $context['external_reference'], $data['amount'], $data['currency']], JSON_THROW_ON_ERROR)),
            'idempotency_key' => null, 'order_reference' => $data['order_reference'], 'operations' => [],
        ];
        $record['payments'] = [['reference' => $data['transaction_reference'], 'amount' => $data['amount'], 'currency' => $data['currency']]];
        $record['dispatch_state'] = 'resolved';
        foreach (['state', 'source_status', 'source_status_detail'] as $field) {
            $record[$field] = $data[$field];
        }
        return $this->attempts->save($order, $record);
    }
}
