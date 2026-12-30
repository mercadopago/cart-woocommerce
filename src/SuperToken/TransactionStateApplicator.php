<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\SuperToken;

use MercadoPago\Woocommerce\Helpers\Numbers;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Order\TransactionEffectOwnership;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\WoocommerceMercadoPago;
use Throwable;
use WC_Order;
use WC_Order_Refund;

if (!defined('ABSPATH')) {
    exit;
}

/** Applies domain facts under the same durable native-effect protocol used by Smart Pix. */
final class TransactionStateApplicator
{
    public const PAID_REFERENCE = '_mp_fast_payments_paid_reference';
    public const MEDIATION_REFERENCE = '_mp_fast_payments_mediation_reference';
    public const REFUND_OPERATION = '_mp_fast_payments_refund_operation';
    public const REFUND_ORIGIN = '_mp_fast_payments_refund_origin';
    public const REFUND_BALANCE = '_mp_fast_payments_refund_balance';

    private WoocommerceMercadoPago $plugin;
    private TransactionAttemptRepository $attempts;
    /** @var callable(string): TransactionEffectOwnership */
    private $ownership;

    public function __construct(WoocommerceMercadoPago $plugin, TransactionAttemptRepository $attempts, callable $ownership)
    {
        $this->plugin = $plugin;
        $this->attempts = $attempts;
        $this->ownership = $ownership;
    }

    public function apply(WC_Order $order, TransactionUpdate $update, array $context, array $stored): void
    {
        $transaction = $update->transaction();
        if ($stored['state'] !== $transaction->state()) {
            return; // A consolidated observation survived an older response.
        }
        $order = $this->fresh($order);
        $state = $transaction->state();
        $refunds = $update->refunds();
        $reference = $transaction->transactionReference();
        $paidReference = $order->get_meta(self::PAID_REFERENCE);
        if ($refunds !== [] && (($paidReference !== '' && $paidReference !== $reference)
            || ($order->is_paid() && $paidReference !== $reference))) {
            throw new TransactionException('ambiguous_transaction');
        }
        if ($refunds !== [] || $state === 'refunded' || ($state === 'confirmed' && !$order->is_paid())) {
            TransactionPostPaymentContext::requireCurrentFinancialContext($order, $context);
        }
        if ($state === 'confirmed') {
            if (!$order->is_paid()) {
                if ($paidReference === $reference && $order->get_date_paid() !== null) {
                    if ($order->has_status('on-hold') && $order->get_meta(self::MEDIATION_REFERENCE) === $reference) {
                        $this->plugin->orderStatus->applyTransactionState($order, $state, true);
                    }
                } else {
                    if (!$this->plugin->orderStatus->canCompleteTransactionApproval($order)) {
                        throw new TransactionException('unresolved_transaction');
                    }
                    $this->owned($order, $stored['attempt_id'], 'complete_payment', 'approval', function () use ($order, $reference): void {
                        $order->update_meta_data(self::PAID_REFERENCE, $reference);
                        $order->save();
                        $this->plugin->orderStatus->applyTransactionState($order, 'confirmed');
                    }, function () use ($order, $reference): bool {
                        $fresh = $this->fresh($order);
                        return $fresh->is_paid() && $fresh->get_meta(self::PAID_REFERENCE) === $reference;
                    });
                }
            }
        } elseif (in_array($state, ['declined', 'canceled', 'expired', 'under_review'], true)) {
            // A closed old attempt must not fail a different attempt or a paid order.
            $other = array_filter($this->attempts->all($order), static function ($attempt) use ($stored): bool {
                return $attempt['attempt_id'] !== $stored['attempt_id'];
            });
            // Neither may it close an order whose newer charge was accepted but is not linked yet.
            $accepted = array_diff_key(TransactionReferences::acceptedCharges($order), [$stored['order_reference'] => '']);
            if (!$order->is_paid() && $other === [] && $accepted === [] && TransactionReferences::legacyPaymentIds($this->plugin->orderMetadata->getPaymentIds($order)) === []) {
                $this->applyNonfinancialState($order, $stored, $state);
            }
        } elseif (in_array($state, ['disputed', 'charged_back'], true)) {
            if ($paidReference === '') {
                throw new TransactionException('unresolved_transaction');
            }
            if ($paidReference === $reference) {
                if ($state === 'disputed' && $order->is_paid()) {
                    // The native status save persists the reference that put this payment on hold.
                    $order->update_meta_data(self::MEDIATION_REFERENCE, $reference);
                }
                $this->applyNonfinancialState($order, $stored, $state);
            }
        }
        $fullRefund = $state === 'refunded';
        $originals = $matched = $unmatched = [];
        foreach ($refunds as $refund) {
            $operation = $this->matchOperation($stored['operations'], $refund->toArray(), $stored['order_reference']);
            if ($fullRefund && isset($operation['native_amount'])) {
                $originals[] = $refund;
            } elseif ($operation !== null) {
                $matched[] = $refund;
            } else {
                $unmatched[] = $refund;
            }
        }
        // Preserve original amounts before allocating any balance or reconciling unmatched refunds.
        $refunds = array_merge($originals, $matched, $unmatched);
        $balanceReference = $fullRefund ? $this->lastMissingRefund($order, $refunds, $stored, $context) : null;
        foreach ($refunds as $refund) {
            $this->applyRefund($order, $stored['attempt_id'], $refund, $context, $fullRefund,
                $balanceReference !== null && $refund->toArray()['reference'] === $balanceReference);
        }
        if ($fullRefund) {
            if (TransactionAmount::isPositive($this->nativeRefundBalance($order))) {
                throw new TransactionException('unresolved_refund');
            }
            $fresh = $this->fresh($order);
            $nativeRefunds = $fresh->get_refunds();
            $lastRefund = reset($nativeRefunds);
            if ($lastRefund instanceof WC_Order_Refund) {
                $this->plugin->orderStatus->reconcileTransactionRefundStatus($fresh, $lastRefund);
            }
        }
        if (in_array($state, ['unknown', 'requires_action'], true)) {
            throw new TransactionException('unresolved_transaction');
        }
    }

