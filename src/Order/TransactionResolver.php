<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\Order;

use MercadoPago\Woocommerce\Helpers\PaymentMetadata;
use MercadoPago\Woocommerce\Interfaces\LogInterface;
use Throwable;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

/** Resolves a requested reference locally; never selects a provider by list position. */
final class TransactionResolver
{
    private OrderMetadata $metadata;
    private TransactionAttemptRepository $attempts;
    private LogInterface $logger;

    public function __construct(OrderMetadata $metadata, LogInterface $logger, ?TransactionAttemptRepository $attempts = null)
    {
        $this->metadata = $metadata;
        $this->attempts = $attempts ?? new TransactionAttemptRepository();
        $this->logger = $logger;
    }

    /**
     * Conservative boundary for consumers that only understand Payments.
     * Even malformed or prepared attempt metadata must prevent legacy fallback.
     */
    public static function hasOrdersContext(WC_Order $order): bool
    {
        return $order->get_meta(TransactionAttemptRepository::META_KEY, false) !== []
            || $order->get_meta(TransactionReferences::ORDER_IDS_META_KEY, false) !== []
            || TransactionReferences::orderPaymentIds($order->get_meta(PaymentMetadata::PAYMENT_IDS_META_KEY, false)) !== []
            || TransactionReferences::recoveryOrderIds($order) !== [];
    }

    /** @return array{origin: string, product: ?string, attempt_id: ?string, order_reference: ?string, payment_reference: ?string} */
    public function resolve(WC_Order $order, string $reference): array
    {
        $unknown = $this->result('unknown');
        if (TransactionReferences::isLegacyPaymentId($reference)) {
            return in_array($reference, $this->metadata->getPaymentIds($order), true)
                ? $this->result('payments', 'legacy', null, null, $reference) : $unknown;
        }
        if (!TransactionReferences::isOrderId($reference) && !TransactionReferences::isOrderPaymentId($reference)) {
            return $unknown;
        }
        try {
            $attempts = $this->attempts->all($order);
            if ($this->metadata->getPaymentContract($order) === OrderMetadata::PAYMENT_CONTRACT_ORDERS_SMART_PIX_V1) {
                // Smart Pix owns its existing contract, not every PPORD in the store.
                $orderId = $this->metadata->getPpOrderId($order);
                $paymentId = $this->metadata->getPpPaymentId($order);
                if ($attempts !== [] || !TransactionReferences::isOrderId($orderId) || !TransactionReferences::isOrderPaymentId($paymentId)) {
                    return $unknown;
                }
                return in_array($reference, [$orderId, $paymentId], true)
                    ? $this->result('orders', 'smart_pix', null, $orderId, $paymentId) : $unknown;
            }
            foreach ($attempts as $attempt) {
                $paymentId = $attempt['payments'][0]['reference'] ?? null;
                if ($attempt['order_reference'] !== null && in_array($reference, [$attempt['order_reference'], $paymentId], true)) {
                    return $this->result('orders', 'fast_payments', $attempt['attempt_id'], $attempt['order_reference'], $paymentId);
                }
            }
        } catch (Throwable $exception) {
            // Incomplete, incompatible or conflicting local data never selects another API.
            try {
                $this->logger->warning('Transaction reference resolution failed.', 'TransactionResolver', [
                    'order_id' => $order->get_id(),
                    'failure_type' => get_class($exception),
                ]);
            } catch (Throwable $loggingFailure) {
                // An unavailable logger must not turn unknown ownership into a provider selection.
            }
            return $unknown;
        }
        return $unknown;
    }

    private function result(string $origin, ?string $product = null, ?string $attemptId = null, ?string $orderId = null, ?string $paymentId = null): array
    {
        return [
            'origin' => $origin, 'product' => $product, 'attempt_id' => $attemptId,
            'order_reference' => $orderId, 'payment_reference' => $paymentId,
        ];
    }
}
