<?php

namespace MercadoPago\Woocommerce\Order;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Store-local telemetry state, independent of WooCommerce's order data store.
 * Unique option names and compare-and-swap updates keep duplicate workers from
 * counting the same transition. These options are never autoloaded or cached.
 */
class CancellationObservationStore
{
    private const CANCELLATION = '_mp_cancel_observation_';
    private const RECOVERY = '_mp_cancel_recovery_';
    private const RETENTION_SECONDS = 30 * 86400;
    private const CLEANUP_BATCH = 200;

    /** @var \wpdb */
    private $database;

    public function __construct()
    {
        global $wpdb;
        $this->database = $wpdb;
    }

    public function claimRecovery(int $orderId): bool
    {
        return $this->insert(self::RECOVERY . $orderId, '1');
    }

    /** @param array<string, string|float> $transition */
    public function recordCancellation(int $orderId, array $transition): bool
    {
        $transition['results'] = [];
        return $this->updateCancellations($orderId, static function (array $transitions) use ($transition): ?array {
            if (isset($transitions[$transition['id']])) {
                return null;
            }
            foreach ($transitions as $existing) {
                if (
                    isset($existing['started_at'], $existing['confirmed_at'])
                    && $transition['started_at'] <= $existing['confirmed_at']
                    && $existing['started_at'] <= $transition['confirmed_at']
                ) {
                    // Overlapping snapshots cannot prove two separate cancellation saves.
                    return null;
                }
            }
            $transitions[$transition['id']] = $transition;
            return $transitions;
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function readCancellations(int $orderId): array
    {
        $raw = $this->readRaw($orderId);
        return array_values($raw === null ? [] : $this->unexpired($this->decode($raw) ?? [], microtime(true)));
    }

    private function readRaw(int $orderId): ?string
    {
        $raw = $this->quietly(function () use ($orderId) {
            return $this->database->get_var($this->database->prepare(
                "SELECT option_value FROM {$this->database->options} WHERE option_name = %s",
                self::CANCELLATION . $orderId
            ));
        });
        return is_string($raw) ? $raw : null;
    }

    /** @return array<string, array<string, mixed>>|null */
    private function decode(string $raw): ?array
    {
        if (preg_match('/^\d{12}:/', $raw) === 1) {
            $raw = substr($raw, 13);
        }
        $state = json_decode($raw, true);
        if (!is_array($state)) {
            return null;
        }
        $transitions = $state['transitions'] ?? [];
        if (isset($state['at'])) {
            // Older snapshots used the late status hook time. Keep the evidence,
            // but do not use that timestamp to order the approval and save.
            $state['observed_at'] = $state['at'];
            unset($state['at']);
            $transitions = ['legacy' => ['id' => 'legacy'] + $state];
        }
        if (!is_array($transitions)) {
            return null;
        }
        foreach ($transitions as $id => $transition) {
            if (
                !is_array($transition) || ($transition['id'] ?? null) !== $id
                || !isset(
                    $transition['method'],
                    $transition['origin'],
                    $transition['before'],
                    $transition['after'],
                    $transition['currency'],
                    $transition['total']
                )
                || !is_string($transition['currency']) || !is_string($transition['total'])
                || !is_array($transition['results'] ?? null)
                || ($id !== 'legacy' && (!is_numeric($transition['started_at'] ?? null)
                    || !is_numeric($transition['confirmed_at'] ?? null)))
            ) {
                return null;
            }
        }
        return $transitions;
    }

    /** @param array<string, mixed> $transition */
    private static function expiresAt(array $transition): float
    {
        $timestamp = $transition['confirmed_at'] ?? $transition['observed_at'] ?? null;
        return is_numeric($timestamp) ? (float) $timestamp + self::RETENTION_SECONDS : 0.0;
    }

    private function unexpired(array $transitions, float $now): array
    {
        return array_filter($transitions, static fn (array $transition): bool => self::expiresAt($transition) > $now);
    }

    private function encode(array $transitions): ?string
    {
        $encoded = wp_json_encode(['transitions' => $transitions]);
        if (!is_string($encoded)) {
            return null;
        }

        // Prefix the JSON with the earliest expiry, rounded up to the next second.
        // Cron can select due rows on supported MySQL and MariaDB versions without JSON functions.
        $expiry = min(array_map([self::class, 'expiresAt'], $transitions));
        return sprintf('%012d:', (int) ceil($expiry)) . $encoded;
    }

    /** @param array<string, mixed> $transition */
    public function claimResult(int $orderId, array $transition, string $result): bool
    {
        $id = $transition['id'];
        return $this->updateCancellations($orderId, static function (array $transitions) use ($id, $result): ?array {
            if (!isset($transitions[$id]) || in_array($result, $transitions[$id]['results'], true)) {
                return null;
            }
            $transitions[$id]['results'][] = $result;
            return $transitions;
        });
    }

    /** @param callable(array): ?array $mutation */
    private function updateCancellations(int $orderId, callable $mutation): bool
    {
        $name = self::CANCELLATION . $orderId;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $previous = $this->readRaw($orderId);
            $transitions = $previous === null ? [] : $this->decode($previous);
            $next = $transitions === null ? null : $mutation($this->unexpired($transitions, microtime(true)));
            if ($next === null) {
                return false;
            }
            $encoded = $this->encode($next);
            if ($encoded === null) {
                return false;
            }
            if ($previous === null) {
                if ($this->insert($name, $encoded)) {
                    return true;
                }
                continue;
            }
            $updated = $this->replace($name, $previous, $encoded);
            if ($updated !== 0) {
                return $updated === 1;
            }
        }

        return false;
    }

    /** Returns true when another batch may be due. Only cancellation observations are selected. */
    public function pruneExpiredObservations(): bool
    {
        $now = microtime(true);
        $rows = $this->quietly(function () use ($now) {
            return $this->database->get_results($this->database->prepare(
                "SELECT option_name, option_value FROM {$this->database->options}
                 WHERE option_name LIKE %s AND (LEFT(option_value, 1) = '{' OR BINARY LEFT(option_value, 12) <= %s)
                 ORDER BY option_name LIMIT %d",
                $this->database->esc_like(self::CANCELLATION) . '%',
                sprintf('%012d', (int) $now),
                self::CLEANUP_BATCH
            ), 'ARRAY_A');
        }) ?? [];

        foreach ($rows as $row) {
            $previous = $row['option_value'];
            $transitions = $this->unexpired($this->decode($previous) ?? [], $now);
            if ($transitions === []) {
                $this->replace($row['option_name'], $previous, null);
                continue;
            }
            $encoded = $this->encode($transitions);
            if ($encoded !== null && $encoded !== $previous) {
                $this->replace($row['option_name'], $previous, $encoded);
            }
        }

        return count($rows) === self::CLEANUP_BATCH;
    }

    /** @return int|false */
    private function replace(string $name, string $previous, ?string $next)
    {
        return $this->quietly(function () use ($name, $previous, $next) {
            $sql = $next === null
                ? $this->database->prepare(
                    "DELETE FROM {$this->database->options} WHERE option_name = %s AND BINARY option_value = %s",
                    $name,
                    $previous
                )
                : $this->database->prepare(
                    "UPDATE {$this->database->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s",
                    $next,
                    $name,
                    $previous
                );
            return $this->database->query($sql);
        });
    }

    public function deleteOrder(int $orderId): void
    {
        $this->delete(self::CANCELLATION . $orderId);
        $this->delete(self::RECOVERY . $orderId);
    }

    private function insert(string $name, string $value): bool
    {
        return $this->quietly(function () use ($name, $value) {
            return $this->database->query($this->database->prepare(
                "INSERT IGNORE INTO {$this->database->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
                $name,
                $value,
                'no'
            ));
        }) === 1;
    }

    private function delete(string $name): void
    {
        $this->quietly(function () use ($name) {
            return $this->database->delete($this->database->options, ['option_name' => $name], ['%s']);
        });
    }

    /** @return mixed */
    private function quietly(callable $operation)
    {
        $previous = $this->database->suppress_errors(true);
        try {
            return $operation();
        } finally {
            $this->database->suppress_errors($previous);
        }
    }
}
