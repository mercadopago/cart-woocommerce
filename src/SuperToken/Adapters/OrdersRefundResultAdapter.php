<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken\Adapters;

use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\SuperToken\RefundResult;
use MercadoPago\Woocommerce\SuperToken\TransactionAmount;
use MercadoPago\Woocommerce\SuperToken\TransactionException;

if (!defined('ABSPATH')) {
    exit;
}

/** Refund receipts use reference/pp_payment_id; notifications use references/object keys. */
final class OrdersRefundResultAdapter
{
    public function adapt(HttpResponse $response, string $orderReference, string $paymentReference, string $amount, string $currency): RefundResult
    {
        $data = $response->getData();
        $payment = is_array($data) && is_array($data['payments'] ?? null) && array_keys($data['payments']) === [0]
            ? $data['payments'][0] : null;
        if ($response->getStatus() !== 200 || !is_array($data) || ($data['pp_order_id'] ?? null) !== $orderReference
            || !is_array($payment) || ($payment['pp_payment_id'] ?? null) !== $paymentReference
            || TransactionAmount::normalize($payment['amount'] ?? null, $currency) !== $amount
            || (isset($data['total_amount']) && TransactionAmount::normalize($data['total_amount'], $currency) !== $amount)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The refund adapter passes the numeric HTTP status as the exception code.
            throw new TransactionException('invalid_refund_response', $response->getStatus());
        }
        return $this->observation($payment['status'] ?? null, $amount, $currency, $payment['reference'] ?? [], null);
    }

    /** Parse one refund after its payment and Order have been authenticated and correlated. */
    public function notification(array $refund, string $key, string $currency): RefundResult
    {
        $value = $refund['amount'] ?? null;
        if (is_int($value) || (is_float($value) && is_finite($value))) {
            $value = (string) $value;
        }
        return $this->observation($refund['status'] ?? null, TransactionAmount::normalize($value, $currency),
            $currency, $refund['references'] ?? [], $key);
    }

    private function observation($status, string $amount, string $currency, $rawReferences, ?string $fallback): RefundResult
    {
        if (!TransactionAmount::isPositive($amount) || !is_array($rawReferences)) {
            throw new TransactionException('invalid_refund_response');
        }
        $references = [];
        foreach (['refund_order_id', 'refund_payment_id'] as $name) {
            $value = $rawReferences[$name] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (!$this->isReference($value)) {
                throw new TransactionException('invalid_refund_response');
            }
            $references[$name] = $value;
        }
        $reference = $references['refund_order_id'] ?? $references['refund_payment_id'] ?? $fallback;
        if (!$this->isReference($reference)) {
            throw new TransactionException('unresolved_refund');
        }
        $states = ['processed' => 'confirmed', 'processing' => 'processing', 'failed' => 'failed'];
        return new RefundResult($reference, $amount, $currency, is_string($status) ? ($states[$status] ?? 'unknown') : 'unknown', $references);
    }

    private function isReference($value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/D', $value) === 1;
    }
}
