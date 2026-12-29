<?php

use Automattic\WooCommerce\Utilities\OrderUtil;
use MercadoPago\Woocommerce\Helpers\PaymentMetadata;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\Order\TransactionResolver;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH')) {
    throw new RuntimeException('Run this opt-in datastore harness inside a CLI WordPress process.');
}

$mode = getenv('MP_TRANSACTION_DATASTORE');
if (!in_array($mode, ['posts', 'hpos'], true)) {
    throw new RuntimeException('MP_TRANSACTION_DATASTORE must be posts or hpos.');
}
$sync = getenv('MP_TRANSACTION_SYNC');
$sync = $sync === false || $sync === '' ? 'no' : $sync;
if (!in_array($sync, ['yes', 'no'], true) || ($sync === 'yes' && $mode !== 'hpos')) {
    throw new RuntimeException('MP_TRANSACTION_SYNC must be no, or yes with the hpos datastore.');
}

// Overrides apply to this CLI process only. Never persist a shop configuration change.
$hpos = static function () use ($mode): string { return $mode === 'hpos' ? 'yes' : 'no'; };
$syncOption = static function () use ($sync): string { return $sync; };
$httpCalls = 0;
$blockHttp = static function () use (&$httpCalls) {
    $httpCalls++;
    return new WP_Error('mp_transaction_harness_network_disabled', 'Datastore harness has no network access.');
};
add_filter('pre_option_woocommerce_custom_orders_table_enabled', $hpos);
add_filter('pre_option_woocommerce_custom_orders_table_data_sync_enabled', $syncOption);
add_filter('pre_http_request', $blockHttp, PHP_INT_MAX);
$order = null;
$observeFinancialEffect = null;
$financialEffects = 0;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$assertMirror = static function (WC_Order $subject) use ($mode, $sync, $assert): void {
    if ($mode !== 'hpos' || $sync !== 'yes') {
        return;
    }
    global $wpdb;
    foreach ([TransactionAttemptRepository::META_KEY, TransactionReferences::ORDER_IDS_META_KEY, PaymentMetadata::PAYMENT_IDS_META_KEY] as $key) {
        $primary = $wpdb->get_col($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->prefix}wc_orders_meta WHERE order_id = %d AND meta_key = %s",
            $subject->get_id(), $key
        ));
        $backup = $wpdb->get_col($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
            $subject->get_id(), $key
        ));
        sort($primary);
        sort($backup);
        $assert($primary === $backup, 'HPOS compatibility metadata differs for ' . $key);
    }
};

