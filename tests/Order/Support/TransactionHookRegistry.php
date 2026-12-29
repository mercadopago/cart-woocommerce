<?php

namespace MercadoPago\Woocommerce\Tests\Order\Support {
    /** WordPress hook boundary for unit tests; native CRUD effects are also checked by the opt-in harness. */
    final class TransactionHookRegistry
    {
        public static array $actions = [];
    }
}

namespace MercadoPago\Woocommerce\SuperToken {
    function add_action(string $name, $callback, int $priority = 10, int $arguments = 1)
    {
        \MercadoPago\Woocommerce\Tests\Order\Support\TransactionHookRegistry::$actions[$name][$priority][] = $callback;
        return \add_action($name, $callback, $priority, $arguments);
    }

    function remove_action(string $name, $callback, int $priority = 10)
    {
        $callbacks = &\MercadoPago\Woocommerce\Tests\Order\Support\TransactionHookRegistry::$actions;
        foreach ($callbacks[$name][$priority] ?? [] as $key => $registered) {
            if ($registered === $callback) unset($callbacks[$name][$priority][$key]);
        }
        return \remove_action($name, $callback, $priority);
    }
}
