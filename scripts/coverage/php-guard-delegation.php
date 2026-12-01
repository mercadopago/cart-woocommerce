<?php

namespace MercadoPago\Woocommerce\Tests\Exceptions {
    // Only the canonical coverage bootstrap loads this test-namespace adapter.
    function proc_open($command, $descriptors, &$pipes, $cwd = null, $environment = null, $options = null)
    {
        $arguments = [$command, $descriptors, &$pipes];
        foreach (array_slice(func_get_args(), 3) as $argument) {
            $arguments[] = $argument;
        }
        return \coverageGuardOpen($arguments);
    }
}

namespace {
    function coverageGuardContext(?array $context = null): ?array
    {
        static $configured;
        if ($context !== null) {
            $configured = $context;
        }
        return $configured;
    }

    function coverageGuardWrite(string $file, array $record): void
    {
        $temporary = $file . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (file_put_contents($temporary, json_encode($record, JSON_THROW_ON_ERROR), LOCK_EX) === false || !rename($temporary, $file)) {
            @unlink($temporary);
            throw new \RuntimeException('Cannot retain PHP coverage delegation evidence');
        }
    }

    function coverageGuardRead(string $file): array
    {
        if (!is_file($file) || is_link($file)) {
            throw new \RuntimeException('PHP coverage delegation evidence is missing');
        }
        return json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }

    function coverageGuardDirectory(array $context): string
    {
        return $context['directory'] . '/compilation-receipts/delegations';
    }

    function coverageGuardIdentity(array $context): void
    {
        foreach (['helper', 'test'] as $kind) {
            $identity = $context['guardDelegation'][$kind];
            if (!is_file($identity['path']) || hash_file('sha256', $identity['path']) !== $identity['sha256']) {
                throw new \RuntimeException('PHP coverage original guard helper/test identity changed');
            }
        }
    }

    function coverageGuardExpectedContext(array $context): array
    {
        // The original guard command deliberately disables the coverage-only prepend.
        // Record this real configuration; all compiler/cache fields remain exact.
        $expected = $context['compilation'];
        $expected['preload'] = null;
        return $expected;
    }

