<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Preview;

use DateTimeInterface;
use EnrolmentSync\Import\Classification\DatabaseDiffEngine;
use EnrolmentSync\Import\Classification\InFileClassifier;
use EnrolmentSync\Import\Csv\CsvReader;
use EnrolmentSync\Import\Validation\RowValidator;
use PDO;
use RuntimeException;
use Throwable;

final readonly class DryRunPreviewService
{
    private const int TEMP_BATCH_ID = 1;

    private const int INSERT_BATCH_SIZE = 250;

    public function __construct(
        private PDO $connection,
        private CsvReader $csvReader,
        private RowValidator $rowValidator,
        private InFileClassifier $inFileClassifier,
        private DatabaseDiffEngine $databaseDiffEngine,
    ) {
    }

    /**
     * Classifies a CSV without persisting changes to permanent tables.
     *
     * Each classified row is passed to the callback as:
     *
     * [
     *     'line' => 1,
     *     'action' => 'create',
     *     'reason' => 'ok',
     * ]
     *
     * The callback is invoked while the temporary staging table exists.
     *
     * @param callable(array{line: int, action: string, reason: string}): void $onRow
     *
     * @return array{
     *     filename: string,
     *     file_sha256: string,
     *     total_rows: int,
     *     created: int,
     *     updated: int,
     *     unchanged: int,
     *     skipped: int,
     *     conflicts: int
     * }
     *
     * @throws Throwable
     */
    public function preview(
        string $filePath,
        callable $onRow,
    ): array {
        if ($this->connection->inTransaction()) {
            throw new RuntimeException(
                'Dry-run preview cannot run inside an existing transaction.'
            );
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException(
                "CSV file does not exist or is not readable: {$filePath}"
            );
        }

        $filename = basename($filePath);

        if ($filename === '' || strlen($filename) > 255) {
            throw new RuntimeException(
                'The CSV filename must contain between 1 and 255 bytes.'
            );
        }

        $fileHash = hash_file('sha256', $filePath);

        if ($fileHash === false) {
            throw new RuntimeException(
                'Unable to calculate the CSV file checksum.'
            );
        }

        $this->connection->beginTransaction();

        try {
            $this->createTemporaryImportRowsTable();

            $totalRows = $this->stageRows($filePath);

            if ($totalRows === 0) {
                throw new RuntimeException(
                    'The CSV file contains no data rows.'
                );
            }

            $this->inFileClassifier->classify(
                self::TEMP_BATCH_ID,
                diagnostics: true,
            );

            $this->databaseDiffEngine->classify(
                self::TEMP_BATCH_ID
            );

            $summary = $this->countClassifications();

            $this->streamClassifiedRows($onRow);

            $currentFileHash = hash_file('sha256', $filePath);

            if (
                $currentFileHash === false
                || !hash_equals($fileHash, $currentFileHash)
            ) {
                throw new RuntimeException(
                    'The CSV file changed while it was being processed.'
                );
            }

            $this->connection->rollBack();

            return [
                'filename' => $filename,
                'file_sha256' => $fileHash,
                'total_rows' => $totalRows,
                'created' => $summary['created'],
                'updated' => $summary['updated'],
                'unchanged' => $summary['unchanged'],
                'skipped' => $summary['skipped'],
                'conflicts' => $summary['conflicts'],
            ];
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * Creates a session-local table which shadows the permanent import_rows.
     *
     * It intentionally has no foreign key to import_batches.
     */
    private function createTemporaryImportRowsTable(): void
    {
        $this->connection->exec(
            <<<'SQL'
                CREATE TEMPORARY TABLE import_rows (
                    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,

                    batch_id BIGINT NOT NULL,
                    line_number INTEGER NOT NULL,
                    raw_row JSONB NOT NULL,

                    normalized_email VARCHAR(320),
                    course_code VARCHAR(100),
                    role VARCHAR(20),

                    starts_at TIMESTAMPTZ,
                    ends_at TIMESTAMPTZ,
                    status VARCHAR(20),
                    source_updated_at TIMESTAMPTZ,

                    action VARCHAR(20),
                    reason VARCHAR(40),
                    error_details JSONB,

                    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),

                    CONSTRAINT dry_run_import_rows_batch_line_unique
                        UNIQUE (batch_id, line_number)
                )
                ON COMMIT DROP
                SQL
        );
    }

    /**
     * Streams and validates CSV records into bounded insert batches.
     */
    private function stageRows(string $filePath): int
    {
        $buffer = [];
        $totalRows = 0;

        foreach ($this->csvReader->read($filePath) as $record) {
            $totalRows++;

            try {
                $validation = $this->rowValidator->validate($record);
            } catch (\InvalidArgumentException $exception) {
                throw new RuntimeException(
                    sprintf(
                        'Invalid value in CSV row %d: %s',
                        $record->rowNumber,
                        $exception->getMessage()
                    ),
                    previous: $exception,
                );
            }

            $rawRow = $record->values;

            if ($validation->valid) {
                $data = $validation->data;

                if ($data === null) {
                    throw new RuntimeException(
                        "Valid CSV row {$record->rowNumber} has no normalized data."
                    );
                }

                // Preserve normalized names in the staged raw row.
                $rawRow['first_name'] = $data['first_name'];
                $rawRow['last_name'] = $data['last_name'];

                $buffer[] = [
                    'batch_id' => self::TEMP_BATCH_ID,
                    'line_number' => $record->rowNumber,
                    'raw_row' => $this->encodeJson($rawRow),
                    'normalized_email' => $data['email'],
                    'course_code' => $data['course_code'],
                    'role' => $data['role'],
                    'starts_at' => $this->formatTimestamp($data['starts_at']),
                    'ends_at' => $this->formatTimestamp($data['ends_at']),
                    'status' => $data['status'],
                    'source_updated_at' => $this->formatTimestamp(
                        $data['source_updated_at']
                    ),
                    'action' => null,
                    'reason' => null,
                    'error_details' => null,
                ];
            } else {
                $buffer[] = [
                    'batch_id' => self::TEMP_BATCH_ID,
                    'line_number' => $record->rowNumber,
                    'raw_row' => $this->encodeJson($rawRow),
                    'normalized_email' => null,
                    'course_code' => null,
                    'role' => null,
                    'starts_at' => null,
                    'ends_at' => null,
                    'status' => null,
                    'source_updated_at' => null,
                    'action' => 'skip',
                    'reason' => $validation->reason->value,
                    'error_details' => $this->encodeJson([
                        'message' => $validation->details,
                    ]),
                ];
            }

            if (count($buffer) >= self::INSERT_BATCH_SIZE) {
                $this->insertRows($buffer);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            $this->insertRows($buffer);
        }

        // Temporary performance experiment: support classification queries.
        $this->connection->exec(
            'CREATE INDEX idx_dry_run_import_rows_identity
            ON import_rows (
                batch_id,
                normalized_email,
                course_code,
                role,
                line_number
            )'
        );

        // Refresh planner statistics after bulk staging.
        $this->connection->exec('ANALYZE import_rows');

        return $totalRows;
    }

    /**
     * Inserts a bounded batch of temporary staging rows.
     *
     * @param array<int, array<string, int|string|null>> $rows
     */
    private function insertRows(array $rows): void
    {
        $columns = [
            'batch_id',
            'line_number',
            'raw_row',
            'normalized_email',
            'course_code',
            'role',
            'starts_at',
            'ends_at',
            'status',
            'source_updated_at',
            'action',
            'reason',
            'error_details',
        ];

        $values = [];
        $parameters = [];

        foreach ($rows as $rowIndex => $row) {
            $placeholders = [];

            foreach ($columns as $columnIndex => $column) {
                $parameter = "p_{$rowIndex}_{$columnIndex}";

                $placeholders[] = ':' . $parameter;
                $parameters[$parameter] = $row[$column];
            }

            $placeholders[2] =
                'CAST(' . $placeholders[2] . ' AS jsonb)';

            $placeholders[12] =
                'CAST(' . $placeholders[12] . ' AS jsonb)';

            $values[] = '(' . implode(', ', $placeholders) . ')';
        }

        $sql = sprintf(
            'INSERT INTO import_rows (%s) VALUES %s',
            implode(', ', $columns),
            implode(', ', $values)
        );

        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
    }

    /**
     * Counts classifications without loading individual rows into PHP.
     *
     * @return array{
     *     created: int,
     *     updated: int,
     *     unchanged: int,
     *     skipped: int,
     *     conflicts: int
     * }
     */
    private function countClassifications(): array
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
                SELECT
                    COUNT(*) FILTER (
                        WHERE action = 'create'
                    ) AS created,

                    COUNT(*) FILTER (
                        WHERE action = 'update'
                    ) AS updated,

                    COUNT(*) FILTER (
                        WHERE action = 'unchanged'
                    ) AS unchanged,

                    COUNT(*) FILTER (
                        WHERE action = 'skip'
                    ) AS skipped,

                    COUNT(*) FILTER (
                        WHERE action = 'conflict'
                    ) AS conflicts

                FROM import_rows
                WHERE batch_id = :batch_id
                SQL
        );

        $statement->execute([
            'batch_id' => self::TEMP_BATCH_ID,
        ]);

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            throw new RuntimeException(
                'Unable to count dry-run classifications.'
            );
        }

        return [
            'created' => (int) $row['created'],
            'updated' => (int) $row['updated'],
            'unchanged' => (int) $row['unchanged'],
            'skipped' => (int) $row['skipped'],
            'conflicts' => (int) $row['conflicts'],
        ];
    }

    /**
     * Streams classifications in CSV order.
     *
     * @param callable(array{line: int, action: string, reason: string}): void $onRow
     */
    private function streamClassifiedRows(callable $onRow): void
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
                SELECT
                    line_number,
                    action,
                    reason
                FROM import_rows
                WHERE batch_id = :batch_id
                ORDER BY line_number ASC
                SQL
        );

        $statement->execute([
            'batch_id' => self::TEMP_BATCH_ID,
        ]);

        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            $onRow([
                'line' => (int) $row['line_number'],
                'action' => (string) $row['action'],
                'reason' => (string) $row['reason'],
            ]);
        }

        $statement->closeCursor();
    }

    /**
     * Encodes a value for PostgreSQL JSONB.
     */
    private function encodeJson(array $value): string
    {
        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
            );
        } catch (\JsonException $exception) {
            throw new RuntimeException(
                'Unable to encode a CSV row as JSON.',
                previous: $exception,
            );
        }
    }

    /**
     * Formats normalized timestamps for PostgreSQL.
     */
    private function formatTimestamp(
        DateTimeInterface $dateTime,
    ): string {
        return $dateTime->format('Y-m-d H:i:s.uP');
    }
}
