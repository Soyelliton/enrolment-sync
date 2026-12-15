# AI Usage

## Overview

ChatGPT was used as an AI-assisted development and review tool during the implementation of the Enrolment Sync challenge.

The purpose of using AI was to support technical problem-solving, explore implementation approaches, review code, identify edge cases, and improve documentation. AI assistance was not treated as a substitute for understanding or validating the implementation.

## Areas Where AI Was Used

### 1. Architecture and Design

AI assistance was used to discuss and review:

- Project structure and separation of responsibilities.
- CSV processing and validation architecture.
- Preview and apply workflow.
- Database staging and classification.
- Transaction handling and concurrency considerations.
- CLI and HTTP API design.

Final implementation decisions were reviewed against the challenge requirements.

### 2. Implementation Assistance

AI was used as a coding assistant while developing and refining parts of:

- Streaming CSV parsing and malformed CSV detection.
- Input normalization and validation.
- Import action and reason classification.
- Database diff and source timestamp handling.
- Transactional import application.
- Dry-run preview processing.
- CLI commands and HTTP API endpoints.
- React-based import dashboard.

Generated or suggested code was reviewed, adapted, and tested as part of the development process.

### 3. Debugging and Code Review

ChatGPT helped investigate implementation issues, reason about edge cases, and review potential failure scenarios.

This included:

- CSV parsing edge cases, including quoted and multiline fields.
- Duplicate and conflicting enrolment records.
- Stale source timestamps.
- Database transaction and concurrency behaviour.
- API validation and error handling.
- Memory usage and large-file processing.

### 4. Testing Support

AI assistance was used to identify test scenarios, review expected behaviour, and investigate test failures.

Tests were executed in the Docker environment. Test results and application behaviour were checked against the actual implementation rather than assumed from AI-generated suggestions.

### 5. Documentation

AI assisted with drafting and reviewing:

- README.md
- DECISIONS.md
- AI_USAGE.md

Documentation was checked against the implemented behaviour and the challenge requirements.

## Human Review and Responsibility

The developer was responsible for directing the implementation work and verifying the resulting application.

This included:

- Providing the project requirements and clarifying expected behaviour.
- Discussing and deciding implementation approaches with AI assistance.
- Reviewing proposed solutions and requesting changes where necessary.
- Executing development commands and running automated tests in the Docker environment.
- Sharing actual command output, errors, and application behaviour for investigation.
- Checking the implementation through CLI commands, API requests, database results, and browser testing.
- Reviewing the project documentation and deciding what would be included in the submission.

ChatGPT provided substantial assistance with architecture discussions, code generation and refinement, debugging, test development, and documentation. The developer used the resulting suggestions and implementation changes as part of an iterative development and verification process.

The reported test results and manual checks reflect commands executed and results observed in the development environment. They are not claims that every possible scenario has been independently verified.

The developer takes responsibility for understanding the submitted implementation, its design decisions, its limitations, and the final deliverables.

## Verification

The implementation was tested in the provided Docker-based development environment.

The last recorded automated test run completed with:

- **59 tests passed**
- **0 tests failed**

Additional manual checks covered CLI behaviour, API endpoints, frontend workflows, malformed CSV handling, import application, rejects export, and a 200,000-row dry-run benchmark under a 128 MB PHP memory limit.

These results represent observed test runs in the development environment, not a guarantee of behaviour in every production environment.

## Transparency

AI was used throughout development as a technical assistant for reasoning, coding support, debugging, testing guidance, and documentation.

The final implementation, its verification, and the submitted work remain the developer's responsibility.