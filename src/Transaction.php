<?php

declare(strict_types=1);

namespace Owner888\Mysql;

use Generator;
use Owner888\Async\AbortSignal;

/** Scoped handle bound to a single exclusive {@see Connection} for an active transaction. */
final class Transaction
{
    private bool $finished = false;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /** @param list<mixed> $params */
    public function query(string $sql, array $params = [], ?float $timeout = null, ?AbortSignal $signal = null): Result
    {
        $this->assertActive();
        return $this->connection->query($sql, $params, $timeout, $signal);
    }

    /**
     * @param list<mixed> $params
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function stream(string $sql, array $params = [], ?float $timeout = null, ?AbortSignal $signal = null): Generator
    {
        $this->assertActive();
        yield from $this->connection->stream($sql, $params, $timeout, $signal);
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

    public function commit(?float $timeout = null, ?AbortSignal $signal = null): void
    {
        $this->assertActive();
        $this->finished = true;
        $this->connection->commit($timeout, $signal);
    }

    public function rollback(?float $timeout = null, ?AbortSignal $signal = null): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $this->connection->rollback($timeout, $signal);
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }

    private function assertActive(): void
    {
        if ($this->finished) {
            throw new MysqlError('Transaction has already been committed or rolled back');
        }
    }
}
