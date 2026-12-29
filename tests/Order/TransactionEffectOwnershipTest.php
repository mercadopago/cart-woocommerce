<?php

namespace MercadoPago\Woocommerce\Tests\Order;

use MercadoPago\Woocommerce\Order\TransactionEffectOwnership;
use MercadoPago\Woocommerce\Tests\Order\Support\TransactionEffectDatabase;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class TransactionEffectOwnershipTest extends TestCase
{
    private const KEY = '_mp_transaction_effect_owner_75';

    protected function setUp(): void
    {
        WP_Mock::setUp();
        WP_Mock::userFunction('wp_cache_delete')->andReturn(true);
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
        Mockery::close();
    }

    private static function record(): array
    {
        return ['version' => 2, 'attempt_hash' => hash('sha256', 'attempt-a'), 'effect' => 'complete_payment',
            'owner' => str_repeat('a', 64), 'state' => 'reserved', 'reserved_until' => 1300];
    }

    /** @dataProvider malformedRecords */
    public function testMalformedPersistedOwnershipNeverGrantsAnOwnerOrRewritesTheRecord(string $raw): void
    {
        $storage = new TransactionEffectDatabase();
        $storage->rows[self::KEY] = $raw;
        $ownership = new TransactionEffectOwnership($storage->create(), static function (): int { return 1000; });

        self::assertSame(['outcome' => 'unavailable', 'owner' => null], $ownership->acquire(75, 'attempt-a', 'complete_payment'));
        self::assertSame([self::KEY => $raw], $storage->rows);
        self::assertCount(1, $storage->queries);
        self::assertStringStartsWith('INSERT INTO', $storage->queries[0]['sql']);
    }

    public static function malformedRecords(): array
    {
        $record = self::record();
        $cases = [
            'invalid JSON' => '{', 'JSON scalar' => 'true', 'oversized storage' => str_repeat('x', 1025),
            'JSON list' => '[]',
        ];
        foreach ([
            'version' => [3], 'attempt_hash' => [123, 'invalid'], 'owner' => [123, 'invalid'],
            'effect' => ['unsupported'], 'state' => ['unsupported'], 'reserved_until' => ['1300', 0],
        ] as $field => $values) {
            foreach ($values as $index => $value) {
                $cases[$field . '-' . $index] = json_encode(array_replace($record, [$field => $value]));
            }
        }
        $cases['extra field'] = json_encode($record + ['unexpected' => true]);
        $missing = $record;
        unset($missing['owner']);
        $cases['missing field'] = json_encode($missing);
        return array_map(static function (string $raw): array { return [$raw]; }, $cases);
    }

    /** @dataProvider invalidOwners */
    public function testInvalidOwnerTokensNeverReadOrMutateOwnership(string $owner): void
    {
        $storage = new TransactionEffectDatabase();
        $storage->rows[self::KEY] = json_encode(self::record());
        $reads = 0;
        $storage->beforeRead = static function () use (&$reads): void {
            $reads++;
        };
        $ownership = new TransactionEffectOwnership($storage->create());
        $before = $storage->rows;

        self::assertFalse($ownership->start(75, 'attempt-a', 'complete_payment', $owner));
        self::assertFalse($ownership->complete(75, 'attempt-a', 'complete_payment', $owner));
        self::assertFalse($ownership->markUncertain(75, 'attempt-a', 'complete_payment', $owner));
        self::assertFalse($ownership->releaseReserved(75, 'attempt-a', 'complete_payment', $owner));
        self::assertSame(0, $reads, 'Invalid owners must be rejected before reading ownership.');
        self::assertSame($before, $storage->rows);
        self::assertSame([], $storage->queries);
    }

    public static function invalidOwners(): array
    {
        return [[''], [str_repeat('A', 64)], [str_repeat('a', 63)], [str_repeat('a', 64) . "\n"]];
    }

    /** @dataProvider failedTakeovers */
    public function testExpiredReservationRequiresBothSuccessfulCasAndFreshVerification(string $failure, string $expected): void
    {
        $storage = new TransactionEffectDatabase();
        $expired = array_replace(self::record(), ['reserved_until' => 999]);
        $storage->rows[self::KEY] = json_encode($expired);
        $before = $storage->rows;
        $winner = null;
        $storage->beforeQuery = static function (string $sql, array $args, TransactionEffectDatabase $db) use ($failure, &$winner): void {
            if (strpos($sql, 'UPDATE ') !== 0) return;
            if ($failure === 'update') $db->failWrites = true;
            if ($failure === 'reread') $db->failReads = true;
            if ($failure === 'competitor') {
                $record = self::record();
                $record['owner'] = str_repeat('b', 64);
                $winner = json_encode($record);
                $db->rows[self::KEY] = $winner;
            }
        };
        $ownership = new TransactionEffectOwnership($storage->create(), static function (): int { return 1000; });

        self::assertSame(['outcome' => $expected, 'owner' => null], $ownership->acquire(75, 'attempt-a', 'complete_payment'));
        self::assertCount(2, $storage->queries);
        self::assertStringStartsWith('UPDATE ', $storage->queries[1]['sql']);
        self::assertMatchesRegularExpression(
            '/\bWHERE\s+option_name\s*=\s*%s\s+AND\s+BINARY\s+option_value\s*=\s*BINARY\s+%s\s*$/i',
            $storage->queries[1]['sql']
        );
        self::assertCount(4, $storage->queries[1]['args']);
        self::assertSame(['no', self::KEY, $before[self::KEY]], array_slice($storage->queries[1]['args'], 1));
        if ($failure === 'update') {
            self::assertSame($before, $storage->rows);
        } elseif ($failure === 'competitor') {
            self::assertSame([self::KEY => $winner], $storage->rows);
        } else {
            $persisted = json_decode($storage->rows[self::KEY], true);
            self::assertSame('reserved', $persisted['state']);
            self::assertSame(1300, $persisted['reserved_until']);
            self::assertNotSame($expired['owner'], $persisted['owner']);
        }
    }

    public static function failedTakeovers(): array
    {
        return [['update', 'unavailable'], ['reread', 'unavailable'], ['competitor', 'busy']];
    }

    /** @dataProvider invalidContexts */
    public function testInvalidContextFailsBeforeSql(int $orderId, string $attempt, string $effect): void
    {
        $storage = new TransactionEffectDatabase();
        $ownership = new TransactionEffectOwnership($storage->create());
        try {
            $ownership->acquire($orderId, $attempt, $effect);
            self::fail('Invalid effect context was accepted.');
        } catch (\InvalidArgumentException $failure) {
            self::assertSame('Invalid transaction ownership context.', $failure->getMessage());
            self::assertSame([], $storage->rows);
            self::assertSame([], $storage->queries);
        }
    }

    public static function invalidContexts(): array
    {
        return [[0, 'attempt-a', 'complete_payment'], [75, '', 'complete_payment'],
            [75, str_repeat('a', 257), 'complete_payment'], [75, 'attempt-a', 'unsupported']];
    }

    /** @dataProvider invalidStorage */
    public function testInvalidNamespaceOrStorageFailsAtConstruction($table, string $namespace, string $message): void
    {
        $database = Mockery::mock(\wpdb::class);
        $database->options = $table;
        $database->shouldNotReceive('prepare', 'query', 'get_var');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new TransactionEffectOwnership($database, null, $namespace);
    }

    public static function invalidStorage(): array
    {
        return [
            ['wp_options', '', 'Invalid transaction effect namespace.'],
            ['wp_options', 'Invalid', 'Invalid transaction effect namespace.'],
            ['wp_options', str_repeat('a', 113), 'Invalid transaction effect namespace.'],
            [null, '_valid_', 'Invalid transaction ownership storage.'],
            ['wp.options', '_valid_', 'Invalid transaction ownership storage.'],
        ];
    }
}
