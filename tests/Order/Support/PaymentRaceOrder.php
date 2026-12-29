<?php

namespace MercadoPago\Woocommerce\Tests\Order\Support;

use Mockery;

/** WooCommerce CRUD boundary for cancellation/approval races. Plugin decisions remain real. */
class PaymentRaceOrder extends \WC_Order
{
    public array $metadata = [];
    public string $status = 'pending';
    public string $method = 'woo-mercado-pago-custom';
    public int $completions = 0;
    public int $saves = 0;
    public array $notes = [];
    public array $customerNotes = [];
    public array $statusUpdates = [];

    public function get_id() { return 75; }
    public function get_currency() { return 'BRL'; }
    public function get_total() { return '27.00'; }
    public function get_payment_method() { return $this->method; }
    public function get_status($context = 'view') { return $this->status; }
    public function get_transaction_id($context = 'view') { return '100'; }
    public function is_paid() { return in_array($this->status, ['processing', 'completed'], true); }
    public function get_date_paid($context = 'view') { return $this->is_paid() ? new \stdClass() : null; }
    public function needs_processing() { return true; }
    public function get_customer_order_notes() { return $this->customerNotes; }
    public function get_meta($key = '', $single = true, $context = 'view')
    {
        if ($single) return $this->metadata[$key] ?? '';
        if (!array_key_exists($key, $this->metadata)) return [];
        $meta = Mockery::mock(\WC_Meta_Data::class);
        $meta->id = 1;
        $meta->value = $this->metadata[$key];
        $meta->shouldReceive('get_data')->andReturn(['id' => 1, 'key' => $key, 'value' => $this->metadata[$key]]);
        return [$meta];
    }
    public function update_meta_data($key, $value, $metaId = 0) { $this->metadata[$key] = $value; }
    public function add_meta_data($key, $value, $unique = false) { $this->metadata[$key] = $value; }
    public function delete_meta_data($key) { unset($this->metadata[$key]); }
    public function save() { $this->saves++; return 75; }
    public function save_meta_data() {}
    public function read_meta_data($force = false) {}
    public function apply_changes() {}
    public function set_object_read($read) {}
    public function get_data_store() { return new class () { public function read($order) {} }; }
    public function payment_complete($transactionId = '') { $this->completions++; $this->status = 'processing'; return true; }
    public function update_status($status, $note = '', $manual = false) { $this->statusUpdates[] = $status; $this->status = $status; return true; }
    public function add_order_note($note, $customer = 0) { $this->notes[] = [$note, $customer]; return 1; }
}
