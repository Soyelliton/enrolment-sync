# Large-import performance audit (200k–2M rows)

This document records the root cause of the 200,000-row preview failure, the changes made, and measured results from 10k to 2M rows. Every number here was measured; tests that were not run are marked.

## 1. Summary

| | Original code | After this change |
|---|---:|---:|
| 10k-row preview | 145.8 s | 0.47 s |
| 200k-row preview + apply | did not finish (cancelled) | 12.7 s |
| 2M-row preview + apply | not runnable | 142.8 s |
| PHP peak memory (allocator), any size | 4 MB | 4 MB |
| PHP process peak RSS, 2M import | — | 37.5 MB |
| PHP process peak RSS, 2M dry-run | 195.7 MB | 47.9 MB |
| API process peak RSS, 2M rejects.csv export | 172 MB | 48 MB |

Classification results are unchanged: per-row output of the original and optimised code is byte-identical at 200k rows, and an independent reference model of the business rules passes against both versions (section 7).

No schema change or migration is required.

## 2. Root cause of the 200k failure

### What happened

Preview stages all rows into `import_rows` and then classifies them **inside the same, still uncommitted transaction**. Nothing refreshed the planner statistics in between:

- Autovacuum cannot analyse rows that belong to an uncommitted transaction, so it never helps here.
- Even on a table with old statistics, a brand-new `batch_id` value is unknown to the planner, so `batch_id = $1` is estimated at about **one row**.

