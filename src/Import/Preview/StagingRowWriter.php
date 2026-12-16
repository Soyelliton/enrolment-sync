<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Preview;

use PDO;
use RuntimeException;

/**
 * Buffers staged rows and writes them with PostgreSQL COPY FROM STDIN.
 *
 * COPY avoids building, parsing and planning a multi-row INSERT with
 * thousands of bound parameters for every batch. It uses pdo_pgsql's
 * built-in copy support, so no additional extension or dependency is
 * required.
 *
 * Memory is bounded by the flush size: at most FLUSH_ROWS encoded lines
 * are held in PHP at any time.
 *
 * The caller owns the transaction. A failed COPY raises a PDOException
 * and the caller's transaction rolls back exactly as a failed INSERT did.
 */
final class StagingRowWriter
{
    private const int FLUSH_ROWS = 2000;

    /** @var list<string> */
    private array $buffer = [];

    private int $written = 0;

    private readonly string $fieldList;

    private readonly int $columnCount;

    /**
     * @param list<string> $columns Column names, in the order values are supplied.
     */
    public function __construct(
        private readonly PDO $connection,
        private readonly string $table,
        array $columns,
    ) {
        if ($columns === []) {
            throw new RuntimeException('At least one staging column is required.');
        }

        $this->fieldList = implode(', ', $columns);
        $this->columnCount = count($columns);
    }

    /**
     * Adds one row. Values must be in the constructor's column order.
     * Null values are written as SQL NULL.
     *
     * @param list<int|string|null> $values
     */
    public function add(array $values): void
    {
        if (count($values) !== $this->columnCount) {
            throw new RuntimeException('Staging row has an unexpected number of values.');
        }

        $encoded = [];

        foreach ($values as $value) {
            $encoded[] = $value === null
                ? '\N'
                : strtr((string) $value, [
                    '\\' => '\\\\',
                    "\t" => '\t',
                    "\n" => '\n',
                    "\r" => '\r',
                ]);
        }

        $this->buffer[] = implode("\t", $encoded);

        if (count($this->buffer) >= self::FLUSH_ROWS) {
            $this->flush();
        }
    }

    /**
     * Writes any buffered rows.
     */
    public function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        $rows = $this->buffer;
        $this->buffer = [];

        // PHP 8.4 offers Pdo\Pgsql::copyFromArray(); PDO::pgsqlCopyFromArray()
        // is the same implementation and is available on PHP 8.3 and 8.4.
        $result = $this->connection instanceof \Pdo\Pgsql
            ? $this->connection->copyFromArray($this->table, $rows, "\t", '\\\\N', $this->fieldList)
            : $this->connection->pgsqlCopyFromArray($this->table, $rows, "\t", '\\\\N', $this->fieldList);

        if ($result !== true) {
            throw new RuntimeException('Unable to copy staged rows into the database.');
        }

        $this->written += count($rows);
    }

    public function written(): int
    {
        return $this->written;
    }
}
