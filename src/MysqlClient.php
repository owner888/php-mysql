<?php

declare(strict_types=1);

namespace Owner888\Mysql;

use Closure;
use Generator;
use Owner888\Async\AbortSignal;
use Throwable;

/**
 * High-level asynchronous MySQL client backed by a Fiber-safe {@see Pool}.
 *
 * Uses {@see \Owner888\Async\Socket} and {@see \Owner888\Async\Loop::scheduler()}, so it runs
 * directly on standalone php-async or a host event loop such as Revolt/Workerman.
 */
final class MysqlClient
{
    public readonly Config $config;
    private readonly Pool $pool;

    public function __construct(Config|string|null $config = null)
    {
        $this->config = match (true) {
            $config instanceof Config => $config,
            is_string($config) => Config::fromUrl($config),
            default => new Config(),
        };
        $this->pool = new Pool($this->config);
    }

    public function pool(): Pool
    {
        return $this->pool;
    }

    public function close(): void
    {
        $this->pool->closeAll();
    }

    public function ping(?float $timeout = null, ?AbortSignal $signal = null): bool
    {
        return $this->pool->withConnection(
            static fn (Connection $conn): bool => $conn->ping($timeout, $signal),
            $signal,
        );
    }

    /** @param list<mixed> $params */
    public function query(string $sql, array $params = [], ?float $timeout = null, ?AbortSignal $signal = null): Result
    {
        return $this->pool->withConnection(
            static fn (Connection $conn): Result => $conn->query($sql, $params, $timeout, $signal),
            $signal,
        );
    }

    /**
     * Stream rows one-by-one as a Generator (O(1) memory for large result sets).
     * Borrows a connection for the lifetime of iteration and releases (or discards on early break) it automatically.
     *
     * @param list<mixed> $params
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function stream(string $sql, array $params = [], ?float $timeout = null, ?AbortSignal $signal = null): Generator
    {
        $conn = $this->pool->acquire($signal);
        try {
            foreach ($conn->stream($sql, $params, $timeout, $signal) as $row) {
                yield $row;
            }
        } finally {
            $this->pool->release($conn);
        }
    }

    /** @param list<mixed> $params */
    public function execute(string $sql, array $params = [], ?float $timeout = null, ?AbortSignal $signal = null): int
    {
        return $this->query($sql, $params, $timeout, $signal)->affectedRows;
    }

    /** @param list<mixed> $params @return array<string, mixed>|null */
    public function fetchOne(string $sql, array $params = [], ?float $timeout = null, ?AbortSignal $signal = null): ?array
    {
        return $this->query($sql, $params, $timeout, $signal)->first();
    }

    /** @param list<mixed> $params @return list<array<string, mixed>> */
    public function fetchAll(string $sql, array $params = [], ?float $timeout = null, ?AbortSignal $signal = null): array
    {
        return $this->query($sql, $params, $timeout, $signal)->rows;
    }

    /** @param list<mixed> $params */
    public function fetchScalar(string $sql, array $params = [], ?float $timeout = null, ?AbortSignal $signal = null): mixed
    {
        return $this->query($sql, $params, $timeout, $signal)->scalar();
    }

    /**
     * Run $fn inside an atomic transaction on a dedicated connection.
     * Commits automatically if $fn returns without throwing; rolls back on exception.
     *
     * @template T
     * @param Closure(Transaction): T $fn
     * @return T
     */
    public function transaction(Closure $fn, ?float $timeout = null, ?AbortSignal $signal = null): mixed
    {
        return $this->pool->withConnection(static function (Connection $conn) use ($fn, $timeout, $signal): mixed {
            $conn->beginTransaction($timeout, $signal);
            $tx = new Transaction($conn);
            try {
                $result = $fn($tx);
                if (!$tx->isFinished()) {
                    $tx->commit($timeout, $signal);
                }
                return $result;
            } catch (Throwable $e) {
                if (!$tx->isFinished() && $conn->isAlive()) {
                    try {
                        $tx->rollback($timeout, $signal);
                    } catch (Throwable) {
                        $conn->close();
                    }
                }
                throw $e;
            }
        }, $signal);
    }
}
