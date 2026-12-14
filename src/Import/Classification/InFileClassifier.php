<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Classification;

use PDO;

final readonly class InFileClassifier
{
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
     */
    public function classify(int $batchId): void
    {
        if ($batchId <= 0) {
            throw new \InvalidArgumentException(
                'The import batch ID must be greater than zero.'
            );
        }

        $this->markValidRows($batchId);
        $this->markRoleConflicts($batchId);
        $this->markDuplicates($batchId);
    }

    private function markValidRows(int $batchId): void
    {
        $sql = <<<'SQL'
            UPDATE import_rows
            SET reason = 'ok'
            WHERE batch_id = :batch_id
              AND action IS NULL
              AND reason IS NULL
            SQL;

        $statement = $this->connection->prepare($sql);
        $statement->execute([
            'batch_id' => $batchId,
        ]);
    }

    private function markRoleConflicts(int $batchId): void
    {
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

        $statement = $this->connection->prepare($sql);
        $statement->execute([
            'group_batch_id' => $batchId,
            'target_batch_id' => $batchId,
        ]);
    }

    private function markDuplicates(int $batchId): void
    {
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

        $statement = $this->connection->prepare($sql);
        $statement->execute([
            'batch_id' => $batchId,
            'target_batch_id' => $batchId,
        ]);
    }
}
