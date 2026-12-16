# Enrolment Sync

A PHP 8.4 application for importing SIS enrolment CSV exports into PostgreSQL. It provides validation, normalization, in-file conflict detection, database diff previews, transactional imports, a CLI and a React-based web interface.

## Features

- Streaming CSV processing for large files.
- CSV header validation, BOM handling and multiline quoted fields.
- Email and display-name normalization.
- Auckland local date/time conversion to UTC.
- Detection of duplicate enrolments and role conflicts within an import.
- Protection against stale source updates.
- Preview classifications before applying changes.
- Read-only dry-run imports.
- Transactional database application with concurrency protection.
- JSON and text CLI output.
- React dashboard with filtering, pagination and rejects CSV downloads.
- PostgreSQL 16 database support.

## Technology Stack

| Component | Technology |
|---|---|
| Backend | PHP 8.4 |
| Database | PostgreSQL 16 |
| Database access | PDO |
| Frontend | React 19, TypeScript |
| Frontend tooling | Vite 7, Node.js 22 |
| Infrastructure | Docker Compose |

## Requirements

- Docker Desktop with Docker Compose.
- Git.
- A web browser.

PHP, PostgreSQL and Node.js run inside Docker containers. A local PHP or Node.js installation is not required for the application.

## Getting Started

### 1. Clone the repository

```bash
git clone <repository-url>
cd enrolment-sync
```

### 2. Configure environment variables

Copy the example environment file:

```powershell
Copy-Item .env.example .env
```

Review the database settings. The Docker Compose configuration uses the PostgreSQL service as the database host.

### 3. Start the application

```bash
docker compose up --build
```

The services are available at:

| Service | URL |
|---|---|
| Web dashboard | http://localhost:5173 |
| Backend API | http://localhost:8080 |
| PostgreSQL | localhost:5432 |

### 4. Initialize the database schema

In another terminal:

```bash
docker compose exec -T api php bin/sync create-schema
```

### 5. Open the dashboard

Visit:

http://localhost:5173

Upload the sample CSV file:

`sample/enrolments_sample.csv`

The application generates a preview before modifying enrolment records.

## CSV Format

The importer expects the following columns:

| Column | Description |
|---|---|
| `email` | Person's email address |
| `first_name` | First name |
| `last_name` | Last name |
| `course_code` | Course identifier |
| `role` | `student`, `teacher` or `assistant` |
| `starts_at` | Auckland local start date/time |
| `ends_at` | Auckland local end date/time |
| `status` | `active` or `suspended` |
| `source_updated_at` | Source record update timestamp |

Date/time values are interpreted as Auckland local times and converted to UTC before persistence.

## Import Behaviour

### Validation and normalization

- Emails are trimmed and normalized to lowercase.
- Names are trimmed and consecutive whitespace is collapsed.
- Required fields and email formats are validated.
- Invalid date/time values are rejected.
- End dates must not precede start dates.
- Ambiguous or nonexistent Auckland local times are rejected.

### Classification

Each data row receives an action and reason.

| Action | Meaning |
|---|---|
| `create` | A new enrolment will be inserted |
| `update` | An existing enrolment will be updated |
| `unchanged` | No database change is necessary |
| `skip` | The row cannot be imported |
| `conflict` | The row conflicts with another record in the same import |

Supported reason codes:

- `ok`
- `invalid_email`
- `missing_field`
- `bad_date`
- `ends_before_start`
- `role_conflict_in_file`
- `stale_source`
- `duplicate_in_file`

### Import safety

- Older source records must not overwrite newer stored records.
- Duplicate enrolments within a file are detected.
- Different roles for the same person and course are treated as conflicts.
- Invalid records are excluded from duplicate and conflict classification.
- Applying an import is transactional.
- Database-level locking and apply-time classification refresh help protect concurrent imports.
- Re-importing the same CSV does not create duplicate enrolments.

## Command Line Interface

The CLI is available through `bin/sync`.

### Create database schema

```bash
docker compose exec -T api php bin/sync create-schema
```

### Preview an import

```bash
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run
```

### Preview with JSON output

```bash
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```

### Apply an import

```bash
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv
```

### Output format

JSON output contains a `rows` array with one classification per data row:

```json
{
  "rows": [
    {
      "line": 1,
      "action": "create",
      "reason": "ok"
    }
  ]
}
```

Line numbers are one-based data-row numbers, excluding the CSV header.

Dry-run mode does not modify persistent database records.

## HTTP API

The backend exposes the following endpoints:

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/health` | Health check |
| POST | `/api/imports` | Upload CSV and generate preview |
| GET | `/api/imports/{id}` | Retrieve preview rows and pagination |
| POST | `/api/imports/{id}/apply` | Apply a previewed import |
| GET | `/api/imports/{id}/rejects.csv` | Download skipped and conflicting rows |

### Upload an import

Send a multipart form request containing a `file` field.

```bash
curl -X POST http://localhost:8080/api/imports \
  -F "file=@sample/enrolments_sample.csv"
