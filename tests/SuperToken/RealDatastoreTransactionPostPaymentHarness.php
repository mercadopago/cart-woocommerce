<?php

use Automattic\WooCommerce\Utilities\OrderUtil;
use MercadoPago\Woocommerce\Api\Core\CoreRequestContext;
use MercadoPago\Woocommerce\Api\Http\HttpClientInterface;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\SuperToken\OrdersPostPaymentProcessor;
use MercadoPago\Woocommerce\Tests\SuperToken\TransactionFixtures;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH')) throw new RuntimeException('Local WordPress CLI only.');
require_once __DIR__ . '/TransactionFixtures.php';
$mode = getenv('MP_TRANSACTION_DATASTORE');
$sync = getenv('MP_TRANSACTION_SYNC') ?: 'no';
$rounding = getenv('MP_TRANSACTION_ROUNDING') ?: 'none';
$flow = getenv('MP_TRANSACTION_REFUND_FLOW') ?: 'external';
if (!in_array($mode, ['posts', 'hpos'], true) || !in_array($sync, ['no', 'yes'], true) || ($sync === 'yes' && $mode !== 'hpos')) {
    throw new RuntimeException('Choose posts/no, hpos/no or hpos/yes.');
}
if (!in_array($rounding, ['none', 'down', 'up', 'under'], true)) throw new RuntimeException('Choose rounding none, down, up or under.');
if (!in_array($flow, ['external', 'panel', 'delayed'], true)) throw new RuntimeException('Choose refund flow external, panel or delayed.');
// This underpayment case also has an exact native float sum; CPT WooCommerce can
// create its own zero refund for 90.02 = 5.01 + 85.01, independently of a gateway.
$nativeTotal = ['none' => '27.00', 'down' => '54.00', 'up' => '67.50', 'under' => '50.05'][$rounding];
$providerTotal = $rounding === 'under' ? '15.02' : '27.00';
$ratio = ['none' => '1', 'down' => '0.5', 'up' => '0.4', 'under' => '0.3'][$rounding];
$panelNative = $rounding === 'none' ? 5.0 : 5.01;
$panelProvider = ['none' => 5, 'down' => 2.51, 'up' => 2, 'under' => 1.50][$rounding];
$panelCount = $rounding === 'none' ? 2 : 1;
$remainingProvider = ['none' => '17.00', 'down' => '24.49', 'up' => '25.00', 'under' => '13.52'][$rounding];
$remainingNative = ['none' => '17.00', 'down' => '48.99', 'up' => '62.49', 'under' => '45.04'][$rounding];
add_filter('pre_option_woocommerce_custom_orders_table_enabled', static function () use ($mode) { return $mode === 'hpos' ? 'yes' : 'no'; });
add_filter('pre_option_woocommerce_custom_orders_table_data_sync_enabled', static function () use ($sync) { return $sync; });
$assert = static function (bool $value, string $message): void { if (!$value) throw new RuntimeException($message); };
$databaseErrors = $GLOBALS['wpdb']->suppress_errors(true);
$networkCalls = 0;
$monitorCalls = 0;
add_filter('pre_http_request', static function ($response, $args, $url) use (&$networkCalls, &$monitorCalls) {
    if (strpos($url, 'https://api.mercadopago.com/ppcore/prod/monitor/v1/event/datadog/') === 0) $monitorCalls++;
    else $networkCalls++;
    return new WP_Error('synthetic_network_blocked');
}, PHP_INT_MAX, 3);
$plugin = clone $GLOBALS['mercadopago'];
$plugin->sellerConfig = new class extends \MercadoPago\Woocommerce\Configs\Seller {
    public function __construct() {}
    public function getSiteId(): string { return 'MLB'; }
    public function getCustIdFromAT(): ?string { return '1234'; }
    public function getCredentialsAccessToken(): string { return 'synthetic-credential-1234'; }
    public function getCredentialsAccessTokenProd(): string { return 'synthetic-credential-1234'; }
    public function getCredentialsAccessTokenTest(): string { return 'synthetic-credential-1234'; }
};
$plugin->storeConfig = new class extends \MercadoPago\Woocommerce\Configs\Store {
    public function __construct() {}
    public function getStoreId(string $default = 'WC-'): string { return 'STORE'; }
    public function getIntegratorId(): string { return 'synthetic-integrator'; }
    public function isTestMode(): bool { return false; }
};
$plugin->orderStatus = new OrderStatus($plugin->storeTranslations, $plugin->orderMetadata, $plugin->sellerConfig,
    $plugin->helpers->requester, $plugin->logs);
