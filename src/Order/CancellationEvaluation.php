<?php

namespace MercadoPago\Woocommerce\Order;

use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

/** Context of one cron or notification evaluation in the current request. */
class CancellationEvaluation
{
    public WC_Order $order;
    public int $orderId;
    public string $origin;
    public string $before;
    public ?string $after = null;
    public string $reason = 'status_update_not_applied';
    public bool $notificationAllowed = false;
    public bool $applyingFullApproval = false;
    public bool $paidTransition = false;
    public ?CancellationEvaluation $previous;

    public function __construct(WC_Order $order, string $origin, ?CancellationEvaluation $previous)
    {
        $this->order = $order;
        $this->orderId = $order->get_id();
        $this->origin = $origin;
        $this->before = $order->get_status('edit');
        $this->previous = $previous;
    }
}
