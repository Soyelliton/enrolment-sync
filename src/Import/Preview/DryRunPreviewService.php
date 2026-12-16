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

    /**
     * Rows fetched per round trip while streaming classifications.
     */
    private const int STREAM_FETCH_SIZE = 10000;

    /**
     * Columns written for each staged row, in value order.
     */
    private const array STAGING_COLUMNS = [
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
            TemporaryImportRows::create($this->connection);

            $totalRows = $this->stageRows($filePath);

            if ($totalRows === 0) {
                throw new RuntimeException(
                    'The CSV file contains no data rows.'
                );
            }

            $this->inFileClassifier->classify(
                self::TEMP_BATCH_ID,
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
     * Streams and validates CSV records into bounded insert batches.
     */
    private function stageRows(string $filePath): int
    {
        $writer = new StagingRowWriter(
            $this->connection,
            TemporaryImportRows::TABLE,
            self::STAGING_COLUMNS,
        );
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

            // Values follow the order of STAGING_COLUMNS.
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

                $writer->add([
                    self::TEMP_BATCH_ID,
                    $record->rowNumber,
                    $this->encodeJson($rawRow),
                    $data['email'],
                    $data['course_code'],
                    $data['role'],
                    $this->formatTimestamp($data['starts_at']),
                    $this->formatTimestamp($data['ends_at']),
                    $data['status'],
                    $this->formatTimestamp($data['source_updated_at']),
                    null,
                    'ok',
                    null,
                ]);
            } else {
                $writer->add([
                    self::TEMP_BATCH_ID,
                    $record->rowNumber,
                    $this->encodeJson($rawRow),
                    null,
                    null,
                    null,
                    null,
                    null,
                    null,
                    null,
                    'skip',
                    $validation->reason->value,
                    $this->encodeJson([
                        'message' => $validation->details,
                    ]),
                ]);
            }
        }

        $writer->flush();

        // Refresh planner statistics after bulk staging.
        TemporaryImportRows::analyze($this->connection);

        return $totalRows;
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
        // A server-side cursor keeps memory bounded: a plain SELECT would
        // make libpq buffer every classified row in the PHP process before
        // the first callback.
        $statement = $this->connection->prepare(
            <<<'SQL'
                DECLARE dry_run_classified_rows NO SCROLL CURSOR FOR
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

        $fetch = $this->connection->prepare(
            'FETCH FORWARD ' . self::STREAM_FETCH_SIZE
            . ' FROM dry_run_classified_rows'
        );

        do {
            $fetch->execute();
            $rows = $fetch->fetchAll(PDO::FETCH_ASSOC);
            $fetch->closeCursor();

            foreach ($rows as $row) {
                $onRow([
                    'line' => (int) $row['line_number'],
                    'action' => (string) $row['action'],
                    'reason' => (string) $row['reason'],
                ]);
            }
        } while (count($rows) === self::STREAM_FETCH_SIZE);

        $this->connection->exec('CLOSE dry_run_classified_rows');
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
