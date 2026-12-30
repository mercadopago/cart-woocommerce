<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\Order;

use InvalidArgumentException;
use MercadoPago\Woocommerce\Helpers\PaymentMetadata;
use MercadoPago\Woocommerce\Helpers\Numbers;
use RuntimeException;
use WC_Meta_Data;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

/** Fast Payments history; one WooCommerce metadata entry per attempt. */
final class TransactionAttemptRepository
{
    public const META_KEY = '_mp_fast_payments_order_attempts';

    /** Final results without a charge. */
    public const UNSUCCESSFUL_STATES = ['declined', 'canceled', 'expired'];

    /** The buyer does not hold a charge: it never happened or was fully returned. */
    public const UNCHARGED_STATES = ['declined', 'canceled', 'expired', 'refunded'];

    private const CONTEXT_FIELDS = [
        'schema_version', 'attempt_id', 'order_id', 'gateway_id', 'seller_reference',
        'environment', 'external_reference', 'amount', 'currency', 'fingerprint', 'idempotency_key',
    ];

    private const STATES = [
        'processing', 'requires_action', 'confirmed', 'declined', 'canceled', 'expired',
        'under_review', 'refunded', 'disputed', 'charged_back', 'unknown',
    ];

    private const DISPATCH_STATES = ['prepared' => 0, 'dispatched' => 1, 'unknown' => 2, 'resolved' => 3];

    /** Consolidated observations cannot return to prepayment states. */
    private const CONSOLIDATED_TRANSITIONS = [
        'confirmed' => ['confirmed', 'disputed', 'refunded', 'charged_back'],
        'disputed' => ['disputed', 'confirmed', 'refunded', 'charged_back'],
        'refunded' => ['refunded', 'charged_back'],
        'charged_back' => ['charged_back'],
        'declined' => ['declined'],
        'canceled' => ['canceled'],
        'expired' => ['expired'],
    ];

    private const CONSOLIDATED_OPERATION_TRANSITIONS = [
        'confirmed' => ['confirmed'],
        'failed' => ['failed', 'confirmed'],
    ];

    /** @var callable(int): mixed */
    private $loadOrder;

    public function __construct(?callable $loadOrder = null)
    {
        $this->loadOrder = $loadOrder ?? static function (int $orderId) {
            return wc_get_order($orderId);
        };
    }

    /** @return array<string, array<string, mixed>> */
    public function all(WC_Order $order): array
    {
        return array_map(static function (array $entry): array {
            return $entry['data'];
        }, $this->entries($this->fresh($order)));
    }

    /**
     * Uses a separate instance so a forced reload never discards the caller's pending changes.
     * This save is not a transaction or an admission lock for outbound financial operations.
     *
     * @param array<string, mixed> $attempt
     * @return array<string, mixed>
     */
    public function save(WC_Order $order, array $attempt): array
    {
        $candidate = $this->normalize($attempt, $order->get_id());
        $storedOrder = $this->fresh($order);
        $entries = $this->entries($storedOrder);
        $attemptId = $candidate['attempt_id'];
        $previous = $entries[$attemptId] ?? null;
        if ($previous !== null) {
            $candidate = $this->merge($previous['data'], $candidate);
        }
        foreach ($entries as $id => $entry) {
            if ((string) $id !== $attemptId && array_intersect($this->references($candidate), $this->references($entry['data'])) !== []) {
                throw new RuntimeException('Transaction references belong to another attempt.');
            }
        }

        $changed = $this->stageAttempt($storedOrder, $candidate, $previous);
        $entries[$attemptId] = ['data' => $candidate, 'ids' => $previous['ids'] ?? []];
        $indexes = $this->indexes($storedOrder, $entries);
        foreach ($indexes as $key => $ids) {
            $changed = $this->stageIndex($storedOrder, $key, $ids) || $changed;
        }
        if ($changed) {
            // A full CRUD save also backfills repeated metadata keys in HPOS compatibility mode.
            $storedOrder->save();
        }
        $this->verify($storedOrder, $candidate, $indexes);
        return $candidate;
    }