    private function applyNonfinancialState(WC_Order $order, array $record, string $state): void
    {
        // Mediation is reversible; the caller already holds the postpayment lock.
        if ($state === 'disputed') {
            $this->plugin->orderStatus->applyTransactionState($order, $state);
            if ($this->fresh($order)->get_status() !== 'on-hold') {
                throw new TransactionException('effect_unresolved');
            }
            return;
        }
        $effects = ['declined' => 'mark_failed', 'canceled' => 'mark_cancelled', 'expired' => 'mark_cancelled',
            'under_review' => 'hold_payment', 'charged_back' => 'chargeback_payment'];
        $this->owned($order, $record['attempt_id'], $effects[$state], hash('sha256', $record['attempt_id'] . '|' . $state),
            function () use ($order, $state): void { $this->plugin->orderStatus->applyTransactionState($order, $state); },
            function () use ($order, $state): bool {
                $targets = ['declined' => 'failed', 'canceled' => 'cancelled', 'expired' => 'cancelled',
                    'under_review' => 'on-hold', 'charged_back' => 'refunded'];
                return $this->fresh($order)->get_status() === $targets[$state];
            });
    }

    /** Only a complete authenticated refund history can allocate the final native balance. */
    private function lastMissingRefund(WC_Order $order, array $refunds, array $record, array $context): ?string
    {
        $total = TransactionAmount::normalize('0', $context['currency']);
        $last = null;
        foreach ($refunds as $refund) {
            $data = $refund->toArray();
            if ($data['state'] === 'failed') {
                continue;
            }
            if ($data['state'] !== 'confirmed') {
                throw new TransactionException('unresolved_refund');
            }
            $total = TransactionAmount::add($total, $data['amount'], $context['currency']);
            $operation = $this->matchOperation($record['operations'], $data, $record['order_reference']);
            $marker = $operation['operation_id'] ?? 'provider_' . hash('sha256', $record['order_reference'] . '|' . $data['reference']);
            if ($this->nativeRefund($order, $marker, $operation ?? $data, $context, true) === null) {
                if (!isset($operation['native_amount'])) {
                    if (strpos($marker, 'wc_refund_') === 0) throw new TransactionException('unresolved_refund');
                    $last = $data['reference'];
                }
            }
        }
        if ($total !== $context['amount']) {
            throw new TransactionException('unresolved_refund');
        }
        return $last;
    }

