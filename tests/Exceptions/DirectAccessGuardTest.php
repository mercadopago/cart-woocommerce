<?php

namespace MercadoPago\Woocommerce\Tests\Exceptions;

use PHPUnit\Framework\TestCase;
use SebastianBergmann\CodeCoverage\RawCodeCoverageData;

class DirectAccessGuardTest extends TestCase
{
    /** @dataProvider exceptionFiles */
    public function testOriginalExceptionOnlyContinuesInsideWordPress(string $file, bool $authorized): void
    {
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $mode = $coverage ? ($coverage->collectsBranchAndPathCoverage() ? 'paths' : 'lines') : 'off';
        $process = proc_open(
            [PHP_BINARY, '-d', 'auto_prepend_file=', dirname(__DIR__) . '/Mocks/ExceptionGuardRuntime.php', $file, $authorized ? '1' : '0', $mode],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);
        $this->assertSame('', $errors);
        $state = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($authorized, $state['wordpress']);
        $this->assertSame($authorized, $state['continued']);
        $this->assertSame('', $state['output']);
        $this->assertNull($state['error']);

        if ($coverage) {
            // Like PHPUnit's PHPT runner, append only the real child driver's native data.
            // No fabricated hits, source rewriting, graph/ID mapping or coverage exclusions.
            $native = [];
            foreach ($state['lines'] as $source => $lines) {
                $native[$source] = ['lines' => $lines, 'functions' => $state['functions'][$source] ?? []];
            }
            $coverage->append(RawCodeCoverageData::fromXdebugWithPathCoverage($native), $this);
        }
    }

    public static function exceptionFiles(): array
    {
        $cases = [];
        foreach (['InvalidCheckoutDataException', 'OrderStatusLockException', 'PaymentEvidenceUnavailableException', 'PixCompletionException', 'RefundException', 'RejectedPaymentException', 'ResponseStatusException'] as $exception) {
            $cases[$exception . ' direct access'] = [$exception . '.php', false];
            $cases[$exception . ' WordPress'] = [$exception . '.php', true];
        }
        return $cases;
    }
}
