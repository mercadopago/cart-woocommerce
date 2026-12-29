<?php

use Automattic\WooCommerce\Utilities\OrderUtil;
use MercadoPago\Woocommerce\Helpers\PaymentMetadata;
use MercadoPago\Woocommerce\Hooks\OrderMeta;
use MercadoPago\Woocommerce\Order\OrderMetadata;
use MercadoPago\Woocommerce\Order\OrderStatus;
use MercadoPago\Woocommerce\Order\TransactionAttemptRepository;
use MercadoPago\Woocommerce\Order\TransactionReferences;
use MercadoPago\Woocommerce\SuperToken\Adapters\OrdersTransactionResultAdapter;
use MercadoPago\Woocommerce\Api\Http\HttpResponse;
use MercadoPago\Woocommerce\Tests\SuperToken\TransactionFixtures;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH')) {
    throw new RuntimeException('Run this opt-in harness in a local WordPress CLI process.');
}
require_once __DIR__ . '/TransactionFixtures.php';
$mode = getenv('MP_TRANSACTION_DATASTORE');
$sync = getenv('MP_TRANSACTION_SYNC') ?: 'no';
if (!in_array($mode, ['posts', 'hpos'], true) || !in_array($sync, ['no', 'yes'], true) || ($sync === 'yes' && $mode !== 'hpos')) {
    throw new RuntimeException('Choose posts/no, hpos/no or hpos/yes.');
}
add_filter('pre_option_woocommerce_custom_orders_table_enabled', static function () use ($mode) { return $mode === 'hpos' ? 'yes' : 'no'; });
add_filter('pre_option_woocommerce_custom_orders_table_data_sync_enabled', static function () use ($sync) { return $sync; });
$httpCalls = 0;
add_filter('pre_http_request', static function () use (&$httpCalls) {
    $httpCalls++;
    return new WP_Error('transaction_harness_network_disabled', 'No network access in this harness.');
}, PHP_INT_MAX);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$mirror = static function (int $orderId) use ($mode, $sync, $assert): void {
    if ($mode !== 'hpos' || $sync !== 'yes') return;
    global $wpdb;
    foreach ([TransactionAttemptRepository::META_KEY, TransactionReferences::ORDER_IDS_META_KEY, PaymentMetadata::PAYMENT_IDS_META_KEY, '_transaction_harness_edit'] as $key) {
        $primary = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->prefix}wc_orders_meta WHERE order_id = %d AND meta_key = %s", $orderId, $key));
        $backup = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $orderId, $key));
        sort($primary);
        sort($backup);
        $assert($primary === $backup, 'Compatibility mirror differs for ' . $key);
    }
};
$order = null;
$product = null;
$completions = 0;
$stockReductions = 0;
$emailDecisions = 0;
$complete = static function () use (&$completions): void { $completions++; };
$stock = static function () use (&$stockReductions): void { $stockReductions++; };
$email = static function () use (&$emailDecisions): bool { $emailDecisions++; return false; };
try {
    $assert(OrderUtil::custom_orders_table_usage_is_enabled() === ($mode === 'hpos'), 'Unexpected datastore.');
    $product = new WC_Product_Simple();
    $product->set_name('Disposable transaction harness product');
    $product->set_regular_price('27');
    $product->set_manage_stock(true);
    $product->set_stock_quantity(3);
    $product->set_status('private');
    $product->save();
    $order = wc_create_order(['status' => 'pending']);
    $order->set_currency('BRL');
    $order->set_billing_email('buyer@example.test');
    $order->add_product($product, 1);
    $order->calculate_totals(false);
    $order->update_meta_data(PaymentMetadata::PAYMENT_IDS_META_KEY, '123');
    $order->update_meta_data('_transaction_harness_edit', 'baseline');
    $order->save();
    $caller = wc_get_order($order->get_id());
    $caller->set_customer_note('dirty caller note');
    $caller->set_billing_city('Synthetic City');
    $caller->update_meta_data('_transaction_harness_edit', 'pending edit');
    $caller->update_meta_data(PaymentMetadata::PAYMENT_IDS_META_KEY, '456');
    $plugin = clone $GLOBALS['mercadopago'];
    $plugin->sellerConfig = new class extends \MercadoPago\Woocommerce\Configs\Seller {
        public function __construct() {}
        public function getSiteId(): string { return 'MLB'; }
        public function getCustIdFromAT(): ?string { return '1234'; }
        public function getCredentialsAccessToken(): string { return 'synthetic-credential'; }
    };
    $plugin->storeConfig = new class extends \MercadoPago\Woocommerce\Configs\Store {
        public function __construct() {}
        public function getStoreId(string $default = 'WC-'): string { return 'STORE'; }
        public function getStoreName(string $default = ''): string { return 'Synthetic Store'; }
        public function getStoreCategory(string $default = ''): string { return 'others'; }
        public function getCustomDomain(): string { return 'https://store.example.test/callback'; }
        public function getCustomDomainOptions(): string { return 'no'; }
        public function getIntegratorId(): string { return 'synthetic-integrator'; }
        public function isTestMode(): bool { return false; }
    };
    $plugin->helpers = clone $plugin->helpers;
    $plugin->helpers->currency = new class extends \MercadoPago\Woocommerce\Helpers\Currency {
        public function __construct() {}
        public function getRatio(\MercadoPago\Woocommerce\Gateways\AbstractGateway $gateway): float { return 1.0; }
        public function getCurrencyCode(\MercadoPago\Woocommerce\Gateways\AbstractGateway $gateway): string { return 'BRL'; }
    };
    $plugin->helpers->country = new class extends \MercadoPago\Woocommerce\Helpers\Country {
        public function __construct() {}
        public function getCountryConfigs(): array { return ['sponsor_id' => 12345]; }
    };
    $plugin->helpers->cart = new class extends \MercadoPago\Woocommerce\Helpers\Cart {
        public function __construct() {}
        public function emptyCart(): void {}
    };
    $gateway = new class extends \MercadoPago\Woocommerce\Gateways\CustomGateway {
        public function __construct() { $this->id = self::ID; $this->settings = ['binary_mode' => 'no']; }
    };
    $gateway->mercadopago = $plugin;
    $gateway->datadog = new class extends \MercadoPago\Woocommerce\Libraries\Metrics\Datadog {
        public function __construct() {}
        public function sendEvent(string $event_type, $value, $message = null, $paymentMethod = null, $details = [], ?string $platformUrl = null, ?string $platformUri = null): void {}
    };
    $http = new class implements \MercadoPago\Woocommerce\Api\Http\HttpClientInterface {
        public int $calls = 0;
        public function request(string $method, string $path, array $headers = [], ?string $body = null): HttpResponse
        {
            if ($method !== 'POST' || $path !== '/plugins-platforms/v1/orders') throw new RuntimeException('Unexpected HTTP request.');
            $this->calls++;
            $raw = TransactionFixtures::response();
            $raw['external_reference'] = json_decode($body, true)['external_reference'];
            return new HttpResponse($this->calls === 1 ? 201 : 200, [], '', $raw);
        }
    };
    $repository = new TransactionAttemptRepository();
    $processor = new \MercadoPago\Woocommerce\SuperToken\OrdersTransactionProcessor(
        $repository,
        new \MercadoPago\Woocommerce\SuperToken\TransactionRequestBuilder(), new OrdersTransactionResultAdapter(),
        new \MercadoPago\Woocommerce\SuperToken\TransactionCheckoutResultHandler(), $http
    );
    $otherConnection = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $otherConnection->set_prefix($GLOBALS['wpdb']->prefix);
    $otherConnection->suppress_errors(true);
    $webhookLock = new \MercadoPago\Woocommerce\Order\RefundReconciliationLock($otherConnection);
    $blockedWrites = 0;
    $checkLock = static function ($saving) use ($order, $webhookLock, $assert, &$blockedWrites): void {
        if (!$saving instanceof WC_Order || $saving->get_id() !== $order->get_id()) {
            return;
        }
        $lease = $webhookLock->acquire($order->get_id(), \MercadoPago\Woocommerce\Order\OrderStatus::TRANSACTION_LOCK_CONTEXT);
        if ($lease !== null) {
            $webhookLock->release($lease);
        }
        $assert($lease === null, 'A webhook could write while checkout was saving the order.');
        ++$blockedWrites;
    };
    add_action('woocommerce_payment_complete', $complete);
    add_action('woocommerce_reduce_order_stock', $stock);
    add_filter('woocommerce_email_enabled_customer_completed_order', $email);
    add_filter('woocommerce_email_enabled_customer_processing_order', $email);
    add_filter('woocommerce_email_enabled_new_order', $email);
    add_action('woocommerce_before_order_object_save', $checkLock);
    try {
        $result = $processor->process($gateway, $caller, TransactionFixtures::checkout());
    } finally {
        remove_action('woocommerce_before_order_object_save', $checkLock);
        $otherConnection->close();
    }
    $assert($blockedWrites > 0, 'The independent connection did not check a checkout write.');
    $assert(($result['result'] ?? null) === 'success', 'The real processor did not complete checkout.');
    $mirror($order->get_id());
    $fresh = wc_get_order($order->get_id());
    $fresh->read_meta_data(true);
    $assert($fresh->get_customer_note() === 'dirty caller note' && $fresh->get_billing_city() === 'Synthetic City', 'Native checkout edits were not preserved.');
    $assert($fresh->get_meta('_transaction_harness_edit') === 'pending edit', 'Pending metadata was not preserved.');
    $ids = TransactionReferences::paymentIds($fresh->get_meta(PaymentMetadata::PAYMENT_IDS_META_KEY, false));
    $assert(in_array('PPPAYTESTA', $ids, true) && in_array('456', $ids, true), 'The payment index was overwritten.');
    $assert(count($repository->all($fresh)) === 1, 'The resource association was not persisted.');
    $emailsAfterConfirmation = $emailDecisions;
    $again = $processor->process($gateway, wc_get_order($order->get_id()), TransactionFixtures::checkout());
    $assert(($again['result'] ?? null) === 'success', 'The same API resource could not be observed again.');
    $mirror($order->get_id());
    $final = wc_get_order($order->get_id());
    $final->read_meta_data(true);
    $assert($final->get_status() === 'pending' && !$final->is_paid(), 'Creation changed the current notification-owned financial transition.');
    $assert($completions === 0 && $stockReductions === 0, 'Checkout creation applied notification-owned financial effects.');
    $assert(wc_get_product($product->get_id())->get_stock_quantity() === 3, 'Checkout creation reduced stock before notification.');
    $assert($emailDecisions === $emailsAfterConfirmation, 'Replay attempted another order email.');
    $assert($httpCalls === 0, 'The datastore harness attempted network access.');
    echo json_encode(['datastore' => $mode, 'sync' => $sync, 'associations' => count($repository->all($final)), 'api_calls' => $http->calls, 'completions' => $completions, 'stock_reductions' => $stockReductions, 'network_calls' => $httpCalls, 'result' => 'passed']) . PHP_EOL;
} finally {
    remove_action('woocommerce_payment_complete', $complete);
    remove_action('woocommerce_reduce_order_stock', $stock);
    if ($order instanceof WC_Order) $order->delete(true);
    if ($product instanceof WC_Product) $product->delete(true);
}
