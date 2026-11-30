<?php

declare(strict_types=1);

namespace Owner888\Mysql;

/** Immutable connection and pool configuration for MySQL. */
final readonly class Config
{
    /**
     * @param list<string> $initCommands SQL statements run once on every newly established connection
     */
    public function __construct(
        public string $host = '127.0.0.1',
        public int $port = 3306,
        public string $user = 'root',
        public string $password = '',
        public string $database = '',
        public string $charset = 'utf8mb4',
        public bool $tls = false,
        public float $connectTimeout = 5.0,
        public float $readTimeout = 30.0,
        public int $poolSize = 16,
        public float $idleTimeout = 60.0,
        public int $statementCacheSize = 64,
        public array $initCommands = [],
    ) {
        if ($port < 1 || $port > 65535) {
            throw new MysqlError("Invalid MySQL port: {$port}");
        }
        if ($poolSize < 1) {
            throw new MysqlError("Invalid MySQL pool size: {$poolSize}");
        }
        if ($statementCacheSize < 0) {
            throw new MysqlError("Invalid MySQL statement cache size: {$statementCacheSize}");
        }
    }

    /**
     * Parse a mysql:// or mysqls:// URL.
     *
     * Example: mysql://user:pass@127.0.0.1:3306/app?charset=utf8mb4&pool=16
     */
    public static function fromUrl(string $url): self
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new MysqlError("Invalid MySQL URL: {$url}");
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'mysql' && $scheme !== 'mysqls') {
            throw new MysqlError("Unsupported MySQL URL scheme: {$scheme}");
        }

        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        return new self(
            host: trim($parts['host'], '[]'),
            port: $parts['port'] ?? 3306,
            user: isset($parts['user']) ? rawurldecode($parts['user']) : 'root',
            password: isset($parts['pass']) ? rawurldecode($parts['pass']) : '',
            database: isset($parts['path']) ? ltrim($parts['path'], '/') : '',
            charset: isset($query['charset']) && is_string($query['charset']) ? $query['charset'] : 'utf8mb4',
            tls: $scheme === 'mysqls' || (isset($query['tls']) && ($query['tls'] === '1' || $query['tls'] === 'true')),
            connectTimeout: isset($query['connect_timeout']) ? (float) $query['connect_timeout'] : 5.0,
            readTimeout: isset($query['timeout']) ? (float) $query['timeout'] : 30.0,
            poolSize: isset($query['pool']) ? (int) $query['pool'] : 16,
            idleTimeout: isset($query['idle_timeout']) ? (float) $query['idle_timeout'] : 60.0,
            statementCacheSize: isset($query['stmt_cache']) ? (int) $query['stmt_cache'] : 64,
        );
    }
}
