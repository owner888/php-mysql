<?php

declare(strict_types=1);

namespace Owner888\Mysql\Protocol;

use Owner888\Async\AbortSignal;
use Owner888\Async\Socket;
use Owner888\Mysql\MysqlError;
use Throwable;

/**
 * Framed MySQL packet stream over {@see Socket}.
 *
 * Handles 4-byte packet headers (3-byte little-endian payload length + 1-byte sequence id)
 * and transparent splitting/reassembly of payloads >= 16 MiB (0xffffff bytes).
 */
final class PacketStream
{
    private const int MAX_PACKET = 0xffffff;
    private const int READ_CHUNK = 16384;

    private string $buffer = '';
    private int $offset = 0;
    private int $sequenceId = 0;
    private bool $closed = false;

    public function __construct(
        private readonly Socket $socket,
    ) {
    }

    public function resetSequence(): void
    {
        $this->sequenceId = 0;
    }

    public function enableTls(string $host, float $timeout, ?AbortSignal $signal = null): void
    {
        try {
            $this->socket->enableTls($host, $timeout, $signal);
        } catch (Throwable $e) {
            $this->close();
            throw new MysqlError("MySQL TLS handshake failed: {$e->getMessage()}", 0, $e);
        }
    }

    public function writePacket(string $payload, float $timeout, ?AbortSignal $signal = null): void
    {
        $this->assertOpen();
        $len = strlen($payload);
        $pos = 0;

        try {
            do {
                $chunkLen = min(self::MAX_PACKET, $len - $pos);
                $header = chr($chunkLen & 0xff)
                    . chr(($chunkLen >> 8) & 0xff)
                    . chr(($chunkLen >> 16) & 0xff)
                    . chr($this->sequenceId & 0xff);
                $this->sequenceId = ($this->sequenceId + 1) & 0xff;

                $frame = $chunkLen > 0 ? $header . substr($payload, $pos, $chunkLen) : $header;
                $this->socket->write($frame, $timeout, $signal);
                $pos += $chunkLen;
            } while ($chunkLen === self::MAX_PACKET);
        } catch (Throwable $e) {
            $this->close();
            throw $e instanceof MysqlError ? $e : new MysqlError("MySQL write failed: {$e->getMessage()}", 0, $e);
        }
    }

    public function readPacket(float $timeout, ?AbortSignal $signal = null): string
    {
        $this->assertOpen();
        $payload = '';

        try {
            do {
                $header = $this->readExact(4, $timeout, $signal);
                $chunkLen = ord($header[0]) | (ord($header[1]) << 8) | (ord($header[2]) << 16);
                $this->sequenceId = (ord($header[3]) + 1) & 0xff;

                if ($chunkLen > 0) {
                    $payload .= $this->readExact($chunkLen, $timeout, $signal);
                }
            } while ($chunkLen === self::MAX_PACKET);
        } catch (Throwable $e) {
            $this->close();
            throw $e instanceof MysqlError ? $e : new MysqlError("MySQL read failed: {$e->getMessage()}", 0, $e);
        }

        if ($this->offset > 0 && $this->offset >= strlen($this->buffer)) {
            $this->buffer = '';
            $this->offset = 0;
        } elseif ($this->offset > 65536) {
            $this->buffer = substr($this->buffer, $this->offset);
            $this->offset = 0;
        }

        return $payload;
    }

    public function isAlive(): bool
    {
        return !$this->closed && !$this->socket->isClosed();
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->buffer = '';
        $this->offset = 0;
        $this->socket->close();
    }

    private function readExact(int $length, float $timeout, ?AbortSignal $signal): string
    {
        while (strlen($this->buffer) - $this->offset < $length) {
            $chunk = $this->socket->read(self::READ_CHUNK, $timeout, $signal);
            if ($chunk === null || $chunk === '') {
                throw new MysqlError('MySQL connection closed by peer');
            }
            $this->buffer .= $chunk;
        }

        $out = substr($this->buffer, $this->offset, $length);
        $this->offset += $length;
        return $out;
    }

    private function assertOpen(): void
    {
        if (!$this->isAlive()) {
            throw new MysqlError('MySQL connection is closed');
        }
    }
}
