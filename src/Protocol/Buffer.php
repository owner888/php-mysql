<?php

declare(strict_types=1);

namespace Owner888\Mysql\Protocol;

use Owner888\Mysql\ProtocolError;

/** Cursor-based reader and static writers for MySQL wire primitives. */
final class Buffer
{
    private int $offset = 0;
    private readonly int $length;

    public function __construct(private readonly string $data)
    {
        $this->length = strlen($data);
    }

    public function remaining(): int
    {
        return $this->length - $this->offset;
    }

    public function skip(int $bytes): void
    {
        $this->requireBytes($bytes);
        $this->offset += $bytes;
    }

    public function readBytes(int $length): string
    {
        $this->requireBytes($length);
        $out = substr($this->data, $this->offset, $length);
        $this->offset += $length;
        return $out;
    }

    public function readRest(): string
    {
        $out = substr($this->data, $this->offset);
        $this->offset = $this->length;
        return $out;
    }

    public function readUint8(): int
    {
        $this->requireBytes(1);
        return ord($this->data[$this->offset++]);
    }

    public function readUint16(): int
    {
        /** @var array{1: int} $u */
        $u = unpack('v', $this->readBytes(2));
        return $u[1];
    }

    public function readUint24(): int
    {
        $b = $this->readBytes(3);
        return ord($b[0]) | (ord($b[1]) << 8) | (ord($b[2]) << 16);
    }

    public function readUint32(): int
    {
        /** @var array{1: int} $u */
        $u = unpack('V', $this->readBytes(4));
        return $u[1];
    }

    public function readUint64(): int
    {
        /** @var array{1: int} $u */
        $u = unpack('P', $this->readBytes(8));
        return $u[1];
    }

    public function readInt8(): int
    {
        /** @var array{1: int} $u */
        $u = unpack('c', $this->readBytes(1));
        return $u[1];
    }

    public function readInt16(): int
    {
        $v = $this->readUint16();
        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }

    public function readInt32(): int
    {
        $v = $this->readUint32();
        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }

    public function readInt64(): int
    {
        /** @var array{1: int} $u */
        $u = unpack('q', $this->readBytes(8));
        return $u[1];
    }

    public function readFloat(): float
    {
        /** @var array{1: float} $u */
        $u = unpack('g', $this->readBytes(4));
        return $u[1];
    }

    public function readDouble(): float
    {
        /** @var array{1: float} $u */
        $u = unpack('e', $this->readBytes(8));
        return $u[1];
    }

    public function readNullTerminatedString(): string
    {
        $pos = strpos($this->data, "\0", $this->offset);
        if ($pos === false) {
            throw new ProtocolError('Missing NUL terminator in MySQL packet');
        }
        $out = substr($this->data, $this->offset, $pos - $this->offset);
        $this->offset = $pos + 1;
        return $out;
    }

    public function readLenEncInt(): int
    {
        $first = $this->readUint8();
        return match (true) {
            $first < 0xfb => $first,
            $first === 0xfc => $this->readUint16(),
            $first === 0xfd => $this->readUint24(),
            $first === 0xfe => $this->readUint64(),
            default => throw new ProtocolError(sprintf('Invalid length-encoded integer prefix: 0x%02x', $first)),
        };
    }

    public function readLenEncString(): ?string
    {
        $this->requireBytes(1);
        if (ord($this->data[$this->offset]) === 0xfb) {
            $this->offset++;
            return null;
        }
        $len = $this->readLenEncInt();
        return $len === 0 ? '' : $this->readBytes($len);
    }

    public static function writeLenEncInt(int $value): string
    {
        if ($value < 0) {
            throw new ProtocolError("Cannot length-encode negative integer: {$value}");
        }
        if ($value < 0xfb) {
            return chr($value);
        }
        if ($value < 0x10000) {
            return "\xfc" . pack('v', $value);
        }
        if ($value < 0x1000000) {
            return "\xfd" . chr($value & 0xff) . chr(($value >> 8) & 0xff) . chr(($value >> 16) & 0xff);
        }
        return "\xfe" . pack('P', $value);
    }

    public static function writeLenEncString(string $value): string
    {
        return self::writeLenEncInt(strlen($value)) . $value;
    }

    private function requireBytes(int $needed): void
    {
        if ($needed < 0 || $this->offset + $needed > $this->length) {
            throw new ProtocolError("Truncated MySQL packet: need {$needed} bytes, have {$this->remaining()}");
        }
    }
}
