# Architecture & Technical Decisions

This document records the key technical and architectural decisions for the Enrolment Sync project, including the reasoning behind them and the trade-offs considered.

The goal is to keep the implementation maintainable, testable, reliable with large CSV files, and aligned with the Moodle Platform Developer Coding Challenge 2027.

---

## 1. Architecture

### Decision

Use a framework-independent modular monolith built with PHP 8.4.

The application will expose multiple entry points:

- Web UI using React, TypeScript and Vite.
- CLI commands using PHP.
- HTTP API using PHP.

All entry points will use the same import core. Business rules must not be duplicated between the CLI, API and Web UI.

### Reasoning

A shared import core ensures that validation, normalization, duplicate detection, diff calculation and database writes behave consistently regardless of how an import is initiated.

It also avoids introducing the complexity of multiple independently deployed services for a relatively focused application.

---

## 2. CSV Processing

### Decision

Use PHP's native CSV handling through `fgetcsv()` and process records incrementally using generators.

Do not load the entire CSV file into memory.

### Reasoning

The challenge requires support for files containing up to 200,000 rows with PHP's `memory_limit` set to 128 MB.

Streaming keeps PHP memory usage bounded and makes the implementation suitable for large imports.

The reader will:

- Validate required CSV headers.
- Normalize header names.
- Handle a UTF-8 BOM.
- Support additional columns from different exporters.
- Report malformed records with their data-row numbers.
- Preserve the original row data for reject reporting.

The CSV reader will use a logical data-record number, starting at 1 after the header, for row references.

---

## 3. Validation and Normalization

### Decision

Keep validation and normalization in dedicated classes, independent of database persistence.

The current validation layer consists of:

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

Names retain their original casing. The application will not automatically title-case names because that can incorrectly alter legitimate names.

### Timestamp handling

The CSV timestamps represent local time in `Pacific/Auckland`, without an explicit timezone offset.

The application converts valid timestamps to UTC before persistence.

Ambiguous and nonexistent local times caused by daylight-saving transitions are rejected rather than guessed.

### Validation precedence

Validation occurs before duplicate detection and database diff classification.

Invalid rows are excluded from subsequent duplicate and conflict checks.

The challenge's public validation reason codes are:

- `invalid_email`
- `missing_field`
- `bad_date`
- `ends_before_start`

---

## 4. Unsupported Role and Status Values

### Decision

Treat unsupported role and status values as file-level input errors with a descriptive message and the corresponding data-row number.

Do not introduce a ninth public reason code.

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

The validator currently identifies these cases internally using `unsupported_value`. The import adapter must translate this into a clear file-level error rather than exposing it as a public row action or reason.

This policy must be covered by tests when the import orchestration layer is implemented.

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

---

## 6. Database Design

### Decision

Use PostgreSQL 16 as the primary database.

Separate person, course and enrolment information into relational tables.

The current schema includes:

- `people`
- `courses`
- `enrolments`
- `import_batches`
- `import_rows`

### Reasoning

Separating people, courses and enrolments avoids unnecessarily duplicating person and course information.

Unique constraints protect against duplicate people, courses and enrolments.

Database constraints also provide a final integrity boundary when multiple imports run concurrently.

Import batch and row tables provide a place to retain preview information and import results.

### Database configuration

Database connection details must come from environment configuration.

Credentials and connection settings must not be hardcoded in application source code.

---

## 7. Import Staging

### Decision

Use PostgreSQL staging tables to process and classify large imports.

Do not keep all 200,000 parsed or validated rows in PHP arrays.

### Reasoning

A staging-based approach allows PostgreSQL to perform set-based duplicate detection, conflict detection and database comparisons.

It also provides a foundation for repeatable preview and apply workflows.

The staging implementation must preserve row numbers, normalized values, validation results and classification details.

---

## 8. Preview and Apply Separation

### Decision

Separate import planning from database mutation.

The import workflow will follow:

1. Upload or receive the CSV.
2. Parse records.
3. Validate and normalize records.
4. Detect duplicates and role conflicts.
5. Compare valid records with existing database records.
6. Produce a preview.
7. Apply the accepted changes.

