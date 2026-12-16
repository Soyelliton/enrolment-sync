<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Preview;

use PDO;
use RuntimeException;

/**
 * Session-local staging table used while a CSV is classified.
 *
 * The table is named import_rows and lives in the session's pg_temp
 * schema, which PostgreSQL searches before any permanent schema. While it
 * exists, unqualified references to import_rows (InFileClassifier and
 * DatabaseDiffEngine) resolve to it, so the existing classification SQL
 * runs unchanged against the temporary copy.
 *
 * Why a temporary table:
 * - Classification rewrites every valid row at least once. On the
 *   permanent table each rewrite is a non-HOT update (action is indexed)
 *   that touches every index and writes WAL. Temporary tables write no
 *   WAL and have no secondary indexes here.
 * - ANALYZE on a temporary table only locks the session's own table, so
 *   concurrent previews never wait for each other's statistics refresh.
 *   ANALYZE on the shared table would hold a SHARE UPDATE EXCLUSIVE lock
 *   until the preview commits, serialising concurrent previews.
 *
 * The table is created inside the caller's transaction with ON COMMIT
 * DROP, so a rollback or commit always removes it.
 */
final class TemporaryImportRows
{
    public const string TABLE = 'import_rows';

    /**
     * Columns copied into the permanent import_rows table.
     */
    private const array PERSISTED_COLUMNS = [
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

    /**
     * Returns the schema-qualified name of the permanent import_rows
     * table. Must be called before create(), while the name still
     * resolves to the permanent table.
     */
    public static function resolvePermanentTable(PDO $connection): string
    {
        $statement = $connection->query(
            <<<'SQL'
                SELECT
                    quote_ident(namespace.nspname)
                    || '.'
                    || quote_ident(class.relname) AS qualified_name,
                    namespace.oid = pg_my_temp_schema() AS is_temporary
                FROM pg_class AS class
                INNER JOIN pg_namespace AS namespace
                    ON namespace.oid = class.relnamespace
                WHERE class.oid = to_regclass('import_rows')
                SQL
        );

        $row = $statement !== false ? $statement->fetch(PDO::FETCH_ASSOC) : false;

        if ($row === false) {
            throw new RuntimeException(
                'The import_rows table does not exist. Run create-schema first.'
            );
        }

        if ($row['is_temporary'] === true || $row['is_temporary'] === 't') {
            throw new RuntimeException(
                'A temporary import_rows table is already active in this session.'
            );
        }

        return (string) $row['qualified_name'];
    }

    /**
     * Creates the temporary staging table inside the current transaction.
     *
     * The table deliberately has no indexes. With current statistics every
     * classification statement uses hash joins and hash aggregates over
     * the whole batch, so indexes are never read; maintaining them only
     * slowed COPY and every classification UPDATE (measured at 2M rows:
     * load 4.2 s -> 2.5 s, diff 40 s -> 20 s without them).
     *
     * Uniqueness is still enforced: identity values are unique by
     * construction, line numbers come from a single CSV pass, and the
     * permanent table's (batch_id, line_number) constraint checks every
     * row when the batch is persisted.
     */
    public static function create(PDO $connection): void
    {
        if (!$connection->inTransaction()) {
            throw new RuntimeException(
                'The temporary staging table must be created inside a transaction.'
            );
        }

        $connection->exec(
            <<<'SQL'
                CREATE TEMPORARY TABLE import_rows (
                    id BIGINT GENERATED ALWAYS AS IDENTITY,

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

                    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
                )
                ON COMMIT DROP
                SQL
        );
    }

    /**
     * Refreshes planner statistics after bulk staging.
     *
     * Without this the planner sees an empty or stale table and estimates
     * about one row for the whole batch. That misestimate is what turned
     * the role-conflict and duplicate UPDATE ... FROM statements into
     * nested loops that re-ran the grouped subquery once per staged row
     * (quadratic time).
     */
    public static function analyze(PDO $connection): void
    {
        $connection->exec('ANALYZE pg_temp.import_rows');
    }

    /**
     * Copies classified rows into the permanent table in CSV order and
     * drops the temporary table so later statements in the transaction
     * see the permanent table again.
     *
     * @return int Number of rows written.
     */
    public static function persistTo(
        PDO $connection,
        string $permanentTable,
    ): int {
        $columns = implode(', ', self::PERSISTED_COLUMNS);

        $inserted = $connection->exec(
            "INSERT INTO {$permanentTable} ({$columns})
             SELECT {$columns}
             FROM pg_temp.import_rows
             ORDER BY line_number"
        );

        self::drop($connection);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to persist classified import rows.'
            );
        }

        return $inserted;
    }

    public static function drop(PDO $connection): void
    {
        $connection->exec('DROP TABLE IF EXISTS pg_temp.import_rows');
    }
}
