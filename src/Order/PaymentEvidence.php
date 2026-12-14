<?php

namespace MercadoPago\Woocommerce\Order;

use MercadoPago\Woocommerce\Helpers\Arrays;
use MercadoPago\Woocommerce\Helpers\Numbers;
use MercadoPago\Woocommerce\Exceptions\PaymentEvidenceUnavailableException;
use MercadoPago\Woocommerce\Gateways\PixGateway;
use MercadoPago\Woocommerce\Api\Http\HttpGetInterface;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

final class PaymentEvidence
{
    private const MAX_PREFERENCES = 10;
    private const MAX_PAYMENT_READS = 50;
    private const MAX_PIX_PAYMENT_READS = 10;

    private OrderMetadata $metadata;
    private HttpGetInterface $requester;

    /** @var callable|null Selects the credential for the original checkout mode. */
    private $modeToken;
    private ?Datadog $metrics;
    private bool $smartPixTrace = false;

    /** Only the shadow observation of a conventional payment may cross Orders ownership. */
    public function observeLegacyNotificationOnSmartPix(): self
    {
        $reader = clone $this;
        $reader->smartPixTrace = true;
        return $reader;
    }

    public function __construct(OrderMetadata $metadata, HttpGetInterface $requester, ?callable $modeToken = null, ?Datadog $metrics = null)
    {
        $this->metadata = $metadata;
        $this->modeToken = $modeToken;
        $this->metrics = $metrics;
        $this->requester = $requester;
    }