    private function stageAttempt(WC_Order $order, array $candidate, ?array $previous): bool
    {
        if ($previous === null) {
            $order->add_meta_data(self::META_KEY, $candidate, false);
            return true;
        }
        if ($previous['data'] === $candidate) {
            return false;
        }
        foreach ($previous['ids'] as $metaId) {
            $order->update_meta_data(self::META_KEY, $candidate, $metaId);
        }
        return true;
    }

    private function indexes(WC_Order $order, array $entries): array
    {
        $paymentIds = TransactionReferences::paymentIds($order->get_meta(PaymentMetadata::PAYMENT_IDS_META_KEY, false));
        $orderIds = TransactionReferences::orderIds($order->get_meta(TransactionReferences::ORDER_IDS_META_KEY, false));
        foreach ($entries as $entry) {
            $references = $this->references($entry['data']);
            $orderIds = array_merge($orderIds, TransactionReferences::orderIds($references));
            $paymentIds = array_merge($paymentIds, TransactionReferences::orderPaymentIds($references));
        }
        return [
            PaymentMetadata::PAYMENT_IDS_META_KEY => array_values(array_unique($paymentIds)),
            TransactionReferences::ORDER_IDS_META_KEY => array_values(array_unique($orderIds)),
        ];
    }

    private function verify(WC_Order $order, array $candidate, array $indexes): void
    {
        $order->read_meta_data(true);
        $persisted = $this->entries($order);
        if (($persisted[$candidate['attempt_id']]['data'] ?? null) !== $candidate) {
            throw new RuntimeException('Transaction attempt persistence could not be verified.');
        }
        $stored = [
            PaymentMetadata::PAYMENT_IDS_META_KEY => TransactionReferences::paymentIds($order->get_meta(PaymentMetadata::PAYMENT_IDS_META_KEY, false)),
            TransactionReferences::ORDER_IDS_META_KEY => TransactionReferences::orderIds($order->get_meta(TransactionReferences::ORDER_IDS_META_KEY, false)),
        ];
        if ($stored !== $indexes) {
            throw new RuntimeException('Transaction indexes persistence could not be verified.');
        }
    }

    private function fresh(WC_Order $order): WC_Order
    {
        $orderId = $order->get_id();
        if ($orderId <= 0) {
            throw new InvalidArgumentException('A saved order is required for transaction attempts.');
        }
        $loaded = ($this->loadOrder)($orderId);
        if (!$loaded instanceof WC_Order || $loaded === $order || $loaded->get_id() !== $orderId) {
            throw new RuntimeException('A separate order instance is required for transaction attempts.');
        }
        $loaded->read_meta_data(true);
        return $loaded;
    }

    /** @return array<string, array{data: array<string, mixed>, ids: int[]}> */
    private function entries(WC_Order $order): array
    {
        $rows = $order->get_meta(self::META_KEY, false);
        if (!is_array($rows)) {
            throw new RuntimeException('Invalid transaction attempt metadata.');
        }
        $entries = [];
        foreach ($rows as $row) {
            if (!$row instanceof WC_Meta_Data) {
                throw new RuntimeException('Invalid transaction attempt metadata row.');
            }
            $meta = $row->get_data();
            $metaId = $meta['id'] ?? null;
            if (!TransactionReferences::isLegacyPaymentId($metaId) || (int) $metaId <= 0 || !is_array($meta['value'] ?? null)) {
                throw new RuntimeException('Invalid transaction attempt metadata row.');
            }
            $data = $this->normalize($meta['value'], $order->get_id());
            $attemptId = $data['attempt_id'];
            if (isset($entries[$attemptId]) && $entries[$attemptId]['data'] !== $data) {
                throw new RuntimeException('Conflicting transaction attempt metadata.');
            }
            foreach ($entries as $id => $entry) {
                if ((string) $id !== $attemptId && array_intersect($this->references($data), $this->references($entry['data'])) !== []) {
                    throw new RuntimeException('Conflicting transaction reference ownership.');
                }
            }
            $entries[$attemptId]['data'] = $data;
            $entries[$attemptId]['ids'][] = (int) $metaId;
        }
        return $entries;
    }

