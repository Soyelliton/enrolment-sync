# AI Usage

## Overview

AI-assisted tools were used during the development, optimization, testing and documentation of the Enrolment Sync challenge.

The tools used were:

- **ChatGPT:** Architecture discussions, implementation assistance, debugging, code review, test planning and documentation.
- **Claude:** Performance investigation, optimization proposals, implementation refinement and performance benchmarking.

AI assistance was used to support technical problem-solving. It was not treated as a substitute for understanding, reviewing or validating the implementation.

## Areas Where AI Was Used

### 1. Architecture and Design

ChatGPT was used to discuss and review:

- Project structure and separation of responsibilities.
- CSV processing and validation architecture.
- Preview and apply workflow.
- Database staging and classification.
- Transaction handling and concurrency considerations.
- CLI and HTTP API design.

Final implementation decisions were reviewed against the challenge requirements.

### 2. Implementation Assistance

AI assistance was used during the development and refinement of:

- Streaming CSV parsing and malformed CSV detection.
- Input normalization and validation.
- Import action and reason classification.
- Database diff and source timestamp handling.
- Transactional import application.
- Dry-run preview processing.
- CLI commands and HTTP API endpoints.
- React-based import dashboard.

Generated or suggested code was reviewed, adapted and tested as part of the development process.

### 3. Performance Investigation and Optimization

Claude was used extensively during the large CSV performance investigation and optimization work documented in `PERFORMANCE.md`.

The work covered:

- Investigating PostgreSQL query plans and incorrect row-count estimates.
- Moving persistent preview classification to a session temporary table.
- Using `ANALYZE` to provide accurate planner statistics.
- Replacing multi-row INSERT staging with PostgreSQL `COPY FROM STDIN`.
- Reducing unnecessary writes to permanent staging tables.
- Optimizing CSV structural validation and timestamp parsing.
- Reducing PHP-side buffering through cursor-based result streaming.
- Optimizing apply-time classification refresh and result counting.
- Measuring performance across datasets from 10,000 to 2,000,000 rows.

Optimization proposals were evaluated through measurements rather than accepted automatically. Several database configuration changes and alternative query approaches were tested and not adopted because they did not provide sufficient end-to-end improvement.

The implementation details, benchmark methodology, measurements and rejected alternatives are documented in `PERFORMANCE.md`.

### 4. Debugging and Code Review

ChatGPT helped investigate implementation issues, reason about edge cases and review potential failure scenarios.

This included:

- CSV parsing edge cases, including quoted and multiline fields.
- Duplicate and conflicting enrolment records.
- Stale source timestamps.
- Database transaction and concurrency behaviour.
- API validation and error handling.
- Memory usage and large-file processing.

### 5. Testing Support

AI assistance was used to identify test scenarios, review expected behaviour and investigate test failures.

Tests were executed in the Docker environment. Test results and application behaviour were checked against the actual implementation rather than assumed from AI-generated suggestions.

### 6. Documentation

AI assistance was used to draft and review:

- `README.md`
- `DECISIONS.md`
- `PERFORMANCE.md`
- `AI_USAGE.md`

Documentation was checked against the implemented behaviour, measured results and challenge requirements.

## Human Review and Responsibility

The developer was responsible for directing the implementation work and verifying the resulting application.

This included:

- Providing the project requirements and clarifying expected behaviour.
- Discussing and deciding implementation approaches with AI assistance.
- Reviewing proposed solutions and requesting changes where necessary.
- Executing development commands and running automated tests in the Docker environment.
- Sharing actual command output, errors and application behaviour for investigation.
- Checking the implementation through CLI commands, API requests, database results and browser testing.
- Reviewing performance measurements and deciding which optimizations to retain.
- Reviewing the project documentation and deciding what would be included in the submission.

ChatGPT and Claude provided assistance with architecture discussions, code generation and refinement, debugging, performance optimization, test development and documentation.

The developer reviewed and validated the resulting implementation through an iterative development and verification process.

The reported test results and manual checks reflect commands executed and results observed in the development environment. They are not claims that every possible scenario has been independently verified.

The developer takes responsibility for understanding the submitted implementation, its design decisions, its limitations and the final deliverables.

## Verification

The implementation was tested in the Docker-based development environment.

The latest locally verified automated test runs completed with:

- **61 integration tests passed, 0 failed.**
- **6 performance unit tests passed, 0 failed.**
- **67 tests passed, 0 failed** across these two recorded suites.

`PERFORMANCE.md` also records a separate optimization audit with 78 passing tests in its audit environment. That result is reported separately from the 67 tests independently executed in the local Docker environment.

Additional manual checks covered:

- CLI behaviour and API endpoints.
- Frontend upload, preview and apply workflows.
- Malformed CSV handling.
- Reject CSV export.
- A 200,000-row CLI dry-run under a 128 MB PHP memory limit.
- A 200,000-row web import followed by an identical re-import, with all 200,000 rows classified as unchanged and database counts remaining stable.

These results represent observed test runs in the development environment, not a guarantee of behaviour in every production environment.

## Transparency

AI tools were used throughout development as technical assistants for reasoning, coding support, debugging, performance optimization, testing guidance and documentation.

AI-generated suggestions were reviewed and evaluated as part of the development process. Not every proposed approach was adopted.

The final implementation, its verification and the submitted work remain the developer's responsibility.