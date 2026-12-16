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

        $initialHash = hash_file('sha256', $filePath);

        if ($initialHash === false) {
            throw new RuntimeException(
                'Unable to calculate the CSV file checksum.'
            );
        }

        $previewStartedAt = hrtime(true);

        error_log(sprintf(
            '[IMPORT] Preview request started | file=%s | size=%.2f MB',
            $filename,
            filesize($filePath) / 1024 / 1024,
        ));

        $this->connection->beginTransaction();

        try {
            $batchStartedAt = hrtime(true);
            $batchId = $this->createBatch($filename, $initialHash);

            $this->logStage(
                $batchId,
                'Batch created',
                $batchStartedAt,
                $previewStartedAt,
            );

            // Rows are staged and classified in a session-local temporary
            // table (see TemporaryImportRows) and written to the permanent
            // import_rows table once, already classified.
            $permanentTable = TemporaryImportRows::resolvePermanentTable(
                $this->connection
            );
            TemporaryImportRows::create($this->connection);

            $stageStartedAt = hrtime(true);
            $totalRows = $this->stageRows(
                $batchId,
                $filePath,
                $previewStartedAt,
            );

            $this->logStage(
                $batchId,
                sprintf('Staging completed (%d rows)', $totalRows),
                $stageStartedAt,
                $previewStartedAt,
            );

            if ($totalRows === 0) {
                throw new RuntimeException(
                    'The CSV file contains no data records.'
                );
            }

            // Fresh statistics keep the classification plans linear.
            TemporaryImportRows::analyze($this->connection);

            $hashStartedAt = hrtime(true);
            $finalHash = hash_file('sha256', $filePath);

            $this->logStage(
                $batchId,
                'Final checksum completed',
                $hashStartedAt,
                $previewStartedAt,
            );

            if ($finalHash === false || !hash_equals($initialHash, $finalHash)) {
                throw new RuntimeException(
                    'The CSV file changed while it was being processed. Please retry.'
                );
            }

            $classificationStartedAt = hrtime(true);

            // Diagnostics are disabled by default. Enable them explicitly
            // with IMPORT_CLASSIFIER_DIAGNOSTICS=1 in the API environment.
            $classifierDiagnostics = filter_var(
                getenv('IMPORT_CLASSIFIER_DIAGNOSTICS') ?: 'false',
                FILTER_VALIDATE_BOOL,
            );

            $this->inFileClassifier->classify(
                $batchId,
                $classifierDiagnostics,
            );

            $this->logStage(
                $batchId,
                'In-file classification completed',
                $classificationStartedAt,
                $previewStartedAt,
            );

            $diffStartedAt = hrtime(true);

            $this->databaseDiffEngine->classify($batchId);

            $this->logStage(
                $batchId,
                'Database diff classification completed',
                $diffStartedAt,
                $previewStartedAt,
            );

            $summaryStartedAt = hrtime(true);
            $summary = $this->countClassifications($batchId);

            $persistStartedAt = hrtime(true);
            $persistedRows = TemporaryImportRows::persistTo(
                $this->connection,
                $permanentTable,
            );

            if ($persistedRows !== $totalRows) {
                throw new RuntimeException(
                    sprintf(
                        'Import preview row count mismatch. Staged: %d, persisted: %d.',
                        $totalRows,
                        $persistedRows,
                    )
                );
            }

            $this->logStage(
                $batchId,
                sprintf('Classified rows persisted (%d rows)', $persistedRows),
                $persistStartedAt,
                $previewStartedAt,
            );

            $this->markBatchPreviewed(
                $batchId,
                $totalRows,
                $summary
            );

            $this->logStage(
                $batchId,
                'Summary and batch update completed',
                $summaryStartedAt,
                $previewStartedAt,
            );

            $this->connection->commit();

            $this->logStage(
                $batchId,
                'Preview committed',
                $previewStartedAt,
                $previewStartedAt,
            );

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
            error_log(sprintf(
                '[IMPORT:%s] Preview failed after %.3f sec | error=%s: %s',
                isset($batchId) ? (string) $batchId : 'not-created',
                (hrtime(true) - $previewStartedAt) / 1_000_000_000,
                $exception::class,
                $exception->getMessage(),
            ));

            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();

                error_log(sprintf(
                    '[IMPORT:%s] Transaction rolled back',
                    isset($batchId) ? (string) $batchId : 'not-created',
                ));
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
        int $previewStartedAt,
    ): int {
        $writer = new StagingRowWriter(
            $this->connection,
            'import_rows',
            self::STAGING_COLUMNS,
        );
        $totalRows = 0;
        $lastProgressLogAt = hrtime(true);
        $lastLoggedRows = 0;

        error_log(sprintf(
            '[IMPORT:%d] Staging started',
            $batchId,
        ));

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

            // Values follow the order of STAGING_COLUMNS.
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

                $writer->add([
                    $batchId,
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
                    $batchId,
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
                    $this->getReasonValue($validation->reason),
                    $this->encodeJson([
                        'message' => $validation->details,
                    ]),
                ]);
            }

            // Log progress every 10,000 CSV data rows without logging each insert.
            if ($totalRows - $lastLoggedRows >= 10_000) {
                $now = hrtime(true);

                error_log(sprintf(
                    '[IMPORT:%d] Staging progress: read=%d | inserted=%d | elapsed=%.3f sec | PHP memory=%.2f MB | peak=%.2f MB',
                    $batchId,
                    $totalRows,
                    $writer->written(),
                    ($now - $previewStartedAt) / 1_000_000_000,
                    memory_get_usage(true) / 1024 / 1024,
                    memory_get_peak_usage(true) / 1024 / 1024,
                ));

                $lastLoggedRows = $totalRows;
                $lastProgressLogAt = $now;
            }
        }

        $writer->flush();

        error_log(sprintf(
            '[IMPORT:%d] Staging loop finished: read=%d | inserted=%d | last_progress_gap=%.3f sec',
            $batchId,
            $totalRows,
            $writer->written(),
            (hrtime(true) - $lastProgressLogAt) / 1_000_000_000,
        ));

        return $totalRows;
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

    private function logStage(
        int $batchId,
        string $stage,
        int $stageStartedAt,
        int $previewStartedAt,
    ): void {
        error_log(sprintf(
            '[IMPORT:%d] %s | stage=%.3f sec | total=%.3f sec | PHP memory=%.2f MB | peak=%.2f MB',
            $batchId,
            $stage,
            (hrtime(true) - $stageStartedAt) / 1_000_000_000,
            (hrtime(true) - $previewStartedAt) / 1_000_000_000,
            memory_get_usage(true) / 1024 / 1024,
            memory_get_peak_usage(true) / 1024 / 1024,
        ));
    }
}
