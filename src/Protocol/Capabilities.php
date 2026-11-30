<?php

declare(strict_types=1);

namespace Owner888\Mysql\Protocol;

/** MySQL wire protocol constants: capabilities, command codes, field types and charsets. */
final class Capabilities
{
    public const int LONG_PASSWORD = 0x00000001;
    public const int FOUND_ROWS = 0x00000002;
    public const int LONG_FLAG = 0x00000004;
    public const int CONNECT_WITH_DB = 0x00000008;
    public const int PROTOCOL_41 = 0x00000200;
    public const int TRANSACTIONS = 0x00002000;
    public const int SECURE_CONNECTION = 0x00008000;
    public const int MULTI_RESULTS = 0x00020000;
    public const int PS_MULTI_RESULTS = 0x00040000;
    public const int PLUGIN_AUTH = 0x00080000;
    public const int PLUGIN_AUTH_LENENC_CLIENT_DATA = 0x00200000;
    public const int DEPRECATE_EOF = 0x01000000;
    public const int SSL = 0x00000800;

    // Command codes
    public const int COM_QUIT = 0x01;
    public const int COM_QUERY = 0x03;
    public const int COM_PING = 0x0e;
    public const int COM_STMT_PREPARE = 0x16;
    public const int COM_STMT_EXECUTE = 0x17;
    public const int COM_STMT_CLOSE = 0x19;

    // Column types
    public const int TYPE_DECIMAL = 0x00;
    public const int TYPE_TINY = 0x01;
    public const int TYPE_SHORT = 0x02;
    public const int TYPE_LONG = 0x03;
    public const int TYPE_FLOAT = 0x04;
    public const int TYPE_DOUBLE = 0x05;
    public const int TYPE_NULL = 0x06;
    public const int TYPE_TIMESTAMP = 0x07;
    public const int TYPE_LONGLONG = 0x08;
    public const int TYPE_INT24 = 0x09;
    public const int TYPE_DATE = 0x0a;
    public const int TYPE_TIME = 0x0b;
    public const int TYPE_DATETIME = 0x0c;
    public const int TYPE_YEAR = 0x0d;
    public const int TYPE_VARCHAR = 0x0f;
    public const int TYPE_BIT = 0x10;
    public const int TYPE_JSON = 0xf5;
    public const int TYPE_NEWDECIMAL = 0xf6;
    public const int TYPE_ENUM = 0xf7;
    public const int TYPE_SET = 0xf8;
    public const int TYPE_TINY_BLOB = 0xf9;
    public const int TYPE_MEDIUM_BLOB = 0xfa;
    public const int TYPE_LONG_BLOB = 0xfb;
    public const int TYPE_BLOB = 0xfc;
    public const int TYPE_VAR_STRING = 0xfd;
    public const int TYPE_STRING = 0xfe;
    public const int TYPE_GEOMETRY = 0xff;

    // Column flags
    public const int FLAG_UNSIGNED = 0x0020;

    public static function charsetId(string $charset): int
    {
        return match (strtolower($charset)) {
            'utf8mb4' => 45, // utf8mb4_general_ci (supported by MySQL 5.7/8.x/9.x and MariaDB)
            'utf8', 'utf8mb3' => 33,
            'latin1' => 8,
            'ascii' => 11,
            'binary' => 63,
            default => 45,
        };
    }
}
