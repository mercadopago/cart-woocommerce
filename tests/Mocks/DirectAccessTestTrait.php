<?php

declare(strict_types=1);

namespace MercadoPago\Woocommerce\Tests\Mocks;

use SebastianBergmann\CodeCoverage\RawCodeCoverageData;

trait DirectAccessTestTrait
{
    private function assertDirectAccessIsBlocked(string $relative): void
    {
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $mode = $coverage === null ? 'none' : ($coverage->collectsBranchAndPathCoverage() ? 'paths' : 'lines');
        $process = proc_open([
            PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'xdebug.start_with_request=no',
            __DIR__ . '/DirectAccessRuntime.php', $relative, $mode,
        ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), [
            'XDEBUG_MODE' => $mode === 'none' ? 'off' : 'coverage',
        ]);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        try {
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
        }
        $this->assertSame(0, $exit, $errors);
        $this->assertSame('', $errors);
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $source = realpath(dirname(__DIR__, 2) . '/' . $relative);
        $this->assertSame($source, $result['source']);
        $this->assertFalse($result['wordpress_initialized']);
        $this->assertFalse($result['continued_after_require'], 'Direct access must stop before returning to the caller.');

        if ($coverage !== null) {
            $this->assertArrayHasKey($source, $result['coverage']);
            $raw = $mode === 'paths'
                ? RawCodeCoverageData::fromXdebugWithPathCoverage($result['coverage'])
                : RawCodeCoverageData::fromXdebugWithoutPathCoverage($result['coverage']);
            // Merge only real child observations under this test's identity, retaining the active filter.
            $coverage->append($raw, $this);
        }
    }
}
