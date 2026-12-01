<?php
// Canonical coverage instrumentation only: delegate each snapshot's unchanged guard helper.
require_once __DIR__ . '/php-compilation-context.php';
require_once __DIR__ . '/php-guard-delegation.php';

$contextFile = $argv[1] ?? '';
$nonce = $argv[2] ?? '';
if (!is_file($contextFile) || !preg_match('/\A[0-9a-f]{32}\z/D', $nonce)) {
    throw new RuntimeException('PHP coverage guard child context is missing');
}
$context = json_decode(file_get_contents($contextFile), true, 512, JSON_THROW_ON_ERROR);
coverageGuardIdentity($context);
$directory = coverageGuardDirectory($context);
$expected = coverageGuardRead($directory . '/' . $nonce . '.expected.json');
if (($expected['nonce'] ?? null) !== $nonce || ($expected['runId'] ?? null) !== $context['guardDelegation']['runId'] || ($expected['invocation'] ?? null) !== getenv('COVERAGE_COMPILATION_INVOCATION') || ($argv[3] ?? null) !== $context['guardDelegation']['helper']['path'] || array_slice($argv, 4) !== $expected['arguments']) {
    throw new RuntimeException('PHP coverage guard child delegation is incompatible');
}
$launchFile = $directory . '/' . $nonce . '.launched.json';
while (!is_file($launchFile)) {
    // Reuse the existing collection deadline; do not introduce a separate timeout budget.
    if (microtime(true) * 1000 >= $context['guardDelegation']['deadlineUnixMs']) {
        throw new RuntimeException('PHP coverage guard launch handshake exceeded the collection deadline');
    }
    usleep(1000);
}
$launch = coverageGuardRead($launchFile);
if (($launch['pid'] ?? null) !== getmypid()) {
    throw new RuntimeException('PHP coverage guard launch PID differs from its actual worker');
}
$actual = coverageCompilationAssert(coverageGuardExpectedContext($context));
$initialUsage = coverageCompilationUsage();
$bufferLevel = ob_get_level();
ob_start();
register_shutdown_function(static function () use ($context, $expected, $launch, $actual, $initialUsage, $directory, $nonce, $bufferLevel) {
    // Append the finalizer during shutdown so the original helper first stops its native driver,
    // including the original direct-access exit path, and writes JSON into our outer buffer.
    register_shutdown_function(static function () use ($context, $expected, $launch, $actual, $initialUsage, $directory, $nonce, $bufferLevel) {
        try {
            if (ob_get_level() !== $bufferLevel + 1) {
                throw new RuntimeException('PHP coverage guard output buffers are incomplete');
            }
            $payload = ob_get_clean();
            $native = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($native['lines'] ?? null) || !is_array($native['functions'] ?? null)) {
                throw new RuntimeException('PHP coverage guard native payload is missing');
            }
            coverageCompilationAssert(coverageGuardExpectedContext($context));
            $receipt = $expected + ['pid' => getmypid(), 'context' => $actual, 'initialUsage' => $initialUsage, 'finalUsage' => coverageCompilationUsage(), 'payloadSha256' => hash('sha256', $payload), 'complete' => true];
            $receiptFile = $directory . '/' . $nonce . '.receipt.json';
            coverageGuardWrite($receiptFile, $receipt);
            $retained = coverageGuardRead($receiptFile);
            coverageGuardValidateReceipt($context, $expected, $launch, $retained);
            if ($retained['pid'] !== getmypid() || $retained['payloadSha256'] !== hash('sha256', $payload)) {
                throw new RuntimeException('PHP coverage guard receipt differs from its native contribution');
            }
            coverageGuardWrite($directory . '/' . $nonce . '.delivered.json', $expected + ['pid' => getmypid(), 'payloadSha256' => hash('sha256', $payload), 'receiptSha256' => hash_file('sha256', $receiptFile)]);
            echo $payload; // Preserve the original JSON bytes consumed by the unchanged PHPUnit test.
        } catch (Throwable $failure) {
            while (ob_get_level() > $bufferLevel) ob_end_clean();
            fwrite(STDERR, 'PHP coverage guard attestation failed: ' . $failure->getMessage() . PHP_EOL);
            exit(1);
        }
    });
});
$argv = array_slice($argv, 3);
$argc = count($argv);
$_SERVER['argv'] = $argv;
$_SERVER['argc'] = $argc;
$_SERVER['SCRIPT_FILENAME'] = $argv[0];
require $argv[0];