    public function applyRefund(WC_Order $order, string $attemptId, RefundResult $refund, array $context,
        bool $fullRefund = false, bool $reconcileBalance = false): void
    {
        $observation = $refund->toArray();
        $record = $this->attempts->all($order)[$attemptId] ?? null;
        if ($record === null) {
            throw new TransactionException('unresolved_refund');
        }
        $operation = $this->matchOperation($record['operations'], $observation, $record['order_reference']);
        if ($operation === null) {
            foreach ($record['operations'] as $pending) {
                if (!in_array($pending['state'], ['processing', 'unknown'], true) || strpos($pending['operation_id'], 'wc_refund_') !== 0) continue;
                // Different values under a shared alias name prove separate refunds; amount alone never does.
                $sharedNames = array_intersect_key($pending['references'], $observation['references']);
                if (array_diff_assoc($sharedNames, $observation['references']) === []) {
                    throw new TransactionException('ambiguous_refund');
                }
            }
        }
        $operation = $operation ?? ['operation_id' => 'provider_' . hash('sha256', $record['order_reference'] . '|' . $observation['reference']),
            'amount' => $observation['amount'], 'currency' => $observation['currency'], 'state' => $observation['state'], 'references' => []];
        if ($operation['amount'] !== $observation['amount'] || $operation['currency'] !== $observation['currency']) {
            throw new TransactionException('invalid_refund_response');
        }
        $operation['state'] = $observation['state'];
        $operation['references'] = array_merge($operation['references'], $observation['references']);
        $record['operations'][] = $operation;
        // Replace an operation in the candidate; the repository merges observations with the stored row.
        $record['operations'] = array_values(array_column($record['operations'], null, 'operation_id'));
        $total = TransactionAmount::normalize('0', $record['currency']);
        foreach ($record['operations'] as $candidate) {
            if ($candidate['state'] === 'confirmed') {
                $total = TransactionAmount::add($total, $candidate['amount'], $record['currency']);
            }
        }
        if (TransactionAmount::compare($total, $record['amount']) > 0) {
            throw new TransactionException('invalid_refund_response');
        }
        $stored = $this->attempts->save($order, $record);
        $operation = array_column($stored['operations'], null, 'operation_id')[$operation['operation_id']];
        if ($operation['state'] !== 'confirmed') {
            if (in_array($operation['state'], ['processing', 'unknown'], true)) {
                throw new TransactionException('unresolved_refund');
            }
            return;
        }
        $marker = $operation['operation_id'];
        $existing = $this->nativeRefund($order, $marker, $operation, $context, $fullRefund);
        if ($existing !== null) {
            if ($existing->get_meta(self::REFUND_ORIGIN) === 'panel' && !$existing->get_refunded_payment('edit')) {
                throw new TransactionException('refund_unsettled');
            }
            return;
        }
        // Earlier partials retain their original amounts; only the last missing import closes rounding residue.
        if (isset($operation['native_amount'])) {
            if ($operation['native_currency'] !== $order->get_currency()) throw new TransactionException('invalid_refund_context');
            $nativeAmount = $operation['native_amount'];
            $reconcileBalance = false;
        } else {
            // A deleted legacy panel refund has no recoverable original amount.
            if (strpos($marker, 'wc_refund_') === 0) throw new TransactionException('unresolved_refund');
            $nativeAmount = $reconcileBalance ? $this->nativeRefundBalance($order)
                : Numbers::formatByCurrency($order->get_currency(), (float) $operation['amount'] / $context['ratio']);
        }
        $this->owned($order, $attemptId, 'record_refund', hash('sha256', $attemptId . '|' . $marker),
            function () use ($order, $nativeAmount, $marker, $reconcileBalance): void {
                $marked = false;
                $stamp = static function ($native, array $args) use ($order, $marker, $nativeAmount, $reconcileBalance, &$marked): void {
                    if (!$marked && $native instanceof WC_Order_Refund && $native->get_parent_id('edit') === $order->get_id()
                        && $native->get_currency('edit') === $order->get_currency()
                        && Numbers::formatByCurrency($order->get_currency(), -(float) $native->get_total('edit')) === $nativeAmount
                        && empty($args['refund_payment'])) {
                        $marked = true;
                        $native->update_meta_data(self::REFUND_OPERATION, $marker);
                        $native->update_meta_data(self::REFUND_ORIGIN, 'notification');
                        if ($reconcileBalance) $native->update_meta_data(self::REFUND_BALANCE, 'yes');
                    }
                };
                add_action('woocommerce_create_refund', $stamp, 0, 2);
                try {
                    $result = wc_create_refund(['order_id' => $order->get_id(), 'amount' => (float) $nativeAmount,
                        'reason' => __('Mercado Pago: payment refunded.', 'woocommerce-mercadopago'),
                        'refund_payment' => false, 'restock_items' => false]);
                } finally {
                    remove_action('woocommerce_create_refund', $stamp, 0);
                }
                if (is_wp_error($result) || !$marked) {
                    throw new TransactionException('refund_unsettled');
                }
            }, function () use ($order, $marker, $operation, $context, $fullRefund): bool {
                return $this->nativeRefund($order, $marker, $operation, $context, $fullRefund) !== null;
            });
    }

    public function matchOperation(array $operations, array $refund, string $orderReference): ?array
    {
        $matches = [];
        foreach ($operations as $operation) {
            $shared = array_intersect_assoc($operation['references'], $refund['references']);
            if ($shared !== [] || $operation['operation_id'] === 'provider_' . hash('sha256', $orderReference . '|' . $refund['reference'])) {
                $matches[] = $operation;
            }
        }
        if (count($matches) > 1) {
            throw new TransactionException('ambiguous_refund');
        }
        return $matches[0] ?? null;
    }

