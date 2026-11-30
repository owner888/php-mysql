<?php

declare(strict_types=1);

namespace Owner888\Mysql;

use Generator;
use Owner888\Async\AbortSignal;
use Owner888\Async\Socket;
use Owner888\Async\SocketError;
use Owner888\Mysql\Protocol\Auth;
use Owner888\Mysql\Protocol\BinaryCodec;
use Owner888\Mysql\Protocol\Buffer;
use Owner888\Mysql\Protocol\Capabilities;
use Owner888\Mysql\Protocol\PacketStream;
use Throwable;

/**
 * Single non-blocking MySQL connection backed by {@see Socket}.
 *
 * Implements MySQL protocol v10 handshake, mysql_native_password and caching_sha2_password
 * (fast auth, TLS cleartext, and RSA-OAEP full auth), COM_QUERY, binary prepared statements,
 * and transactions.
 */
final class Connection
{
    private bool $deprecateEof = false;
    private bool $inTransaction = false;
    private float $lastUsedAt;
    /** @var array<string, array{id: int, numParams: int}> LRU cache: oldest first, most-recently-used last */
    private array $statementCache = [];

    private function __construct(
        private readonly PacketStream $stream,
        private readonly Config $config,
    ) {
        $this->lastUsedAt = microtime(true);
    }

    public static function connect(Config $config, ?AbortSignal $signal = null): self
    {
        try {
            $socket = Socket::connect(
                host: $config->host,
                port: $config->port,
                tls: false, // MySQL uses STARTTLS-style upgrade after Initial Handshake
                timeout: $config->connectTimeout,
                signal: $signal,
            );
        } catch (SocketError $e) {
            throw new MysqlError("Failed to connect to MySQL {$config->host}:{$config->port}: {$e->getMessage()}", 0, $e);
        }

        $conn = new self(new PacketStream($socket), $config);
        try {
            $conn->handshake($signal);
            foreach ($config->initCommands as $sql) {
                if ($sql !== '') {
                    $conn->queryText($sql, $config->connectTimeout, $signal);
                }
            }
        } catch (Throwable $e) {
            $conn->close();
            throw $e;
        }
        return $conn;
    }

    /**
     * Run a SQL query. Uses COM_QUERY when $params is empty, or COM_STMT_PREPARE +
     * COM_STMT_EXECUTE + COM_STMT_CLOSE when positional parameters are bound.
     *
     * @param list<mixed> $params
     */
    public function query(string $sql, array $params = [], ?float $timeout = null, ?AbortSignal $signal = null): Result
    {
        return $params === []
            ? $this->queryText($sql, $timeout, $signal)
            : $this->queryPrepared($sql, $params, $timeout, $signal);
    }

