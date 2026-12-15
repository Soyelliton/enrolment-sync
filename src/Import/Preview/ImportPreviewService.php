<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Preview;

use DateTimeInterface;
use EnrolmentSync\Import\Classification\DatabaseDiffEngine;
use EnrolmentSync\Import\Classification\ImportReason;
use EnrolmentSync\Import\Classification\InFileClassifier;
use EnrolmentSync\Import\Csv\CsvReader;
use EnrolmentSync\Import\Validation\RowValidator;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final readonly class ImportPreviewService
{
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
     * Creates a preview for a CSV file without modifying enrolments.
     *
     * @return array{
     *     batch_id: int,
     *     filename: string,
     *     file_sha256: string,
     *     total_rows: int,
     *     created: int,
     *     updated: int,
     *     unchanged: int,
     *     skipped: int,
     *     conflicts: int
     * }
     */
    public function preview(
        string $filePath,
        ?string $originalFilename = null,
    ): array
    {
        if ($this->connection->inTransaction()) {
            throw new RuntimeException(
                'Import preview cannot run inside an existing transaction.'
            );
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException(
                "CSV file does not exist or is not readable: {$filePath}"
            );
        }

        $filename = basename(
            str_replace('\\', '/', $originalFilename ?? $filePath)
        );

        if (
            $filename === ''
            || strlen($filename) > 255
            || preg_match('/[\x00-\x1F\x7F]/', $filename)
        ) {
            throw new RuntimeException(
                'The CSV filename must be valid and contain between 1 and 255 bytes.'
            );
        }

        if ($filename === '' || strlen($filename) > 255) {
            throw new RuntimeException(
                'The CSV filename must contain between 1 and 255 bytes.'
            );
        }

        $initialHash = hash_file('sha256', $filePath);

        if ($initialHash === false) {
            throw new RuntimeException(
                'Unable to calculate the CSV file checksum.'
            );
        }

        $this->connection->beginTransaction();

        try {
            $batchId = $this->createBatch($filename, $initialHash);

            $totalRows = $this->stageRows($batchId, $filePath);

            if ($totalRows === 0) {
                throw new RuntimeException(
                    'The CSV file contains no data records.'
                );
            }

            $finalHash = hash_file('sha256', $filePath);

            if ($finalHash === false || !hash_equals($initialHash, $finalHash)) {
                throw new RuntimeException(
                    'The CSV file changed while it was being processed. Please retry.'
                );
            }

            $this->inFileClassifier->classify($batchId);

            $this->databaseDiffEngine->classify($batchId);

            $summary = $this->countClassifications($batchId);

            $this->markBatchPreviewed(
                $batchId,
                $totalRows,
                $summary
            );

            $this->connection->commit();

            return [
                'batch_id' => $batchId,
                'filename' => $filename,
                'file_sha256' => $initialHash,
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

    private function createBatch(
        string $filename,
        string $fileHash,
    ): int {
        $statement = $this->connection->prepare(
            <<<'SQL'
                INSERT INTO import_batches (
                    original_filename,
                    file_sha256,
                    status
                )
                VALUES (
                    :filename,
                    :file_hash,
                    'pending'
                )
                RETURNING id
                SQL
        );

        $statement->execute([
            'filename' => $filename,
            'file_hash' => $fileHash,
        ]);

        $batchId = $statement->fetchColumn();

        if ($batchId === false) {
            throw new RuntimeException(
                'Unable to create the import batch.'
            );
        }

        return (int) $batchId;
    }

    private function stageRows(
        int $batchId,
        string $filePath,
    ): int {
        $insertBuffer = [];
        $totalRows = 0;

        foreach ($this->csvReader->read($filePath) as $record) {
            $totalRows++;

            try {
                $validation = $this->rowValidator->validate($record);
            } catch (InvalidArgumentException $exception) {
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

                // Preserve normalized display names for the apply stage.
                $rawRow['first_name'] = $data['first_name'];
                $rawRow['last_name'] = $data['last_name'];

                $insertBuffer[] = [
                    'batch_id' => $batchId,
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
                $insertBuffer[] = [
                    'batch_id' => $batchId,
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
                    'reason' => $this->getReasonValue($validation->reason),
                    'error_details' => $this->encodeJson([
                        'message' => $validation->details,
                    ]),
                ];
            }

            if (count($insertBuffer) >= self::INSERT_BATCH_SIZE) {
                $this->insertRows($insertBuffer);
                $insertBuffer = [];
            }
        }

        if ($insertBuffer !== []) {
            $this->insertRows($insertBuffer);
        }

        return $totalRows;
    }

    /**
     * Inserts a bounded batch of staged rows.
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

            $placeholders[2] = 'CAST(' . $placeholders[2] . ' AS jsonb)';
            $placeholders[12] = 'CAST(' . $placeholders[12] . ' AS jsonb)';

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
     * @return array{
     *     created: int,
     *     updated: int,
     *     unchanged: int,
     *     skipped: int,
     *     conflicts: int
     * }
     */
    private function countClassifications(int $batchId): array
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
                SELECT
                    COUNT(*) FILTER (WHERE action = 'create') AS created,
                    COUNT(*) FILTER (WHERE action = 'update') AS updated,
                    COUNT(*) FILTER (WHERE action = 'unchanged') AS unchanged,
                    COUNT(*) FILTER (WHERE action = 'skip') AS skipped,
                    COUNT(*) FILTER (WHERE action = 'conflict') AS conflicts,
                    COUNT(*) FILTER (
                        WHERE action IS NULL
                        OR action NOT IN (
                            'create',
                            'update',
                            'unchanged',
                            'skip',
                            'conflict'
                        )
                    ) AS unclassified,
                    COUNT(*) AS total
                FROM import_rows
                WHERE batch_id = :batch_id
                SQL
        );

        $statement->execute([
            'batch_id' => $batchId,
        ]);

        $result = $statement->fetch(PDO::FETCH_ASSOC);

        if ($result === false) {
            throw new RuntimeException(
                'Unable to retrieve import preview classifications.'
            );
        }

        $summary = [
            'created' => (int) $result['created'],
            'updated' => (int) $result['updated'],
            'unchanged' => (int) $result['unchanged'],
            'skipped' => (int) $result['skipped'],
            'conflicts' => (int) $result['conflicts'],
        ];

        $unclassified = (int) $result['unclassified'];
        $classifiedTotal = array_sum($summary);
        $actualTotal = (int) $result['total'];

        if ($unclassified !== 0 || $classifiedTotal !== $actualTotal) {
            throw new RuntimeException(
                sprintf(
                    'Import classification is incomplete. Total: %d, classified: %d, unclassified: %d.',
                    $actualTotal,
                    $classifiedTotal,
                    $unclassified,
                )
            );
        }

        return $summary;
    }

    /**
     * @param array{
     *     created: int,
     *     updated: int,
     *     unchanged: int,
     *     skipped: int,
     *     conflicts: int
     * } $summary
     */
    private function markBatchPreviewed(
    int $batchId,
    int $totalRows,
    array $summary,
    ): void {
        $classifiedTotal = array_sum($summary);

        if ($classifiedTotal !== $totalRows) {
            throw new RuntimeException(
                sprintf(
                    'Import preview row count mismatch. Staged: %d, classified: %d.',
                    $totalRows,
                    $classifiedTotal,
                )
            );
        }

        $statement = $this->connection->prepare(
            <<<'SQL'
                UPDATE import_batches
                SET
                    status = 'previewed',
                    total_rows = :total_rows,
                    created_rows = :created,
                    updated_rows = :updated,
                    unchanged_rows = :unchanged,
                    skipped_rows = :skipped,
                    conflict_rows = :conflicts
                WHERE id = :batch_id
                SQL
        );

        $statement->execute([
            'total_rows' => $totalRows,
            'created' => $summary['created'],
            'updated' => $summary['updated'],
            'unchanged' => $summary['unchanged'],
            'skipped' => $summary['skipped'],
            'conflicts' => $summary['conflicts'],
            'batch_id' => $batchId,
        ]);

        if ($statement->rowCount() !== 1) {
            throw new RuntimeException(
                'Unable to mark the import batch as previewed.'
            );
        }
    }

    private function formatTimestamp(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!$value instanceof DateTimeInterface) {
            throw new RuntimeException(
                'A validated timestamp must implement DateTimeInterface.'
            );
        }

        return $value->format('Y-m-d H:i:sP');
    }

    private function getReasonValue(ImportReason $reason): string
    {
        if ($reason === ImportReason::OK) {
            throw new RuntimeException(
                'An invalid validation result cannot have the OK reason.'
            );
        }

        return $reason->value;
    }

    /**
     * @param array<string, mixed> $value
     */
    private function encodeJson(array $value): string
    {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );
    }
}