    /**
     * Each group represents one direct charge or one merchant order. Separate
     * attempts must never contribute their partial amounts to one another.
     */
    public function payments(WC_Order $order, array $headers, bool $pixOnly = false, array $extraIds = [], bool $forRefund = false, bool $requireComplete = false, bool $includeRefundHistory = false): array
    {
        if (
            (!$this->smartPixTrace && $this->metadata->getPaymentContract($order) === OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1)
            || ($pixOnly && $order->get_payment_method() !== PixGateway::ID)
        ) {
            $this->observe('mismatch');
            throw new \DomainException('Unexpected payment contract');
        }
        $sources = [];
        $unavailable = false;
        $incomplete = false;
        $preferences = array_reverse($this->metadata->getPreferenceIds($order));
        if (count($preferences) > self::MAX_PREFERENCES) {
            if ($forRefund && $requireComplete) {
                $this->observe('mismatch');
                throw new \DomainException('Refund requires complete payment history');
            }
            $incomplete = true;
            $preferences = array_slice($preferences, 0, self::MAX_PREFERENCES);
        }
        foreach ($preferences as $id) {
            try {
                $validated = $sources;
                $this->collectPreference($order, $id, $headers, $validated);
                $sources = $validated;
            } catch (\DomainException $e) {
                $incomplete = true;
            } catch (\Exception $e) {
                $unavailable = true;
            }
        }
        $ids = array_unique(array_merge($extraIds, $this->metadata->getPaymentIds($order), array_keys($sources)));
        $groups = [];
        $limit = $pixOnly ? self::MAX_PIX_PAYMENT_READS : self::MAX_PAYMENT_READS;
        if (count($ids) > $limit) {
            if ($forRefund && $requireComplete) {
                $this->observe('mismatch');
                throw new \DomainException('Refund requires complete payment history');
            }
            $ids = array_slice($ids, 0, $limit);
            $incomplete = true;
        }
        foreach ($ids as $id) {
            $id = (string) $id;
            if (!ctype_digit($id)) {
                $incomplete = true;
                continue;
            }
            $terms = PaymentAttempt::terms($order, 'payment', $id);
            $group = 'payment_' . $id;
            if (isset($sources[$id])) {
                [$group, $terms] = $sources[$id];
            }
            $legacySubscription = !$terms && $this->isLegacyRenewal($order, $id);
            $routing = $legacySubscription ? $this->renewalCredential($order) : [];
            $attemptHeaders = $this->headersFor($terms ?: $routing, $headers);
            try {
                $payment = $this->get('/v1/payments/' . $id, $attemptHeaders);
            } catch (\Exception $e) {
                $unavailable = true;
                continue;
            }
            unset($payment['_mp_verified_test_mode'], $payment['_mp_attempt_ratio'], $payment['_mp_subscription']);
            if (isset($sources[$id])) {
                $merchantOrder = (array) ($payment['order'] ?? []);
                if ((string) ($merchantOrder['id'] ?? '') !== $group) {
                    $incomplete = true;
                    continue;
                }
            } elseif (!$terms) {
                $terms = $this->legacyTerms($order, $payment, $legacySubscription);
                if ($terms) {
                    $terms += $routing;
                }
            }
            $collector = (string) ($terms['collector'] ?? '');
            if (preg_match('/-(\d+)$/D', (string) ($attemptHeaders[0] ?? ''), $matches)) {
                $collector = $matches[1];
            }
            if (
                !$terms || $collector === '' || (string) ($payment['collector_id'] ?? '') !== $collector
                || (isset($terms['order_id']) && $terms['order_id'] !== (string) $order->get_id())
                || (string) ($payment['id'] ?? '') !== $id
                || ($payment['external_reference'] ?? '') !== $terms['reference']
                || ($payment['currency_id'] ?? '') !== $terms['currency']
                || (!empty($terms['method']) && ($payment['payment_method_id'] ?? '') !== $terms['method'])
                || (!empty($terms['subscription']) && !in_array($payment['payment_type_id'] ?? '', ['credit_card', 'debit_card', 'prepaid_card'], true))
            ) {
                $incomplete = true;
                continue;
            }
            if (
                !in_array($payment['status'] ?? '', [
                'approved', 'authorized', 'cancelled', 'charged_back', 'in_mediation',
                'in_process', 'pending', 'refunded', 'rejected',
                ], true) || ($payment['status'] === 'approved'
                && (empty($payment['payment_method_id']) || empty($payment['payment_type_id'])))
            ) {
                if ($forRefund && $requireComplete) {
                    // This attempt belongs to the order, but its balance cannot be verified.
                    $this->observe('mismatch');
                    throw new \DomainException('Refund requires complete payment history');
                }
                $incomplete = true;
                continue;
            }
            if (!$this->claim($order, $id)) {
                $incomplete = true;
                continue;
            }
            if ($pixOnly && ($payment['payment_method_id'] ?? '') !== 'pix') {
                $closedCard = in_array($payment['payment_type_id'] ?? '', ['credit_card', 'debit_card', 'prepaid_card'], true)
                    && in_array($payment['status'], ['rejected', 'cancelled'], true);
                if (!$closedCard) {
                    $incomplete = true;
                }
                continue;
            }
            if (isset($terms['test_mode'])) {
                $payment['_mp_verified_test_mode'] = (bool) $terms['test_mode'];
                if (!empty($terms['subscription'])) {
                    $payment['_mp_subscription'] = true;
                }
            }
            $groups[$group]['terms'] = $terms;
            $groups[$group]['payments'][] = $payment;
        }

        $result = [];
        foreach ($groups as $group) {
            $settled = PaymentAttempt::settled($group['payments'], $group['terms']);
            foreach ($group['payments'] as $payment) {
                if (!$forRefund && $payment['status'] === 'approved' && !$settled) {
                    if (
                        $includeRefundHistory && is_numeric($payment['transaction_amount_refunded'] ?? null)
                        && is_numeric($payment['transaction_amount'] ?? null) && $payment['transaction_amount_refunded'] > 0
                        && $payment['transaction_amount_refunded'] <= $payment['transaction_amount']
                    ) {
                        // Render the verified refund as such. Never expose an approved
                        // status from a charge whose net balance cannot settle the order.
                        $payment['status'] = 'refunded';
                        $payment['status_detail'] = $payment['transaction_amount_refunded'] < $payment['transaction_amount']
                            ? 'partially_refunded' : 'refunded';
                    } else {
                        $incomplete = true;
                        continue;
                    }
                }
                if ($forRefund) {
                    $payment['_mp_attempt_ratio'] = $group['terms']['ratio'] ?? null;
                }
                $result[] = $payment;
            }
        }
        if ($incomplete || $unavailable) {
            $this->observe($unavailable ? 'unavailable' : 'mismatch');
        }
        if ($unavailable && (($forRefund && $requireComplete) || !in_array('approved', array_column($result, 'status'), true))) {
            throw new PaymentEvidenceUnavailableException('Payment evidence unavailable');
        }
        if ($incomplete && (!$result || ($requireComplete && !in_array('approved', array_column($result, 'status'), true)))) {
            throw new \DomainException('Payment evidence mismatch');
        }
        return $result;
    }

