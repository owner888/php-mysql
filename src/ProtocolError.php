<?php

declare(strict_types=1);

namespace Owner888\Mysql;

/** Raised when the peer sends malformed or unsupported MySQL wire packets. */
final class ProtocolError extends MysqlError
{
}