try {
    $assert(OrderUtil::custom_orders_table_usage_is_enabled() === ($mode === 'hpos'), 'Datastore override was not applied.');
    $assert(get_option('woocommerce_custom_orders_table_data_sync_enabled') === $sync, 'Synchronization override was not applied.');
    $order = wc_create_order(['status' => 'pending']);
    $assert($order instanceof WC_Order, 'Could not create disposable order.');
    $class = $order->get_data_store()->get_current_class_name();
    $assert(($mode === 'hpos') === (strpos($class, 'OrdersTableDataStore') !== false), 'Unexpected real order datastore.');
    $observeFinancialEffect = static function ($orderId) use ($order, &$financialEffects): void {
        if ((int) $orderId === $order->get_id()) {
            $financialEffects++;
        }
    };
    add_action('woocommerce_payment_complete', $observeFinancialEffect);
    add_action('woocommerce_order_status_changed', $observeFinancialEffect);
    $order->update_meta_data(PaymentMetadata::PAYMENT_IDS_META_KEY, '123');
    $order->update_meta_data('PAYMENT_ID: DATE', '123: 2026-11-01');
    $order->save_meta_data();
    $order->update_meta_data('_mp_transaction_harness_pending', 'caller-change');
    $order->set_customer_note('pending-caller-note');

    $attempt = [
        'schema_version' => 1, 'attempt_id' => 'attempt-a', 'order_id' => $order->get_id(),
        'gateway_id' => 'woo-mercado-pago-custom', 'seller_reference' => '1234',
        'environment' => 'homologation', 'external_reference' => 'WC-' . $order->get_id(),
        'amount' => '27.00', 'currency' => 'BRL', 'fingerprint' => str_repeat('a', 64),
        'idempotency_key' => 'transaction-harness-' . wp_generate_uuid4(), 'dispatch_state' => 'prepared',
        'order_reference' => null, 'payments' => [],
    ];
    $repository = new TransactionAttemptRepository();
    $repository->save($order, $attempt);
    $assertMirror($order);
    $other = array_replace($attempt, ['attempt_id' => 'attempt-b', 'idempotency_key' => 'transaction-harness-' . wp_generate_uuid4()]);
    $repository->save($order, $other);
    $assertMirror($order);
    $linked = array_replace($attempt, [
        'order_reference' => 'PPORDHARNESSA', 'dispatch_state' => 'resolved',
        'payments' => [['reference' => 'PPPAYHARNESSA', 'amount' => '27.00', 'currency' => 'BRL']],
    ]);
    $saved = $repository->save($order, $linked);
    $assertMirror($order);
    $assert($repository->save($order, $linked) === $saved, 'Replay changed the attempt.');
    $assertMirror($order);
    $assert($repository->save($order, $attempt) === $saved, 'Prepared replay lost remote references.');
    $assertMirror($order);
    $assert(count($repository->all($order)) === 2, 'Another attempt was lost.');
    $assert($order->get_meta('_mp_transaction_harness_pending') === 'caller-change', 'Caller pending metadata was discarded.');
    $assert($order->get_customer_note() === 'pending-caller-note', 'Caller pending properties were discarded.');

    $plugin = $GLOBALS['mercadopago'];
    $metadata = new OrderMetadata(new OrderMeta(), $plugin->logs);
    $resolver = new TransactionResolver($metadata, $plugin->logs->file, $repository);
    $fresh = wc_get_order($order->get_id());
    $assert($fresh instanceof WC_Order && $fresh !== $order, 'Expected an independent order instance.');
    $fresh->read_meta_data(true);
    $assert($fresh->get_meta('_mp_transaction_harness_pending') === '', 'Repository saved caller pending changes.');
    $assert($fresh->get_customer_note() === '', 'Repository saved caller pending properties.');
    $assert($metadata->getPaymentIds($fresh) === ['123'], 'Legacy numeric reader changed.');
    $assert($metadata->getTransactionPaymentIds($fresh) === ['123', 'PPPAYHARNESSA'], 'Mixed index was not persisted.');
    $assert($metadata->getTransactionOrderIds($fresh) === ['PPORDHARNESSA'], 'Order index was not persisted.');
    $assert($resolver->resolve($fresh, 'PPPAYHARNESSA')['attempt_id'] === 'attempt-a', 'Association was not resolved.');
    $assert($resolver->resolve($fresh, '123')['origin'] === 'payments', 'Historical Payments reference was lost.');
    $assert($resolver->resolve($fresh, 'PPPAYUNKNOWN')['origin'] === 'unknown', 'Unassociated payment was accepted.');

    $confirmed = array_replace($linked, [
        'state' => 'confirmed', 'source_status' => 'processed', 'source_status_detail' => 'accredited',
        'operations' => [[
            'operation_id' => 'refund-a', 'amount' => '5.00', 'currency' => 'BRL', 'state' => 'confirmed',
            'references' => ['refund_payment_id' => 'REFPAYHARNESSA'],
        ]],
    ]);
    $repository->save($fresh, $confirmed);
    $assertMirror($fresh);
    $delayed = array_replace($confirmed, ['state' => 'processing', 'source_status' => 'processing', 'source_status_detail' => 'pending']);
    $delayed['operations'][0]['state'] = 'processing';
    $delayed['operations'][0]['references'] = ['refund_order_id' => 'REFORDHARNESSA'];
    $preserved = $repository->save($fresh, $delayed);
    $assertMirror($fresh);
    $assert($preserved['state'] === 'confirmed' && $preserved['source_status'] === 'processed' && $preserved['source_status_detail'] === 'accredited', 'Delayed snapshot regressed the transaction observation.');
    $assert($preserved['operations'][0]['state'] === 'confirmed', 'Delayed snapshot regressed the refund observation.');
    $assert($preserved['operations'][0]['references'] === ['refund_order_id' => 'REFORDHARNESSA', 'refund_payment_id' => 'REFPAYHARNESSA'], 'Delayed snapshot lost refund aliases.');
    $assert($repository->all($fresh)['attempt-a'] === $preserved, 'Consolidated observation did not persist.');
    $refunded = array_replace($preserved, ['state' => 'refunded', 'source_status' => 'refunded', 'source_status_detail' => 'refunded']);
    $assert($repository->save($fresh, $refunded)['state'] === 'refunded', 'Valid refund progression was blocked.');
    $assertMirror($fresh);
    $assert($repository->save($fresh, $confirmed)['state'] === 'refunded', 'Delayed confirmation undid the refund.');
    $assertMirror($fresh);

    // Actual shared legacy writer must retain the new payment reference.
    $metadata->replacePaymentIds($fresh, ['456']);
    $assertMirror($fresh);
    $fresh = wc_get_order($order->get_id());
    $fresh->read_meta_data(true);
    $assert($metadata->getTransactionPaymentIds($fresh) === ['456', 'PPPAYHARNESSA', '123'], 'Legacy write erased Orders or history.');
    try {
        $repository->save($fresh, array_replace($linked, ['seller_reference' => '5678']));
        throw new RuntimeException('Conflicting seller was accepted.');
    } catch (InvalidArgumentException $expected) {
        $assert($repository->all($fresh)['attempt-a']['seller_reference'] === '1234', 'Conflict changed stored context.');
    }

    // Verify actual physical metadata rows, not only the WooCommerce object cache.
    global $wpdb;
    $table = $mode === 'hpos' ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
    $ownerColumn = $mode === 'hpos' ? 'order_id' : 'post_id';
    $count = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$table} WHERE {$ownerColumn} = %d AND meta_key = %s",
        $order->get_id(), TransactionAttemptRepository::META_KEY
    ));
    $assert($count === 2, 'Physical attempt rows do not match the history.');
    $assert($httpCalls === 0, 'Transaction persistence or resolution attempted an HTTP request.');
    $assert($financialEffects === 0, 'Metadata persistence changed native financial state.');
    echo json_encode(['datastore' => $mode, 'sync' => $sync, 'class' => $class, 'attempts' => $count, 'http_attempts' => $httpCalls, 'financial_effects' => $financialEffects, 'result' => 'passed']) . PHP_EOL;
} finally {
    if ($order instanceof WC_Order && $order->get_id() > 0) {
        // Only this process-created, empty disposable order is removed.
        $order->delete(true);
    }
    remove_filter('pre_option_woocommerce_custom_orders_table_enabled', $hpos);
    remove_filter('pre_option_woocommerce_custom_orders_table_data_sync_enabled', $syncOption);
    remove_filter('pre_http_request', $blockHttp, PHP_INT_MAX);
    if ($observeFinancialEffect !== null) {
        remove_action('woocommerce_payment_complete', $observeFinancialEffect);
        remove_action('woocommerce_order_status_changed', $observeFinancialEffect);
    }
}
