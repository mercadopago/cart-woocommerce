<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

use MercadoPago\Woocommerce\Helpers\Numbers;

if (!defined('ABSPATH')) {
    exit;
}

/** Builds Orders JSON data from a server snapshot and the current authorized selection. */
final class TransactionRequestBuilder
{
    public function build(array $context, array $checkout): array
    {
        $currency = $context['currency'] ?? '';
        if (!is_string($currency) || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1) {
            throw new TransactionException('validation');
        }
        $amount = TransactionAmount::normalize($context['amount'] ?? null, $currency);
        $selectionAmount = TransactionAmount::normalize($checkout['amount'] ?? null, $currency);
        $type = $checkout['payment_type_id'] ?? null;
        $method = $checkout['payment_method_id'] ?? null;
        $token = $checkout['authorized_pseudotoken'] ?? null;
        if (
            !TransactionAmount::isPositive($amount) || $selectionAmount !== $amount
            || !in_array($type, ['credit_card', 'debit_card', 'prepaid_card', 'account_money', 'digital_currency'], true)
            || !is_string($method) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\z/D', $method) !== 1
            || !is_string($token) || $token === '' || strlen($token) > 8192 || preg_match('/[\x00-\x20\x7f]/', $token) === 1
            || !is_string($context['external_reference'] ?? null) || $context['external_reference'] === ''
            || !is_array($context['payer'] ?? null) || !filter_var($context['payer']['email'] ?? '', FILTER_VALIDATE_EMAIL)
            || !is_bool($context['binary_mode'] ?? null)
        ) {
            throw new TransactionException('validation');
        }
        $paymentMethod = ['id' => $method, 'type' => $type, 'token' => $token];
        if (in_array($type, ['credit_card', 'digital_currency'], true)) {
            $installments = $checkout['installments'] ?? null;
            if ((!is_int($installments) && !(is_string($installments) && ctype_digit($installments))) || (int) $installments < 1 || (int) $installments > 1000) {
                throw new TransactionException('validation');
            }
            $paymentMethod['installments'] = (int) $installments;
        }
        if (is_string($context['statement_descriptor'] ?? null) && $context['statement_descriptor'] !== '') {
            $paymentMethod['statement_descriptor'] = $context['statement_descriptor'];
        }
        // Order/payment amounts are JSON numbers; item unit prices remain decimal strings.
        $wireAmount = Numbers::makesValueSafe($amount);
        $payment = ['amount' => $wireAmount, 'payment_method' => $paymentMethod];
        if (is_string($context['flow_id'] ?? null) && $context['flow_id'] !== '') {
            $payment['mp_flow_id'] = $context['flow_id'];
        }
        $payload = [
            'type' => 'online', 'transaction_amount' => $wireAmount,
            'external_reference' => $context['external_reference'],
            'description' => $context['description'] ?? 'Consolidated Items',
            'payments' => [$payment], 'payer' => $context['payer'],
            'items' => [[
                'id' => (string) $context['order_id'], 'title' => 'Consolidated Items',
                'quantity' => 1, 'unit_price' => $amount, 'type' => $context['item_type'] ?? 'others',
            ]],
            'config' => ['capture' => true, 'binary_mode' => $context['binary_mode'], 'processing_mode' => 'automatic', 'currency_id' => $currency],
        ];
        foreach (['notification_url', 'sponsor_id', 'ip_address', 'device_id', 'platform', 'store', 'seller', 'shipment', 'billing', 'metadata'] as $field) {
            if (isset($context[$field]) && $context[$field] !== '' && $context[$field] !== []) {
                $payload[$field] = $context[$field];
            }
        }
        return $payload;
    }
}