    /** Requires one-to-one native counterparts before closing the provider's remaining balance. */
    public function refundHistoryMatchesNative(WC_Order $order, TransactionUpdate $update, array $record, array $context, int $excluding): bool
    {
        $matched = [];
        foreach ($update->refunds() as $refund) {
            $data = $refund->toArray();
            if ($data['state'] !== 'confirmed') continue;
            $operation = $this->matchOperation($record['operations'], $data, $record['order_reference']);
            $native = $operation === null ? null : $this->nativeRefund($order, $operation['operation_id'], $operation, $context);
            if ($native === null || $native->get_id() === $excluding || in_array($native->get_id(), $matched, true)
                || ($native->get_meta(self::REFUND_ORIGIN) === 'panel' && !$native->get_refunded_payment('edit'))) {
                return false;
            }
            $matched[] = $native->get_id();
        }
        foreach ($this->fresh($order)->get_refunds() as $native) {
            if ($native->get_id() !== $excluding && !in_array($native->get_id(), $matched, true)) {
                return false;
            }
        }
        return true;
    }

    public function nativeRefundBalance(WC_Order $order, int $excluding = 0): string
    {
        $currency = $order->get_currency();
        $total = TransactionAmount::normalize('0', $currency);
        foreach ($this->fresh($order)->get_refunds() as $refund) {
            if ($refund->get_id() !== $excluding) {
                $total = TransactionAmount::add($total, Numbers::formatByCurrency($currency, (float) $refund->get_amount()), $currency);
            }
        }
        return TransactionAmount::subtract(Numbers::formatByCurrency($currency, (float) $order->get_total()), $total, $currency);
    }

    private function nativeRefund(WC_Order $order, string $marker, array $operation, array $context, bool $fullRefund = false): ?WC_Order_Refund
    {
        $found = null;
        foreach ($this->fresh($order)->get_refunds() as $refund) {
            if (!$refund instanceof WC_Order_Refund || $refund->get_meta(self::REFUND_OPERATION) !== $marker) {
                continue;
            }
            $panel = $refund->get_meta(self::REFUND_ORIGIN) === 'panel';
            $original = isset($operation['native_amount']);
            if ($original && $operation['native_currency'] !== $order->get_currency()) throw new TransactionException('ambiguous_refund');
            $balanced = !$panel && $refund->get_meta(self::REFUND_BALANCE) === 'yes';
            $currency = $panel && !$original ? $context['currency'] : $order->get_currency();
            $expected = $original ? $operation['native_amount'] : ($panel ? $operation['amount']
                : ($balanced ? $this->nativeRefundBalance($order, $refund->get_id())
                    : Numbers::formatByCurrency($currency, (float) $operation['amount'] / $context['ratio'])));
            $observed = $panel && !$original ? Numbers::calculateByCurrency($currency, (float) $refund->get_amount(), $context['ratio'])
                : (float) $refund->get_amount();
            if ($found !== null || ($balanced && !$fullRefund) || $refund->get_parent_id('edit') !== $order->get_id()
                || $refund->get_currency('edit') !== $order->get_currency()
                || Numbers::formatByCurrency($currency, $observed) !== $expected) {
                throw new TransactionException('ambiguous_refund');
            }
            $found = $refund;
        }
        return $found;
    }

    private function owned(WC_Order $order, string $attempt, string $effect, string $scope, callable $apply, callable $verify): void
    {
        $store = ($this->ownership)($scope);
        $reservation = $store->acquire($order->get_id(), $attempt, $effect);
        if (in_array($reservation['outcome'], ['completed', 'uncertain'], true) && $verify()) {
            return;
        }
        if ($reservation['outcome'] !== 'acquired' || !$store->start($order->get_id(), $attempt, $effect, $reservation['owner'])) {
            throw new TransactionException('effect_unresolved');
        }
        try {
            $apply();
            if (!$verify() || !$store->complete($order->get_id(), $attempt, $effect, $reservation['owner'])) {
                throw new TransactionException('effect_unresolved');
            }
        } catch (Throwable $failure) {
            $store->markUncertain($order->get_id(), $attempt, $effect, $reservation['owner']);
            throw $failure;
        }
    }

    private function fresh(WC_Order $order): WC_Order
    {
        $fresh = wc_get_order($order->get_id());
        if (!$fresh instanceof WC_Order || $fresh === $order) {
            throw new TransactionException('persistence');
        }
        $fresh->read_meta_data(true);
        return $fresh;
    }
}