With one-row estimates on both sides, the planner produced this plan for `markRoleConflicts` (captured from the original code's own diagnostics on a 200k batch):

```
Update on import_rows staged
  ->  Nested Loop
        Join Filter: conflicts.normalized_email = staged.normalized_email AND ...
        ->  Index Scan using idx_import_rows_batch_action on import_rows staged   (estimated rows=1, actual 200,000)
        ->  Subquery Scan on conflicts                                          (estimated rows=1)
              ->  GroupAggregate
                    ->  Index Only Scan using idx_import_rows_role_conflict      (re-executed for every outer row)
```

The grouped subquery is the inner side of a nested loop with a plain **join filter**: there is no parameterised index path into an aggregate result, and no Materialize node because the planner believed the inner side returns one row. The whole 200k-row grouping is therefore recomputed for every one of the 200k outer rows: about 4×10¹⁰ index-tuple visits. That is pure CPU work on already-cached pages, which matches the observed symptoms: PostgreSQL at 100% CPU, no wait event, and the API idle.

`markDuplicates` and the database diff had the same misestimate. On a 10k-row file with the original code:

| Statement | Time |
|---|---:|
| Staging | 0.83 s |
| `markRoleConflicts` | 42.3 s |
| `markDuplicates` | 96.0 s |
| Database diff | 6.6 s |
| **Preview total** | **145.8 s** |

Time grows with the square of the row count, so 200k rows would need roughly 400× longer, i.e. hours. A 200k reproduction was cancelled here after about 90 s in `markRoleConflicts` (you observed 22 minutes); the rollback left no rows behind.

### What was *not* the cause

- **The indexes.** The partial index `idx_import_rows_role_conflict` is usable by the query (its predicate matches); the problem was the join strategy, not index choice.
- **The SQL shape.** With fresh statistics the original statements use hash aggregates and hash joins and run in linear time. A window-function rewrite of `markRoleConflicts` produced identical results (same MD5 over all 2M classifications) at the same speed (3.96 s vs 4.10 s at 2M), so the original SQL was kept unchanged.

The dry-run path was already fast because `DryRunPreviewService` runs `ANALYZE` after staging; the persistent preview did not.

## 3. Bottlenecks after the plan fix

Adding only `ANALYZE` after staging makes the import complete, but profiling at 2M rows (with `auto_explain`) showed the next limits:

| Stage at 2M rows (ANALYZE-only fix) | Time | Cause |
|---|---:|---|
| Staging | 78.2 s | PHP parse/validate, 250-row INSERTs with 3,250 bound parameters each |
| Role conflicts + duplicates | 25.5 s | |
| Database diff | 87.0 s | Rewrites 1.68M rows in the permanent table: every update is non-HOT because `action` is indexed, so all 5 indexes and the WAL are written again; checkpoints every 8 s |
| Apply: refresh classifications | 45.8 s | Rewrites the same 1.68M rows again although nothing changed |
| Apply: enrolment upsert | 43.2 s | Inherent work, plus `RETURNING` 1.68M rows into PHP |
| **Preview + apply** | **292.7 s** | PHP process RSS 89 MB (libpq buffering the `RETURNING` rows) |

## 4. Changes

### 4.1 Classify in a session temporary table, write `import_rows` once (`ImportPreviewService`, new `TemporaryImportRows`)

The preview now stages and classifies rows in a temporary table named `import_rows`, then copies the classified rows into the permanent table in one `INSERT … SELECT … ORDER BY line_number`, and drops the temporary table.

- PostgreSQL searches the session's `pg_temp` schema first, so `InFileClassifier` and `DatabaseDiffEngine` run **unchanged** against the temporary copy. The dry-run already used this pattern.
- Temporary tables write no WAL, and the temporary table has no indexes. The classification UPDATEs no longer churn the permanent table's five indexes, and each permanent row is written exactly once, already classified.
- `ANALYZE` runs on the temporary table. That only locks the session's own table. Running `ANALYZE` on the shared table inside the preview transaction would hold a `SHARE UPDATE EXCLUSIVE` lock until commit and serialise concurrent previews.
- The temporary table is created inside the transaction with `ON COMMIT DROP`, so rollback and commit both remove it. Batch creation, checksums, the completeness check, `markBatchPreviewed` and the single transaction are unchanged.
- Rows keep CSV order and identity values are assigned in that order, as before.

Measured on a 2M-row snapshot (each stage in isolation), the temporary table with and without indexes:

| | With PK + unique index | Without indexes (chosen) |
|---|---:|---:|
| Load | 4.2 s | 2.5 s |
| Role conflicts | 4.8 s | 4.3 s |
| Duplicates | 7.9 s | 5.7 s |
| Diff | 40.2 s | 20.0 s |

### 4.2 Stage with `COPY FROM STDIN` (new `StagingRowWriter`)

`StagingRowWriter` replaces the 250-row multi-row INSERTs, each with 3,250 bound parameters and prepared once per batch. It uses pdo_pgsql's built-in `COPY` support (`PDO::pgsqlCopyFromArray`, or `Pdo\Pgsql::copyFromArray` when the connection is a `Pdo\Pgsql`), so no new extension or dependency is needed. It buffers at most 2,000 encoded rows. It escapes backslash, tab, LF and CR and writes `NULL` as `\N`; round-tripping of these values is covered by tests. A failed `COPY` raises `PDOException`, and the caller's transaction rolls back exactly as before.

200k staging: 14.8 s → 7.1 s (together with 4.3: 4.9 s).

### 4.3 PHP CPU in parsing and validation (`CsvReader`, `LocalDateTimeParser`)

- **`CsvReader::validateCsvStructure`**: the same state machine, but runs of ordinary bytes are skipped with `strcspn()` instead of a PHP loop per byte. Error messages and physical line numbers are unchanged. 200k file: 1.39 s → 0.37 s. A fuzz comparison against the original (122,889 inputs, including inputs straddling the 64 KiB read buffer) found 0 differences.
- **`LocalDateTimeParser`**:
  - A bounded memo of input → result (4,096 entries, cleared when full). Course start and end timestamps repeat heavily.
  - The Auckland UTC offsets are cached per wall-clock day, using a window that is a superset of the original ±2 days. Every candidate is still verified by the round trip, so DST gap and overlap rejection is unchanged.
  - A comparison against the original over 2,533,167 inputs (every 15 minutes from 1990 to 2040, plus dense DST windows and invalid values) found 0 differences.

### 4.4 Apply (`ImportApplier`)

- **Planner statistics.** `ANALYZE import_rows` runs in its own short autocommit transaction before the apply transaction, so the lock is not held for the whole apply. The batch was committed only moments earlier and is otherwise unknown to the planner.
- **Refresh rewrites only rows whose classification changes.** The same `CASE` expressions are compared with `IS DISTINCT FROM`. When the database has not changed since the preview, nothing is rewritten. 2M: 45.8 s → about 2 s.
- **Upsert result counted in SQL.** `WITH upserted AS (INSERT … RETURNING (xmax = 0)) SELECT COUNT(*) FILTER (…)` returns one row instead of 1.68M. This removes about 50 MB of libpq buffering from the PHP process at 2M rows; the counts are identical.

Advisory lock, row lock on the batch, source-timestamp guard in `ON CONFLICT … WHERE`, `markApplyTimeStaleRows`, idempotency and atomicity are unchanged.

### 4.5 Dry-run (`DryRunPreviewService`)

- It uses the same `COPY` writer and the same index-free temporary table. The experimental `idx_dry_run_import_rows_identity` index was not used by any hash plan and cost a 2M-row sort, so it was removed.
- Classified rows are streamed through a server-side cursor, `FETCH 10000` at a time, so libpq no longer buffers every row before the first callback. The CLI JSON and text output are byte-identical to the original.

### 4.6 Rejects export (`public/index.php`)

`GET /api/imports/{id}/rejects.csv` now reads rejected rows through a cursor in 5,000-row chunks inside a read-only transaction. The output is byte-identical to the original (53.9 MB, 319,953 lines at 2M), and peak API process RSS falls from 172 MB to 48 MB.

### 4.7 Evaluated and not adopted

| Option | Result | Decision |
|---|---|---|
| `SET LOCAL work_mem` 16/32/64 MB | 2M preview + apply: 141.1 s (default 4 MB), 136.1 s (16 MB), 137.1 s (32 MB), 142.8–150.3 s (64 MB). The PostgreSQL backend peak rose from 286 MB to 366 MB at 32 MB. | Not worth the memory; server default kept |
| `max_wal_size` 4 GB | 162 s vs 159 s at 2M | No Docker configuration change |
| Temporary table `fillfactor` 50/70 | Diff 19.3/18.3 s vs 20.0 s | No meaningful gain |
| `temp_buffers` 256 MB | Within noise | Not needed |
| Window-function role conflicts | Same results, same speed | Original SQL kept |
| `ANALYZE` on the shared `import_rows` inside the preview | Fixes the plans, but holds a lock that serialises concurrent previews | Replaced by the temporary-table `ANALYZE` |

## 5. Benchmarks

**Environment:** 2 vCPU, 8 GB RAM, Ubuntu 24.04, PHP 8.3.6 CLI with `memory_limit=128M`, and a native PostgreSQL 16.15 with default configuration (`shared_buffers` 128 MB, `work_mem` 4 MB, `max_wal_size` 1 GB). Docker was not available in the audit environment, so no container was measured. These are single runs; repeated 2M runs varied by about ±5%.

**Data:** generated with `scripts/generate-benchmark-csv.php`, profile `mixed`: about 2% invalid rows (bad email, missing field, DST gap, ends before start, bad date), 10% in-file duplicates (half with older timestamps), 2% role conflicts, and the remainder unique. Each size was run on an empty database.

### 5.1 After (final code): preview + apply

| Metric | 10k | 200k | 500k | 1M | 2M |
|---|---:|---:|---:|---:|---:|
| CSV size | 1.2 MB | 23.5 MB | 58.8 MB | 117.6 MB | 235.1 MB |
| Staging (parse, validate, COPY) | 0.26 s | 4.93 s | 12.52 s | 24.74 s | 50.26 s |
| Conflict classification | 0.01 s | 0.36 s | 0.87 s | 1.60 s | 3.80 s |
| Duplicate classification | 0.02 s | 0.41 s | 1.14 s | 2.46 s | 5.26 s |
| Database diff | 0.02 s | 0.41 s | 1.69 s | 4.22 s | 11.24 s |
| Persist classified rows | 0.09 s | 1.93 s | 5.33 s | 11.23 s | 23.53 s |
| **Total preview time** | **0.47 s** | **8.90 s** | **23.04 s** | **47.33 s** | **98.63 s** |
| Apply time | 0.25 s | 3.78 s | 10.39 s | 21.39 s | 44.18 s |
| PHP peak memory (`memory_get_peak_usage(true)`) | 4 MB | 4 MB | 4 MB | 4 MB | 4 MB |
| PHP process peak RSS | 37.6 MB | 37.6 MB | 37.5 MB | 37.5 MB | 37.5 MB |
| Container memory | not measured | not measured | not measured | not measured | not measured |
| PostgreSQL backend CPU (preview + apply) | 0.46 s | 7.9 s | 21.4 s | 44.0 s | 92.0 s |
| PostgreSQL backend peak RSS (includes shared buffers) | 55 MB | 232 MB | 255 MB | 264 MB | 287 MB |

Rows at 2M: 1,680,048 created, 235,780 skipped, 84,172 conflicts. Throughput is roughly linear at about 14k rows/s end to end.

### 5.2 Before: original code

| Metric | 10k | 200k | 500k | 1M | 2M |
|---|---:|---:|---:|---:|---:|
| Staging | 0.83 s | 15.4 s | not run | not run | not run |
| Conflict classification | 42.3 s | did not finish (cancelled after about 90 s; 22 min observed by you) | not run | not run | not run |
| Duplicate classification | 96.0 s | not reached | not run | not run | not run |
| Database diff | 6.6 s | not reached | not run | not run | not run |
| Total preview time | 145.8 s | did not finish | not run (quadratic) | not run (quadratic) | not run (quadratic) |
| Apply time | 0.32 s | not reached | not run | not run | not run |
| PHP peak memory | 4 MB | 4 MB | — | — | — |
| PHP process peak RSS | 36.9 MB | 36.6 MB | — | — | — |
| PostgreSQL backend CPU | 143.3 s | 100% for the whole run | — | — | — |

Intermediate measurement for reference, original code plus `ANALYZE` only: 200k preview 19.8 s / apply 8.8 s; 2M preview 195.8 s / apply 96.9 s (292.7 s total, PHP process RSS 89 MB).

### 5.3 Other scenarios (final code)

| Scenario | Result |
|---|---|
| 2M re-import into the 2M database (`variant 2`) | 159 create, 168,135 update, 1,343,772 unchanged, 403,764 skip (including stale vs database), 84,170 conflict. Preview 110.2–119.8 s, apply 14.8–17.9 s (two runs) |
| The same 2M file imported again (idempotency) | 0 create, 0 update, 1,512,066 unchanged. Preview 118.8 s, apply 15.3 s |
| 2M dry-run | 84.7 s (original 203.9 s); PHP process RSS 47.9 MB (original 195.7 MB); no permanent table modified |
| 200k high-duplicate file (`dupes` profile, ~50% duplicates) | Preview 9.5 s, apply 2.6 s |
| Your `sample/enrolments_200k.csv` (all unique) | Staging 5.3 s (reported before: about 19 s), preview 9.1 s, apply 5.0 s |
| Concurrent previews (3 processes, same file) and concurrent applies | All succeed; every enrolment is created exactly once (test) |

## 6. Files changed

| File | Change |
|---|---|
| `src/Import/Preview/ImportPreviewService.php` | Stage and classify in a temporary table, `COPY` staging, `ANALYZE`, persist once |
| `src/Import/Preview/DryRunPreviewService.php` | Shared temporary table and `COPY` writer, cursor streaming, experimental index removed |
| `src/Import/Preview/TemporaryImportRows.php` (new) | Temporary-table lifecycle: resolve, create, analyse, persist, drop |
| `src/Import/Preview/StagingRowWriter.php` (new) | Bounded `COPY FROM STDIN` writer |
| `src/Import/Apply/ImportApplier.php` | `ANALYZE` before the transaction, refresh only rows that change, counts in SQL |
| `src/Import/Csv/CsvReader.php` | `strcspn()` fast path in the structure scan |
| `src/Import/Validation/LocalDateTimeParser.php` | Bounded result memo and per-day offset cache |
| `public/index.php` | Rejects export through a cursor |
| `scripts/generate-benchmark-csv.php` (new) | Deterministic benchmark data generator |
| `scripts/benchmark-import.php` (new) | Benchmark runner (JSON output) |
| `tests/…` (5 new files, 19 tests) | See section 7 |
| `README.md`, `DECISIONS.md`, `PERFORMANCE.md` | Documentation |

Not changed: `database/schema.sql` (no migration), `InFileClassifier` SQL, `DatabaseDiffEngine`, `bin/sync`, the Docker files, the frontend, and every existing test.

## 7. Verification

- **Existing suite:** 59 / 59 pass before and after.
- **New tests:** 19 / 19 pass, 78 / 78 in total.
  - `tests/Integration/Import/Preview/ClassificationEquivalenceTest.php` (6): first import, apply, dry-run, re-import (create, update, unchanged, stale against the database) and repeated import, compared row by row with an independent PHP model of the rules. It also checks `raw_row` round-tripping through `COPY` (tabs, newlines, backslashes, quotes, Unicode, a literal `\N`) and that dry-run leaves permanent tables untouched. **The original code also passes this test** (in 179 s, against 6.5 s now), so the model encodes the original behaviour.
  - `tests/Integration/Import/Preview/StagingRowWriterTest.php` (4): escaping round trip, NULL vs empty string, flush bounds, `PDOException` and rollback on bad data.
  - `tests/Integration/Import/Preview/ConcurrentImportTest.php` (2): three concurrent previews, then two concurrent applies of overlapping batches.
  - `tests/Integration/Import/Preview/LargeBatchRegressionTest.php` (1): 25k-row preview must finish in under 60 s. It takes 1.1 s now; **the original code was killed by a 90 s timeout**, so this test fails before the fix.
  - `tests/Unit/Import/Performance/run.php` (6): scanner error messages and line numbers (including across the 64 KiB buffer) and parser caching with DST. These also pass on the original code.
- **Differential at scale:** CLI `--dry-run --format=json` output is byte-identical between the original and the final code for the 200k mixed and 200k high-duplicate files. The final persistent preview's per-row classifications equal the original dry-run's.

Run all tests (inside Docker, after `create-schema`):

```bash
for t in tests/Unit/Import/Validation/run.php tests/Unit/Import/Performance/run.php \
         tests/Integration/Import/Classification/*.php tests/Integration/Import/Apply/*.php \
         tests/Integration/Import/Preview/*.php tests/Integration/Cli/SyncCommandTest.php; do
  docker compose exec -T api php -d memory_limit=128M "$t" || echo "FAILED: $t"
done
```

Reproduce benchmarks:

```bash
docker compose exec api php scripts/generate-benchmark-csv.php 2000000 /tmp/m2m.csv mixed
docker compose exec -e IMPORT_CLASSIFIER_DIAGNOSTICS=1 api \
    php -d memory_limit=128M scripts/benchmark-import.php /tmp/m2m.csv
docker stats   # container memory, in another terminal
```

## 8. Remaining limitations

1. **Not measured in Docker or on PHP 8.4.** The audit environment had no Docker daemon and only PHP 8.3.6. The code uses nothing newer than PHP 8.3, and the copy method it calls is available and not deprecated on 8.4. Container memory and CPU should be confirmed with `docker stats` and `scripts/benchmark-import.php`.
2. **PHP 8.5.** `PDO::pgsqlCopyFromArray()` is deprecated from PHP 8.5. The writer already prefers `Pdo\Pgsql::copyFromArray()`; on 8.5, `ConnectionFactory` should create the connection with `PDO::connect()` (which returns `Pdo\Pgsql`) to avoid the deprecation notice.
3. **Staging is bound by PHP CPU.** Parsing and validation account for about half of preview time (about 25 s per million rows on one core). Remaining date-parse cache misses cost about 6.6 s at 2M; the rest is native `fgetcsv` and validation.
4. **Persist and apply are bound by write volume.** At 2M they write 2M `import_rows` rows, 1.68M people and 1.68M enrolments, each with index maintenance and foreign-key checks. `idx_import_rows_batch_source_updated` is not used by any current query, but it was kept for schema compatibility; dropping it would reduce persist cost (not measured).
5. **HTTP upload size.** `upload_max_filesize=32M` and `post_max_size=40M` limit dashboard uploads to roughly 270k rows. Larger files need the CLI or higher limits; a 2M preview over HTTP is also a synchronous request of about 100 s.
6. **Rejects route under PHP's built-in server (existing behaviour).** In this environment (PHP 8.3), `php -S … -t public` without a router script answers `/api/imports/{id}/rejects.csv` with its own static-file 404 before `index.php` runs, and the original code behaves the same. Starting the server with `php -S 0.0.0.0:8080 -t public public/index.php` fixes it. Please check this on your 8.4 container; it was not changed here.
7. **Deep pagination.** `GET /api/imports/{id}?page=N` uses `OFFSET`. At 2M rows, page 20,000 takes about 1.6 s and a filtered page 30,000 about 2.1 s. Keyset pagination would fix this, but it would change the API, so it was left as is.
8. **`import_rows` growth.** Each batch keeps all of its rows (about 2M per 2M-row import). No retention or delete behaviour was added, as requested. `ANALYZE` samples a fixed number of rows, so its cost does not grow with the table.
9. **PostgreSQL memory.** The backend peaks at about 290 MB during a 2M import, including the shared buffers it touched. Size the database container accordingly.
