<?php

namespace MercadoPago\Woocommerce\Hooks;

use WC_Meta_Data;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class OrderMeta
{
    /** WooCommerce 8.8+: whether HPOS runs a full order save() after a meta change. */
    private const SAVE_AFTER_META_CHANGE_FILTER = 'woocommerce_orders_table_datastore_should_save_after_meta_change';

    /** First WooCommerce version with SAVE_AFTER_META_CHANGE_FILTER. */
    private const SAVE_AFTER_META_CHANGE_SINCE = '8.8.0';

    /**
     * Get meta
     *
     * @param WC_Order $order
     * @param string $metaKey
     * @param bool $single
     *
     * @return mixed
     */
    public function get(WC_Order $order, string $metaKey, bool $single = true)
    {
        return $order->get_meta($metaKey, $single);
    }

    /**
     * Get the value of the earliest-persisted row for a meta key, resolving
     * ties deterministically when a concurrent writer left more than one row
     * behind. `get($order, $key, true)` cannot do this on its own: which row
     * a data store treats as "the" value depends on the order its own read
     * query returns rows in, and that order is only explicitly sorted by
     * insertion (`ORDER BY meta_id`) for the legacy postmeta store -- HPOS's
     * meta query has no `ORDER BY` and is not guaranteed to match insertion
     * order. Reading every row for the key and sorting locally by
     * `WC_Meta_Data::$id` (the row's real, monotonically increasing primary
     * key) is deterministic regardless of which data store is active.
     *
     * @param WC_Order $order
     * @param string $metaKey
     *
     * @return mixed
     */
    public function getEarliest(WC_Order $order, string $metaKey)
    {
        $entries = $order->get_meta($metaKey, false);

        if (empty($entries)) {
            return '';
        }

        usort($entries, static function (WC_Meta_Data $first, WC_Meta_Data $second): int {
            return ($first->id ?? PHP_INT_MAX) <=> ($second->id ?? PHP_INT_MAX);
        });

        return reset($entries)->value;
    }

    /**
     * Add metadata
     *
     * @param WC_Order $order
     * @param string $metaKey
     * @param mixed $value
     * @param bool $unique
     *
     * @return void
     */
    public function add(WC_Order $order, string $metaKey, $value, bool $unique = false): void
    {
        $order->add_meta_data($metaKey, $value, $unique);
    }

    /**
     * Set metadata
     *
     * @param WC_Order $order
     * @param string $metaKey
     * @param mixed $value
     *
     * @return void
     */
    public function update(WC_Order $order, string $metaKey, $value): void
    {
        $order->update_meta_data($metaKey, $value);
        $order->save();
    }

    /**
     * Every value of a key that allows several rows, in insertion order
     *
     * Sorted by the row's real primary key, as getEarliest() does, because HPOS does not guarantee insertion
     * order. Values without an id (not saved yet) come last.
     *
     * @param WC_Order $order
     * @param string $metaKey
     *
     * @return array<int, mixed>
     */
    public function getAllByInsertion(WC_Order $order, string $metaKey): array
    {
        $entries = $order->get_meta($metaKey, false);
        if (!is_array($entries) || $entries === []) {
            return [];
        }

        usort($entries, static function (WC_Meta_Data $first, WC_Meta_Data $second): int {
            return ($first->id ?? PHP_INT_MAX) <=> ($second->id ?? PHP_INT_MAX);
        });

        return array_map(static function (WC_Meta_Data $entry) {
            // Magic property of WC_Meta_Data, read the same null-safe way as `id` above.
            return $entry->value ?? null;
        }, $entries);
    }

    /**
     * Add one metadata row without the full order save that update() runs
     *
     * Only inserts a new row: rows already stored are never rewritten, so concurrent writers cannot replace
     * each other's row. WC_Order::save() fires woocommerce_update_order, which feeds the order.updated webhook.
     * save_meta_data() writes only the meta rows, but on HPOS each meta write still runs a full save unless the
     * documented WooCommerce filter below says otherwise, so it is turned off only around this write. For
     * internal bookkeeping meta that must not look like an order change to the store.
     *
     * HPOS before WooCommerce 8.8 has no such filter: there the meta cannot be written without a full save, so
     * nothing is written and the caller gets false. The legacy (posts) storage never runs that full save.
     *
     * @param WC_Order $order
     * @param string $metaKey
     * @param mixed $value
     *
     * @return bool false when nothing was written because this store cannot write the meta alone
     */
    public function addWithoutOrderSave(WC_Order $order, string $metaKey, $value): bool
    {
        if (!$this->canWriteWithoutOrderSave()) {
            return false;
        }

        $skipFullSave = static function (): bool {
            return false;
        };

        // Global WordPress functions on purpose: this namespace has test stubs named add_filter.
        \add_filter(self::SAVE_AFTER_META_CHANGE_FILTER, $skipFullSave, PHP_INT_MAX);
        try {
            $order->add_meta_data($metaKey, $value, false);
            $order->save_meta_data();
        } finally {
            \remove_filter(self::SAVE_AFTER_META_CHANGE_FILTER, $skipFullSave, PHP_INT_MAX);
        }

        return true;
    }

    /**
     * Whether a meta row can be written without WC_Order::save(): always on the legacy storage, and on
     * HPOS only from the WooCommerce version that added the filter.
     */
    protected function canWriteWithoutOrderSave(): bool
    {
        if (!$this->usesOrdersTable()) {
            return true;
        }

        return $this->wooCommerceVersion() !== ''
            && version_compare($this->wooCommerceVersion(), self::SAVE_AFTER_META_CHANGE_SINCE, '>=');
    }

    protected function usesOrdersTable(): bool
    {
        $orderUtil = 'Automattic\\WooCommerce\\Utilities\\OrderUtil';

        return class_exists($orderUtil) && $orderUtil::custom_orders_table_usage_is_enabled();
    }

    protected function wooCommerceVersion(): string
    {
        return defined('WC_VERSION') ? (string) WC_VERSION : '';
    }

    /**
     * @param array<string, string> $metadata
     *
     * This boundary uses one WooCommerce CRUD save and does not claim a
     * database transaction spanning multiple metadata rows.
     */
    public function updateMany(WC_Order $order, array $metadata): void
    {
        foreach ($metadata as $metaKey => $value) {
            $order->update_meta_data($metaKey, $value);
        }

        $order->save();
    }

    /**
     * @param array<string> $metaKeys
     */
    public function deleteMany(WC_Order $order, array $metaKeys): void
    {
        foreach ($metaKeys as $metaKey) {
            $order->delete_meta_data($metaKey);
        }

        $order->save();
    }
}