    function coverageGuardOpen(array &$arguments)
    {
        $context = coverageGuardContext();
        $command = $arguments[0];
        $helper = $context['guardDelegation']['helper']['path'] ?? null;
        if (!$context || !is_array($command) || !in_array($helper, $command, true)) {
            return \proc_open(...$arguments);
        }
        if (count($command) !== 7 || $command[0] !== PHP_BINARY || $command[1] !== '-d' || $command[2] !== 'auto_prepend_file=' || $command[3] !== $helper || !is_string($command[4]) || basename($command[4]) !== $command[4] || !in_array($command[5], ['0', '1'], true) || !in_array($command[6], ['lines', 'paths'], true)) {
            throw new \RuntimeException('Unsupported canonical PHP guard subprocess command');
        }
        coverageGuardIdentity($context);
        $testId = null;
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (isset($frame['object']) && get_class($frame['object']) === $context['guardDelegation']['testClass']) {
                $testId = get_class($frame['object']) . '::' . $frame['object']->getName();
                break;
            }
        }
        $invocation = getenv('COVERAGE_COMPILATION_INVOCATION');
        if (!$testId || !in_array($invocation, $context['compilationInvocations'], true)) {
            throw new \RuntimeException('PHP coverage guard testcase/invocation is missing');
        }
        $directory = coverageGuardDirectory($context);
        if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
            throw new \RuntimeException('Cannot create PHP coverage delegation directory');
        }
        $nonce = bin2hex(random_bytes(16));
        $expected = [
            'schemaVersion' => 1, 'nonce' => $nonce,
            'runId' => $context['guardDelegation']['runId'],
            'parentPid' => getmypid(), 'invocation' => $invocation, 'testId' => $testId,
            'helperSha256' => $context['guardDelegation']['helper']['sha256'],
            'testSha256' => $context['guardDelegation']['test']['sha256'],
            'arguments' => array_slice($command, 4),
        ];
        // This expectation is parent-owned and exists before the child can register.
        coverageGuardWrite($directory . '/' . $nonce . '.expected.json', $expected);
        $arguments[0] = array_merge(array_slice($command, 0, 3), [__DIR__ . '/php-guard-child.php', $context['guardDelegation']['contextPath'], $nonce], array_slice($command, 3));
        $process = \proc_open(...$arguments);
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot launch PHP coverage guard subprocess');
        }
        try {
            // The child waits for this launch record before executing the original helper.
            // Consequently this status read cannot consume a successful PHP 7 exit code.
            $status = proc_get_status($process);
            if (!$status || !$status['running'] || $status['pid'] <= 1) {
                throw new \RuntimeException('PHP coverage guard subprocess did not reach its launch handshake');
            }
            coverageGuardWrite($directory . '/' . $nonce . '.launched.json', $expected + ['pid' => $status['pid']]);
        } catch (\Throwable $failure) {
            proc_terminate($process);
            foreach ($arguments[2] as $pipe) {
                if (is_resource($pipe)) fclose($pipe);
            }
            proc_close($process);
            throw $failure;
        }
        return $process;
    }

    function coverageGuardValidateReceipt(array $context, array $expected, array $launch, array $receipt): void
    {
        foreach ($expected as $key => $value) {
            if (!array_key_exists($key, $launch) || $launch[$key] !== $value || !array_key_exists($key, $receipt) || $receipt[$key] !== $value) {
                throw new \RuntimeException('PHP coverage delegated worker receipt is incompatible');
            }
        }
        if (!isset($launch['pid']) || !is_int($launch['pid']) || $launch['pid'] <= 1 || ($receipt['pid'] ?? null) !== $launch['pid'] || ($receipt['complete'] ?? null) !== true || ($receipt['context'] ?? null) !== coverageGuardExpectedContext($context) || !isset($receipt['initialUsage'], $receipt['finalUsage']) || !preg_match('/\A[0-9a-f]{64}\z/D', $receipt['payloadSha256'] ?? '')) {
            throw new \RuntimeException('PHP coverage delegated worker receipt is missing, incomplete or incompatible');
        }
    }

    function coverageGuardReceipts(array $context, array $registrations): array
    {
        coverageGuardIdentity($context);
        $directory = coverageGuardDirectory($context);
        $inventory = $context['directory'] . '/tests.xml';
        if (!is_file($inventory)) {
            throw new \RuntimeException('PHP coverage guard testcase inventory is missing');
        }
        $expectedTests = [];
        foreach (simplexml_load_file($inventory)->testCaseClass as $class) {
            if ((string) $class['name'] !== $context['guardDelegation']['testClass']) continue;
            foreach ($class->testCaseMethod as $method) {
                $expectedTests[] = (string) $class['name'] . '::' . (string) $method['name'] . (isset($method['dataSet']) ? ' with data set ' . (string) $method['dataSet'] : '');
            }
        }
        if (!$expectedTests) {
            throw new \RuntimeException('PHP coverage guard testcase inventory is empty');
        }
        $actualTests = [];
        $receipts = [];
        $pids = [];
        foreach (glob($directory . '/*.expected.json') as $file) {
            $expected = coverageGuardRead($file);
            $nonce = $expected['nonce'] ?? '';
            $parent = $registrations[$expected['parentPid'] ?? 0] ?? null;
            if (!preg_match('/\A[0-9a-f]{32}\z/D', $nonce) || basename($file) !== $nonce . '.expected.json' || ($expected['schemaVersion'] ?? null) !== 1 || ($expected['runId'] ?? null) !== $context['guardDelegation']['runId'] || !$parent || $parent['phase'] !== 'phpunit' || $parent['invocation'] !== ($expected['invocation'] ?? null) || ($expected['helperSha256'] ?? null) !== $context['guardDelegation']['helper']['sha256'] || ($expected['testSha256'] ?? null) !== $context['guardDelegation']['test']['sha256'] || !in_array($expected['testId'] ?? null, $expectedTests, true)) {
                throw new \RuntimeException('PHP coverage expected guard delegation is incompatible');
            }
            $launch = coverageGuardRead($directory . '/' . $nonce . '.launched.json');
            $receiptFile = $directory . '/' . $nonce . '.receipt.json';
            $receipt = coverageGuardRead($receiptFile);
            coverageGuardValidateReceipt($context, $expected, $launch, $receipt);
            $delivered = coverageGuardRead($directory . '/' . $nonce . '.delivered.json');
            foreach ($expected as $key => $value) {
                if (!array_key_exists($key, $delivered) || $delivered[$key] !== $value) {
                    throw new \RuntimeException('PHP coverage delivered native contribution is incompatible');
                }
            }
            if (($delivered['pid'] ?? null) !== $receipt['pid'] || ($delivered['payloadSha256'] ?? null) !== $receipt['payloadSha256'] || ($delivered['receiptSha256'] ?? null) !== hash_file('sha256', $receiptFile)) {
                throw new \RuntimeException('PHP coverage delivered native contribution differs from its receipt');
            }
            if (isset($pids[$receipt['pid']]) || isset($registrations[$receipt['pid']])) {
                throw new \RuntimeException('PHP coverage delegated worker PID is duplicated');
            }
            $pids[$receipt['pid']] = true;
            $actualTests[] = $expected['testId'];
            $receipts[] = ['pid' => $receipt['pid'], 'testId' => $expected['testId'], 'invocation' => $expected['invocation'], 'nonce' => $nonce, 'context' => $receipt['context'], 'payloadSha256' => $receipt['payloadSha256'], 'sha256' => hash_file('sha256', $receiptFile)];
        }
        sort($expectedTests);
        sort($actualTests);
        if ($expectedTests !== $actualTests || count(glob($directory . '/*.launched.json')) !== count($receipts) || count(glob($directory . '/*.receipt.json')) !== count($receipts) || count(glob($directory . '/*.delivered.json')) !== count($receipts)) {
            throw new \RuntimeException('PHP coverage guard testcase inventory has missing or duplicate delegations');
        }
        return $receipts;
    }
}