    private function stageIndex(WC_Order $order, string $key, array $ids): bool
    {
        if ($ids === []) {
            return false;
        }
        $value = PaymentMetadata::joinPaymentIds($ids);
        if ($order->get_meta($key, true) === $value) {
            return false;
        }
        $order->update_meta_data($key, $value);
        return true;
    }

    /** @return string[] */
    private function references(array $attempt): array
    {
        return array_merge(
            $attempt['order_reference'] === null ? [] : [$attempt['order_reference']],
            array_column($attempt['payments'], 'reference')
        );
    }

    private function merge(array $stored, array $candidate): array
    {
        foreach (self::CONTEXT_FIELDS as $field) {
            // Recovery cannot reconstruct an idempotency key lost with the create response.
            if ($field === 'idempotency_key' && ($stored[$field] === null || $candidate[$field] === null)) {
                $candidate[$field] = $stored[$field] ?? $candidate[$field];
                continue;
            }
            if ($stored[$field] !== $candidate[$field]) {
                throw new InvalidArgumentException('Transaction attempt context cannot be replaced.');
            }
        }
        foreach (['currency_ratio', 'native_currency'] as $field) {
            if (isset($stored[$field], $candidate[$field]) && $stored[$field] !== $candidate[$field]) {
                throw new InvalidArgumentException('Transaction currency context cannot be replaced.');
            }
            if (isset($stored[$field])) {
                $candidate[$field] = $stored[$field];
            }
        }
        $candidate['order_reference'] = $this->mergeOrderReference($stored['order_reference'], $candidate['order_reference']);
        $candidate['payments'] = $this->mergePayments($stored['payments'], $candidate['payments']);
        if (self::DISPATCH_STATES[$candidate['dispatch_state']] < self::DISPATCH_STATES[$stored['dispatch_state']]) {
            $candidate['dispatch_state'] = $stored['dispatch_state'];
        }
        if (!$this->acceptsObservation($stored['state'], $candidate['state'], self::CONSOLIDATED_TRANSITIONS)) {
            foreach (['state', 'source_status', 'source_status_detail'] as $field) {
                $candidate[$field] = $stored[$field];
            }
        }
        $candidate['operations'] = $this->mergeOperations($stored['operations'], $candidate['operations']);
        return $candidate;
    }

    private function acceptsObservation(?string $stored, ?string $candidate, array $transitions): bool
    {
        return $candidate !== null
            && (!isset($transitions[$stored ?? '']) || in_array($candidate, $transitions[$stored], true));
    }

    private function mergeOrderReference(?string $stored, ?string $candidate): ?string
    {
        if ($stored !== null && $candidate !== null && $candidate !== $stored) {
            throw new InvalidArgumentException('Transaction order reference cannot be replaced.');
        }
        return $stored ?? $candidate;
    }

    private function mergePayments(array $stored, array $candidate): array
    {
        if ($stored !== [] && $candidate !== [] && $candidate !== $stored) {
            throw new InvalidArgumentException('Transaction payment references cannot be replaced.');
        }
        return $stored !== [] ? $stored : $candidate;
    }

    private function mergeOperations(array $stored, array $candidate): array
    {
        $operations = [];
        foreach (array_merge($stored, $candidate) as $operation) {
            $id = $operation['operation_id'];
            if (isset($operations[$id])) {
                $operation = $this->mergeOperation($operations[$id], $operation);
            }
            $operations[$id] = $operation;
        }
        return array_values($operations);
    }

    private function mergeOperation(array $stored, array $candidate): array
    {
        foreach (['amount', 'currency'] as $field) {
            if ($stored[$field] !== $candidate[$field]) {
                throw new InvalidArgumentException('Transaction operation context cannot be replaced.');
            }
        }
        foreach (['native_amount', 'native_currency'] as $field) {
            if (isset($stored[$field])) {
                if (isset($candidate[$field]) && $candidate[$field] !== $stored[$field]) {
                    throw new InvalidArgumentException('Native refund context cannot be replaced.');
                }
                $candidate[$field] = $stored[$field];
            }
        }
        foreach ($stored['references'] as $name => $reference) {
            if (isset($candidate['references'][$name]) && $candidate['references'][$name] !== $reference) {
                throw new InvalidArgumentException('Transaction operation reference cannot be replaced.');
            }
            $candidate['references'][$name] = $reference;
        }
        if (!$this->acceptsObservation($stored['state'], $candidate['state'], self::CONSOLIDATED_OPERATION_TRANSITIONS)) {
            $candidate['state'] = $stored['state'];
        }
        ksort($candidate['references']);
        return $candidate;
    }

