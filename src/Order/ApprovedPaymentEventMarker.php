<?php

namespace MercadoPago\Woocommerce\Order;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Database-backed once-only marker for the multiple approved payments event of one order and payment.
 *
 * The options table has a unique option_name on both legacy and HPOS stores, so only one insert can win,
 * whatever happens to the per-order lock or to the order meta list (a reconnection, a stale write, a
 * redelivered notification). A row is written only when an extra approved payment is about to be counted,
 * never for the first payment of an order.
 */
class ApprovedPaymentEventMarker
{
    private const PREFIX = 'mp_approved_evt_';

    /** @var \wpdb */
    private $database;

    public function __construct($database = null)
    {
        if ($database === null) {
            global $wpdb;
            $database = $wpdb;
        }
        $this->database = $database;
    }

    /**
     * True only for the first caller for this order and payment. False when it was already claimed or the
     * database failed: the event is then not sent, so the metric can under-count but never doubles.
     */
    public function claim(int $orderId, string $paymentId): bool
    {
        // INSERT IGNORE: a duplicate is the expected "already counted" answer, not a database error that
        // a store with WP_DEBUG_DISPLAY would print into the notification response.
        $inserted = $this->database->query($this->database->prepare(
            "INSERT IGNORE INTO {$this->database->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
            $this->name($orderId, $paymentId),
            (string) time(),
            'no'
        ));

        return $inserted === 1;
    }

    private function name(int $orderId, string $paymentId): string
    {
        return self::PREFIX . substr(
            hash('sha256', $this->database->prefix . ':' . $orderId . ':' . $paymentId),
            0,
            32
        );
    }
}
