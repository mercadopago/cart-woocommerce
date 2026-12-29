<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

use MercadoPago\Woocommerce\Api\Core\OrdersClient;
use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Exceptions\RefundException;
use MercadoPago\Woocommerce\Helpers\MetricContext;
use MercadoPago\Woocommerce\Helpers\Numbers;
use MercadoPago\Woocommerce\Libraries\Metrics\Datadog;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\RefundReconciliationLock;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Order\TransactionResolver;
use MercadoPago\Woocommerce\SuperToken\Adapters\OrdersRefundResultAdapter;
use MercadoPago\Woocommerce\WoocommerceMercadoPago;
use Throwable;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

/** Administrative Orders refunds; each native refund owns its own stable remote operation. */
final class OrdersRefundProcessor
{
    private WoocommerceMercadoPago $plugin;
    private HttpClientInterface $http;
    private TransactionAttemptRepository $attempts;
    private RefundReconciliationLock $lock;
    private TransactionPostPaymentContext $context;
    private TransactionRefundContext $refundContext;
    private OrdersTransactionReader $reader;
    private TransactionStateApplicator $applicator;
    private Datadog $metrics;

    public function __construct(WoocommerceMercadoPago $plugin, HttpClientInterface $http, TransactionAttemptRepository $attempts,
        RefundReconciliationLock $lock, TransactionPostPaymentContext $context, TransactionRefundContext $refundContext,
        OrdersTransactionReader $reader, TransactionStateApplicator $applicator, Datadog $metrics)
    {
        $this->plugin = $plugin;
        $this->http = $http;
        $this->attempts = $attempts;
        $this->lock = $lock;
        $this->context = $context;
        $this->refundContext = $refundContext;
        $this->reader = $reader;
        $this->applicator = $applicator;
        $this->metrics = $metrics;
    }