    /** @return array<string, mixed> */
    private function normalize(array $attempt, int $orderId): array
    {
        $required = array_merge(self::CONTEXT_FIELDS, ['dispatch_state', 'order_reference', 'payments']);
        $allowed = array_merge($required, ['state', 'source_status', 'source_status_detail', 'operations', 'currency_ratio', 'native_currency']);
        if (array_diff($required, array_keys($attempt)) !== [] || array_diff(array_keys($attempt), $allowed) !== []) {
            throw new InvalidArgumentException('Invalid transaction attempt fields.');
        }
        $this->validateContext($attempt, $orderId);
        $data = [];
        foreach ($required as $field) {
            $data[$field] = $attempt[$field];
        }
        $data['payments'] = $this->normalizePayments($attempt);
        $data['state'] = $this->normalizeState($attempt['state'] ?? null);
        $data['source_status'] = $this->normalizeObservation($attempt['source_status'] ?? null);
        $data['source_status_detail'] = $this->normalizeObservation($attempt['source_status_detail'] ?? null);
        $data['operations'] = $this->normalizeOperations($attempt['operations'] ?? [], $attempt['currency']);
        if (array_key_exists('currency_ratio', $attempt) || array_key_exists('native_currency', $attempt)) {
            $ratio = $attempt['currency_ratio'] ?? null;
            $currency = $attempt['native_currency'] ?? null;
            if ((!is_int($ratio) && !is_float($ratio)) || !is_finite($ratio) || $ratio <= 0 || !$this->currency($currency)) {
                throw new InvalidArgumentException('Invalid transaction currency context.');
            }
            $data['currency_ratio'] = (float) $ratio;
            $data['native_currency'] = $currency;
        }
        return $data;
    }

    private function validateContext(array $attempt, int $orderId): void
    {
        $validations = [
            $attempt['schema_version'] === 1, $orderId > 0, $attempt['order_id'] === $orderId,
            $this->numericSeller($attempt['seller_reference']),
            in_array($attempt['environment'], ['production', 'homologation'], true),
            $this->text($attempt['external_reference'], 256),
            $this->decimal($attempt['amount']), $this->currency($attempt['currency']),
            $this->matches($attempt['fingerprint'], '/\A[a-f0-9]{64}\z/D'),
            $this->dispatchState($attempt['dispatch_state']),
            $this->orderReference($attempt['order_reference']),
            $this->opaque($attempt['attempt_id']), $this->opaque($attempt['gateway_id']),
            $this->opaque($attempt['idempotency_key']) || ($attempt['idempotency_key'] === null
                && $attempt['dispatch_state'] === 'resolved' && $attempt['order_reference'] !== null && $attempt['payments'] !== []),
        ];
        foreach ($validations as $valid) {
            if (!$valid) {
                throw new InvalidArgumentException('Invalid transaction attempt context.');
            }
        }
    }

    private function numericSeller($value): bool
    {
        return is_string($value) && ctype_digit($value);
    }

    private function matches($value, string $pattern): bool
    {
        return is_string($value) && preg_match($pattern, $value) === 1;
    }

    private function dispatchState($value): bool
    {
        return is_string($value) && isset(self::DISPATCH_STATES[$value]);
    }

    private function orderReference($value): bool
    {
        return $value === null || TransactionReferences::isOrderId($value);
    }

    private function normalizePayments(array $attempt): array
    {
        $payments = $attempt['payments'];
        if (!is_array($payments) || !$this->isList($payments) || count($payments) > 1) {
            throw new InvalidArgumentException('Invalid transaction payments.');
        }
        return array_map(function ($payment) use ($attempt): array {
            return $this->normalizePayment($payment, $attempt['order_reference'], $attempt['currency']);
        }, $payments);
    }