```

### Retrieve preview rows

```bash
curl "http://localhost:8080/api/imports/1?page=1&per_page=10"
```

An optional `action` filter can be used to filter classifications.

### Apply an import

```bash
curl -X POST http://localhost:8080/api/imports/1/apply
```

### Download rejected rows

```bash
curl -O http://localhost:8080/api/imports/1/rejects.csv
```

The rejects export includes skipped and conflicting rows with their line numbers, actions, reasons, error messages and original CSV values.

## Frontend Development

The frontend is located in `web/`.

Install dependencies and start Vite inside the web container:

```bash
docker compose exec web npm install
docker compose exec web npm run dev -- --host 0.0.0.0
```

Create a production build:

```bash
docker compose exec web npm run build
```

The frontend uses plain CSS rather than a utility CSS framework.

## Testing

Run the validation unit tests:

```bash
docker compose exec -T api php -d zend.assertions=1 -d assert.exception=1 tests/Unit/Import/Validation/run.php
```

The integration tests are organized by feature.

Run them individually:

```bash
docker compose exec -T api php -d zend.assertions=1 -d assert.exception=1 tests/Integration/Cli/SyncCommandTest.php
docker compose exec -T api php -d zend.assertions=1 -d assert.exception=1 tests/Integration/Import/Apply/ImportApplierConcurrencyTest.php
docker compose exec -T api php -d zend.assertions=1 -d assert.exception=1 tests/Integration/Import/Apply/ImportApplierTest.php
docker compose exec -T api php -d zend.assertions=1 -d assert.exception=1 tests/Integration/Import/Classification/DatabaseDiffEngineTest.php
docker compose exec -T api php -d zend.assertions=1 -d assert.exception=1 tests/Integration/Import/Classification/InFileClassifierTest.php
docker compose exec -T api php -d zend.assertions=1 -d assert.exception=1 tests/Integration/Import/Preview/DryRunPreviewServiceTest.php
docker compose exec -T api php -d zend.assertions=1 -d assert.exception=1 tests/Integration/Import/Preview/ImportPreviewServiceTest.php
```

## Performance Verification

The implementation was tested with a generated CSV containing 200,000 data rows under a PHP memory limit of 128 MB.

Observed dry-run results in the development environment:

- 200,000 rows processed.
- No invalid or duplicate rows in the benchmark dataset.
- Approximately 35 seconds for one successful text-output run.
- Approximately 4 MB PHP allocated peak memory reported by the PHP memory allocator.

These are observed results from a development environment, not guaranteed production performance figures. PHP allocated memory is not equivalent to total process resident memory.

### Large imports (200k to 2M rows)

A later audit fixed a 200,000-row preview that never finished: classification ran with stale planner statistics and became quadratic. Preview now classifies in a session temporary table with fresh statistics, stages rows with `COPY`, and writes `import_rows` once. Measured preview + apply on a 2-vCPU development machine:

| Rows | Preview | Apply | PHP peak memory |
|---:|---:|---:|---:|
| 10,000 | 0.47 s | 0.25 s | 4 MB |
| 200,000 | 8.9 s | 3.8 s | 4 MB |
| 1,000,000 | 47.3 s | 21.4 s | 4 MB |
| 2,000,000 | 98.6 s | 44.2 s | 4 MB |

See [PERFORMANCE.md](PERFORMANCE.md) for the root cause, all changes, before/after measurements and remaining limitations.

Generate data and benchmark:

```bash
docker compose exec api php scripts/generate-benchmark-csv.php 500000 /tmp/m500k.csv mixed
docker compose exec -e IMPORT_CLASSIFIER_DIAGNOSTICS=1 api php -d memory_limit=128M scripts/benchmark-import.php /tmp/m500k.csv
```

Dashboard uploads are limited by `upload_max_filesize=32M` (about 270k rows); use the CLI for larger files.

## Project Structure

```text
.
├── bin/
│   └── sync
├── config/
│   └── database.php
├── database/
│   └── schema.sql
├── public/
│   └── index.php
├── src/
│   ├── Infrastructure/
│   │   └── Database/
│   └── Import/
│       ├── Apply/
│       ├── Classification/
│       ├── Csv/
│       ├── Preview/
│       └── Validation/
├── tests/
│   ├── Unit/
│   └── Integration/
├── sample/
├── web/
│   └── src/
├── docker-compose.yml
├── Dockerfile
├── composer.json
├── .env.example
├── DECISIONS.md
└── AI_USAGE.md
```

## Design Documentation

- `DECISIONS.md` — implementation decisions, trade-offs and design rationale.
- `AI_USAGE.md` — disclosure of AI-assisted development and review.

## Limitations and Scope

This project focuses on importing and synchronizing enrolment records from CSV exports. It does not implement deletion of enrolments based on records missing from a subsequent CSV.

The web interface is intended as a functional import and review interface rather than a production-ready administrative platform.

## License

Developed as part of the Moodle Platform Developer Coding Challenge assign to Soyel Ghosh.
