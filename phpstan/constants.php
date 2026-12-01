<?php

// Symbol discovery only: PHPStan parses this file without executing WordPress or the plugin.
use MercadoPago\Woocommerce\WoocommerceMercadoPago;

if (!defined('ABSPATH')) {
    exit;
}

define('MP_PLUGIN_FILE', dirname(__DIR__) . '/woocommerce-mercadopago.php');
define('MP_MIN_PHP', WoocommerceMercadoPago::PLUGIN_MIN_PHP);
define('MP_VERSION', WoocommerceMercadoPago::PLUGIN_VERSION);
define('MP_PLATFORM_ID', WoocommerceMercadoPago::PLATFORM_ID);
define('MP_PLATFORM_NAME', WoocommerceMercadoPago::PLATFORM_NAME);
define('MP_PRODUCT_ID_DESKTOP', WoocommerceMercadoPago::PRODUCT_ID_DESKTOP);
define('MP_PRODUCT_ID_MOBILE', WoocommerceMercadoPago::PRODUCT_ID_MOBILE);
define('MP_SUPER_TOKEN_USE_BUNDLE', WoocommerceMercadoPago::PLUGIN_SUPER_TOKEN_USE_BUNDLE);
define('MP_SDK_ENV', WoocommerceMercadoPago::PLUGIN_SDK_ENV);
define('WP_DEBUG', false);
define('WP_CONTENT_DIR', '/wordpress/wp-content');
define('HOUR_IN_SECONDS', 3600);
