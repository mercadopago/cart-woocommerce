<?php

namespace MercadoPago\Woocommerce\Tests;

use MercadoPago\Woocommerce\Startup;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class StartupTest extends TestCase
{
    protected function setUp(): void
    {
        WP_Mock::setUp();
        require __DIR__ . '/Mocks/StartupFilesystem.php';
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
        Mockery::close();
    }

    public function testReadableAutoloadNeedsNoNotice(): void
    {
        $GLOBALS['startupAutoloadIsFile'] = true;
        $GLOBALS['startupAutoloadIsReadable'] = true;
        $GLOBALS['startupNoticeCallback'] = null;

        $this->assertTrue(Startup::available());
        $this->assertNull($GLOBALS['startupNoticeCallback']);
    }

    /** @dataProvider unavailableAutoload */
    public function testMissingAutoloadNoticeRendersItsPathWithoutWarnings(bool $exists, bool $readable): void
    {
        $GLOBALS['startupAutoloadIsFile'] = $exists;
        $GLOBALS['startupAutoloadIsReadable'] = $readable;
        WP_Mock::expectActionAdded('admin_notices', \Closure::class);
        $path = dirname(__DIR__) . '/vendor/autoload.php';
        WP_Mock::userFunction('esc_html')->once()->with($path)->andReturn(htmlspecialchars($path, ENT_QUOTES, 'UTF-8'));

        $this->assertFalse(Startup::available());
        $callback = $GLOBALS['startupNoticeCallback'];
        set_error_handler(static function ($severity, $message, $file, $line): void {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        ob_start();
        try {
            $callback();
            $html = ob_get_contents();
        } finally {
            ob_end_clean();
            restore_error_handler();
        }
        $this->assertStringContainsString('<code>' . htmlspecialchars($path, ENT_QUOTES, 'UTF-8') . '</code>', $html);
        $this->assertStringContainsString('Your installation of Mercado Pago is incomplete.', $html);
    }

    public static function unavailableAutoload(): array
    {
        return [[false, false], [true, false]];
    }
}
