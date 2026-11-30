<?php

declare(strict_types=1);

namespace Owner888\Mysql;

/** Raised when MySQL replies with an ERR_Packet (connection remains healthy). */
final class QueryError extends MysqlError
{
    public function __construct(
        string $message,
        public readonly int $errorCode,
        public readonly string $sqlState = 'HY000',
    ) {
        parent::__construct($message, $errorCode);
    }
}
