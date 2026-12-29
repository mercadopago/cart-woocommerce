<?php

declare(strict_types=1);

// Run without the WordPress/PHPUnit bootstrap: the source must terminate this process.
$allowedSources = [
    'src/SuperToken/SuperTokenPaymentProcessor.php',
    'src/Notification/CoreNotification.php',
    'src/Order/TransactionEffectOwnership.php',
    'src/SuperToken/TransactionAmount.php',
    'src/SmartPix/Adapters/Persistence/SmartPixEffectOwnership.php',
    'src/SuperToken/OrdersPostPaymentProcessor.php',
    'src/SuperToken/OrdersRefundProcessor.php',
    'src/SuperToken/OrdersTransactionReader.php',
    'src/SuperToken/RefundResult.php',
    'src/SuperToken/TransactionPostPaymentContext.php',
    'src/SuperToken/TransactionRefundContext.php',
    'src/SuperToken/TransactionStateApplicator.php',
    'src/SuperToken/TransactionUpdate.php',
    'src/SuperToken/Adapters/OrdersTransactionUpdateAdapter.php',
    'src/SuperToken/Adapters/OrdersRefundResultAdapter.php',
    'src/SmartPix/Adapters/Http/RealSmartPixOrderClient.php',
];
$relative = $argv[1] ?? '';
$mode = $argv[2] ?? 'none';
if (PHP_SAPI !== 'cli' || !in_array($relative, $allowedSources, true) || !in_array($mode, ['none', 'lines', 'paths'], true)) {
    exit(64);
}

$source = realpath(dirname(__DIR__, 2) . '/' . $relative);
$continued = false;
if ($mode !== 'none') {
    if (!function_exists('xdebug_start_code_coverage')) {
        throw new RuntimeException('Xdebug is required for isolated direct-access coverage.');
    }
    xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [$source]);
    $flags = XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE;
    if ($mode === 'paths') {
        $flags |= XDEBUG_CC_BRANCH_CHECK;
    }
    xdebug_start_code_coverage($flags);
}

register_shutdown_function(static function () use ($source, $mode, &$continued): void {
    echo json_encode([
        'source' => $source,
        'wordpress_initialized' => defined('ABSPATH'),
        'continued_after_require' => $continued,
        'coverage' => $mode === 'none' ? [] : xdebug_get_code_coverage(),
    ], JSON_THROW_ON_ERROR);
});

require $source;
$continued = true;
