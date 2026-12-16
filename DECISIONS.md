# Architecture & Technical Decisions

This document records the key architectural and technical decisions for the Enrolment Sync project, including the reasoning behind them, implementation details and trade-offs.

The goal is to keep the implementation maintainable, testable, reliable with large CSV files, and aligned with the Moodle Platform Developer Coding Challenge 2027.

---

## 1. Architecture

### Decision

Use a framework-independent modular monolith built with PHP 8.4.

The application exposes multiple entry points:

- Web UI using React, TypeScript and Vite.
- CLI commands using PHP.
- HTTP API using PHP.

All entry points share the same import core. Validation, normalization, classification and database application logic are implemented independently of the presentation layer.

### Reasoning

A shared import core ensures that validation, normalization, duplicate detection, diff calculation and database writes behave consistently regardless of how an import is initiated.

It also avoids introducing the complexity of multiple independently deployed services for a relatively focused application.

The frontend communicates with the backend through the HTTP API rather than implementing import rules independently.

---

## 2. CSV Processing

### Decision

Use PHP's native CSV functionality through `fgetcsv()` and process records incrementally.

Do not load the entire CSV file into PHP memory.

The CSV reader also performs structural validation to detect malformed quoting that should not be silently accepted.

### Reasoning

The challenge requires support for files containing up to 200,000 rows with PHP's `memory_limit` set to 128 MB.

Streaming keeps PHP memory usage bounded and makes the implementation suitable for large imports.

The reader handles:

- Required CSV header validation.
- Header normalization.
- UTF-8 BOM handling.
- Additional columns from different exporters.
- Quoted fields and escaped quotes.
- Delimiters inside quoted fields.
- Multiline quoted fields.
- Malformed quote structures.
- Unterminated quoted fields.
- Original row preservation for reject reporting.

A structural scanner checks CSV quoting rules, including invalid characters after a closing quote and quotes appearing inside unquoted fields.

The reader uses logical data-record numbers starting at 1 after the header. These are the row numbers used in import classification and reporting.

Physical line information is retained where relevant for malformed CSV diagnostics, since a logical CSV record can span multiple physical lines.

### Trade-off

The additional structural validation makes the reader more complex than directly relying on `fgetcsv()` alone.

This complexity is intentional: malformed input should produce a clear error rather than being interpreted as valid data.

---

## 3. Validation and Normalization

### Decision

Keep validation and normalization in dedicated classes, independent of database persistence.

The validation layer consists of:

- `EmailNormalizer`
- `NameNormalizer`
- `LocalDateTimeParser`
- `RowValidator`
- `ValidationResult`

### Normalization rules

| Field | Decision |
|---|---|
| Email | Trim whitespace and convert to lowercase |
| First name | Trim and collapse repeated whitespace |
| Last name | Trim and collapse repeated whitespace |
| Course code | Trim surrounding whitespace |
| Role | Trim and convert to lowercase |
| Status | Trim and convert to lowercase |
| Timestamps | Parse Auckland local time and convert to UTC |

Names retain their original casing. The application does not automatically title-case names because that can incorrectly alter legitimate names.

### Timestamp handling

The CSV timestamps represent local time in `Pacific/Auckland`, without an explicit timezone offset.

The application converts valid timestamps to UTC before persistence.

Ambiguous and nonexistent local times caused by daylight-saving transitions are rejected rather than guessed.

### Validation precedence

Validation occurs before duplicate detection and database diff classification.

Invalid rows are excluded from subsequent duplicate and conflict checks.

The challenge's public validation reason codes include:

- `invalid_email`
- `missing_field`
- `bad_date`
- `ends_before_start`

The additional classification reason codes are documented in the duplicate and source timestamp sections.

---

## 4. Unsupported Role and Status Values

### Decision

Treat unsupported role and status values as input errors with a descriptive message and the corresponding data-row number.

Do not introduce an additional public reason code.

### Reasoning

The challenge explicitly defines the supported role values:

- `student`
- `teacher`
- `assistant`

It also defines the supported status values:

- `active`
- `suspended`

However, its public reason-code list does not define a reason for unsupported role or status values.

Adding `unsupported_value` to the public output would change the specified contract.

