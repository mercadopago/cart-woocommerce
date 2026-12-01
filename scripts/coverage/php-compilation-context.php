<?php
// Development-only compilation contract. Keep changing usage counters outside fingerprints.
function coverageCompilationSources(): array
{
    $root = realpath(getenv('COVERAGE_SOURCE_ROOT') ?: getcwd());
    $source = realpath($root . '/src');
    $cached = [];
    if ($source !== false) {
        foreach (get_included_files() as $file) {
            if (strpos($file, $source . DIRECTORY_SEPARATOR) !== 0) {
                continue;
            }
            $relative = substr($file, strlen($root) + 1);
            if (!opcache_is_script_cached($file)) {
                throw new RuntimeException('PHP coverage measured source bypassed OPcache: ' . $relative);
            }
            $cached[] = $relative;
        }
    }
    sort($cached);
    return $cached;
}

function coverageCompilationUsage(): array
{
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    if (!is_array($status) || empty($status['opcache_enabled']) || !empty($status['cache_full']) || !empty($status['restart_pending']) || !empty($status['restart_in_progress'])) {
        throw new RuntimeException('PHP coverage requires an active OPcache without a full cache or pending restart');
    }
    $statistics = $status['opcache_statistics'];
    if ($statistics['oom_restarts'] || $statistics['hash_restarts']) {
        throw new RuntimeException('PHP coverage OPcache exceeded its memory or file capacity');
    }
    return [
        'cachedSources' => coverageCompilationSources(),
        'cachedScripts' => $statistics['num_cached_scripts'],
        'cachedKeys' => $statistics['num_cached_keys'],
        'maxCachedKeys' => $statistics['max_cached_keys'],
        'memory' => $status['memory_usage'],
        'memoryLimit' => ini_get('memory_limit'),
        'peakMemoryBytes' => memory_get_peak_usage(true),
    ];
}

function coverageCompilationContext(): array
{
    if (strpos(PHP_VERSION, '8.4.') !== 0 || !extension_loaded('xdebug') || phpversion('xdebug') !== '3.5.0' || !function_exists('xdebug_info') || !in_array('coverage', xdebug_info('mode'), true)) {
        throw new RuntimeException('Coverage requires PHP 8.4 with Xdebug 3.5.0 branch/path support');
    }
    $extensions = get_loaded_extensions(true);
    $names = array_map('strtolower', $extensions);
    $opcache = array_search('zend opcache', $names, true);
    $xdebug = array_search('xdebug', $names, true);
    if ($opcache === false || $xdebug === false || $opcache >= $xdebug) {
        throw new RuntimeException('PHP coverage requires OPcache loaded before Xdebug');
    }
    $directives = [];
    foreach (['enable', 'enable_cli', 'optimization_level', 'file_update_protection', 'validate_timestamps', 'revalidate_freq', 'revalidate_path', 'use_cwd', 'memory_consumption', 'interned_strings_buffer', 'max_accelerated_files', 'max_wasted_percentage', 'max_file_size', 'blacklist_filename', 'restrict_api', 'file_cache', 'file_cache_only', 'file_cache_consistency_checks', 'enable_file_override', 'save_comments', 'protect_memory', 'preload', 'preload_user'] as $name) {
        $directives[$name] = ini_get('opcache.' . $name);
    }
    if ($directives['enable'] !== '1' || $directives['enable_cli'] !== '1' || intval($directives['optimization_level'], 0) !== 0 || intval($directives['file_update_protection']) !== 0 || intval($directives['max_file_size']) !== 0 || $directives['blacklist_filename'] !== '' || $directives['restrict_api'] !== '') {
        throw new RuntimeException('PHP coverage requires OPcache CLI enabled, optimization/file protection/file size zero, and no blacklist or API restriction');
    }
    $cache = $directives['file_cache'];
    if (!$cache || !is_dir($cache) || is_link($cache) || realpath($cache) !== $cache || !is_writable($cache) || (fileperms($cache) & 0077) !== 0 || $directives['file_cache_only'] === '1' || $directives['file_cache_consistency_checks'] !== '1') {
        throw new RuntimeException('PHP coverage requires a private writable OPcache file cache with consistency checks');
    }
    coverageCompilationUsage();
    if (!opcache_is_script_cached(__FILE__)) {
        throw new RuntimeException('PHP coverage compilation helper bypassed OPcache; inspect cache capacity, file protection and exclusions');
    }
    $prepend = ini_get('auto_prepend_file');
    return [
        'schemaVersion' => 1,
        'php' => PHP_VERSION,
        'xdebug' => phpversion('xdebug'),
        'mode' => xdebug_info('mode'),
        'preload' => $prepend ? hash_file('sha256', $prepend) : null,
        'opcache' => ['version' => phpversion('Zend OPcache'), 'zendExtensions' => $extensions, 'directives' => $directives],
    ];
}

function coverageCompilationAssert(array $expected): array
{
    $actual = coverageCompilationContext();
    if ($actual !== $expected) {
        throw new RuntimeException('PHP coverage compilation context differs between runtime probe and worker');
    }
    return $actual;
}

