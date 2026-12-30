<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken\Adapters;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\SuperToken\TransactionAmount;
use MercadoPago\Woocommerce\SuperToken\TransactionException;
use MercadoPago\Woocommerce\SuperToken\TransactionResult;

if (!defined('ABSPATH')) {
    exit;
}

/** Pure Orders-to-domain translation; transport, persistence and effects are outside this adapter. */
final class OrdersTransactionResultAdapter
{
    public function adapt(HttpResponse $response, array $context): TransactionResult
    {
        $data = $response->getData();
        if (!in_array($response->getStatus(), [200, 201], true)) {
            $categories = [400 => 'validation', 401 => 'authentication', 403 => 'authentication', 409 => 'conflict', 423 => 'locked'];
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The mapped category and HTTP status are transaction metadata; the exception message is fixed.
            throw new TransactionException($categories[$response->getStatus()] ?? 'unavailable', $response->getStatus(),
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- TransactionException validates the provider code before storing it for telemetry.
                is_array($data) && is_string($data['code'] ?? null) ? $data['code'] : null);
        }
        if (
            !is_array($data) || !TransactionReferences::isOrderId($data['id'] ?? null)
            || ($data['type'] ?? null) !== 'online' || ($data['site_id'] ?? null) !== $context['site_id']
            || ($data['external_reference'] ?? null) !== $context['external_reference']
            || !is_array($data['payments'] ?? null) || array_keys($data['payments']) !== [0]
            || !is_array($data['payments'][0])
        ) {
            throw new TransactionException('invalid_response');
        }
        $payment = $data['payments'][0];
        $currency = $context['currency'];
        $amount = TransactionAmount::normalize($data['total_amount'] ?? null, $currency);
        $transactionAmount = TransactionAmount::normalize($payment['amount'] ?? null, $currency);
        $method = $payment['payment_method'] ?? null;
        if (
            !TransactionReferences::isOrderPaymentId($payment['id'] ?? null) || $amount !== $context['amount'] || $transactionAmount !== $amount
            || !is_array($method) || ($method['id'] ?? null) !== $context['payment_method_id'] || ($method['type'] ?? null) !== $context['payment_type_id']
            || (isset($data['config']['currency_id']) && $data['config']['currency_id'] !== $currency)
        ) {
            throw new TransactionException('invalid_response');
        }
        $orderStatus = $this->observation($data['status'] ?? null);
        $orderDetail = $this->observation($data['status_detail'] ?? null);
        $transactionStatus = $this->observation($payment['status'] ?? null);
        $transactionDetail = $this->observation($payment['status_detail'] ?? null);
        $state = $this->state($orderStatus, $orderDetail);
        if ($state !== $this->state($transactionStatus, $transactionDetail)) {
            throw new TransactionException('invalid_response');
        }
        $charged = isset($data['total_paid_amount']) ? TransactionAmount::normalize($data['total_paid_amount'], $currency) : null;
        $transactionCharged = isset($payment['paid_amount']) ? TransactionAmount::normalize($payment['paid_amount'], $currency) : null;
        $installments = $method['installments'] ?? null;
        if ($installments !== null && (!is_int($installments) || $installments < 1 || $installments > 1000)) {
            throw new TransactionException('invalid_response');
        }
        if ($installments !== null && isset($context['installments']) && $installments !== $context['installments']) {
            throw new TransactionException('invalid_response');
        }
        // The two totals can differ: installments are rounded, and only the order total includes taxes on balance.
        if (
            $state === 'confirmed' && ($charged === null || $transactionCharged === null
            || !TransactionAmount::covers($charged, $amount, $installments, $currency)
            || !TransactionAmount::covers($transactionCharged, $amount, $installments, $currency))
        ) {
            throw new TransactionException('invalid_response');
        }
        $references = [];
        foreach (['source', 'order_id', 'order_transaction_id', 'transaction_intent_id', 'payment_id'] as $key) {
            $value = is_array($payment['references'] ?? null) ? ($payment['references'][$key] ?? null) : null;
            if (is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,255}\z/D', $value) === 1) {
                $references[$key] = $value;
            }
        }
        $lastDigits = $method['last_four_digits'] ?? null;
        return new TransactionResult([
            'schema_version' => 1, 'attempt_id' => $context['attempt_id'] ?? $data['id'],
            'order_reference' => $data['id'], 'transaction_reference' => $payment['id'],
            'external_reference' => $data['external_reference'], 'state' => $state,
            'source_status' => $orderStatus, 'source_status_detail' => $orderDetail,
            'transaction_source_status' => $transactionStatus, 'transaction_source_status_detail' => $transactionDetail,
            'amount' => $amount, 'charged_amount' => $charged, 'currency' => $currency,
            'payment_method_id' => $method['id'], 'payment_type_id' => $method['type'], 'installments' => $installments,
            'last_four_digits' => is_string($lastDigits) && preg_match('/\A[0-9]{4}\z/D', $lastDigits) === 1 ? $lastDigits : null,
            'references' => $references,
        ]);
    }

    private function observation($value): ?string
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/D', $value) === 1 ? $value : null;
    }

    private function state(?string $status, ?string $detail): string
    {
        $states = ['created' => 'processing', 'processing' => 'processing', 'action_required' => 'requires_action',
            'failed' => 'declined', 'canceled' => 'canceled', 'expired' => 'expired', 'in_review' => 'under_review',
            'refunded' => 'refunded', 'in_mediation' => 'disputed', 'charged_back' => 'charged_back'];
        if ($status === 'processed') {
            return in_array($detail, ['accredited', 'partially_refunded'], true) ? 'confirmed' : 'unknown';
        }
        return $states[$status] ?? 'unknown';
    }
}
