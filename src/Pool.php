<?php

declare(strict_types=1);

namespace Owner888\Mysql;

use Closure;
use Owner888\Async\AbortError;
use Owner888\Async\AbortSignal;
use Owner888\Async\Deferred;
use Throwable;

/**
 * Fiber-safe asynchronous MySQL connection pool.
 *
 * Connections are borrowed exclusively for each query or transaction. Dirty connections
 * (closed or left inside an uncommitted transaction) are discarded instead of returned to the pool.
 */
final class Pool
{
    /** @var list<Connection> */
    private array $idle = [];

    /** @var array<int, Deferred<Connection|null>> */
    private array $waiters = [];

    private int $active = 0;
    private bool $closed = false;

    public function __construct(
        private readonly Config $config,
    ) {
    }

    /**
     * @template T
     * @param Closure(Connection): T $fn
     * @return T
     */
    public function withConnection(Closure $fn, ?AbortSignal $signal = null): mixed
    {
        $conn = $this->acquire($signal);
        try {
            return $fn($conn);
        } finally {
            $this->release($conn);
        }
    }

    public function acquire(?AbortSignal $signal = null): Connection
    {
        while (true) {
            if ($this->closed) {
                throw new MysqlError('MySQL connection pool is closed');
            }
            $signal?->throwIfAborted();

            $now = microtime(true);
            while ($this->idle !== []) {
                $conn = array_pop($this->idle);
                if (!$conn->isAlive() || $conn->inTransaction()) {
                    $conn->close();
                    $this->active--;
                    continue;
                }
                if ($this->config->idleTimeout > 0.0 && ($now - $conn->lastUsedAt()) >= $this->config->idleTimeout) {
                    $conn->close();
                    $this->active--;
                    continue;
                }
                return $conn;
            }

            if ($this->active < $this->config->poolSize) {
                $this->active++;
                try {
                    return Connection::connect($this->config, $signal);
                } catch (Throwable $e) {
                    $this->active--;
                    $this->wakeOne(null);
                    throw $e;
                }
            }

            /** @var Deferred<Connection|null> $deferred */
            $deferred = new Deferred();
            $waiterId = spl_object_id($deferred);
            $this->waiters[$waiterId] = $deferred;

            $abortListener = null;
            if ($signal !== null) {
                $abortListener = $signal->onAbort(function (string $reason) use ($waiterId, $deferred): void {
                    unset($this->waiters[$waiterId]);
                    if (!$deferred->isComplete()) {
                        $deferred->error(new AbortError($reason));
                    }
                });
            }

            try {
                $handed = $deferred->future->await();
            } finally {
                unset($this->waiters[$waiterId]);
                if ($abortListener !== null && $signal !== null) {
                    $signal->removeListener($abortListener);
                }
            }

            if ($handed instanceof Connection) {
                if ($handed->isAlive() && !$handed->inTransaction()) {
                    return $handed;
                }
                $handed->close();
                $this->active--;
            }
        }
    }

    public function release(Connection $conn): void
    {
        if ($this->closed || !$conn->isAlive() || $conn->inTransaction()) {
            $conn->close();
            $this->active = max(0, $this->active - 1);
            if (!$this->closed) {
                $this->wakeOne(null);
            }
            return;
        }

        if ($this->wakeOne($conn)) {
            return;
        }

        $this->idle[] = $conn;
    }

    public function activeCount(): int
    {
        return $this->active;
    }

    public function idleCount(): int
    {
        return count($this->idle);
    }

    public function closeAll(): void
    {
        $this->closed = true;

        while ($this->idle !== []) {
            $conn = array_pop($this->idle);
            $conn->close();
            $this->active = max(0, $this->active - 1);
        }

        $waiters = $this->waiters;
        $this->waiters = [];
        foreach ($waiters as $deferred) {
            if (!$deferred->isComplete()) {
                $deferred->error(new MysqlError('MySQL connection pool closed'));
            }
        }
    }

    private function wakeOne(?Connection $conn): bool
    {
        while ($this->waiters !== []) {
            $key = array_key_first($this->waiters);
            $deferred = $this->waiters[$key];
            unset($this->waiters[$key]);
            if (!$deferred->isComplete()) {
                $deferred->complete($conn);
                return true;
            }
        }
        return false;
    }
}