### Reasoning

Users should be able to review the changes before applying them.

The preview process must not modify enrolment records.

The CLI `--dry-run` option must not modify the database.

The implementation must distinguish between persisted preview metadata and actual enrolment changes. CLI dry-run must not persist even preview metadata.

---

## 9. Source Timestamp Protection

### Decision

Never overwrite stored enrolment data with an older `source_updated_at` value.

### Reasoning

The SIS CSV is the source of truth, but source data can arrive out of order.

Comparing timestamps prevents an older export from replacing newer information.

The same protection must be applied during the final database write, not only during preview, because another import may change the record between preview and apply.

A stale incoming record must not overwrite the current stored record.

---

## 10. Idempotency

### Decision

Importing the same file more than once must not create additional enrolments or unnecessarily update unchanged records.

### Reasoning

The challenge requires repeated imports of the same file to be safe.

The application will calculate a SHA-256 hash of the input file and retain import batch information.

Database uniqueness constraints and the diff engine will provide additional protection against duplicate writes.

An unchanged record must remain unchanged during a repeated import.

---

## 11. Concurrency and Transactions

### Decision

Use PostgreSQL transactions and database-level concurrency protection when applying imports.

The final implementation must revalidate relevant database state during apply.

### Reasoning

Two imports may attempt to modify the same enrolment concurrently.

Preview results alone cannot guarantee that the database remains unchanged until apply.

The apply process must protect against race conditions and preserve database integrity.

The exact locking strategy will be finalized alongside the import application service and tested with concurrent imports.

---

## 12. Missing CSV Records

### Decision

Do not automatically delete or suspend existing enrolments simply because they are absent from an imported CSV.

### Reasoning

The challenge defines create, update, unchanged, skip and conflict actions, but does not define a delete action or a complete-snapshot deletion rule.

Therefore, absence from a CSV will not be interpreted as a deletion instruction.

---

## 13. Reject Reporting

### Decision

Provide row-level reject details and support downloading rejected records as `rejects.csv`.

### Reasoning

Users need to understand why records were not imported and correct their source data.

Reject reporting should preserve the original CSV values and include the relevant row number and supported reason code.

Public output must use only the reason codes defined by the challenge.

---

## 14. Testing Strategy

### Decision

Use focused automated tests for individual components and integration tests for database-dependent behavior.

Tests will cover:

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
- Reject CSV generation.
- Large-file memory usage.

### Reasoning

Testing individual components makes failures easier to isolate.

Integration tests are necessary to verify PostgreSQL constraints, transaction behavior and concurrency handling.

Performance must be measured rather than assumed.

The 200,000-row requirement will be verified using PHP with `memory_limit=128M`.

---

## 15. Technology Choices

| Component | Technology |
|---|---|
| Backend | PHP 8.4 |
| Database | PostgreSQL 16 |
| Database access | PDO |
| Frontend | React |
| Language | TypeScript |
| Frontend tooling | Vite |
| Containers | Docker Compose |
| CSV processing | Native PHP `fgetcsv()` |
| Database driver | PDO PostgreSQL |

### Decision

Prefer native PHP functionality and a small number of dependencies.

### Reasoning

The project is intended to demonstrate backend engineering fundamentals, maintainability and sound data-processing decisions rather than framework-specific knowledge.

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
- Measure execution time and peak memory during benchmarking.

No performance result will be claimed until it has been measured against the required dataset and environment.

---

## 17. Deferred Scope

The following features are optional and will be considered only after the mandatory requirements are complete:

- MCP stdio integration.
- `preview_import` and `apply_import` MCP tools.
- Preview-token verification for MCP apply requests.

Mandatory import functionality, tests, documentation and performance verification take priority.

---

## 18. Decision Review

This document will evolve as implementation reveals additional constraints.

Any change affecting the public CLI/API contract, database integrity, import classification or concurrency behavior should be recorded here with its reasoning.

Implementation details should not silently contradict these decisions.