    private function collectPreference(WC_Order $order, string $id, array $headers, array &$sources): void
    {
        $snapshot = PaymentAttempt::terms($order, 'preference', $id);
        $result = $this->get('/merchant_orders/search?preference_id=' . rawurlencode($id), $this->headersFor($snapshot, $headers));
        if (!array_key_exists('elements', $result)) {
            throw new \RuntimeException('Incomplete merchant order search');
        }
        $elements = $result['elements'] ?? [];
        if (
            !is_array($elements) || !isset($result['total']) || !ctype_digit((string) $result['total'])
            || count($elements) !== (int) $result['total']
        ) {
            throw new \RuntimeException('Incomplete merchant order search');
        }
        foreach ($elements as $element) {
            $merchant = (array) $element;
            $terms = $snapshot ?: $this->legacyPreferenceTerms($order, $id, $merchant, $headers);
            $merchantId = (string) ($merchant['id'] ?? '');
            if (
                !ctype_digit($merchantId) || ($merchant['preference_id'] ?? '') !== $id
                || ($merchant['external_reference'] ?? '') !== $terms['reference'] || !is_array($merchant['payments'] ?? null)
            ) {
                throw new \DomainException('Merchant order evidence mismatch');
            }
            foreach ($merchant['payments'] as $payment) {
                $payment = (array) $payment;
                $paymentId = (string) ($payment['id'] ?? '');
                if (!ctype_digit($paymentId) || (isset($sources[$paymentId]) && $sources[$paymentId][0] !== $merchantId)) {
                    throw new \DomainException('Ambiguous payment attempt');
                }
                $sources[$paymentId] = [$merchantId, $terms];
            }
        }
    }

    private function legacyPreferenceTerms(WC_Order $order, string $id, array $merchant, array $headers): array
    {
        $reference = (string) ($merchant['external_reference'] ?? '');
        $orderId = (string) $order->get_id();
        $currentReference = (string) get_option('_mp_store_identificator', 'WC-') . $orderId;
        if (
            $reference !== $currentReference
            && (!preg_match('/(?:^|[^0-9])([0-9]+)$/D', $reference, $matches) || $matches[1] !== $orderId)
        ) {
            throw new \DomainException('Merchant order reference mismatch');
        }
        // The locally persisted preference and its original server-side items
        // survive a store currency, prefix or exchange-rate change.
        $preference = $this->get('/checkout/preferences/' . rawurlencode($id), $headers);
        if (
            ($preference['id'] ?? '') !== $id || ($preference['external_reference'] ?? '') !== $reference
            || empty($preference['items']) || !is_array($preference['items'])
        ) {
            throw new \DomainException('Original preference is unavailable');
        }
        $currency = '';
        foreach ($preference['items'] as $item) {
            $item = (array) $item;
            if (
                !is_string($item['currency_id'] ?? null) || !is_numeric($item['unit_price'] ?? null)
                || !ctype_digit((string) ($item['quantity'] ?? '')) || (int) $item['quantity'] <= 0
                || ($currency !== '' && $currency !== $item['currency_id'])
            ) {
                throw new \DomainException('Original preference items are incomplete');
            }
            $currency = $item['currency_id'];
        }
        $shipping = (array) ($preference['shipments'] ?? []);
        $shippingCost = $shipping['cost'] ?? 0;
        if (!is_numeric($shippingCost) || $shippingCost < 0) {
            throw new \DomainException('Original preference shipping is incomplete');
        }
        $terms = [
            'reference' => $reference, 'currency' => $currency,
            'amount' => Numbers::preferenceTotal($preference['items'], $currency, (float) $shippingCost),
            'collector' => (string) ($preference['collector_id'] ?? ''),
        ];
        if ($currency === $order->get_currency()) {
            $terms['ratio'] = 1.0;
        }
        return $terms;
    }

    private function isLegacyRenewal(WC_Order $order, string $id): bool
    {
        return function_exists('wcs_order_contains_renewal') && wcs_order_contains_renewal($order)
            && (string) $order->get_transaction_id('edit') === $id;
    }

    private function renewalCredential(WC_Order $order): array
    {
        $mode = $this->metadata->getIsProductionModeData($order);
        if (!in_array($mode, ['yes', 'no', '1', '0', true, false, 1, 0], true)) {
            throw new \DomainException('Original subscription credential mode unavailable');
        }
        return ['test_mode' => in_array($mode, ['no', '0', false, 0], true), 'subscription' => true];
    }