    public function process(WC_Order $order, float $amount, array $target): array
    {
        $lease = null;
        $record = null;
        $operation = null;
        $dispatched = false;
        $createdOperation = false;
        $response = null;
        $requestId = null;
        try {
            if (!current_user_can('manage_woocommerce')) {
                throw new RefundException('unknown_error', RefundException::TYPE_NO_PERMISSION);
            }
            $native = $this->refundContext->resolve($order, $amount);
            $lease = $this->lock->acquire($order->get_id(), OrderStatus::TRANSACTION_LOCK_CONTEXT);
            if ($lease === null) {
                throw new TransactionException('busy');
            }
            $fresh = wc_get_order($order->get_id());
            if (!$fresh instanceof WC_Order) {
                throw new TransactionException('persistence');
            }
            $order = $fresh;
            $reference = $target['order_reference'] ?? '';
            $resolved = (new TransactionResolver($this->plugin->orderMetadata, $this->plugin->logs->file, $this->attempts))->resolve($order, $reference);
            if ($resolved['origin'] !== 'orders' || $resolved['product'] !== 'fast_payments'
                || $resolved['payment_reference'] !== ($target['payment_reference'] ?? null)) {
                throw new TransactionException('invalid_linkage');
            }
            $before = $this->reader->read($order, $reference);
            $context = $before['context'];
            TransactionPostPaymentContext::requireCurrentFinancialContext($order, $context);
            $record = $context['attempt'];
            $nativeCurrency = $native->get_currency('edit');
            $nativeAmount = Numbers::formatByCurrency($nativeCurrency, -(float) $native->get_total('edit'));
            $identity = 'wc_refund_' . $native->get_id();
            $operations = array_column($record['operations'], null, 'operation_id');
            if (isset($operations[$identity])) {
                $operation = $operations[$identity];
                $sameNative = isset($operation['native_amount'])
                    ? $operation['native_amount'] === $nativeAmount && $operation['native_currency'] === $nativeCurrency
                    : $operation['amount'] === Numbers::formatByCurrency($context['currency'],
                        Numbers::calculateByCurrency($context['currency'], (float) $nativeAmount, $context['ratio']));
                if (!$sameNative || $operation['currency'] !== $context['currency']) {
                    throw new TransactionException('invalid_refund_context');
                }
                $operation['native_amount'] = $nativeAmount;
                $operation['native_currency'] = $nativeCurrency;
                // A replay may only read/confirm; it never dispatches another POST.
                $confirmed = $this->confirmation($before['update'], $operation, $reference);
                if ($confirmed === null) {
                    throw new TransactionException('unresolved_refund');
                }
                $operation['state'] = 'confirmed';
                $operation['references'] = array_merge($operation['references'], $confirmed['references']);
                $this->save($order, $record, $operation);
                $this->observe($order, 'confirmed', null);
                return ['status' => 'approved', 'data' => []];
            }
            foreach ($operations as $existing) {
                if (in_array($existing['state'], ['processing', 'unknown'], true)) {
                    throw new TransactionException('unresolved_refund');
                }
            }
            $refunded = TransactionAmount::normalize('0', $context['currency']);
            foreach ($before['update']->refunds() as $refund) {
                $data = $refund->toArray();
                if ($data['state'] === 'confirmed') $refunded = TransactionAmount::add($refunded, $data['amount'], $context['currency']);
                if (in_array($data['state'], ['processing', 'unknown'], true)) throw new TransactionException('unresolved_refund');
            }
            if ($before['update']->transaction()->state() !== 'confirmed') {
                throw new TransactionException('invalid_amount');
            }
            $remaining = TransactionAmount::subtract($context['amount'], $refunded, $context['currency']);
            $value = Numbers::formatByCurrency($context['currency'],
                Numbers::calculateByCurrency($context['currency'], (float) $nativeAmount, $context['ratio']));
            if ($nativeAmount === $this->applicator->nativeRefundBalance($order, $native->get_id())
                && $this->applicator->refundHistoryMatchesNative($order, $before['update'], $record, $context, $native->get_id())) {
                $value = $remaining;
            }
            if (!TransactionAmount::isPositive($value) || TransactionAmount::compare($value, $remaining) > 0) {
                throw new TransactionException('invalid_amount');
            }
            $operation = ['operation_id' => $identity, 'amount' => $value, 'currency' => $context['currency'], 'state' => 'processing', 'references' => [],
                'native_amount' => $nativeAmount, 'native_currency' => $nativeCurrency];
            $record = $this->save($order, $record, $operation);
            $createdOperation = true;
            $native->update_meta_data(TransactionStateApplicator::REFUND_OPERATION, $identity);
            $native->update_meta_data(TransactionStateApplicator::REFUND_ORIGIN, 'panel');
            $native->save();
            $headers = $this->context->request($order)->toHeaders();
            $headers['x-idempotency-key'] = hash('sha256', implode('|', [$record['seller_reference'], $reference, $identity, $value, $context['currency']]));
            $response = (new OrdersClient($this->http))->refund($reference,
                ['payments' => [['id' => $resolved['payment_reference'], 'amount' => Numbers::makesValueSafe($value)]]],
                $headers, static function () use (&$dispatched): void { $dispatched = true; });
            $requestId = OrdersClient::requestId($response);
            $receipt = (new OrdersRefundResultAdapter())->adapt($response, $reference, $resolved['payment_reference'], $value, $context['currency'])->toArray();
            $operation['references'] = $receipt['references'];
            $operation['state'] = $receipt['state'] === 'confirmed' ? 'processing' : $receipt['state'];
            $record = $this->save($order, $record, $operation);
            if ($operation['state'] === 'failed') {
                throw new TransactionException('refund_failed');
            }
            $after = $this->reader->read($order, $reference);
            $confirmed = $this->confirmation($after['update'], $operation, $reference);
            if ($confirmed === null) {
                throw new TransactionException('unresolved_refund');
            }
            $operation['state'] = 'confirmed';
            $operation['references'] = array_merge($operation['references'], $confirmed['references']);
            $this->save($order, $record, $operation);
            $this->observe($order, 'confirmed', null, $requestId);
            return ['status' => 'approved', 'data' => []];
        } catch (Throwable $failure) {
            if ($createdOperation && $record !== null && $operation !== null && $operation['state'] !== 'failed') {
                $rejected = $response !== null && $this->refundWasRejected($response);
                $operation['state'] = !$dispatched || $rejected ? 'failed' : 'unknown';
                try {
                    $this->save($order, $record, $operation);
                } catch (Throwable $persistenceFailure) {
                    $this->observe($order, 'persistence_failed', $persistenceFailure, $requestId);
                }
            }
            $this->observe($order, $failure instanceof TransactionException ? $failure->category() : 'refund_failed', $failure, $requestId);
            if ($failure instanceof RefundException) {
                throw $failure;
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The refund handler uses the fixed message key, error type and numeric exception code.
            throw new RefundException('unknown_error', RefundException::TYPE_UNKNOWN, (int) $failure->getCode(), null, null,
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The order ID and status are integer fields in the refund log context.
                $order->get_id(), (int) $failure->getCode(),
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The failure category goes into the structured refund log context.
                ['reason' => $failure instanceof TransactionException ? $failure->category() : 'refund_failed']);
        } finally {
            if ($lease !== null) $this->lock->release($lease);
        }
    }

    private function refundWasRejected(HttpResponse $response): bool
    {
        $status = $response->getStatus();
        if (in_array($status, [401, 403], true)) {
            return true;
        }

        $data = $response->getData();
        if (!is_array($data)) {
            return false;
        }

        $code = $data['code'] ?? null;
        // Core returns these codes before invoking the financial refund.
        $codeByStatus = [400 => 'CPP_OA_0000016', 404 => 'CPP_OA_0000009'];
        if (isset($codeByStatus[$status])) {
            return $code === $codeByStatus[$status];
        }
        if ($status !== 422 || $code !== 'CPP_OA_0000011') {
            return false;
        }

        // The outer code also wraps pending attempts. Read the original Orders error.
        $prefix = '422 unprocessable_entity: ';
        $original = $data['original_message'] ?? null;
        if (!is_string($original) || strpos($original, $prefix) !== 0) {
            return false;
        }

        $details = json_decode(substr($original, strlen($prefix)));
        $errors = $details->errors ?? null;

        return is_array($errors) && count($errors) === 1 && ($errors[0]->code ?? null) === 'unprocessable_entity';
    }

    private function save(WC_Order $order, array $record, array $operation): array
    {
        $operations = array_column($record['operations'], null, 'operation_id');
        $operations[$operation['operation_id']] = $operation;
        $record['operations'] = array_values($operations);
        return $this->attempts->save($order, $record);
    }

    private function confirmation(TransactionUpdate $update, array $operation, string $reference): ?array
    {
        foreach ($update->refunds() as $refund) {
            $data = $refund->toArray();
            if ($data['state'] === 'confirmed' && $data['amount'] === $operation['amount'] && $data['currency'] === $operation['currency']
                && $this->applicator->matchOperation([$operation], $data, $reference) !== null) {
                return $data;
            }
        }
        return null;
    }

    private function observe(?WC_Order $order, string $state, ?Throwable $failure, ?string $requestId = null): void
    {
        try {
            $details = MetricContext::buildBaseMetricDetails('/plugins-platforms/v1/orders/{id}/refund', $this->plugin);
            if ($order !== null) $details['order_id'] = $order->get_id();
            if ($requestId !== null) $details['request_id'] = $requestId;
            if ($failure !== null) $details['failure_type'] = get_class($failure);
            $this->plugin->logs->file->info('Fast Payments refund observation.', 'FastPayments', $details + ['reason' => $state]);
            $this->metrics->sendEvent('fast_payments_orders_refund_result', $state, null, 'super_token', $details);
        } catch (Throwable $telemetryFailure) {
            // Preserve the operation and its financial result even without telemetry.
        }
    }
}
