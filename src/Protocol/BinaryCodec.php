<?php

declare(strict_types=1);

namespace Owner888\Mysql\Protocol;

/** Binary parameter encoder and binary result-set row decoder for MySQL prepared statements. */
final class BinaryCodec
{
    /**
     * Encode COM_STMT_EXECUTE payload for $stmtId and positional $params.
     *
     * @param list<mixed> $params
     */
    public static function encodeExecute(int $stmtId, array $params): string
    {
        // COM_STMT_EXECUTE + stmt_id (4) + flags=0 (1) + iteration_count=1 (4)
        $out = chr(Capabilities::COM_STMT_EXECUTE) . pack('VCV', $stmtId, 0, 1);

        $count = count($params);
        if ($count === 0) {
            return $out;
        }

        // NULL bitmap: floor((count + 7) / 8) bytes
        $bitmapLen = intdiv($count + 7, 8);
        $bitmap = array_fill(0, $bitmapLen, 0);
        $types = '';
        $values = '';

        foreach ($params as $index => $param) {
            if ($param === null) {
                $bitmap[intdiv($index, 8)] |= 1 << ($index % 8);
                $types .= pack('v', Capabilities::TYPE_NULL);
                continue;
            }

            if (is_bool($param)) {
                $types .= pack('v', Capabilities::TYPE_TINY);
                $values .= chr($param ? 1 : 0);
            } elseif (is_int($param)) {
                $types .= pack('v', Capabilities::TYPE_LONGLONG);
                $values .= pack('q', $param);
            } elseif (is_float($param)) {
                $types .= pack('v', Capabilities::TYPE_DOUBLE);
                $values .= pack('e', $param);
            } else {
                $str = (string) $param;
                $types .= pack('v', Capabilities::TYPE_VAR_STRING);
                $values .= Buffer::writeLenEncString($str);
            }
        }

        foreach ($bitmap as $byte) {
            $out .= chr($byte);
        }

        // new-params-bound-flag = 1
        return $out . "\x01" . $types . $values;
    }

    /**
     * Decode one binary result-set row packet into an associative array.
     *
     * @param list<array{name: string, type: int, flags: int}> $columns
     * @return array<string, mixed>
     */
    public static function decodeRow(string $packet, array $columns): array
    {
        $buf = new Buffer($packet);
        $buf->skip(1); // 0x00 binary row header

        $colCount = count($columns);
        $bitmapLen = intdiv($colCount + 7 + 2, 8);
        $bitmap = $buf->readBytes($bitmapLen);

        $row = [];
        foreach ($columns as $i => $col) {
            $bitPos = $i + 2;
            $isNull = (ord($bitmap[intdiv($bitPos, 8)]) & (1 << ($bitPos % 8))) !== 0;
            if ($isNull) {
                $row[$col['name']] = null;
                continue;
            }

            $unsigned = ($col['flags'] & Capabilities::FLAG_UNSIGNED) !== 0;
            $row[$col['name']] = self::decodeField($buf, $col['type'], $unsigned);
        }

        return $row;
    }

    private static function decodeField(Buffer $buf, int $type, bool $unsigned): mixed
    {
        return match ($type) {
            Capabilities::TYPE_TINY => $unsigned ? $buf->readUint8() : $buf->readInt8(),
            Capabilities::TYPE_SHORT, Capabilities::TYPE_YEAR => $unsigned ? $buf->readUint16() : $buf->readInt16(),
            Capabilities::TYPE_LONG, Capabilities::TYPE_INT24 => $unsigned ? $buf->readUint32() : $buf->readInt32(),
            Capabilities::TYPE_LONGLONG => $unsigned ? $buf->readUint64() : $buf->readInt64(),
            Capabilities::TYPE_FLOAT => $buf->readFloat(),
            Capabilities::TYPE_DOUBLE => $buf->readDouble(),
            Capabilities::TYPE_DATE, Capabilities::TYPE_DATETIME, Capabilities::TYPE_TIMESTAMP => self::decodeDateTime($buf, $type === Capabilities::TYPE_DATE),
            Capabilities::TYPE_TIME => self::decodeTime($buf),
            default => $buf->readLenEncString(),
        };
    }

    private static function decodeDateTime(Buffer $buf, bool $dateOnly): string
    {
        $len = $buf->readUint8();
        if ($len === 0) {
            return $dateOnly ? '0000-00-00' : '0000-00-00 00:00:00';
        }
        $year = $buf->readUint16();
        $month = $buf->readUint8();
        $day = $buf->readUint8();
        if ($len === 4 || $dateOnly) {
            if ($len > 4) {
                $buf->skip($len - 4);
            }
            return sprintf('%04d-%02d-%02d', $year, $month, $day);
        }
        $hour = $buf->readUint8();
        $minute = $buf->readUint8();
        $second = $buf->readUint8();
        if ($len >= 11) {
            $micro = $buf->readUint32();
            return sprintf('%04d-%02d-%02d %02d:%02d:%02d.%06d', $year, $month, $day, $hour, $minute, $second, $micro);
        }
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    }

    private static function decodeTime(Buffer $buf): string
    {
        $len = $buf->readUint8();
        if ($len === 0) {
            return '00:00:00';
        }
        $neg = $buf->readUint8() === 1 ? '-' : '';
        $days = $buf->readUint32();
        $hours = $days * 24 + $buf->readUint8();
        $minutes = $buf->readUint8();
        $seconds = $buf->readUint8();
        if ($len >= 12) {
            $micro = $buf->readUint32();
            return sprintf('%s%02d:%02d:%02d.%06d', $neg, $hours, $minutes, $seconds, $micro);
        }
        return sprintf('%s%02d:%02d:%02d', $neg, $hours, $minutes, $seconds);
    }
}