    private function legacyTerms(WC_Order $order, array $payment, bool $renewal): array
    {
        $metadata = (array) ($payment['metadata'] ?? []);
        $id = (string) ($payment['id'] ?? '');
        if (empty($payment['order']['id']) && $id !== '' && ($renewal || $this->matchesLegacyAttempt($order, $payment, $metadata))) {
            $currency = $order->get_currency();
            $amount = $order->get_total();
            $ratio = $order->get_meta(OrderMetadata::CURRENCY_RATIO);
            if ($ratio && (!is_numeric($ratio) || !is_finite((float) $ratio) || $ratio <= 0)) {
                return [];
            }
            if ($ratio && (float) $ratio !== 1.0) {
                // A ratio alone does not identify the original currency. Use the
                // immutable issuing site reported in the original plugin metadata.
                $currencies = ['mla' => 'ARS', 'mlb' => 'BRL', 'mlc' => 'CLP', 'mco' => 'COP', 'mlm' => 'MXN', 'mpe' => 'PEN', 'mlu' => 'UYU'];
                $currency = $currencies[strtolower((string) ($metadata['site_id'] ?? ''))] ?? '';
                $amount = Numbers::formatByCurrency($currency, (float) $amount * (float) $ratio);
            }
            return [
                'reference' => (string) get_option('_mp_store_identificator', 'WC-') . $order->get_id(),
                'amount' => $amount, 'currency' => $currency, 'ratio' => (float) ($ratio ?: 1),
            ];
        }
        return [];
    }

    private function matchesLegacyAttempt(WC_Order $order, array $payment, array $metadata): bool
    {
        $id = (string) $payment['id'];
        $website = (string) get_option('siteurl');
        if ($website === '' || ($metadata['seller_website'] ?? '') !== $website) {
            return false;
        }
        $method = $payment['payment_method_id'] ?? '';
        if ($method === 'pix') {
            $qr = (string) ($payment['point_of_interaction']['transaction_data']['qr_code'] ?? '');
            if ($qr !== '' && hash_equals((string) $this->metadata->getPixQrCodeMeta($order), $qr)) {
                return true;
            }
        }
        if (($payment['payment_type_id'] ?? '') === 'ticket') {
            $url = (string) ($payment['transaction_details']['external_resource_url'] ?? '');
            if ($url !== '' && hash_equals((string) $this->metadata->getTicketTransactionDetailsMeta($order), $url)) {
                return true;
            }
        }
        if ($method === 'pse' && !empty($payment['callback_url'])) {
            return hash_equals($order->get_checkout_order_received_url(), (string) $payment['callback_url']);
        }
        if (($metadata['checkout_type'] ?? '') === 'super_token') {
            $items = $payment['additional_info']['items'] ?? [];
            if (
                count($items) === 1 && ($items[0]['title'] ?? '') === 'Consolidated Items'
                && (string) ($items[0]['id'] ?? '') === (string) $order->get_id()
            ) {
                return true;
            }
        }
        return (string) $order->get_transaction_id('edit') === $id || (!empty($payment['date_created'])
            && $this->metadata->hasCreatedPayment($order, $id, (string) $payment['date_created']));
    }

    private function observe(string $outcome): void
    {
        try {
            ($this->metrics ?? Datadog::getInstance())->sendEvent('payment_correlation', $outcome, null, null, [], '');
        } catch (\Throwable $ignored) {
            // A metrics transport failure cannot change the financial decision.
        }
    }

    private function headersFor(array $terms, array $fallback): array
    {
        if ($this->modeToken === null || !isset($terms['test_mode'])) {
            return $fallback;
        }
        return ['Authorization: Bearer ' . ($this->modeToken)((bool) $terms['test_mode'], !empty($terms['subscription']))];
    }

    private function get(string $path, array $headers): array
    {
        $response = $this->requester->get($path, $headers);
        if ($response->getStatus() !== 200) {
            throw new PaymentEvidenceUnavailableException('Payment evidence unavailable');
        }
        return Arrays::fromJsonObject((array) $response->getData());
    }

    private function claim(WC_Order $order, string $id): bool
    {
        global $wpdb;
        // INSERT IGNORE preserves the first owner under concurrent requests. Read
        // from the same table, bypassing potentially stale per-request option caches.
        $key = '_mp_payment_owner_' . $id;
        $owner = (string) $order->get_id();
        $existing = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key));
        if ($existing !== null) {
            return $existing === $owner;
        }
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $key,
            $owner
        ));
        if ($inserted === false) {
            throw new PaymentEvidenceUnavailableException('Payment ownership storage unavailable');
        }
        // A concurrent worker may have won the insert after our initial read.
        return $inserted === 1
            || $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key)) === $owner;
    }
}