    /**
     * Stream rows one-by-one as a Generator (O(1) memory for large result sets).
     *
     * If the caller stops iterating early (break / exception), the connection is closed
     * so unread row packets never corrupt subsequent queries.
     *
     * @param list<mixed> $params
     * @return Generator<int, array<string, mixed>, mixed, void>
     */
    public function stream(string $sql, array $params = [], ?float $timeout = null, ?AbortSignal $signal = null): Generator
    {
        $t = $timeout ?? $this->config->readTimeout;
        $binary = $params !== [];
        $ephemeralStmtId = null;

        if ($binary) {
            [$stmtId, $numParams, $cached] = $this->prepareOrCached($sql, $t, $signal);
            if (!$cached) {
                $ephemeralStmtId = $stmtId;
            }
            if (count($params) !== $numParams) {
                if ($ephemeralStmtId !== null) {
                    $this->closeStatement($ephemeralStmtId, $t, $signal);
                }
                throw new MysqlError("Parameter count mismatch: expected {$numParams}, got " . count($params));
            }
            $this->stream->resetSequence();
            $this->stream->writePacket(BinaryCodec::encodeExecute($stmtId, $params), $t, $signal);
        } else {
            $this->stream->resetSequence();
            $this->stream->writePacket(chr(Capabilities::COM_QUERY) . $sql, $t, $signal);
        }

        $finished = false;
        try {
            $firstPacket = $this->stream->readPacket($t, $signal);
            if ($firstPacket === '') {
                throw new ProtocolError('Empty MySQL query response');
            }
            $firstByte = ord($firstPacket[0]);
            if ($firstByte === 0xff) {
                $finished = true;
                throw $this->parseErrorPacket($firstPacket);
            }
            if ($firstByte === 0x00) {
                $finished = true;
                $this->lastUsedAt = microtime(true);
                return;
            }

            $colCount = (new Buffer($firstPacket))->readLenEncInt();
            $columns = [];
            for ($i = 0; $i < $colCount; $i++) {
                $columns[] = $this->parseColumnDefinition($this->stream->readPacket($t, $signal));
            }
            if (!$this->deprecateEof) {
                $this->stream->readPacket($t, $signal);
            }

            while (true) {
                $rowPacket = $this->stream->readPacket($t, $signal);
                if ($rowPacket === '') {
                    throw new ProtocolError('Empty MySQL row packet');
                }
                $tag = ord($rowPacket[0]);
                if ($tag === 0xff) {
                    $finished = true;
                    throw $this->parseErrorPacket($rowPacket);
                }
                if ($tag === 0xfe && strlen($rowPacket) < 0xffffff) {
                    $finished = true;
                    $this->lastUsedAt = microtime(true);
                    break;
                }

                yield $binary
                    ? BinaryCodec::decodeRow($rowPacket, $columns)
                    : $this->decodeTextRow($rowPacket, $columns);
            }
        } finally {
            if (!$finished) {
                // Unread row packets remain on the wire; discard this connection safely.
                $this->stream->close();
                $this->statementCache = [];
            } elseif ($ephemeralStmtId !== null && $this->stream->isAlive()) {
                $this->closeStatement($ephemeralStmtId, $t, $signal);
            }
        }
    }

    public function statementCacheCount(): int
    {
        return count($this->statementCache);
    }

    public function ping(?float $timeout = null, ?AbortSignal $signal = null): bool
    {
        $t = $timeout ?? $this->config->readTimeout;
        $this->stream->resetSequence();
        $this->stream->writePacket(chr(Capabilities::COM_PING), $t, $signal);
        $packet = $this->stream->readPacket($t, $signal);
        $this->lastUsedAt = microtime(true);
        if (ord($packet[0]) === 0xff) {
            throw $this->parseErrorPacket($packet);
        }
        return ord($packet[0]) === 0x00;
    }

    public function beginTransaction(?float $timeout = null, ?AbortSignal $signal = null): void
    {
        $this->queryText('START TRANSACTION', $timeout, $signal);
        $this->inTransaction = true;
    }

    public function commit(?float $timeout = null, ?AbortSignal $signal = null): void
    {
        $this->queryText('COMMIT', $timeout, $signal);
        $this->inTransaction = false;
    }