The validator identifies these cases internally using `unsupported_value`. The import orchestration translates them into descriptive errors rather than exposing an unsupported public row action or reason.

This preserves the challenge's public classification contract.

---

## 5. Duplicate Detection

### Decision

Detect duplicates within the same CSV file using the normalized combination of:

`email + course_code + role`

The first valid occurrence wins.

Subsequent occurrences are skipped.

### Reasoning

The same person may legitimately be enrolled in different courses or have different roles in different courses.

Therefore, email alone is not a sufficient duplicate key.

### Duplicate reason precedence

For later rows with the same identity:

- If the later row has an older `source_updated_at` than the earlier occurrence, classify it as `stale_source`.
- Otherwise, classify it as `duplicate_in_file`.

The first valid occurrence remains the winner.

### Role conflicts

If the same normalized email and course code appear with different roles, every valid row participating in that conflict is classified as `conflict` with reason `role_conflict_in_file`.

Role conflicts take precedence over ordinary duplicate classification.

Invalid rows are excluded from duplicate and role-conflict checks.

---

## 6. Database Design

### Decision

Use PostgreSQL 16 as the primary database.

Separate person, course and enrolment information into relational tables.

The schema includes:

- `people`
- `courses`
- `enrolments`
- `import_batches`
- `import_rows`

### Reasoning

Separating people, courses and enrolments avoids unnecessarily duplicating person and course information.

Unique constraints protect against duplicate people, courses and enrolments.

Database constraints provide a final integrity boundary when multiple imports run concurrently.

Import batch and row tables retain preview information and import results.

### Database configuration

Database connection details come from environment configuration.

Credentials and connection settings are not hardcoded in application source code.

The database connection is created through the shared infrastructure layer using PDO and the PostgreSQL driver.

---

## 7. Import Staging

### Decision

Use PostgreSQL staging tables to process and classify persistent imports.

Do not keep all 200,000 parsed or validated rows in PHP arrays.

Use a separate temporary-table workflow for CLI dry-run operations.

### Persistent preview staging

The web/API import preview workflow:

1. Creates an import batch.
2. Creates a session temporary table named `import_rows` (`ON COMMIT DROP`), which shadows the permanent table for the rest of the transaction.
3. Reads and validates CSV records incrementally and stages them with `COPY FROM STDIN` in bounded chunks.
4. Refreshes planner statistics with `ANALYZE` on the temporary table.
5. Performs in-file classification.
6. Compares valid rows with existing database records.
7. Copies the classified rows into the permanent `import_rows` table in CSV order and drops the temporary table.
8. Marks the batch as previewed.

All steps run in one transaction, as before. The implementation uses bounded staging chunks rather than retaining the entire CSV in PHP memory.

Classifying in a temporary table means each permanent row is written once, already classified, instead of being inserted and then rewritten (with WAL and five index updates) by every classification step. `ANALYZE` on the temporary table also avoids locking the shared table, so concurrent previews do not wait for each other. Without fresh statistics the planner estimated about one row per batch and chose quadratic nested-loop plans; see `PERFORMANCE.md`.

### Dry-run staging

The CLI dry-run workflow uses temporary database staging and performs classification without creating persistent import batches or modifying permanent enrolment data.

### Reasoning

PostgreSQL can efficiently perform set-based duplicate detection, conflict detection and database comparisons.

Separating persistent preview metadata from dry-run staging also ensures that dry-run remains read-only with respect to persistent application data.

---

## 8. Preview and Apply Separation

### Decision

Separate import planning from database mutation.

The import workflow follows:

1. Upload or receive the CSV.
2. Parse records.
3. Validate and normalize records.
4. Detect duplicates and role conflicts.
5. Compare valid records with existing database records.
6. Produce a preview.
7. Apply the accepted changes.

### Reasoning

Users should be able to review the changes before applying them.

The preview process does not modify enrolment records.

The CLI `--dry-run` option does not modify persistent database records or create persistent preview metadata.

The implementation distinguishes between persisted preview metadata and actual enrolment changes.

The web workflow persists preview information so that users can retrieve, filter and review the import before applying it.

---

## 9. Source Timestamp Protection

### Decision

