<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Csv;

final readonly class CsvRecord
{
    /**
     * @param array<string, string|null> $values
     */
    public function __construct(
        public int $rowNumber,
        public array $values,
    ) {
    }

    public function get(string $column): ?string
    {
        return $this->values[$column] ?? null;
    }
}