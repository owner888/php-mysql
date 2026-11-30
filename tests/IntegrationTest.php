<?php

declare(strict_types=1);

namespace Owner888\Mysql\Test;

use Owner888\Async\Async;
use Owner888\Async\Loop;
use Owner888\Mysql\Config;
use Owner888\Mysql\MysqlClient;
use Owner888\Mysql\QueryError;
use Owner888\Mysql\Transaction;
use PHPUnit\Framework\TestCase;

final class IntegrationTest extends TestCase
{
    private ?MysqlClient $client = null;
    private string $table = '';

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        $host = getenv('PHP_MYSQL_TEST_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('Set PHP_MYSQL_TEST_HOST (and PHP_MYSQL_TEST_USER / PHP_MYSQL_TEST_PASS) to run live MySQL tests.');
        }

        $port = (int) (getenv('PHP_MYSQL_TEST_PORT') ?: 3306);
        $user = getenv('PHP_MYSQL_TEST_USER') ?: 'root';
        $pass = getenv('PHP_MYSQL_TEST_PASS');
        $db = getenv('PHP_MYSQL_TEST_DB') ?: '';

        $this->client = new MysqlClient(new Config(
            host: $host,
            port: $port,
            user: $user,
            password: $pass === false ? '' : $pass,
            database: $db,
            poolSize: 8,
        ));
        $this->table = 'php_mysql_it_' . getmypid() . '_' . bin2hex(random_bytes(3));
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->client !== null) {
            try {
                Async::run(function (): void {
                    if ($this->table !== '') {
                        $this->client->query("DROP TABLE IF EXISTS `{$this->table}`");
                    }
                    $this->client->close();
                });
            } catch (\Throwable) {
                $this->client->close();
            }
            $this->client = null;
        }
        Loop::reset();
    }

    public function testCrudPreparedStatementsTypesAndErrors(): void
    {
        $db = $this->client;
        $table = $this->table;

        Async::run(static function () use ($db, $table): void {
            self::assertTrue($db->ping());

            if ($db->config->database === '') {
                $db->query('CREATE DATABASE IF NOT EXISTS `php_mysql_test_tmp`');
                $db->query('USE `php_mysql_test_tmp`');
            }

            // Ensure current connection & future pooled connections use the test database
            $dbName = $db->fetchScalar('SELECT DATABASE()');
            self::assertNotEmpty($dbName);

            $db->query("CREATE TABLE `{$table}` (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(128) NOT NULL UNIQUE,
                score DOUBLE NULL,
                payload BLOB NULL,
                meta JSON NULL,
                created_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $binary = "bin\0\r\ndata";
            $res = $db->query(
                "INSERT INTO `{$table}` (name, score, payload, meta, created_at) VALUES (?, ?, ?, ?, ?)",
                ['你好世界 🚀', 99.25, $binary, '{"k":"v"}', '2026-12-01 08:30:00'],
            );
            self::assertSame(1, $res->affectedRows);
            self::assertGreaterThan(0, $res->lastInsertId);

            $row = $db->fetchOne("SELECT id, name, score, payload, meta, created_at FROM `{$table}` WHERE id = ?", [$res->lastInsertId]);
            self::assertNotNull($row);
            self::assertSame($res->lastInsertId, $row['id']);
            self::assertSame('你好世界 🚀', $row['name']);
            self::assertSame(99.25, $row['score']);
            self::assertSame($binary, $row['payload']);
            self::assertSame(['k' => 'v'], json_decode((string) $row['meta'], true));
            self::assertSame('2026-12-01 08:30:00', $row['created_at']);

            // Duplicate key must raise QueryError(1062) without breaking the connection
            $caught = null;
            try {
                $db->query(
                    "INSERT INTO `{$table}` (name, score, payload, meta, created_at) VALUES (?, ?, ?, ?, ?)",
                    ['你好世界 🚀', null, null, null, '2026-12-01 08:30:00'],
                );
            } catch (QueryError $e) {
                $caught = $e;
            }
            self::assertInstanceOf(QueryError::class, $caught);
            self::assertSame(1062, $caught->errorCode);

            // Connection pool stays healthy after QueryError
            self::assertSame(1, (int) $db->fetchScalar("SELECT COUNT(*) FROM `{$table}`"));
        });
    }

    public function testTransactionCommitAndRollback(): void
    {
        $db = $this->client;
        $table = $this->table;

        Async::run(static function () use ($db, $table): void {
            $targetDb = $db->config->database !== '' ? $db->config->database : 'php_mysql_test_tmp';
            $db->query("CREATE DATABASE IF NOT EXISTS `{$targetDb}`");
            $fq = "`{$targetDb}`.`{$table}`";

            $db->query("CREATE TABLE {$fq} (id INT PRIMARY KEY, val VARCHAR(64)) ENGINE=InnoDB");

            // Commit
            $db->transaction(static function (Transaction $tx) use ($fq): void {
                $tx->query("INSERT INTO {$fq} (id, val) VALUES (?, ?)", [1, 'committed']);
            });
            self::assertSame('committed', $db->fetchScalar("SELECT val FROM {$fq} WHERE id = ?", [1]));

            // Rollback on exception
            try {
                $db->transaction(static function (Transaction $tx) use ($fq): void {
                    $tx->query("INSERT INTO {$fq} (id, val) VALUES (?, ?)", [2, 'rolled-back']);
                    throw new \RuntimeException('abort tx');
                });
            } catch (\RuntimeException) {
            }
            self::assertNull($db->fetchScalar("SELECT val FROM {$fq} WHERE id = ?", [2]));

            $db->query("DROP TABLE IF EXISTS {$fq}");
        });
    }

    public function testConcurrentFibersDoNotBlockEachOther(): void
    {
        $db = $this->client;

        Async::run(static function () use ($db): void {
            $started = microtime(true);
            $futures = [];
            for ($i = 0; $i < 6; $i++) {
                $futures[] = Async::spawn(static fn () => $db->fetchScalar('SELECT SLEEP(0.15), ?', [$i]));
            }
            foreach ($futures as $f) {
                $f->await();
            }
            $elapsed = microtime(true) - $started;

            // 6 * 0.15s = 0.90s if sequential; concurrent across pooled Fibers must finish well under 0.6s
            self::assertLessThan(0.6, $elapsed, "Expected concurrent execution, took {$elapsed}s");
        });
    }

    public function testPreparedStatementLruCacheAndEviction(): void
    {
        $host = getenv('PHP_MYSQL_TEST_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('PHP_MYSQL_TEST_PORT') ?: 3306);
        $user = getenv('PHP_MYSQL_TEST_USER') ?: 'root';
        $pass = getenv('PHP_MYSQL_TEST_PASS');
        $pass = $pass === false ? '' : $pass;

        $smallCacheClient = new MysqlClient(new Config(
            host: $host,
            port: $port,
            user: $user,
            password: $pass,
            poolSize: 1,
            statementCacheSize: 2,
        ));

        try {
            Async::run(static function () use ($smallCacheClient): void {
                // Execute 3 distinct prepared SQLs on a single connection with cache size 2
                self::assertSame(11, $smallCacheClient->fetchScalar('SELECT ? + 1', [10]));
                self::assertSame(22, $smallCacheClient->fetchScalar('SELECT ? + 2', [20]));
                // Re-hit the first SQL (refreshes LRU)
                self::assertSame(12, $smallCacheClient->fetchScalar('SELECT ? + 1', [11]));
                // Third distinct SQL evicts the least-recently-used statement (`SELECT ? + 2`)
                self::assertSame(33, $smallCacheClient->fetchScalar('SELECT ? + 3', [30]));

                $conn = $smallCacheClient->pool()->acquire();
                try {
                    self::assertSame(2, $conn->statementCacheCount());
                } finally {
                    $smallCacheClient->pool()->release($conn);
                }

                // Evicted SQL still works transparently (re-prepared on demand)
                self::assertSame(25, $smallCacheClient->fetchScalar('SELECT ? + 2', [23]));
            });
        } finally {
            $smallCacheClient->close();
        }
    }

    public function testStreamingFullIterationAndEarlyBreakSafety(): void
    {
        $db = $this->client;

        Async::run(static function () use ($db): void {
            $sql = 'WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM seq WHERE n < ?) SELECT n FROM seq';

            // 1. Full iteration streams all 200 rows and returns the connection cleanly to the pool
            $count = 0;
            $sum = 0;
            foreach ($db->stream($sql, [200]) as $row) {
                $count++;
                $sum += (int) $row['n'];
            }
            self::assertSame(200, $count);
            self::assertSame(20100, $sum);

            // 2. Early break after 5 rows must safely discard the unread connection without corrupting the next query
            $seen = [];
            foreach ($db->stream($sql, [200]) as $row) {
                $seen[] = (int) $row['n'];
                if (count($seen) === 5) {
                    break;
                }
            }
            self::assertSame([1, 2, 3, 4, 5], $seen);

            // Next query on the same client must return clean results
            self::assertSame(42, $db->fetchScalar('SELECT ?', [42]));
        });
    }

    public function testInitCommandsRunOnNewConnections(): void
    {
        $host = getenv('PHP_MYSQL_TEST_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('PHP_MYSQL_TEST_PORT') ?: 3306);
        $user = getenv('PHP_MYSQL_TEST_USER') ?: 'root';
        $pass = getenv('PHP_MYSQL_TEST_PASS');
        $pass = $pass === false ? '' : $pass;

        $client = new MysqlClient(new Config(
            host: $host,
            port: $port,
            user: $user,
            password: $pass,
            poolSize: 1,
            initCommands: ["SET time_zone = '+00:00'"],
        ));

        try {
            Async::run(static function () use ($client): void {
                self::assertSame('+00:00', $client->fetchScalar('SELECT @@session.time_zone'));
            });
        } finally {
            $client->close();
        }
    }
}
