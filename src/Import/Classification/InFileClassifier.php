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

        $this->markValidRows($batchId, $diagnostics);
        $this->markRoleConflicts($batchId, $diagnostics);
        $this->markDuplicates($batchId, $diagnostics);
    }

    private function markValidRows(
        int $batchId,
        bool $diagnostics,
    ): void {
        $sql = <<<'SQL'
            UPDATE import_rows
            SET reason = 'ok'
            WHERE batch_id = :batch_id
              AND action IS NULL
              AND reason IS NULL
            SQL;

        $this->executeClassification(
            'markValidRows',
            $sql,
            ['batch_id' => $batchId],
            $diagnostics,
        );
    }

    private function markRoleConflicts(
        int $batchId,
        bool $diagnostics,
    ): void {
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
                HAVING COUNT(DISTINCT role) > 1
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
     * Executes a classification statement, optionally capturing its
     * PostgreSQL execution plan before performing the real statement.
     *
     * EXPLAIN ANALYZE executes UPDATE statements. The savepoint ensures
     * those diagnostic changes are rolled back before the real execution.
     *
     * @param array<string, int> $parameters
     */
    private function executeClassification(
        string $operation,
        string $sql,
        array $parameters,
        bool $diagnostics,
    ): void {
        if (!$diagnostics) {
            $statement = $this->connection->prepare($sql);
            $statement->execute($parameters);

            return;
        }

        $this->connection->exec(
            'SAVEPOINT ' . self::DIAGNOSTIC_SAVEPOINT
        );

        try {
            $explainSql = sprintf(
                'EXPLAIN (ANALYZE, BUFFERS, VERBOSE, WAL, SETTINGS, FORMAT TEXT) %s',
                $sql,
            );

            $statement = $this->connection->prepare($explainSql);
            $statement->execute($parameters);

            $planRows = $statement->fetchAll(PDO::FETCH_COLUMN);
            $statement->closeCursor();

            $this->connection->exec(
                'ROLLBACK TO SAVEPOINT ' . self::DIAGNOSTIC_SAVEPOINT
            );

            $this->connection->exec(
                'RELEASE SAVEPOINT ' . self::DIAGNOSTIC_SAVEPOINT
            );

            error_log(
                sprintf(
                    "\n========== PostgreSQL plan: %s ==========\n%s\n========== End plan: %s ==========",
                    $operation,
                    implode(PHP_EOL, array_map('strval', $planRows)),
                    $operation,
                )
            );
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->exec(
                    'ROLLBACK TO SAVEPOINT ' . self::DIAGNOSTIC_SAVEPOINT
                );

                $this->connection->exec(
                    'RELEASE SAVEPOINT ' . self::DIAGNOSTIC_SAVEPOINT
                );
            }

            throw $exception;
        }

        // Execute the actual classification statement after diagnostics.
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
    }
}