    private function normalizePayment($payment, ?string $orderReference, string $currency): array
    {
        if (
            !is_array($payment) || count($payment) !== 3
            || !TransactionReferences::isOrderPaymentId($payment['reference'] ?? null)
            || !$this->decimal($payment['amount'] ?? null) || ($payment['currency'] ?? null) !== $currency
            || $orderReference === null
        ) {
            throw new InvalidArgumentException('Invalid transaction payment association.');
        }
        return ['reference' => $payment['reference'], 'amount' => $payment['amount'], 'currency' => $payment['currency']];
    }

    private function normalizeState($state): ?string
    {
        if ($state !== null && !in_array($state, self::STATES, true)) {
            throw new InvalidArgumentException('Invalid transaction state.');
        }
        return $state;
    }

    private function normalizeObservation($value): ?string
    {
        if ($value !== null && !$this->text($value, 128)) {
            throw new InvalidArgumentException('Invalid transaction observation.');
        }
        return $value;
    }

    private function normalizeOperations($operations, string $currency): array
    {
        if (!is_array($operations) || !$this->isList($operations)) {
            throw new InvalidArgumentException('Invalid transaction operations.');
        }
        $normalized = [];
        foreach ($operations as $operation) {
            $operation = $this->normalizeOperation($operation, $currency);
            if (isset($normalized[$operation['operation_id']])) {
                throw new InvalidArgumentException('Duplicate transaction operation.');
            }
            $normalized[$operation['operation_id']] = $operation;
        }
        return array_values($normalized);
    }

    private function normalizeOperation($operation, string $currency): array
    {
        if (
            !is_array($operation) || !in_array(count($operation), [5, 7], true)
            || array_diff(array_keys($operation), ['operation_id', 'amount', 'currency', 'state', 'references', 'native_amount', 'native_currency']) !== []
            || !$this->opaque($operation['operation_id'] ?? null)
            || !$this->decimal($operation['amount'] ?? null) || ($operation['currency'] ?? null) !== $currency
            || !in_array($operation['state'] ?? null, ['processing', 'confirmed', 'failed', 'unknown'], true)
            || array_key_exists('native_amount', $operation) !== array_key_exists('native_currency', $operation)
        ) {
            throw new InvalidArgumentException('Invalid transaction operation.');
        }
        $normalized = [
            'operation_id' => $operation['operation_id'], 'amount' => $operation['amount'],
            'currency' => $operation['currency'], 'state' => $operation['state'],
            'references' => $this->normalizeOperationReferences($operation['references'] ?? null),
        ];
        if (array_key_exists('native_amount', $operation)) {
            if (!$this->decimal($operation['native_amount']) || !$this->currency($operation['native_currency'])
                || (float) $operation['native_amount'] <= 0
                || Numbers::formatByCurrency($operation['native_currency'], (float) $operation['native_amount']) !== $operation['native_amount']) {
                throw new InvalidArgumentException('Invalid native refund context.');
            }
            $normalized['native_amount'] = $operation['native_amount'];
            $normalized['native_currency'] = $operation['native_currency'];
        }
        return $normalized;
    }

    private function normalizeOperationReferences($references): array
    {
        if (!is_array($references) || array_diff(array_keys($references), ['refund_order_id', 'refund_payment_id']) !== []) {
            throw new InvalidArgumentException('Invalid transaction operation references.');
        }
        foreach ($references as $reference) {
            if (!$this->opaque($reference)) {
                throw new InvalidArgumentException('Invalid transaction operation reference.');
            }
        }
        ksort($references);
        return $references;
    }

    private function opaque($value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/D', $value) === 1;
    }

    private function text($value, int $limit): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= $limit && preg_match('/[\x00-\x1f\x7f]/', $value) === 0;
    }

    private function decimal($value): bool
    {
        return is_string($value) && strlen($value) <= 40 && preg_match('/\A(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/D', $value) === 1;
    }

    private function currency($value): bool
    {
        return is_string($value) && preg_match('/\A[A-Z]{3}\z/D', $value) === 1;
    }

    private function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }
}
