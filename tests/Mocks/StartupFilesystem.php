<?php

namespace MercadoPago\Woocommerce;

// Loaded only by process-isolated Startup tests; the real callback and template run.
function is_file(string $file): bool
{
    return $GLOBALS['startupAutoloadIsFile'];
}

function is_readable(string $file): bool
{
    return $GLOBALS['startupAutoloadIsReadable'];
}

function add_action(string $hook, $callback): void
{
    $GLOBALS['startupNoticeCallback'] = $callback;
    \add_action($hook, $callback);
}