function coverageCompilationRegister(array $context, string $phase): void
{
    static $registered = [];
    $directory = $context['directory'] . '/compilation-receipts';
    if (isset($registered[$directory])) {
        return;
    }
    if (!isset($context['compilation'])) {
        throw new RuntimeException('PHP coverage compilation context is required');
    }
    $invocation = getenv('COVERAGE_COMPILATION_INVOCATION');
    if (!$invocation || !isset($context['compilationInvocations']) || !in_array($invocation, $context['compilationInvocations'], true)) {
        throw new RuntimeException('PHP coverage compilation invocation is missing or incompatible');
    }
    $record = [
        'schemaVersion' => 1,
        'pid' => getmypid(),
        'phase' => $phase,
        'invocation' => $invocation,
        'context' => coverageCompilationAssert($context['compilation']),
        'initialUsage' => coverageCompilationUsage(),
        'complete' => false,
    ];
    if (!is_dir($directory)) {
        mkdir($directory, 0777, true);
    }
    $file = $directory . '/' . getmypid() . '.json';
    file_put_contents($file, json_encode($record, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    $registration = ['pid' => getmypid(), 'phase' => $phase, 'invocation' => $invocation];
    file_put_contents($directory . '/registrations.jsonl', json_encode($registration, JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND | LOCK_EX);
    $registered[$directory] = true;
    register_shutdown_function(function () use ($file, $record, $context) {
        try {
            coverageCompilationAssert($context['compilation']);
            $record['finalUsage'] = coverageCompilationUsage();
            $record['complete'] = true;
        } catch (Throwable $failure) {
            $record['failure'] = $failure->getMessage();
        }
        file_put_contents($file, json_encode($record, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    });
}

function coverageCompilationReceipts(array $context): array
{
    coverageCompilationAssert($context['compilation'] ?? []);
    return coverageCompilationRetainedReceipts($context);
}

// Export reads native data only; worker receipts still carry the complete compiler identity.
function coverageCompilationExportReceipts(array $context): array
{
    if (strpos(PHP_VERSION, '8.4.') !== 0 || !extension_loaded('xdebug') || phpversion('xdebug') !== '3.5.0' || !function_exists('xdebug_info') || in_array('coverage', xdebug_info('mode'), true) || ini_get('opcache.enable_cli') !== '0' || ini_get('auto_prepend_file') !== '') {
        throw new RuntimeException('PHP coverage data-only export requires PHP 8.4/Xdebug 3.5.0 with coverage and OPcache CLI disabled and no prepend');
    }
    return coverageCompilationRetainedReceipts($context);
}

function coverageCompilationRetainedReceipts(array $context): array
{
    if (!isset($context['compilation'], $context['compilationInvocations']) || !$context['compilationInvocations']) {
        throw new RuntimeException('PHP coverage compilation context and invocations are required');
    }
    $directory = $context['directory'] . '/compilation-receipts';
    $registrationFile = $directory . '/registrations.jsonl';
    if (!is_file($registrationFile)) {
        throw new RuntimeException('PHP coverage compilation worker registrations are missing');
    }
    $registrations = [];
    $invocations = [];
    foreach (file($registrationFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $registration = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $key = array_search($registration['invocation'] ?? null, $context['compilationInvocations'], true);
        if (!isset($registration['pid'], $registration['phase']) || !is_int($registration['pid']) || isset($registrations[$registration['pid']]) || $key === false || $registration['phase'] !== ($key === 'declaration' ? 'declaration' : 'phpunit')) {
            throw new RuntimeException('PHP coverage compilation worker registration is incompatible');
        }
        $registrations[$registration['pid']] = $registration;
        $invocations[$key] = true;
    }
    if (count($invocations) !== count($context['compilationInvocations'])) {
        throw new RuntimeException('PHP coverage compilation invocation receipts are missing');
    }
    $receipts = [];
    foreach (glob($directory . '/*.json') as $file) {
        $receipt = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $pid = $receipt['pid'] ?? null;
        if (($receipt['schemaVersion'] ?? null) !== 1 || ($receipt['context'] ?? null) !== $context['compilation'] || ($receipt['complete'] ?? null) !== true || !isset($receipt['initialUsage'], $receipt['finalUsage'], $registrations[$pid]) || isset($receipt['failure']) || basename($file) !== $pid . '.json' || $receipt['phase'] !== $registrations[$pid]['phase'] || $receipt['invocation'] !== $registrations[$pid]['invocation']) {
            throw new RuntimeException('PHP coverage compilation worker receipt is missing, incomplete or incompatible');
        }
        $receipts[] = ['pid' => $pid, 'phase' => $receipt['phase'], 'invocation' => $receipt['invocation'], 'sha256' => hash_file('sha256', $file), 'initialUsage' => $receipt['initialUsage'], 'finalUsage' => $receipt['finalUsage']];
    }
    if (count($receipts) !== count($registrations)) {
        throw new RuntimeException('PHP coverage compilation worker receipt is missing, incomplete or incompatible');
    }
    $result = ['context' => $context['compilation'], 'invocations' => $context['compilationInvocations'], 'registrationsSha256' => hash_file('sha256', $registrationFile), 'receipts' => $receipts];
    if (isset($context['guardDelegation'])) {
        require_once __DIR__ . '/php-guard-delegation.php';
        $result['delegations'] = coverageGuardReceipts($context, $registrations);
    }
    return $result;
}
