<?php

use MercadoPago\Woocommerce\Api\Core\CoreApiClient;
use MercadoPago\Woocommerce\Api\Core\FunnelClient;
use MercadoPago\Woocommerce\Api\Http\WordPressHttpClient;
use MercadoPago\Woocommerce\Configs\Store;
use MercadoPago\Woocommerce\Funnel\Uninstall;
use MercadoPago\Woocommerce\Hooks\Options;

if (!defined('WP_UNINSTALL_PLUGIN')) {
    die;
}

try {
    $mercadopago_autoload = __DIR__ . '/vendor/autoload.php';
    if (is_file($mercadopago_autoload) && is_readable($mercadopago_autoload)) {
        require_once $mercadopago_autoload;

        $mercadopago_uninstall = new Uninstall(
            new Store(new Options()),
            new FunnelClient(new CoreApiClient(new WordPressHttpClient('https://api.mercadopago.com')))
        );
        $mercadopago_uninstall->send();
    }
} catch (\Throwable $error) {
    try {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error(
                'Unable to report plugin uninstallation to the integration funnel.',
                ['source' => 'woocommerce-mercadopago']
            );
        }
    } catch (\Throwable $loggingError) {
        // Logging must not prevent credential cleanup when WooCommerce is unavailable.
    }
}

delete_option('_mp_access_token_prod');
delete_option('_mp_public_key_prod');
delete_option('_mp_public_key_test');
delete_option('_mp_access_token_test');
