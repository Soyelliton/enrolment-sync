<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Csv;

use Generator;
use RuntimeException;

final readonly class CsvReader
{
    private const REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    public function __construct(
        private string $delimiter = ',',
        private string $enclosure = '"',
    ) {
        if (strlen($this->delimiter) !== 1 || strlen($this->enclosure) !== 1) {
            throw new RuntimeException(
                'CSV delimiter and enclosure must each be one character.'
            );
        }
    }

    /**
     * Stream CSV records without loading the entire file into memory.
     *
     * Row numbers start at 1 for the first data record.
     *
     * @return Generator<int, CsvRecord>
     */
    public function read(string $path): Generator
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new CsvFormatException(
                "CSV file does not exist or is not readable: {$path}"
            );
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new CsvFormatException(
                "Unable to open CSV file: {$path}"
            );
        }

        try {
            $header = fgetcsv(
                $handle,
                null,
                $this->delimiter,
                $this->enclosure,
                ''
            );

            if ($header === false || $header === [null]) {
                throw new CsvFormatException('CSV file is empty.');
            }

            $headers = $this->normalizeHeaders($header);

            $this->validateHeaders($headers);

            $rowNumber = 0;

            while (
                ($values = fgetcsv(
                    $handle,
                    null,
                    $this->delimiter,
                    $this->enclosure,
                    ''
                )) !== false
            ) {
                $rowNumber++;

                if (count($values) > count($headers)) {
                    throw new CsvFormatException(
                        "CSV row {$rowNumber} contains more values than the header."
                    );
                }

                $values = array_pad(
                    $values,
                    count($headers),
                    null
                );

                /** @var array<string, string|null> $mappedValues */
                $mappedValues = array_combine($headers, $values);

                yield new CsvRecord(
                    rowNumber: $rowNumber,
                    values: $mappedValues,
                );
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array<int, string|null> $header
     * @return array<int, string>
     */
    private function normalizeHeaders(array $header): array
    {
        $normalized = [];

        foreach ($header as $index => $value) {
            $name = strtolower(trim((string) $value));

            if ($index === 0) {
                $name = preg_replace('/^\xEF\xBB\xBF/', '', $name) ?? $name;
            }

            if ($name === '') {
                throw new CsvFormatException(
                    'CSV contains an empty column name.'
                );
            }

            if (in_array($name, $normalized, true)) {
                throw new CsvFormatException(
                    "CSV contains a duplicate column: {$name}"
                );
            }

            $normalized[] = $name;
        }

        return $normalized;
    }

    /**
     * @param array<int, string> $headers
     */
    private function validateHeaders(array $headers): void
    {
        $missing = array_diff(self::REQUIRED_COLUMNS, $headers);

        if ($missing !== []) {
            throw new CsvFormatException(
                'CSV is missing required columns: ' . implode(', ', $missing)
            );
        }
    }
}