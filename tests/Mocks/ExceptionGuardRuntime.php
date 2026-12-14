<?php

// A real CLI process loads an original exception file without the PHPUnit/WordPress bootstrap.
if (PHP_SAPI !== 'cli') {
    exit;
}

$allowedFiles = [
    'InvalidCheckoutDataException.php',
    'OrderStatusLockException.php',
    'PaymentEvidenceUnavailableException.php',
    'PixCompletionException.php',
    'RefundException.php',
    'RejectedPaymentException.php',
    'ResponseStatusException.php',
];
$file = $argv[1] ?? '';
$authorized = $argv[2] ?? '';
$mode = $argv[3] ?? '';
if (!in_array($file, $allowedFiles, true) || !in_array($authorized, ['0', '1'], true) || !in_array($mode, ['off', 'lines', 'paths'], true)) {
    fwrite(STDERR, "Invalid exception guard scenario\n");
    exit(1);
}

$source = dirname(__DIR__, 2) . '/src/Exceptions/' . $file;
if ($authorized === '1') {
    define('ABSPATH', dirname(__DIR__, 2) . '/');
}

$driver = null;
if ($mode !== 'off') {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';
    $filter = new SebastianBergmann\CodeCoverage\Filter();
    $filter->includeFile($source);
    $selector = new SebastianBergmann\CodeCoverage\Driver\Selector();
    $driver = $mode === 'paths' ? $selector->forLineAndPathCoverage($filter) : $selector->forLineCoverage($filter);
}

$continued = false;
ob_start();
register_shutdown_function(static function () use (&$continued, $driver) {
    $output = ob_get_clean();
    $native = $driver ? $driver->stop() : null;
    echo json_encode([
        'continued' => $continued,
        'wordpress' => defined('ABSPATH'),
        'output' => $output,
        'error' => error_get_last(),
        'lines' => $native ? $native->lineCoverage() : [],
        'functions' => $native ? $native->functionCoverage() : [],
    ], JSON_THROW_ON_ERROR);
});
if ($driver) {
    $driver->start();
}
require $source;
$continued = true;
