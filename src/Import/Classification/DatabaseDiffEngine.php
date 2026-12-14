<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Classification;

use PDO;

final readonly class DatabaseDiffEngine
{
    public function __construct(private PDO $connection) {}

    /**
     * Classifies valid, non-conflicting staged rows against existing
     * enrolments in the database.
     *
     * Expected previous state:
     * - Invalid rows already have an action and reason.
     * - In-file conflicts and duplicates are already classified.
     * - Remaining valid rows have action = NULL and reason = 'ok'.
     *
     * This method only classifies rows in import_rows.
     * It does not insert or update people, courses, or enrolments.
     *
     * The caller must execute this method inside the import transaction.
     *
     * @throws \InvalidArgumentException
     * @throws \PDOException
     */
    public function classify(int $batchId): void
    {
        if ($batchId <= 0) {
            throw new \InvalidArgumentException('The import batch ID must be greater than zero.');
        }

        $sql = <<<'SQL'
        UPDATE import_rows AS staged
        SET
            action = diff.action,
            reason = diff.reason
        FROM (
            SELECT
                staged_row.id,
                CASE
                    WHEN enrolment.id IS NULL
                        THEN 'create'

                    WHEN staged_row.source_updated_at
                         < enrolment.source_updated_at
                        THEN 'skip'

                    WHEN (
                        enrolment.role,
                        enrolment.starts_at,
                        enrolment.ends_at,
                        enrolment.status,
                        enrolment.source_updated_at
                    ) IS DISTINCT FROM (
                        staged_row.role,
                        staged_row.starts_at,
                        staged_row.ends_at,
                        staged_row.status,
                        staged_row.source_updated_at
                    )
                        THEN 'update'

                    ELSE 'unchanged'
                END AS action,

                CASE
                    WHEN enrolment.id IS NOT NULL
                     AND staged_row.source_updated_at
                         < enrolment.source_updated_at
                        THEN 'stale_source'

                    ELSE 'ok'
                END AS reason

            FROM import_rows AS staged_row

            LEFT JOIN people AS person
                ON person.email_normalized =
                   staged_row.normalized_email

            LEFT JOIN courses AS course
                ON course.course_code =
                   staged_row.course_code

            LEFT JOIN enrolments AS enrolment
                ON enrolment.person_id = person.id
               AND enrolment.course_id = course.id

            WHERE staged_row.batch_id = :batch_id
              AND staged_row.action IS NULL
              AND staged_row.reason = 'ok'
        ) AS diff

        WHERE staged.id = diff.id
          AND staged.batch_id = :target_batch_id
          AND staged.action IS NULL
        SQL;

        $statement = $this->connection->prepare($sql);

        $statement->execute([
            'batch_id' => $batchId,
            'target_batch_id' => $batchId,
        ]);
    }
}