    public function rollback(?float $timeout = null, ?AbortSignal $signal = null): void
    {
        try {
            $this->queryText('ROLLBACK', $timeout, $signal);
        } finally {
            $this->inTransaction = false;
        }
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    public function isAlive(): bool
    {
        return $this->stream->isAlive();
    }

    public function lastUsedAt(): float
    {
        return $this->lastUsedAt;
    }

    public function close(): void
    {
        if ($this->stream->isAlive()) {
            try {
                $this->stream->resetSequence();
                $this->stream->writePacket(chr(Capabilities::COM_QUIT), 1.0);
            } catch (Throwable) {
            }
        }
        $this->inTransaction = false;
        $this->statementCache = [];
        $this->stream->close();
    }

    // ==================== Handshake & Auth ====================

    private function handshake(?AbortSignal $signal): void
    {
        $t = $this->config->connectTimeout;
        $packet = $this->stream->readPacket($t, $signal);
        if ($packet === '') {
            throw new ProtocolError('Empty MySQL handshake packet');
        }
        if (ord($packet[0]) === 0xff) {
            throw $this->parseErrorPacket($packet);
        }

        $buf = new Buffer($packet);
        $protocolVersion = $buf->readUint8();
        if ($protocolVersion !== 10) {
            throw new ProtocolError("Unsupported MySQL protocol version: {$protocolVersion}");
        }

        $buf->readNullTerminatedString(); // server version
        $buf->skip(4);                    // connection id
        $noncePart1 = $buf->readBytes(8);
        $buf->skip(1);                    // filler
        $capLow = $buf->readUint16();
        $buf->skip(1);                    // server charset
        $buf->skip(2);                    // status flags
        $capHigh = $buf->readUint16();
        $serverCaps = $capLow | ($capHigh << 16);

        $authDataLen = ($serverCaps & Capabilities::PLUGIN_AUTH) !== 0 ? $buf->readUint8() : 0;
        $buf->skip(10); // reserved

        $nonce = $noncePart1;
        if (($serverCaps & Capabilities::SECURE_CONNECTION) !== 0) {
            $part2Len = max(13, $authDataLen - 8);
            $noncePart2 = $buf->readBytes($part2Len);
            $nonce .= rtrim($noncePart2, "\0");
        }

        $plugin = ($serverCaps & Capabilities::PLUGIN_AUTH) !== 0 && $buf->remaining() > 0
            ? $buf->readNullTerminatedString()
            : Auth::NATIVE_PASSWORD;

        $clientCaps = Capabilities::LONG_PASSWORD
            | Capabilities::LONG_FLAG
            | Capabilities::PROTOCOL_41
            | Capabilities::TRANSACTIONS
            | Capabilities::SECURE_CONNECTION
            | Capabilities::PLUGIN_AUTH
            | Capabilities::PLUGIN_AUTH_LENENC_CLIENT_DATA;

        if ($this->config->database !== '') {
            $clientCaps |= Capabilities::CONNECT_WITH_DB;
        }
        if (($serverCaps & Capabilities::DEPRECATE_EOF) !== 0) {
            $clientCaps |= Capabilities::DEPRECATE_EOF;
            $this->deprecateEof = true;
        }

        $charsetId = Capabilities::charsetId($this->config->charset);

        if ($this->config->tls) {
            if (($serverCaps & Capabilities::SSL) === 0) {
                throw new MysqlError('MySQL server does not support TLS');
            }
            $clientCaps |= Capabilities::SSL;
            $sslRequest = pack('VVC', $clientCaps, 0x01000000, $charsetId) . str_repeat("\0", 23);
            $this->stream->writePacket($sslRequest, $t, $signal);
            $this->stream->enableTls($this->config->host, $t, $signal);
        }

        $authResponse = Auth::scramble($plugin, $this->config->password, $nonce);

        $response = pack('VVC', $clientCaps, 0x01000000, $charsetId)
            . str_repeat("\0", 23)
            . $this->config->user . "\0"
            . Buffer::writeLenEncString($authResponse);

        if ($this->config->database !== '') {
            $response .= $this->config->database . "\0";
        }
        $response .= $plugin . "\0";

        $this->stream->writePacket($response, $t, $signal);
        $this->finishAuth($plugin, $nonce, $t, $signal);
        $this->lastUsedAt = microtime(true);
    }

    private function finishAuth(string $plugin, string $nonce, float $timeout, ?AbortSignal $signal): void
    {
        while (true) {
            $packet = $this->stream->readPacket($timeout, $signal);
            if ($packet === '') {
                throw new ProtocolError('Empty MySQL authentication reply');
            }
            $first = ord($packet[0]);

            // OK_Packet
            if ($first === 0x00) {
                return;
            }
            // ERR_Packet
            if ($first === 0xff) {
                throw $this->parseErrorPacket($packet);
            }
            // AuthSwitchRequest
            if ($first === 0xfe) {
                $buf = new Buffer($packet);
                $buf->skip(1);
                $plugin = $buf->readNullTerminatedString();
                $nonce = rtrim($buf->readRest(), "\0");
                $token = Auth::scramble($plugin, $this->config->password, $nonce);
                $this->stream->writePacket($token, $timeout, $signal);
                continue;
            }
            // AuthMoreData (caching_sha2_password)
            if ($first === 0x01 && $plugin === Auth::CACHING_SHA2) {
                $status = isset($packet[1]) ? ord($packet[1]) : 0;
                if ($status === 0x03) {
                    // Fast authentication succeeded; expect trailing OK_Packet
                    continue;
                }
                if ($status === 0x04) {
                    // Perform full authentication
                    if ($this->config->tls) {
                        $this->stream->writePacket($this->config->password . "\0", $timeout, $signal);
                    } else {
                        // Request RSA public key
                        $this->stream->writePacket("\x02", $timeout, $signal);
                        $keyPacket = $this->stream->readPacket($timeout, $signal);
                        if ($keyPacket === '' || ord($keyPacket[0]) !== 0x01) {
                            if ($keyPacket !== '' && ord($keyPacket[0]) === 0xff) {
                                throw $this->parseErrorPacket($keyPacket);
                            }
                            throw new ProtocolError('Expected RSA public key packet from MySQL');
                        }
                        $publicKey = substr($keyPacket, 1);
                        $encrypted = Auth::encryptPasswordRsa($this->config->password, $nonce, $publicKey);
                        $this->stream->writePacket($encrypted, $timeout, $signal);
                    }
                    continue;
                }
            }

            throw new ProtocolError(sprintf('Unexpected MySQL auth packet prefix: 0x%02x', $first));
        }
    }

    // ==================== Query Execution ====================

    private function queryText(string $sql, ?float $timeout, ?AbortSignal $signal): Result
    {
        $t = $timeout ?? $this->config->readTimeout;
        $this->stream->resetSequence();
        $this->stream->writePacket(chr(Capabilities::COM_QUERY) . $sql, $t, $signal);
        $result = $this->readResultSet(false, $t, $signal);
        $this->lastUsedAt = microtime(true);
        return $result;
    }

    /** @param list<mixed> $params */
    private function queryPrepared(string $sql, array $params, ?float $timeout, ?AbortSignal $signal): Result
    {
        $t = $timeout ?? $this->config->readTimeout;
        $reprepared = false;

        while (true) {
            [$stmtId, $numParams, $cached] = $this->prepareOrCached($sql, $t, $signal);

            try {
                if (count($params) !== $numParams) {
                    throw new MysqlError("Parameter count mismatch: expected {$numParams}, got " . count($params));
                }
                $this->stream->resetSequence();
                $this->stream->writePacket(BinaryCodec::encodeExecute($stmtId, $params), $t, $signal);
                $result = $this->readResultSet(true, $t, $signal);
                $this->lastUsedAt = microtime(true);
                return $result;
            } catch (QueryError $e) {
                // ER_NEED_REPREPARE (1615): table metadata changed; evict cached stmt and retry once.
                if ($cached && !$reprepared && $e->errorCode === 1615) {
                    unset($this->statementCache[$sql]);
                    $this->closeStatement($stmtId, $t, $signal);
                    $reprepared = true;
                    continue;
                }
                throw $e;
            } finally {
                if (!$cached && $this->stream->isAlive()) {
                    $this->closeStatement($stmtId, $t, $signal);
                }
            }
        }
    }

    /** @return array{0: int, 1: int, 2: bool} [stmtId, numParams, cached] */
    private function prepareOrCached(string $sql, float $timeout, ?AbortSignal $signal): array
    {
        if ($this->config->statementCacheSize > 0 && isset($this->statementCache[$sql])) {
            $entry = $this->statementCache[$sql];
            // Refresh LRU recency
            unset($this->statementCache[$sql]);
            $this->statementCache[$sql] = $entry;
            return [$entry['id'], $entry['numParams'], true];
        }

        $this->stream->resetSequence();
        $this->stream->writePacket(chr(Capabilities::COM_STMT_PREPARE) . $sql, $timeout, $signal);
        $prepPacket = $this->stream->readPacket($timeout, $signal);
        if ($prepPacket === '') {
            throw new ProtocolError('Empty COM_STMT_PREPARE response');
        }
        if (ord($prepPacket[0]) === 0xff) {
            throw $this->parseErrorPacket($prepPacket);
        }
        if (ord($prepPacket[0]) !== 0x00) {
            throw new ProtocolError(sprintf('Unexpected COM_STMT_PREPARE header: 0x%02x', ord($prepPacket[0])));
        }

        $buf = new Buffer($prepPacket);
        $buf->skip(1);
        $stmtId = $buf->readUint32();
        $numColumns = $buf->readUint16();
        $numParams = $buf->readUint16();

        if ($numParams > 0) {
            for ($i = 0; $i < $numParams; $i++) {
                $this->stream->readPacket($timeout, $signal);
            }
            if (!$this->deprecateEof) {
                $this->stream->readPacket($timeout, $signal);
            }
        }
        if ($numColumns > 0) {
            for ($i = 0; $i < $numColumns; $i++) {
                $this->stream->readPacket($timeout, $signal);
            }
            if (!$this->deprecateEof) {
                $this->stream->readPacket($timeout, $signal);
            }
        }

        if ($this->config->statementCacheSize > 0) {
            while (count($this->statementCache) >= $this->config->statementCacheSize) {
                $oldestKey = array_key_first($this->statementCache);
                $oldest = $this->statementCache[$oldestKey];
                unset($this->statementCache[$oldestKey]);
                $this->closeStatement($oldest['id'], $timeout, $signal);
            }
            $this->statementCache[$sql] = ['id' => $stmtId, 'numParams' => $numParams];
            return [$stmtId, $numParams, true];
        }

        return [$stmtId, $numParams, false];
    }

    private function closeStatement(int $stmtId, float $timeout, ?AbortSignal $signal): void
    {
        if (!$this->stream->isAlive()) {
            return;
        }
        try {
            $this->stream->resetSequence();
            $this->stream->writePacket(chr(Capabilities::COM_STMT_CLOSE) . pack('V', $stmtId), $timeout, $signal);
        } catch (Throwable) {
            $this->stream->close();
            $this->statementCache = [];
        }
    }

    private function readResultSet(bool $binary, float $timeout, ?AbortSignal $signal): Result
    {
        $firstPacket = $this->stream->readPacket($timeout, $signal);
        if ($firstPacket === '') {
            throw new ProtocolError('Empty MySQL query response');
        }

        $firstByte = ord($firstPacket[0]);
        if ($firstByte === 0xff) {
            throw $this->parseErrorPacket($firstPacket);
        }
        if ($firstByte === 0x00) {
            return $this->parseOkPacket($firstPacket);
        }

        // Result set: column count -> N column definitions -> [EOF] -> rows -> EOF/OK
        $colCount = (new Buffer($firstPacket))->readLenEncInt();
        $columns = [];
        $columnNames = [];
        for ($i = 0; $i < $colCount; $i++) {
            $col = $this->parseColumnDefinition($this->stream->readPacket($timeout, $signal));
            $columns[] = $col;
            $columnNames[] = $col['name'];
        }
        if (!$this->deprecateEof) {
            $this->stream->readPacket($timeout, $signal);
        }

        $rows = [];
        $warningCount = 0;
        while (true) {
            $rowPacket = $this->stream->readPacket($timeout, $signal);
            if ($rowPacket === '') {
                throw new ProtocolError('Empty MySQL row packet');
            }
            $tag = ord($rowPacket[0]);
            if ($tag === 0xff) {
                throw $this->parseErrorPacket($rowPacket);
            }
            if ($tag === 0xfe && strlen($rowPacket) < 0xffffff) {
                if ($this->deprecateEof) {
                    $okBuf = new Buffer($rowPacket);
                    $okBuf->skip(1);
                    $okBuf->readLenEncInt(); // affected
                    $okBuf->readLenEncInt(); // insert id
                    $okBuf->skip(2);         // status flags
                    $warningCount = $okBuf->remaining() >= 2 ? $okBuf->readUint16() : 0;
                } else {
                    $eofBuf = new Buffer($rowPacket);
                    $eofBuf->skip(1);
                    $warningCount = $eofBuf->remaining() >= 2 ? $eofBuf->readUint16() : 0;
                }
                break;
            }

            $rows[] = $binary
                ? BinaryCodec::decodeRow($rowPacket, $columns)
                : $this->decodeTextRow($rowPacket, $columns);
        }

        return new Result(
            rows: $rows,
            affectedRows: count($rows),
            warningCount: $warningCount,
            columnNames: $columnNames,
        );
    }

    /** @return array{name: string, type: int, flags: int} */
    private function parseColumnDefinition(string $packet): array
    {
        $buf = new Buffer($packet);
        $buf->readLenEncString(); // catalog
        $buf->readLenEncString(); // schema
        $buf->readLenEncString(); // table
        $buf->readLenEncString(); // org_table
        $name = (string) ($buf->readLenEncString() ?? '');
        $buf->readLenEncString(); // org_name
        $buf->readLenEncInt();    // fixed-length fields length (0x0c)
        $buf->skip(2);            // character_set
        $buf->skip(4);            // column_length
        $type = $buf->readUint8();
        $flags = $buf->readUint16();

        return ['name' => $name, 'type' => $type, 'flags' => $flags];
    }

    /**
     * @param list<array{name: string, type: int, flags: int}> $columns
     * @return array<string, mixed>
     */
    private function decodeTextRow(string $packet, array $columns): array
    {
        $buf = new Buffer($packet);
        $row = [];
        foreach ($columns as $col) {
            $val = $buf->readLenEncString();
            if ($val === null) {
                $row[$col['name']] = null;
                continue;
            }
            $row[$col['name']] = match ($col['type']) {
                Capabilities::TYPE_TINY,
                Capabilities::TYPE_SHORT,
                Capabilities::TYPE_INT24,
                Capabilities::TYPE_LONG,
                Capabilities::TYPE_YEAR => (int) $val,
                Capabilities::TYPE_LONGLONG => ($col['flags'] & Capabilities::FLAG_UNSIGNED) !== 0 && strlen($val) >= 19
                    ? $val
                    : (int) $val,
                Capabilities::TYPE_FLOAT,
                Capabilities::TYPE_DOUBLE => (float) $val,
                default => $val,
            };
        }
        return $row;
    }

    private function parseOkPacket(string $packet): Result
    {
        $buf = new Buffer($packet);
        $buf->skip(1); // 0x00
        $affectedRows = $buf->readLenEncInt();
        $lastInsertId = $buf->readLenEncInt();
        $buf->skip(2); // status flags
        $warningCount = $buf->remaining() >= 2 ? $buf->readUint16() : 0;

        return new Result(
            affectedRows: $affectedRows,
            lastInsertId: $lastInsertId,
            warningCount: $warningCount,
        );
    }

    private function parseErrorPacket(string $packet): QueryError
    {
        $buf = new Buffer($packet);
        $buf->skip(1); // 0xff
        $code = $buf->readUint16();
        $sqlState = 'HY000';
        if ($buf->remaining() >= 6 && $packet[3] === '#') {
            $buf->skip(1);
            $sqlState = $buf->readBytes(5);
        }
        $message = $buf->readRest();
        return new QueryError("MySQL error [{$code}] ({$sqlState}): {$message}", $code, $sqlState);
    }
}
