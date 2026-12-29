<?php

namespace MercadoPago\Woocommerce\Tests\Order\Support;

use Mockery;

/** Options-table boundary double. The production CAS/ownership implementation remains real. */
final class TransactionEffectDatabase
{
    public array $rows = [];
    public array $queries = [];
    public bool $failReads = false;
    public bool $failWrites = false;
    public $beforeRead = null;
    public $beforeQuery = null;

    public function create(): \wpdb
    {
        $database = Mockery::mock(\wpdb::class);
        $database->options = 'wp_options';
        $database->prefix = 'wp_';
        $database->last_error = '';
        $database->shouldReceive('suppress_errors')->andReturn(false);
        $database->shouldReceive('prepare')->andReturnUsing(static function ($sql, ...$args): string {
            return json_encode(['sql' => $sql, 'args' => $args]);
        });
        $database->shouldReceive('get_var')->andReturnUsing(function ($query) use ($database) {
            $args = json_decode($query, true)['args'];
            if ($this->beforeRead !== null) ($this->beforeRead)($this);
            $database->last_error = $this->failReads ? 'fixture read failure' : '';
            if ($this->failReads) return null;
            return $this->rows[$args[0]] ?? null;
        });
        $database->shouldReceive('query')->andReturnUsing(function ($query) use ($database) {
            ['sql' => $sql, 'args' => $args] = json_decode($query, true);
            $this->queries[] = ['sql' => $sql, 'args' => $args];
            if ($this->beforeQuery !== null) ($this->beforeQuery)($sql, $args, $this);
            $database->last_error = $this->failWrites ? 'fixture write failure' : '';
            if ($this->failWrites) return false;
            if (strpos($sql, 'INSERT INTO') === 0 || strpos($sql, 'INSERT IGNORE INTO') === 0) {
                if (isset($this->rows[$args[0]])) return 0;
                $this->rows[$args[0]] = $args[1];
                return 1;
            }
            if (strpos($sql, 'UPDATE') === 0 && ($this->rows[$args[2]] ?? null) === $args[3]) {
                $this->rows[$args[2]] = $args[0];
                return 1;
            }
            if (strpos($sql, 'DELETE') === 0 && ($this->rows[$args[0]] ?? null) === $args[1]) {
                unset($this->rows[$args[0]]);
                return 1;
            }
            return 0;
        });
        return $database;
    }
}
