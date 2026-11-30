<?php

declare(strict_types=1);

namespace Owner888\Mysql\Test;

use Owner888\Mysql\Config;
use Owner888\Mysql\Protocol\Auth;
use Owner888\Mysql\Protocol\BinaryCodec;
use Owner888\Mysql\Protocol\Buffer;
use Owner888\Mysql\Protocol\Capabilities;
use PHPUnit\Framework\TestCase;

final class ProtocolTest extends TestCase
{
    public function testLenEncIntAndStringRoundTrip(): void
    {
        $raw = Buffer::writeLenEncInt(0)
            . Buffer::writeLenEncInt(250)
            . Buffer::writeLenEncInt(251)
            . Buffer::writeLenEncInt(65535)
            . Buffer::writeLenEncInt(65536)
            . Buffer::writeLenEncInt(0x01000000)
            . Buffer::writeLenEncString('hello')
            . "\xfb";

        $buf = new Buffer($raw);
        self::assertSame(0, $buf->readLenEncInt());
        self::assertSame(250, $buf->readLenEncInt());
        self::assertSame(251, $buf->readLenEncInt());
        self::assertSame(65535, $buf->readLenEncInt());
        self::assertSame(65536, $buf->readLenEncInt());
        self::assertSame(0x01000000, $buf->readLenEncInt());
        self::assertSame('hello', $buf->readLenEncString());
        self::assertNull($buf->readLenEncString());
        self::assertSame(0, $buf->remaining());
    }

    public function testAuthTokenLengthsAndEmptyPassword(): void
    {
        $nonce = str_repeat('a', 20);
        self::assertSame('', Auth::scramble(Auth::NATIVE_PASSWORD, '', $nonce));
        self::assertSame('', Auth::scramble(Auth::CACHING_SHA2, '', $nonce));
        self::assertSame(20, strlen(Auth::nativePassword('secret', $nonce)));
        self::assertSame(32, strlen(Auth::cachingSha2('secret', $nonce)));
    }

    public function testBinaryRowDecoding(): void
    {
        $columns = [
            ['name' => 'id', 'type' => Capabilities::TYPE_LONG, 'flags' => 0],
            ['name' => 'name', 'type' => Capabilities::TYPE_VAR_STRING, 'flags' => 0],
            ['name' => 'opt', 'type' => Capabilities::TYPE_VAR_STRING, 'flags' => 0],
            ['name' => 'score', 'type' => Capabilities::TYPE_DOUBLE, 'flags' => 0],
            ['name' => 'created_at', 'type' => Capabilities::TYPE_DATETIME, 'flags' => 0],
        ];

        // Header 0x00, bitmap: col index 2 (opt) is null => bit (2 + 2) = 4 => 0x10
        $packet = "\x00\x10"
            . pack('V', 42)
            . Buffer::writeLenEncString('alice')
            . pack('e', 98.5)
            . chr(7) . pack('vCCCCC', 2026, 12, 1, 10, 20, 30);

        $row = BinaryCodec::decodeRow($packet, $columns);
        self::assertSame([
            'id' => 42,
            'name' => 'alice',
            'opt' => null,
            'score' => 98.5,
            'created_at' => '2026-12-01 10:20:30',
        ], $row);
    }

    public function testConfigFromUrl(): void
    {
        $cfg = Config::fromUrl('mysqls://bob:p%40ss@db.example.com:3307/shop?charset=utf8mb4&pool=24&timeout=15');
        self::assertSame('db.example.com', $cfg->host);
        self::assertSame(3307, $cfg->port);
        self::assertSame('bob', $cfg->user);
        self::assertSame('p@ss', $cfg->password);
        self::assertSame('shop', $cfg->database);
        self::assertTrue($cfg->tls);
        self::assertSame(24, $cfg->poolSize);
        self::assertSame(15.0, $cfg->readTimeout);
    }
}
