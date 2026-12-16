<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Classification;

use PDO;
use Throwable;

final readonly class InFileClassifier
{
    private const string DIAGNOSTIC_SAVEPOINT = 'classifier_diagnostic';

    public function __construct(
        private PDO $connection,
    ) {
    }

    /**
     * Classifies valid rows already staged for an import batch.
     *
     * The caller must wrap staging and classification in a transaction.
     *
     * Invalid rows must already have a non-null action and reason.
     *
     * @throws \InvalidArgumentException
     * @throws \PDOException
     * @throws Throwable
     */
    public function classify(
        int $batchId,
        bool $diagnostics = false,
    ): void {
        if ($batchId <= 0) {
            throw new \InvalidArgumentException(
                'The import batch ID must be greater than zero.'
            );
        }

        $startedAt = hrtime(true);

        if ($diagnostics) {
            error_log(sprintf(
                '[InFileClassifier] Started batch_id=%d diagnostics=enabled',
                $batchId,
            ));
        }

        try {
            // Valid rows are staged with reason='ok' by ImportPreviewService.
            $this->markRoleConflicts($batchId, $diagnostics);
            $this->markDuplicates($batchId, $diagnostics);

            if ($diagnostics) {
                error_log(sprintf(
                    '[InFileClassifier] Completed batch_id=%d total_ms=%.2f',
                    $batchId,
                    (hrtime(true) - $startedAt) / 1_000_000,
                ));
            }
        } catch (Throwable $exception) {
            if ($diagnostics) {
                error_log(sprintf(
                    '[InFileClassifier] Failed batch_id=%d elapsed_ms=%.2f exception=%s message=%s',
                    $batchId,
                    (hrtime(true) - $startedAt) / 1_000_000,
                    $exception::class,
                    $exception->getMessage(),
                ));
            }

            throw $exception;
        }
    }

    private function markRoleConflicts(
        int $batchId,
        bool $diagnostics,
    ): void {
        // The matching partial index is:
        // (batch_id, normalized_email, course_code, role)
        // WHERE action IS NULL AND reason = 'ok'
        //   AND normalized_email/course_code/role IS NOT NULL.
        //
        // MIN(role) <> MAX(role) is equivalent to COUNT(DISTINCT role) > 1
        // here because role is filtered to non-NULL values.
        $sql = <<<'SQL'
            WITH conflicting_groups AS (
                SELECT
                    normalized_email,
                    course_code
                FROM import_rows
                WHERE batch_id = :group_batch_id
                  AND action IS NULL
                  AND reason = 'ok'
                  AND normalized_email IS NOT NULL
                  AND course_code IS NOT NULL
                  AND role IS NOT NULL
                GROUP BY normalized_email, course_code
                HAVING MIN(role) <> MAX(role)
            )
            UPDATE import_rows AS staged
            SET
                action = 'conflict',
                reason = 'role_conflict_in_file'
            FROM conflicting_groups AS conflicts
            WHERE staged.batch_id = :target_batch_id
              AND staged.action IS NULL
              AND staged.reason = 'ok'
              AND staged.normalized_email = conflicts.normalized_email
              AND staged.course_code = conflicts.course_code
            SQL;

        $this->executeClassification(
            'markRoleConflicts',
            $sql,
            [
                'group_batch_id' => $batchId,
                'target_batch_id' => $batchId,
            ],
            $diagnostics,
        );
    }

    private function markDuplicates(
        int $batchId,
        bool $diagnostics,
    ): void {
        $sql = <<<'SQL'
            WITH ranked_rows AS (
                SELECT
                    line_number,
                    ROW_NUMBER() OVER (
                        PARTITION BY
                            normalized_email,
                            course_code,
                            role
                        ORDER BY line_number ASC
                    ) AS occurrence_number,
                    FIRST_VALUE(source_updated_at) OVER (
                        PARTITION BY
                            normalized_email,
                            course_code,
                            role
                        ORDER BY line_number ASC
                        ROWS BETWEEN UNBOUNDED PRECEDING
                            AND UNBOUNDED FOLLOWING
                    ) AS first_source_updated_at
                FROM import_rows
                WHERE batch_id = :batch_id
                  AND action IS NULL
                  AND reason = 'ok'
                  AND normalized_email IS NOT NULL
                  AND course_code IS NOT NULL
                  AND role IS NOT NULL
                  AND source_updated_at IS NOT NULL
            )
            UPDATE import_rows AS staged
            SET
                action = 'skip',
                reason = CASE
                    WHEN ranked.first_source_updated_at
                         > staged.source_updated_at
                    THEN 'stale_source'
                    ELSE 'duplicate_in_file'
                END
            FROM ranked_rows AS ranked
            WHERE staged.batch_id = :target_batch_id
              AND staged.line_number = ranked.line_number
              AND ranked.occurrence_number > 1
              AND staged.action IS NULL
              AND staged.reason = 'ok'
            SQL;

        $this->executeClassification(
            'markDuplicates',
            $sql,
            [
                'batch_id' => $batchId,
                'target_batch_id' => $batchId,
            ],
            $diagnostics,
        );
    }

    /**
     * Executes a classification statement.
     *
     * When diagnostics are enabled, a non-executing PostgreSQL EXPLAIN
     * captures the estimated query plan before the actual statement runs.
     *
     * EXPLAIN without ANALYZE does not execute the UPDATE.
     *
     * @param array<string, int> $parameters
     */
    private function executeClassification(
        string $operation,
        string $sql,
        array $parameters,
        bool $diagnostics,
    ): void {
        $batchId = (int) (
            $parameters['batch_id']
            ?? $parameters['group_batch_id']
            ?? $parameters['target_batch_id']
            ?? 0
        );

        if ($diagnostics) {
            $this->captureQueryPlan(
                $operation,
                $sql,
                $parameters,
                $batchId,
            );
        }

        // The real classification statement executes exactly once.
        $executionStartedAt = hrtime(true);

        try {
            $statement = $this->connection->prepare($sql);
            $statement->execute($parameters);

            if ($diagnostics) {
                error_log(sprintf(
                    '[InFileClassifier] SQL completed operation=%s batch_id=%d affected_rows=%d elapsed_ms=%.2f',
                    $operation,
                    $batchId,
                    $statement->rowCount(),
                    (hrtime(true) - $executionStartedAt) / 1_000_000,
                ));
            }
        } catch (Throwable $exception) {
            if ($diagnostics) {
                error_log(sprintf(
                    '[InFileClassifier] SQL failed operation=%s batch_id=%d elapsed_ms=%.2f exception=%s message=%s',
                    $operation,
                    $batchId,
                    (hrtime(true) - $executionStartedAt) / 1_000_000,
                    $exception::class,
                    $exception->getMessage(),
                ));
            }

            throw $exception;
        }
    }

    /**
     * Captures the estimated PostgreSQL query plan without executing
     * the classification statement.
     *
     * A savepoint allows the caller's transaction to recover if EXPLAIN
     * fails, because PostgreSQL marks a transaction as failed after an
     * SQL error.
     *
     * Diagnostic failure is logged but does not prevent the real
     * classification statement from being attempted.
     *
     * @param array<string, int> $parameters
     */
    private function captureQueryPlan(
        string $operation,
        string $sql,
        array $parameters,
        int $batchId,
    ): void {
        $diagnosticStartedAt = hrtime(true);

        $this->connection->exec(
            'SAVEPOINT ' . self::DIAGNOSTIC_SAVEPOINT
        );

        try {
            $explainSql = sprintf(
                'EXPLAIN (COSTS, VERBOSE, SETTINGS, FORMAT TEXT) %s',
                $sql,
            );

            $statement = $this->connection->prepare($explainSql);
            $statement->execute($parameters);

            $planRows = $statement->fetchAll(PDO::FETCH_COLUMN);
            $statement->closeCursor();

            $this->connection->exec(
                'RELEASE SAVEPOINT ' . self::DIAGNOSTIC_SAVEPOINT
            );

            error_log(sprintf(
                '[InFileClassifier] EXPLAIN completed operation=%s batch_id=%d elapsed_ms=%.2f',
                $operation,
                $batchId,
                (hrtime(true) - $diagnosticStartedAt) / 1_000_000,
            ));

            error_log(sprintf(
                "\n========== PostgreSQL estimated plan: %s (batch_id=%d) ==========\n%s\n========== End plan: %s ==========",
                $operation,
                $batchId,
                implode(PHP_EOL, array_map('strval', $planRows)),
                $operation,
            ));
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->exec(
                    'ROLLBACK TO SAVEPOINT ' . self::DIAGNOSTIC_SAVEPOINT
                );

                $this->connection->exec(
                    'RELEASE SAVEPOINT ' . self::DIAGNOSTIC_SAVEPOINT
                );
            }

            error_log(sprintf(
                '[InFileClassifier] EXPLAIN failed operation=%s batch_id=%d elapsed_ms=%.2f exception=%s message=%s. Continuing with actual classification.',
                $operation,
                $batchId,
                (hrtime(true) - $diagnosticStartedAt) / 1_000_000,
                $exception::class,
                $exception->getMessage(),
            ));
        }
    }
}