Never overwrite stored enrolment data with an older `source_updated_at` value.

### Reasoning

The SIS CSV is the source of truth, but source data can arrive out of order.

Comparing timestamps prevents an older export from replacing newer information.

This protection is applied both during database diff classification and during the final database write.

The apply process refreshes relevant database classifications before performing mutations because another import may change a record between preview and apply.

A stale incoming record must not overwrite the current stored record.

### Trade-off

Preview classifications represent the database state at preview time. They are not treated as a guarantee that the database will remain unchanged until apply.

Reclassification during apply provides an additional integrity boundary.

---

## 10. Idempotency

### Decision

Importing the same file more than once must not create additional enrolments or unnecessarily update unchanged records.

### Reasoning

The challenge requires repeated imports of the same file to be safe.

The application calculates a SHA-256 hash of the input file and retains import batch information.

Database uniqueness constraints and the diff engine provide additional protection against duplicate writes.

An unchanged record remains unchanged during a repeated import.

### Verification

The same sample CSV was imported into a clean database and subsequently imported again.

The first import classified 32 valid records as `create`, with two skipped rows and two conflicts.

The subsequent import classified the same 32 records as `unchanged`, with the same two skipped rows and two conflicts.

The enrolment count remained unchanged after the repeated import.

---

## 11. Concurrency and Transactions

### Decision

Use PostgreSQL transactions and database-level concurrency protection when applying imports.

The implementation uses:

- Transaction-level PostgreSQL advisory locking.
- Import batch row locking using `FOR UPDATE`.
- Apply-time database reclassification.
- Set-based database writes.
- Database uniqueness constraints.
- Transaction rollback on failures.

### Reasoning

Two imports may attempt to modify the same enrolment concurrently.

Preview results alone cannot guarantee that the database remains unchanged until apply.

The advisory lock coordinates import application operations.

The batch row lock protects the individual batch being applied.

Apply-time reclassification refreshes the comparison against current database state rather than blindly trusting an earlier preview.

Set-based upsert operations and database constraints provide additional protection against duplicate writes.

The transaction ensures that partial application is not committed if an error occurs.

### Trade-off

Database-level locking provides stronger consistency but serializes import application operations that use the same advisory lock.

This is an intentional trade-off in favor of predictable data integrity for the scope of this challenge.

Concurrency tests exercise the apply workflow and verify that database integrity is preserved under concurrent execution.

---

## 12. Missing CSV Records

### Decision

Do not automatically delete or suspend existing enrolments simply because they are absent from an imported CSV.

### Reasoning

The challenge defines create, update, unchanged, skip and conflict actions, but does not define a delete action or a complete-snapshot deletion rule.

Therefore, absence from a CSV is not interpreted as a deletion instruction.

This avoids introducing destructive behavior that is not part of the specified import contract.

---

## 13. Reject Reporting

### Decision

Provide row-level reject details and support downloading rejected records as `rejects.csv`.

### Reasoning

Users need to understand why records were not imported and correct their source data.

Reject reporting preserves the original CSV values and includes:

- Logical data-row number.
- Classification action.
- Supported reason code.
- Error message where available.
- Original CSV values.

The API exposes a rejects CSV download endpoint.

The frontend provides access to the generated reject export.

Public output uses only the reason codes defined by the challenge.

Skipped and conflicting rows are included in reject reporting.

---

## 14. Testing Strategy

### Decision

Use focused automated tests for individual components and integration tests for database-dependent behavior.

### Test coverage

The implemented tests cover:

- CSV parsing and malformed input.
- Header validation.
- Email and name normalization.
- Timestamp parsing and Auckland daylight-saving edge cases.
- Required fields and supported values.
- Duplicate detection.
- Stale source records.
- Role conflicts.
- Create, update and unchanged classifications.
- Repeated imports.
- Dry-run database integrity.
- Transaction rollback.
- Concurrent imports.
- CLI behavior.
- Import preview behavior.

Additional manual API verification covered:

- CSV upload and preview.
- Pagination and action filtering.
- Missing and invalid import identifiers.
- Apply endpoint behavior.
- Reject CSV downloads.
- Malformed CSV uploads.
- Empty CSV uploads.
- Header-only CSV uploads.
- Missing required headers.