$metrics = new class extends \MercadoPago\Woocommerce\Libraries\Metrics\Datadog {
    public array $events = [];
    public function __construct() {}
    public function sendEvent(string $event_type, $value, $message = null, $paymentMethod = null, $details = [], ?string $platformUrl = null, ?string $platformUri = null): void {
        $this->events[] = [$event_type, $value, $details];
    }
};
$http = new class implements HttpClientInterface {
    public array $body = [];
    public array $notification = [];
    public array $posts = [];
    public array $expectedAmounts = [];
    public array $pending = [];
    public bool $delayed = false;
    public bool $finalPanel = false;
    public function request(string $method, string $path, array $headers = [], ?string $body = null): HttpResponse {
        if ($method === 'GET') {
            return new HttpResponse(200, [], '', strpos($path, '/notification/') !== false ? $this->notification : $this->body);
        }
        if ($method !== 'POST' || $path !== '/plugins-platforms/v1/orders/PPORDTESTA/refund') throw new RuntimeException('Unexpected HTTP route.');
        $payload = json_decode($body, true);
        $expected = $this->expectedAmounts[count($this->posts)] ?? null;
        if ($expected === null || ($payload['payments'][0]['id'] ?? null) !== 'PPPAYTESTA'
            || (!is_int($payload['payments'][0]['amount'] ?? null) && !is_float($payload['payments'][0]['amount'] ?? null))
            || (float) $payload['payments'][0]['amount'] !== (float) $expected) throw new RuntimeException('Unexpected refund payload.');
        $this->posts[] = $headers['x-idempotency-key'];
        $reference = 'REF' . count($this->posts);
        $amount = number_format($expected, 2, '.', '');
        $entry = ['amount' => $amount, 'status' => 'processed', 'transaction_id' => 'PPPAYTESTA',
            'references' => ['refund_order_id' => $reference, 'refund_payment_id' => (string) (100 + count($this->posts))]];
        if ($this->delayed) $this->pending[] = $entry;
        else {
            $this->body['payments'][0]['refunds'][] = $entry;
            $this->remoteState($this->finalPanel && count($this->posts) === count($this->expectedAmounts));
        }
        return new HttpResponse(200, [], '', ['pp_order_id' => 'PPORDTESTA', 'total_amount' => $amount,
            'payments' => [['pp_payment_id' => 'PPPAYTESTA', 'amount' => $amount, 'status' => $this->delayed ? 'processing' : 'processed', 'reference' => ['refund_order_id' => $reference]]]]);
    }
    public function confirmPending(bool $full): void {
        foreach ($this->pending as $entry) $this->body['payments'][0]['refunds'][] = $entry;
        $this->pending = [];
        $this->remoteState($full);
    }
    public function remoteState(bool $full): void {
        $this->body['status'] = $this->body['payments'][0]['status'] = $full ? 'refunded' : 'processed';
        $this->body['status_detail'] = $this->body['payments'][0]['status_detail'] = $full ? 'refunded' : 'partially_refunded';
    }
};
$http->expectedAmounts = array_fill(0, $panelCount, $panelProvider);
if ($flow !== 'external') $http->expectedAmounts[] = (float) $remainingProvider;
$http->finalPanel = $flow !== 'external';
$http->delayed = $flow === 'delayed';
$processor = new OrdersPostPaymentProcessor($plugin, $http, null, null, null, $metrics);
$plugin->fastPaymentsPostPayment = $processor;
$gateway = new class extends CustomGateway {
    public function __construct() { $this->id = self::ID; $this->supports = ['refunds']; }
};
$gateway->mercadopago = $plugin;
$gateways = WC()->payment_gateways();
$previousGateway = $gateways->payment_gateways[CustomGateway::ID] ?? null;
$gateways->payment_gateways[CustomGateway::ID] = $gateway;
add_action('woocommerce_create_refund', [$processor->refundContext(), 'capture'], 10, 2);
add_filter('user_has_cap', static function ($caps) { $caps['manage_woocommerce'] = true; return $caps; });
$completions = 0;
$reductions = 0;
$emails = 0;
$nestedResponse = null;
add_action('woocommerce_payment_complete', static function () use (&$completions, &$nestedResponse, $processor): void {
    $completions++;
    $nestedResponse = $processor->notification('PPORDTESTA', new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID));
});
$paidStatus = static function (): string { return 'completed'; };
add_filter('woocommerce_payment_complete_order_status', $paidStatus);
add_action('woocommerce_reduce_order_stock', static function () use (&$reductions): void { $reductions++; });
$email = static function () use (&$emails): bool { $emails++; return false; };
foreach (['customer_processing_order', 'customer_completed_order', 'customer_refunded_order', 'new_order'] as $name) {
    add_filter('woocommerce_email_enabled_' . $name, $email);
}
$product = null;
$order = null;
try {
    $assert(OrderUtil::custom_orders_table_usage_is_enabled() === ($mode === 'hpos'), 'Wrong datastore.');
    $product = new WC_Product_Simple();
    $product->set_name('Disposable postpayment harness');
    $product->set_status('private');
    $product->set_regular_price($nativeTotal);
    $product->set_manage_stock(true);
    $product->set_stock_quantity(3);
    $product->save();
    $order = wc_create_order(['status' => 'pending']);
    $order->set_payment_method(CustomGateway::ID);
    $order->set_currency($rounding === 'none' ? 'BRL' : 'USD');
    if ($rounding !== 'none') $order->update_meta_data('_currency_ratio', $ratio);
    $order->set_billing_email('buyer@example.test');
    $order->add_product($product, 1);
    $order->calculate_totals(false);
    $order->save();
    $firstLock = new \MercadoPago\Woocommerce\Order\RefundReconciliationLock();
    $otherConnection = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $otherConnection->set_prefix($GLOBALS['wpdb']->prefix);
    $otherConnection->suppress_errors(true);
    $assert($otherConnection->options === $GLOBALS['wpdb']->options, 'Independent lock has no options table.');
    $secondLock = new \MercadoPago\Woocommerce\Order\RefundReconciliationLock($otherConnection);
    $lease = $firstLock->acquire($order->get_id(), OrderStatus::TRANSACTION_LOCK_CONTEXT);
    $assert($lease !== null && $secondLock->acquire($order->get_id(), OrderStatus::TRANSACTION_LOCK_CONTEXT) === null, 'Independent database connection bypassed lock.');
    $assert($firstLock->release($lease), 'Lock release failed.');
    $otherConnection->close();
    $external = 'STORE' . $order->get_id();
    if ($rounding !== 'none') {
        // A currency-converted purchase already has its authenticated create association.
        (new TransactionAttemptRepository())->save($order, [
            'schema_version' => 1, 'attempt_id' => 'PPORDTESTA', 'order_id' => $order->get_id(), 'gateway_id' => CustomGateway::ID,
            'seller_reference' => '1234', 'environment' => 'production', 'external_reference' => $external, 'amount' => $providerTotal,
            'currency' => 'BRL', 'fingerprint' => str_repeat('a', 64), 'idempotency_key' => null, 'dispatch_state' => 'resolved',
            'order_reference' => 'PPORDTESTA', 'payments' => [['reference' => 'PPPAYTESTA', 'amount' => $providerTotal, 'currency' => 'BRL']],
            'state' => 'processing', 'operations' => [],
        ]);
    }
    $http->body = TransactionFixtures::response() + ['currency' => 'BRL', 'product_id' => MP_PRODUCT_ID_DESKTOP,
        'metadata' => ['checkout_type' => 'super_token'], 'store' => ['id' => 'STORE', 'url' => home_url('/')]];
    $http->body['external_reference'] = $external;
    $http->body['total_amount'] = $http->body['payments'][0]['amount'] = $providerTotal;
    $http->notification = ['notification_id' => 'PPORDTESTA', 'transaction_type' => 'pp_order', 'platform_id' => MP_PLATFORM_ID,
        'external_reference' => $external, 'payments_details' => [['id' => 'PPPAYTESTA', 'refunds' => []]], 'refunds_notifying' => null];
    $request = new CoreRequestContext('synthetic-credential-1234', MP_PLATFORM_ID);
    $result = $processor->notification('PPORDTESTA', $request);
    $assert($result['status'] === 200, 'Recovery/approval failed: ' . json_encode($metrics->events));
    $assert(wc_get_order($order->get_id())->get_status() === 'completed', 'Approval did not honor native status filter.');
    $assert($nestedResponse['status'] === 500, 'Overlapping callback bypassed effect ownership.');
    $assert($completions === 1 && $reductions === 1, 'Approval did not apply effects once.');
    $assert(wc_get_product($product->get_id())->get_stock_quantity() === 2, 'Stock not reduced.');
    $approvalEmails = $emails;
    $assert($processor->notification('PPORDTESTA', $request)['status'] === 200, 'Approval replay failed.');
    $assert($completions === 1 && $reductions === 1 && $emails === $approvalEmails, 'Approval replay repeated effects.');
    for ($attempt = 1; $attempt <= 10; $attempt++) wp_clear_scheduled_hook(OrdersPostPaymentProcessor::RECONCILIATION_HOOK, [$order->get_id(), 'PPORDTESTA', $attempt]);
    $performPanelRefund = static function (float $amount, bool $full) use ($assert, $order, $http, $processor, $request, $metrics, &$emails): void {
        $beforeIds = array_map(static function ($refund) { return $refund->get_id(); }, wc_get_order($order->get_id())->get_refunds());
        $postCount = count($http->posts);
        $refund = wc_create_refund(['order_id' => $order->get_id(), 'amount' => $amount, 'refund_payment' => true]);
        if ($http->delayed) {
            $assert(is_wp_error($refund), 'An unconfirmed refund was reported as successful.');
            $assert(count(wc_get_order($order->get_id())->get_refunds()) === count($beforeIds), 'WooCommerce did not remove the failed provisional refund.');
            $records = (new TransactionAttemptRepository())->all(wc_get_order($order->get_id()));
            $pending = array_values(array_filter($records['PPORDTESTA']['operations'], static function ($operation) { return $operation['state'] === 'unknown'; }));
            $assert(count($pending) === 1 && $pending[0]['native_amount'] === number_format($amount, 2, '.', ''), 'Original money was not persisted for the pending refund.');
            $deletedId = (int) substr($pending[0]['operation_id'], strlen('wc_refund_'));
            $assert(wc_get_order($deletedId) === false, 'Provisional refund still exists in native storage.');
            $args = [$order->get_id(), 'PPORDTESTA', 1];
            $assert(wp_next_scheduled(OrdersPostPaymentProcessor::RECONCILIATION_HOOK, $args) !== false, 'Initial refund reconciliation was not scheduled.');
            wp_clear_scheduled_hook(OrdersPostPaymentProcessor::RECONCILIATION_HOOK, $args);
            $processor->reconcile(...$args);
            $next = [$order->get_id(), 'PPORDTESTA', 2];
            $assert(wp_next_scheduled(OrdersPostPaymentProcessor::RECONCILIATION_HOOK, $next) !== false, 'A pending refund stopped after the first cron read.');
            $assert(count($http->posts) === $postCount + 1, 'Pending cron repeated the POST.');
            wp_clear_scheduled_hook(OrdersPostPaymentProcessor::RECONCILIATION_HOOK, $next);
            $http->confirmPending($full);
            $processor->reconcile(...$next);
            $assert(wp_next_scheduled(OrdersPostPaymentProcessor::RECONCILIATION_HOOK, [$order->get_id(), 'PPORDTESTA', 3]) === false, 'Confirmed refund kept scheduling reads.');
            $added = array_values(array_filter(wc_get_order($order->get_id())->get_refunds(), static function ($native) use ($beforeIds) { return !in_array($native->get_id(), $beforeIds, true); }));
            $assert(count($added) === 1, 'Delayed confirmation did not create exactly one native refund: ' . json_encode($metrics->events));
            $refund = $added[0];
            $assert(!$refund->get_refunded_payment('edit'), 'An imported refund was incorrectly sent through the native gateway again.');
        } else {
            $assert($refund instanceof WC_Order_Refund, 'Administrative refund failed: ' . (is_wp_error($refund) ? $refund->get_error_message() : 'unknown'));
            $assert($refund->get_refunded_payment('edit'), 'Native refund not confirmed.');
            if ($full) {
                $processor->refundContext()->capture($refund, ['refund_payment' => true]);
                $replay = $processor->refund(wc_get_order($order->get_id()), $amount,
                    ['order_reference' => 'PPORDTESTA', 'payment_reference' => 'PPPAYTESTA']);
                $assert($replay['status'] === 'approved', 'Panel replay rejected the stored final amount.');
            }
        }
        $assert((float) $refund->get_amount() === $amount, 'Panel native amount was changed.');
        $before = count(wc_get_order($order->get_id())->get_refunds());
        $refundEmails = $emails;
        $assert($processor->notification('PPORDTESTA', $request)['status'] === 200, 'Panel refund notification failed: ' . json_encode($metrics->events));
        $assert(count(wc_get_order($order->get_id())->get_refunds()) === $before && $emails === $refundEmails, 'Panel notification duplicated refund/email.');
        $assert(count($http->posts) === $postCount + 1, 'Panel replay/notification repeated the POST.');
    };
    foreach (range(1, $panelCount) as $index) $performPanelRefund($panelNative, false);
    if ($flow === 'external') {
        $http->body['payments'][0]['refunds'][] = ['amount' => $remainingProvider, 'status' => 'processed', 'references' => ['refund_order_id' => 'REFEXTERNAL']];
        $http->remoteState(true);
        $assert($processor->notification('PPORDTESTA', $request)['status'] === 200, 'External remaining-balance refund failed: ' . json_encode($metrics->events));
    } else {
        $performPanelRefund((float) $remainingNative, true);
    }
    $expectedPosts = $panelCount + ($flow === 'external' ? 0 : 1);
    $assert(count(array_unique($http->posts)) === $expectedPosts, 'Refunds reused keys.');
    $fresh = wc_get_order($order->get_id());
    $assert(count($fresh->get_refunds()) === $panelCount + 1 && $fresh->get_status() === 'refunded', 'Full refund not applied once: ' . json_encode([
        'status' => $fresh->get_status(), 'total' => $fresh->get_total(), 'refunded' => $fresh->get_total_refunded(), 'remaining' => $fresh->get_remaining_refund_amount(),
        'refunds' => array_map(static function ($refund) { return [$refund->get_id(), $refund->get_amount()]; }, $fresh->get_refunds()),
    ]));
    $assert(number_format($fresh->get_total_refunded(), 2, '.', '') === $nativeTotal && (float) $fresh->get_remaining_refund_amount() === 0.0, 'Native full refund left a balance.');
    $nativeAmounts = array_map(static function ($refund) { return number_format($refund->get_amount(), 2, '.', ''); }, $fresh->get_refunds());
    $assert(in_array($remainingNative, $nativeAmounts, true), 'Final native refund did not reconcile the original balance.');
    // Reproduce the persisted result of two native refunds that both calculated a partial status.
    $fresh->update_status('processing');
    $assert(wc_get_order($order->get_id())->has_status('processing'), 'Could not establish a stale refund status.');
    $http->body['payments'][0]['refunds'] = array_reverse($http->body['payments'][0]['refunds']);
    $refundEmails = $emails;
    $refundStockReductions = $reductions;
    $assert($processor->notification('PPORDTESTA', $request)['status'] === 200, 'External refund replay failed.');
    $assert($processor->notification('PPORDTESTA', $request)['status'] === 200, 'Repeated full-refund reconciliation failed.');
    $fresh = wc_get_order($order->get_id());
    $assert($fresh->has_status('refunded'), 'Authenticated full refund did not repair the stale status.');
    $assert(count($fresh->get_refunds()) === $panelCount + 1 && $emails === $refundEmails
        && $reductions === $refundStockReductions && count($http->posts) === $expectedPosts, 'Replay repeated financial effects.');
    if ($mode === 'hpos' && $sync === 'yes') {
        global $wpdb;
        foreach ([TransactionAttemptRepository::META_KEY, '_Mercado_Pago_Order_IDs', '_Mercado_Pago_Payment_IDs', '_mp_fast_payments_paid_reference'] as $key) {
            $primary = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->prefix}wc_orders_meta WHERE order_id = %d AND meta_key = %s", $order->get_id(), $key));
            $backup = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $order->get_id(), $key));
            sort($primary); sort($backup);
            $assert($primary === $backup, 'HPOS compatibility mirror differs: ' . $key);
        }
    }
    $assert($networkCalls === 0, 'Harness attempted an external request.');
    echo json_encode(['result' => 'passed', 'datastore' => $mode, 'sync' => $sync, 'rounding' => $rounding, 'refund_flow' => $flow, 'completions' => $completions,
        'stock_reductions' => $reductions, 'refund_posts' => count($http->posts), 'native_refunds' => $panelCount + 1,
        'native_refunded' => $fresh->get_total_refunded(), 'provider_network_attempts' => $networkCalls, 'blocked_monitor_events' => $monitorCalls]) . PHP_EOL;
} finally {
    $gateways->payment_gateways[CustomGateway::ID] = $previousGateway;
    if ($order instanceof WC_Order) {
        foreach (wc_get_order($order->get_id())->get_refunds() as $refund) $refund->delete(true);
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            wp_clear_scheduled_hook(OrdersPostPaymentProcessor::RECONCILIATION_HOOK, [$order->get_id(), 'PPORDTESTA', $attempt]);
        }
        $order->delete(true);
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('_mp_fast_payments_effect_') . '%' . $wpdb->esc_like('_' . $order->get_id())));
    }
    if ($product instanceof WC_Product) $product->delete(true);
    $GLOBALS['wpdb']->suppress_errors($databaseErrors);
}
