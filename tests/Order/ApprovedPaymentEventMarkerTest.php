<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Order\ApprovedPaymentEventMarker;
use PHPUnit\Framework\TestCase;

class ApprovedPaymentEventMarkerTest extends TestCase
{
    public function testOnlyTheFirstClaimPerOrderAndPaymentWins(): void
    {
        $database = new ApprovedPaymentEventMarkerDatabase();
        $first = new ApprovedPaymentEventMarker($database);
        $second = new ApprovedPaymentEventMarker($database);

        $this->assertTrue($first->claim(74, '12345'));
        $this->assertFalse($second->claim(74, '12345'), 'a redelivery or a concurrent worker must not count it again');
        $this->assertTrue($second->claim(74, '67890'));
        $this->assertTrue($second->claim(75, '12345'));
        $this->assertTrue($first->claim(74, 'smart_pix'));
    }

    public function testRowIsNotAutoloadedAndItsNameCarriesNoIds(): void
    {
        $database = new ApprovedPaymentEventMarkerDatabase();
        (new ApprovedPaymentEventMarker($database))->claim(74, '12345');

        $row = array_values($database->rows)[0];
        $this->assertSame('no', $row['autoload']);
        $this->assertMatchesRegularExpression('/^mp_approved_evt_[0-9a-f]{32}$/', $row['option_name']);
        $this->assertStringNotContainsString('12345', $row['option_name']);
        $this->assertStringStartsWith('INSERT IGNORE INTO wp_options ', $database->lastQuery);
    }

    public function testDatabaseFailureIsNotAClaim(): void
    {
        $database = new ApprovedPaymentEventMarkerDatabase();
        $database->fail = true;

        $this->assertFalse((new ApprovedPaymentEventMarker($database))->claim(74, '12345'));
    }
}

/** In-memory model of the options table's unique option_name under INSERT IGNORE. */
class ApprovedPaymentEventMarkerDatabase
{
    public string $options = 'wp_options';

    public string $prefix = 'wp_';

    public array $rows = [];

    public bool $fail = false;

    public string $lastQuery = '';

    /** @var array<int, string> */
    private array $pendingArgs = [];

    public function prepare(string $query, ...$args): string
    {
        $this->pendingArgs = $args;
        return $query;
    }

    public function query(string $query)
    {
        $this->lastQuery = $query;
        if ($this->fail) {
            return false;
        }

        [$name, $value, $autoload] = $this->pendingArgs;
        if (isset($this->rows[$name])) {
            return 0;
        }
        $this->rows[$name] = ['option_name' => $name, 'option_value' => $value, 'autoload' => $autoload];
        return 1;
    }
}
