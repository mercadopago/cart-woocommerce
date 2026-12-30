<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken\Adapters;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\SuperToken\TransactionAmount;
use MercadoPago\Woocommerce\SuperToken\TransactionException;
use MercadoPago\Woocommerce\SuperToken\TransactionResult;
use MercadoPago\Woocommerce\SuperToken\TransactionUpdate;
use MercadoPago\Woocommerce\SuperToken\RefundResult;

if (!defined('ABSPATH')) {
    exit;
}

/** Pure translation of an authoritative Orders snapshot and its fetched notification. */
final class OrdersTransactionUpdateAdapter
{
    public function adapt(HttpResponse $response, array $context, ?array $notification = null): TransactionUpdate
    {
        $data = $response->getData();
        if ($response->getStatus() !== 200 || !is_array($data) || ($data['id'] ?? null) !== $context['order_reference']
            || ($data['type'] ?? null) !== 'online' || ($data['external_reference'] ?? null) !== $context['external_reference']
            || ($data['site_id'] ?? null) !== $context['site_id'] || ($data['currency'] ?? $context['currency']) !== $context['currency']
            || !is_array($data['payments'] ?? null) || array_keys($data['payments']) !== [0] || !is_array($data['payments'][0])) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The update adapter passes the numeric HTTP status as the exception code.
            throw new TransactionException('invalid_response', $response->getStatus());
        }
        $payment = $data['payments'][0];
        $currency = $context['currency'];
        $method = $payment['payment_method'] ?? null;
        $amount = TransactionAmount::normalize($data['total_amount'] ?? null, $currency);
        if (!TransactionReferences::isOrderPaymentId($payment['id'] ?? null)
            || (isset($context['payment_reference']) && $payment['id'] !== $context['payment_reference'])
            || $amount !== $context['amount'] || TransactionAmount::normalize($payment['amount'] ?? null, $currency) !== $amount
            || !is_array($method) || !is_string($method['id'] ?? null)
            || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/D', $method['id']) !== 1
            || !in_array($method['type'] ?? null, ['credit_card', 'debit_card', 'prepaid_card', 'account_money', 'digital_currency'], true)) {
            throw new TransactionException('invalid_response');
        }
        $states = ['created' => 'processing', 'processing' => 'processing', 'action_required' => 'requires_action',
            'failed' => 'declined', 'canceled' => 'canceled', 'expired' => 'expired', 'in_review' => 'under_review',
            'refunded' => 'refunded', 'in_mediation' => 'disputed', 'charged_back' => 'charged_back'];
        $status = $this->source($data['status'] ?? null);
        $detail = $this->source($data['status_detail'] ?? null);
        $paymentStatus = $this->source($payment['status'] ?? null);
        $paymentDetail = $this->source($payment['status_detail'] ?? null);
        $state = $status === 'processed' && in_array($detail, ['accredited', 'partially_refunded'], true) ? 'confirmed' : ($states[$status ?? ''] ?? 'unknown');
        // A missing or malformed status cannot be read as an unknown state of the same Order.
        if ($status === null || $status !== $paymentStatus || ($status === 'processed' && $detail !== $paymentDetail)) {
            throw new TransactionException('invalid_response');
        }
        $paid = isset($payment['paid_amount']) ? TransactionAmount::normalize($payment['paid_amount'], $currency) : null;
        $charged = isset($data['total_paid_amount']) ? TransactionAmount::normalize($data['total_paid_amount'], $currency) : null;
        $installments = $method['installments'] ?? null;
        if ($installments !== null && (!is_int($installments) || $installments < 1 || $installments > 1000)) {
            throw new TransactionException('invalid_response');
        }
        // The two totals can differ: installments are rounded, and only the order total includes taxes on balance.
        if ($state === 'confirmed' && $detail === 'accredited'
            && ($paid === null || !TransactionAmount::covers($paid, $amount, $installments, $currency)
                || ($charged !== null && !TransactionAmount::covers($charged, $amount, $installments, $currency)))) {
            throw new TransactionException('invalid_response');
        }
        $refunds = $this->refunds($notification, $data, $payment, $context);
        if ($refunds !== [] && !in_array($state, ['confirmed', 'refunded', 'disputed', 'charged_back'], true)) {
            throw new TransactionException('invalid_refund_response');
        }
        $lastDigits = $method['last_four_digits'] ?? null;
        return new TransactionUpdate(new TransactionResult([
            'schema_version' => 1, 'attempt_id' => $context['attempt_id'] ?? $data['id'],
            'order_reference' => $data['id'], 'transaction_reference' => $payment['id'],
            'external_reference' => $data['external_reference'], 'state' => $state,
            'source_status' => $status, 'source_status_detail' => $detail,
            'transaction_source_status' => $paymentStatus, 'transaction_source_status_detail' => $paymentDetail,
            'amount' => $amount, 'charged_amount' => $charged, 'currency' => $currency,
            'payment_method_id' => $method['id'], 'payment_type_id' => $method['type'], 'installments' => $installments,
            'last_four_digits' => is_string($lastDigits) && preg_match('/\A[0-9]{4}\z/D', $lastDigits) === 1 ? $lastDigits : null,
            'references' => [],
        ]), $refunds);
    }

    private function refunds(?array $notification, array $data, array $payment, array $context): array
    {
        $adapter = new OrdersRefundResultAdapter();
        $history = $this->history($payment, $context['currency']);
        $total = TransactionAmount::normalize('0', $context['currency']);
        foreach ($history as $refund) {
            $values = $refund->toArray();
            if ($values['state'] === 'confirmed') {
                $total = TransactionAmount::add($total, $values['amount'], $context['currency']);
            }
        }
        if (TransactionAmount::compare($total, $context['amount']) > 0
            || ($data['status'] === 'refunded' && $total !== $context['amount'])) {
            throw new TransactionException('invalid_refund_response');
        }
        if (($data['status'] === 'refunded' || ($data['status'] === 'processed' && ($data['status_detail'] ?? null) === 'partially_refunded')) && $history === []) {
            throw new TransactionException('unresolved_refund');
        }
        if ($notification !== null) {
            if (($notification['notification_id'] ?? null) !== $data['id'] || ($notification['transaction_type'] ?? null) !== 'pp_order'
                || ($notification['external_reference'] ?? null) !== $context['external_reference']
                || !is_array($notification['payments_details'] ?? null) || array_keys($notification['payments_details']) !== [0]
                || !is_array($notification['payments_details'][0]) || ($notification['payments_details'][0]['id'] ?? null) !== $payment['id']) {
                throw new TransactionException('invalid_notification');
            }
            $raw = $notification['payments_details'][0]['refunds'] ?? [];
        } else {
            return $history;
        }
        if (!is_array($raw)) {
            throw new TransactionException('invalid_refund_response');
        }
        $refunds = [];
        $seen = [];
        foreach ($raw as $key => $refund) {
            if (!is_array($refund)) {
                throw new TransactionException('invalid_refund_response');
            }
            if (($refund['notifying'] ?? false) !== true) {
                continue;
            }
            $result = $adapter->notification($refund, (string) $key, $context['currency']);
            $reference = $result->toArray()['reference'];
            if (isset($seen[$reference])) {
                throw new TransactionException('invalid_refund_response');
            }
            $seen[$reference] = true;
            $refunds[] = $this->confirmObservation($result, $history);
        }
        // A sync also repairs refunds missed by a prior delivery; notifying is not a history filter.
        foreach ($history as $entry) {
            $data = $entry->toArray();
            $present = false;
            foreach ($refunds as $refund) {
                $candidate = $refund->toArray();
                if ($candidate['reference'] === $data['reference'] || array_intersect_assoc($candidate['references'], $data['references']) !== []) {
                    $present = true;
                    break;
                }
            }
            if (!$present) $refunds[] = $entry;
        }
        return $refunds;
    }

    /** Public GET includes processed refunds; its parent payment and optional aliases bind them. */
    private function history(array $payment, string $currency): array
    {
        $raw = $payment['refunds'] ?? [];
        if (!is_array($raw)) throw new TransactionException('invalid_refund_response');
        $adapter = new OrdersRefundResultAdapter();
        $result = [];
        $seen = [];
        $paymentAliases = array_filter([$payment['id'], $payment['references']['order_transaction_id'] ?? null,
            $payment['references']['payment_id'] ?? null], 'is_string');
        foreach ($raw as $refund) {
            if (!is_array($refund) || (isset($refund['transaction_id']) && !in_array($refund['transaction_id'], $paymentAliases, true))) {
                throw new TransactionException('invalid_refund_response');
            }
            $observation = $adapter->notification($refund, '', $currency);
            $values = $observation->toArray();
            $keys = ['canonical:' . $values['reference']];
            foreach ($values['references'] as $name => $value) $keys[] = $name . ':' . $value;
            foreach ($keys as $key) {
                if (isset($seen[$key])) throw new TransactionException('invalid_refund_response');
                $seen[$key] = true;
            }
            $result[] = $observation;
        }
        return $result;
    }

    private function confirmObservation(RefundResult $observation, array $history): RefundResult
    {
        $data = $observation->toArray();
        $matches = [];
        foreach ($history as $entry) {
            $candidate = $entry->toArray();
            if ($candidate['reference'] === $data['reference'] || array_intersect_assoc($candidate['references'], $data['references']) !== []) {
                $matches[] = $candidate;
            }
        }
        if (count($matches) > 1) throw new TransactionException('ambiguous_refund');
        if ($matches === []) {
            if ($data['state'] === 'confirmed') throw new TransactionException('unresolved_refund');
            return $observation;
        }
        $matched = $matches[0];
        if ($matched['amount'] !== $data['amount'] || $matched['currency'] !== $data['currency']) {
            throw new TransactionException('invalid_refund_response');
        }
        foreach ($data['references'] as $name => $value) {
            if (isset($matched['references'][$name]) && $matched['references'][$name] !== $value) {
                throw new TransactionException('invalid_refund_response');
            }
        }
        return new RefundResult($matched['reference'], $matched['amount'], $matched['currency'], $matched['state'],
            array_merge($data['references'], $matched['references']));
    }

    private function source($value): ?string
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/D', $value) === 1 ? $value : null;
    }
}
