<?php

declare(strict_types=1);

namespace Owner888\Mysql;

/** Immutable result of a MySQL query or prepared statement execution. */
final readonly class Result
{
    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $columnNames
     */
    public function __construct(
        public array $rows = [],
        public int $affectedRows = 0,
        public int $lastInsertId = 0,
        public int $warningCount = 0,
        public array $columnNames = [],
    ) {
    }

    /** @return array<string, mixed>|null */
    public function first(): ?array
    {
        return $this->rows[0] ?? null;
    }

    public function scalar(): mixed
    {
        $row = $this->rows[0] ?? null;
        if ($row === null || $row === []) {
            return null;
        }
        return $row[array_key_first($row)];
    }

    public function count(): int
    {
        return count($this->rows);
    }
}