### Verified automated test results

The latest verified automated test runs completed with:

- **61 integration tests passed, 0 failed.**
- **6 performance unit tests passed, 0 failed.**
- **67 tests passed, 0 failed** across these two recorded suites.

These results reflect the test suites executed in the Docker development environment. They should not be interpreted as proof that every possible input or production scenario has been tested.

### Reasoning

Testing individual components makes failures easier to isolate.

Integration tests are necessary to verify PostgreSQL constraints, transaction behavior and concurrency handling.

Performance must be measured rather than assumed.

The 200,000-row requirement was also verified using PHP with `memory_limit=128M`.

---

## 15. Technology Choices

| Component | Technology |
|---|---|
| Backend | PHP 8.4 |
| Database | PostgreSQL 16 |
| Database access | PDO |
| Frontend | React 19 |
| Language | TypeScript |
| Frontend tooling | Vite 7 |
| Runtime | Node.js 22 |
| Containers | Docker Compose |
| CSV processing | Native PHP CSV functionality |
| Database driver | PDO PostgreSQL |

### Decision

Prefer native PHP functionality and a small number of dependencies.

### Reasoning

The project demonstrates backend engineering fundamentals, maintainability and sound data-processing decisions rather than framework-specific knowledge.

The framework-independent approach also keeps the import core reusable across CLI and HTTP entry points.

---

## 16. Performance Requirements

### Decision

The implementation must process 200,000 CSV rows within the PHP memory limit of 128 MB.

### Approach

- Stream CSV records.
- Avoid retaining the complete file in PHP memory.
- Use bounded database insert batches.
- Use PostgreSQL for set-based classification.
- Add appropriate indexes for staging and identity lookups.
- Avoid unnecessary per-row database queries.
- Measure execution time and PHP allocated peak memory during benchmarking.

### Observed benchmark

A generated CSV containing 200,000 data rows was processed using CLI dry-run with PHP `memory_limit=128M`.

Observed results:

| Metric | Result |
|---|---:|
| Data rows | 200,000 |
| File size | 24,148,140 bytes |
| Invalid rows | 0 |
| Duplicate rows | 0 |
| Observed text-output runtime | Approximately 35.37 seconds |
| PHP allocated peak memory | Approximately 4 MB |
| PHP memory limit | 128 MB |

The JSON output was also verified to contain 200,000 row classifications with the expected structure and data-row numbering.

The dry-run did not modify permanent database records.

### Limitations

These are observed development-environment results, not guaranteed production performance figures.

The approximately 4 MB figure is PHP allocated peak memory reported by the PHP memory allocator. It is not the total operating-system process resident memory.

Runtime and memory usage can vary with hardware, database configuration, indexes, filesystem performance and input characteristics.

The benchmark demonstrates a successful run under the specified PHP memory limit; it is not a substitute for production load testing.

### Large-import audit

A persistent preview of 200,000 rows did not complete: classification statements ran with about one-row estimates and became quadratic. The fix (temporary-table classification with fresh statistics, `COPY` staging, apply-time statistics refresh, rewriting only changed rows at apply, cursor-based streaming of large result sets) and before/after measurements from 10,000 to 2,000,000 rows are recorded in `PERFORMANCE.md`.

Raising `work_mem`, `max_wal_size`, `temp_buffers` or the temporary table's `fillfactor` was measured and not adopted: none improved end-to-end time beyond run-to-run variation.

---

## 17. Deferred Scope

The following optional feature remains outside the completed mandatory implementation scope:

- MCP stdio integration.
- `preview_import` and `apply_import` MCP tools.
- Preview-token verification for MCP apply requests.

### Reasoning

The mandatory import workflow, CLI, API, web interface, tests and performance verification take priority.

Optional MCP functionality should not compromise the correctness or maintainability of the shared import core.

---

## 18. Decision Review

This document records both the original architectural reasoning and the decisions reflected in the implemented system.

Implementation details should remain consistent with these decisions.

Any future change affecting the public CLI/API contract, database integrity, import classification, concurrency behavior or performance characteristics should be recorded here with its reasoning.

The document should be updated when implementation behavior changes rather than allowing design decisions and actual behavior to diverge.