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

    private const int FIELD_START = 0;
    private const int UNQUOTED_FIELD = 1;
    private const int QUOTED_FIELD = 2;
    private const int AFTER_QUOTE = 3;

    private const int SCAN_BUFFER_SIZE = 65536;

    public function __construct(
        private string $delimiter = ',',
        private string $enclosure = '"',
    ) {
        if (
            strlen($this->delimiter) !== 1
            || strlen($this->enclosure) !== 1
            || $this->delimiter === $this->enclosure
            || in_array($this->delimiter, ["\r", "\n"], true)
            || in_array($this->enclosure, ["\r", "\n"], true)
        ) {
            throw new RuntimeException(
                'CSV delimiter and enclosure must be distinct single characters.'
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
            // Validate CSV quoting before fgetcsv() maps the records.
            $this->validateCsvStructure($handle);

            if (rewind($handle) === false) {
                throw new CsvFormatException(
                    'Unable to rewind CSV file.'
                );
            }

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
     * Validate CSV quoting rules using a bounded-memory streaming scan.
     *
     * Supported:
     * - Quoted fields.
     * - Escaped enclosure characters.
     * - Delimiters inside quoted fields.
     * - Multiline quoted fields.
     * - LF and CRLF record endings.
     *
     * @param resource $handle
     */
    private function validateCsvStructure($handle): void
    {
        $state = self::FIELD_START;
        $physicalLine = 1;

        // Byte sets that end a run of "ordinary" bytes in each state.
        // Runs are skipped with strcspn() instead of a per-byte PHP loop;
        // the state machine and its error messages are unchanged.
        $unquotedStops = $this->enclosure . $this->delimiter . "\r\n";
        $quotedStops = $this->enclosure;

        while (!feof($handle)) {
            $buffer = fread($handle, self::SCAN_BUFFER_SIZE);

            if ($buffer === false) {
                throw new CsvFormatException(
                    'Unable to read CSV file.'
                );
            }

            $length = strlen($buffer);

            for ($index = 0; $index < $length; $index++) {
                if ($state === self::UNQUOTED_FIELD) {
                    // Ordinary bytes inside an unquoted field cannot change
                    // the state and contain no line feeds.
                    $index += strcspn($buffer, $unquotedStops, $index);

                    if ($index >= $length) {
                        break;
                    }
                } elseif ($state === self::QUOTED_FIELD) {
                    // Everything up to the next enclosure stays quoted;
                    // only line feeds need counting.
                    $run = strcspn($buffer, $quotedStops, $index);

                    if ($run > 0) {
                        $physicalLine += substr_count($buffer, "\n", $index, $run);
                        $index += $run;
                    }

                    if ($index >= $length) {
                        break;
                    }
                }

                $character = $buffer[$index];

                if ($character === "\n") {
                    $physicalLine++;
                }

                switch ($state) {
                    case self::FIELD_START:
                        if ($character === $this->enclosure) {
                            $state = self::QUOTED_FIELD;
                        } elseif ($character === $this->delimiter) {
                            // Empty field.
                            $state = self::FIELD_START;
                        } elseif ($character === "\n") {
                            $state = self::FIELD_START;
                        } elseif ($character === "\r") {
                            // Allow CRLF record endings.
                            $state = self::FIELD_START;
                        } else {
                            $state = self::UNQUOTED_FIELD;
                        }

                        break;

                    case self::UNQUOTED_FIELD:
                        if ($character === $this->enclosure) {
                            throw new CsvFormatException(
                                "CSV contains an unexpected quote on physical line {$physicalLine}."
                            );
                        }

                        if (
                            $character === $this->delimiter
                            || $character === "\n"
                            || $character === "\r"
                        ) {
                            $state = self::FIELD_START;
                        }

                        break;

                    case self::QUOTED_FIELD:
                        if ($character === $this->enclosure) {
                            $state = self::AFTER_QUOTE;
                        }

                        break;

                    case self::AFTER_QUOTE:
                        if ($character === $this->enclosure) {
                            // Escaped enclosure: "".
                            $state = self::QUOTED_FIELD;
                        } elseif ($character === $this->delimiter) {
                            $state = self::FIELD_START;
                        } elseif (
                            $character === "\n"
                            || $character === "\r"
                        ) {
                            $state = self::FIELD_START;
                        } else {
                            throw new CsvFormatException(
                                "CSV contains unexpected data after a closing quote on physical line {$physicalLine}."
                            );
                        }

                        break;
                }
            }
        }

        if ($state === self::QUOTED_FIELD) {
            throw new CsvFormatException(
                "CSV contains an unterminated quoted field near physical line {$physicalLine}."
            );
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
