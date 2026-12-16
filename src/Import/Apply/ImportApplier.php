<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Apply;

use PDO;
use RuntimeException;
use Throwable;

final readonly class ImportApplier
{
    /**
     * Serializes import apply operations across the application.
     *
     * PostgreSQL advisory locks are scoped to the current transaction
     * when using pg_advisory_xact_lock().
     */
    private const int APPLY_LOCK_ID = 741852963;

    public function __construct(
        private PDO $connection,
    ) {
    }

    /**
     * Applies the create and update rows belonging to a previewed batch.
     *
     * The operation is atomic: if any database operation fails, all
     * changes made by this apply operation are rolled back.
     *
     * Classifications are refreshed against the current database state
     * before applying changes.
     *
     * @return array{
     *     created: int,
     *     updated: int,
     *     unchanged: int,
     *     skipped: int,
     *     conflicts: int
     * }
     *
     * @throws RuntimeException
     * @throws Throwable
     */
    public function apply(int $batchId): array
    {
        if ($batchId <= 0) {
            throw new RuntimeException(
                'The import batch ID must be greater than zero.'
            );
        }

        if ($this->connection->inTransaction()) {
            throw new RuntimeException(
                'Import apply cannot run inside an existing transaction.'
            );
        }

        $this->refreshPlannerStatistics();

        $this->connection->beginTransaction();

        try {
            $this->acquireApplyLock();
            $this->lockPreviewedBatch($batchId);
            $this->markBatchApplying($batchId);

            $this->refreshDatabaseClassifications($batchId);

            $this->insertMissingPeople($batchId);
            $this->insertMissingCourses($batchId);

            $applied = $this->applyEnrolments($batchId);

            $this->markApplyTimeStaleRows($batchId);

            $result = [
                'created' => $applied['created'],
                'updated' => $applied['updated'],
                'unchanged' => $this->countRows($batchId, 'unchanged'),
                'skipped' => $this->countRows($batchId, 'skip'),
                'conflicts' => $this->countRows($batchId, 'conflict'),
            ];

            $this->completeBatch($batchId, $result);

            $this->connection->commit();

            return $result;
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * Refreshes import_rows statistics before the apply transaction starts.
     *
     * The batch was committed by an earlier preview, usually seconds ago,
     * so autovacuum has rarely analysed it yet and the planner would
     * estimate about one row for the whole batch. ANALYZE runs in its own
     * short autocommit transaction here, so its SHARE UPDATE EXCLUSIVE
     * lock is released immediately instead of being held for the whole
     * apply. It samples a fixed number of rows, so its cost does not grow
     * with the batch size.
     */
    private function refreshPlannerStatistics(): void
    {
        $this->connection->exec('ANALYZE import_rows');
    }

    /**
     * Acquires a global transaction-level lock for import application.
     */
    private function acquireApplyLock(): void
    {
        $statement = $this->connection->prepare(
            'SELECT pg_advisory_xact_lock(:lock_id)'
        );

        $statement->execute([
            'lock_id' => self::APPLY_LOCK_ID,
        ]);
    }

    /**
     * Locks the batch and verifies that it is ready to apply.
     *
     * @throws RuntimeException
     */
    private function lockPreviewedBatch(int $batchId): void
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
                SELECT status
                FROM import_batches
                WHERE id = :batch_id
                FOR UPDATE
                SQL
        );

        $statement->execute([
            'batch_id' => $batchId,
        ]);

        $status = $statement->fetchColumn();

        if ($status === false) {
            throw new RuntimeException(
                "Import batch {$batchId} was not found."
            );
        }

        if ($status !== 'previewed') {
            throw new RuntimeException(
                "Import batch {$batchId} cannot be applied. "
                . "Current status: {$status}."
            );
        }
    }

    private function markBatchApplying(int $batchId): void
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
                UPDATE import_batches
                SET status = 'applying'
                WHERE id = :batch_id
                SQL
        );

        $statement->execute([
            'batch_id' => $batchId,
        ]);
    }

    /**
     * Recalculates database-dependent classifications immediately
     * before applying the batch.
     *
     * In-file validation, duplicate and role-conflict classifications
     * are preserved.
     *
     * @throws \PDOException
     */
    private function refreshDatabaseClassifications(int $batchId): void
    {
        $sql = <<<'SQL'
            UPDATE import_rows AS staged
            SET
                action = CASE
                    WHEN enrolment.person_id IS NULL
                        THEN 'create'

                    WHEN staged.source_updated_at
                         < enrolment.source_updated_at
                        THEN 'skip'

                    WHEN (
                        enrolment.role,
                        enrolment.starts_at,
                        enrolment.ends_at,
                        enrolment.status,
                        enrolment.source_updated_at
                    ) IS DISTINCT FROM (
                        staged.role,
                        staged.starts_at,
                        staged.ends_at,
                        staged.status,
                        staged.source_updated_at
                    )
                        THEN 'update'

                    ELSE 'unchanged'
                END,
                reason = CASE
                    WHEN enrolment.person_id IS NOT NULL
                     AND staged.source_updated_at
                         < enrolment.source_updated_at
                        THEN 'stale_source'

                    ELSE 'ok'
                END
            FROM (
                SELECT
                    staged_row.id,
                    person.id AS person_id,
                    course.id AS course_id
                FROM import_rows AS staged_row
                LEFT JOIN people AS person
                    ON person.email_normalized =
                       staged_row.normalized_email
                LEFT JOIN courses AS course
                    ON course.course_code = staged_row.course_code
                WHERE staged_row.batch_id = :batch_id
                  AND staged_row.action IN (
                      'create',
                      'update',
                      'unchanged'
                  )
            ) AS existing
            LEFT JOIN enrolments AS enrolment
                ON enrolment.person_id = existing.person_id
               AND enrolment.course_id = existing.course_id
            WHERE staged.id = existing.id
              -- Rewrite only rows whose classification actually changes.
              -- Writing identical values would still create a new row
              -- version and new entries in every index.
              AND (staged.action, staged.reason) IS DISTINCT FROM (
                  CASE
                      WHEN enrolment.person_id IS NULL
                          THEN 'create'

                      WHEN staged.source_updated_at
                           < enrolment.source_updated_at
                          THEN 'skip'

                      WHEN (
                          enrolment.role,
                          enrolment.starts_at,
                          enrolment.ends_at,
                          enrolment.status,
                          enrolment.source_updated_at
                      ) IS DISTINCT FROM (
                          staged.role,
                          staged.starts_at,
                          staged.ends_at,
                          staged.status,
                          staged.source_updated_at
                      )
                          THEN 'update'

                      ELSE 'unchanged'
                  END,
                  CASE
                      WHEN enrolment.person_id IS NOT NULL
                       AND staged.source_updated_at
                           < enrolment.source_updated_at
                          THEN 'stale_source'

                      ELSE 'ok'
                  END
              )
            SQL;

        $statement = $this->connection->prepare($sql);

        $statement->execute([
            'batch_id' => $batchId,
        ]);
    }

    /**
     * Inserts people that do not already exist.
     *
     * When multiple rows introduce the same email, the earliest CSV
     * occurrence supplies the initial display name.
     *
     * Normalized names are stored inside the raw_row JSONB column.
     * Existing people's names are not changed by this operation.
     */
    private function insertMissingPeople(int $batchId): void
    {
        $sql = <<<'SQL'
            INSERT INTO people (
                email_normalized,
                first_name,
                last_name
            )
            SELECT DISTINCT ON (normalized_email)
                normalized_email,
                raw_row->>'first_name',
                raw_row->>'last_name'
            FROM import_rows
            WHERE batch_id = :batch_id
              AND action IN ('create', 'update')
              AND normalized_email IS NOT NULL
            ORDER BY normalized_email, line_number
            ON CONFLICT (email_normalized) DO NOTHING
            SQL;

        $statement = $this->connection->prepare($sql);

        $statement->execute([
            'batch_id' => $batchId,
        ]);
    }

    /**
     * Inserts courses that do not already exist.
     */
    private function insertMissingCourses(int $batchId): void
    {
        $sql = <<<'SQL'
            INSERT INTO courses (course_code)
            SELECT DISTINCT course_code
            FROM import_rows
            WHERE batch_id = :batch_id
              AND action IN ('create', 'update')
              AND course_code IS NOT NULL
            ON CONFLICT (course_code) DO NOTHING
            SQL;

        $statement = $this->connection->prepare($sql);

        $statement->execute([
            'batch_id' => $batchId,
        ]);
    }

    /**
     * Applies staged enrolments using a set-based upsert.
     *
     * The WHERE condition prevents an older source timestamp from
     * overwriting a newer stored timestamp.
     *
     * @return array{
     *     created: int,
     *     updated: int
     * }
     */
    private function applyEnrolments(int $batchId): array
    {
        // The upsert result is aggregated in SQL. Returning one row per
        // enrolment would make libpq buffer the whole result set in the
        // PHP process (outside memory_limit accounting) before the first
        // fetch: tens of MB at 2M rows.
        $sql = <<<'SQL'
            WITH upserted AS (
            INSERT INTO enrolments (
                person_id,
                course_id,
                role,
                starts_at,
                ends_at,
                status,
                source_updated_at
            )
            SELECT
                person.id,
                course.id,
                staged.role,
                staged.starts_at,
                staged.ends_at,
                staged.status,
                staged.source_updated_at
            FROM import_rows AS staged
            INNER JOIN people AS person
                ON person.email_normalized = staged.normalized_email
            INNER JOIN courses AS course
                ON course.course_code = staged.course_code
            WHERE staged.batch_id = :batch_id
              AND staged.action IN ('create', 'update')
            ORDER BY staged.line_number
            ON CONFLICT (person_id, course_id)
            DO UPDATE SET
                role = EXCLUDED.role,
                starts_at = EXCLUDED.starts_at,
                ends_at = EXCLUDED.ends_at,
                status = EXCLUDED.status,
                source_updated_at = EXCLUDED.source_updated_at,
                updated_at = NOW()
            WHERE EXCLUDED.source_updated_at >=
                  enrolments.source_updated_at
              AND (
                  enrolments.role,
                  enrolments.starts_at,
                  enrolments.ends_at,
                  enrolments.status,
                  enrolments.source_updated_at
              ) IS DISTINCT FROM (
                  EXCLUDED.role,
                  EXCLUDED.starts_at,
                  EXCLUDED.ends_at,
                  EXCLUDED.status,
                  EXCLUDED.source_updated_at
              )
            RETURNING (xmax = 0) AS was_inserted
            )
            SELECT
                COUNT(*) FILTER (WHERE was_inserted) AS created,
                COUNT(*) FILTER (WHERE NOT was_inserted) AS updated
            FROM upserted
            SQL;

        $statement = $this->connection->prepare($sql);

        $statement->execute([
            'batch_id' => $batchId,
        ]);

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        if ($row === false) {
            throw new RuntimeException(
                'Unable to read the enrolment upsert result.'
            );
        }

        return [
            'created' => (int) $row['created'],
            'updated' => (int) $row['updated'],
        ];
    }

    /**
     * Marks candidates as stale if a newer database version appeared
     * while the upsert was running.
     *
     * This is a final safeguard for writers that do not use the
     * application's advisory lock.
     */
    private function markApplyTimeStaleRows(int $batchId): void
    {
        $sql = <<<'SQL'
            UPDATE import_rows AS staged
            SET
                action = 'skip',
                reason = 'stale_source'
            FROM people AS person,
                 courses AS course,
                 enrolments AS enrolment
            WHERE staged.batch_id = :batch_id
              AND staged.action IN ('create', 'update')
              AND person.email_normalized = staged.normalized_email
              AND course.course_code = staged.course_code
              AND enrolment.person_id = person.id
              AND enrolment.course_id = course.id
              AND staged.source_updated_at < enrolment.source_updated_at
            SQL;

        $statement = $this->connection->prepare($sql);

        $statement->execute([
            'batch_id' => $batchId,
        ]);
    }

    /**
     * Counts staged rows for a particular classification action.
     */
    private function countRows(int $batchId, string $action): int
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
                SELECT COUNT(*)
                FROM import_rows
                WHERE batch_id = :batch_id
                  AND action = :action
                SQL
        );

        $statement->execute([
            'batch_id' => $batchId,
            'action' => $action,
        ]);

        return (int) $statement->fetchColumn();
    }

    /**
     * Stores the final batch status and result counts.
     *
     * @param array{
     *     created: int,
     *     updated: int,
     *     unchanged: int,
     *     skipped: int,
     *     conflicts: int
     * } $result
     */
    private function completeBatch(int $batchId, array $result): void
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
                UPDATE import_batches
                SET
                    status = 'completed',
                    created_rows = :created,
                    updated_rows = :updated,
                    unchanged_rows = :unchanged,
                    skipped_rows = :skipped,
                    conflict_rows = :conflicts,
                    completed_at = NOW()
                WHERE id = :batch_id
                SQL
        );

        $statement->execute([
            'created' => $result['created'],
            'updated' => $result['updated'],
            'unchanged' => $result['unchanged'],
            'skipped' => $result['skipped'],
            'conflicts' => $result['conflicts'],
            'batch_id' => $batchId,
        ]);
    }
}
