<?php

declare(strict_types=1);

use EnrolmentSync\Import\Classification\DatabaseDiffEngine;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$host = getenv('DB_HOST') ?: 'db';
$port = getenv('DB_PORT') ?: '5432';
$name = getenv('DB_NAME') ?: 'sync';
$user = getenv('DB_USER') ?: 'sync';
$password = getenv('DB_PASSWORD') ?: 'sync';

$dsn = sprintf(
    'pgsql:host=%s;port=%s;dbname=%s',
    $host,
    $port,
    $name
);

$connection = new PDO(
    $dsn,
    $user,
    $password,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]
);

$diffEngine = new DatabaseDiffEngine($connection);

$testsPassed = 0;
$testsFailed = 0;

/**
 * @param callable(): void $callback
 */
function test(
    string $description,
    callable $callback,
    int &$passed,
    int &$failed
): void {
    try {
        $callback();
        $passed++;

        echo "[PASS] {$description}" . PHP_EOL;
    } catch (Throwable $exception) {
        $failed++;

        echo "[FAIL] {$description}: {$exception->getMessage()}"
            . PHP_EOL;
    }
}

/**
 * @throws RuntimeException
 */
function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Creates an import batch for testing.
 */
function createBatch(PDO $connection): int
{
    $unique = bin2hex(random_bytes(16));

    $statement = $connection->prepare(
        <<<'SQL'
            INSERT INTO import_batches (
                original_filename,
                file_sha256,
                status
            )
            VALUES (
                :original_filename,
                :file_sha256,
                'previewed'
            )
            RETURNING id
            SQL
    );

    $statement->execute([
        'original_filename' => 'database-diff-test-' . $unique . '.csv',
        'file_sha256' => hash('sha256', $unique),
    ]);

    return (int) $statement->fetchColumn();
}

/**
 * Inserts a staged import row.
 *
 * @param array<string, mixed> $overrides
 */
function insertRow(
    PDO $connection,
    int $batchId,
    int $lineNumber,
    array $overrides = []
): void {
    $data = array_merge([
        'normalized_email' => 'student@example.com',
        'course_code' => 'PHY210',
        'role' => 'student',
        'starts_at' => '2026-03-11 09:00:00+00',
        'ends_at' => '2026-11-11 17:00:00+00',
        'status' => 'active',
        'source_updated_at' => '2026-02-11 08:00:00+00',
        'action' => null,
        'reason' => 'ok',
    ], $overrides);

    $statement = $connection->prepare(
        <<<'SQL'
            INSERT INTO import_rows (
                batch_id,
                line_number,
                raw_row,
                normalized_email,
                course_code,
                role,
                starts_at,
                ends_at,
                status,
                source_updated_at,
                action,
                reason
            )
            VALUES (
                :batch_id,
                :line_number,
                CAST(:raw_row AS jsonb),
                :normalized_email,
                :course_code,
                :role,
                :starts_at,
                :ends_at,
                :status,
                :source_updated_at,
                :action,
                :reason
            )
            SQL
    );

    $statement->execute([
        'batch_id' => $batchId,
        'line_number' => $lineNumber,
        'raw_row' => json_encode($data, JSON_THROW_ON_ERROR),
        'normalized_email' => $data['normalized_email'],
        'course_code' => $data['course_code'],
        'role' => $data['role'],
        'starts_at' => $data['starts_at'],
        'ends_at' => $data['ends_at'],
        'status' => $data['status'],
        'source_updated_at' => $data['source_updated_at'],
        'action' => $data['action'],
        'reason' => $data['reason'],
    ]);
}

/**
 * Creates an existing person, course and enrolment.
 *
 * @param array<string, mixed> $overrides
 * @return array{email: string, course_code: string}
 */
function createExistingEnrolment(
    PDO $connection,
    array &$cleanup,
    array $overrides = []
): array {
    $unique = bin2hex(random_bytes(8));

    $email = 'existing-' . $unique . '@example.com';
    $courseCode = 'TST' . strtoupper($unique);

    $data = array_merge([
        'role' => 'student',
        'starts_at' => '2026-03-11 09:00:00+00',
        'ends_at' => '2026-11-11 17:00:00+00',
        'status' => 'active',
        'source_updated_at' => '2026-02-11 08:00:00+00',
    ], $overrides);

    $personStatement = $connection->prepare(
        <<<'SQL'
            INSERT INTO people (
                email_normalized,
                first_name,
                last_name
            )
            VALUES (
                :email,
                'Test',
                'Student'
            )
            RETURNING id
            SQL
    );

    $personStatement->execute([
        'email' => $email,
    ]);

    $personId = (int) $personStatement->fetchColumn();

    $courseStatement = $connection->prepare(
        <<<'SQL'
            INSERT INTO courses (course_code)
            VALUES (:course_code)
            RETURNING id
            SQL
    );

    $courseStatement->execute([
        'course_code' => $courseCode,
    ]);

    $courseId = (int) $courseStatement->fetchColumn();

    $enrolmentStatement = $connection->prepare(
        <<<'SQL'
            INSERT INTO enrolments (
                person_id,
                course_id,
                role,
                starts_at,
                ends_at,
                status,
                source_updated_at
            )
            VALUES (
                :person_id,
                :course_id,
                :role,
                :starts_at,
                :ends_at,
                :status,
                :source_updated_at
            )
            RETURNING id
            SQL
    );

    $enrolmentStatement->execute([
        'person_id' => $personId,
        'course_id' => $courseId,
        'role' => $data['role'],
        'starts_at' => $data['starts_at'],
        'ends_at' => $data['ends_at'],
        'status' => $data['status'],
        'source_updated_at' => $data['source_updated_at'],
    ]);

    $cleanup[] = [
        'email' => $email,
        'course_code' => $courseCode,
    ];

    return [
        'email' => $email,
        'course_code' => $courseCode,
    ];
}

/**
 * Retrieves a staged row.
 *
 * @return array<string, mixed>
 */
function getRow(
    PDO $connection,
    int $batchId,
    int $lineNumber
): array {
    $statement = $connection->prepare(
        <<<'SQL'
            SELECT line_number, action, reason
            FROM import_rows
            WHERE batch_id = :batch_id
              AND line_number = :line_number
            SQL
    );

    $statement->execute([
        'batch_id' => $batchId,
        'line_number' => $lineNumber,
    ]);

    $row = $statement->fetch();

    if ($row === false) {
        throw new RuntimeException(
            "Staged row {$lineNumber} was not found."
        );
    }

    return $row;
}

/**
 * Retrieves the stored enrolment timestamp.
 */
function getStoredSourceTimestamp(
    PDO $connection,
    string $email,
    string $courseCode
): string {
    $statement = $connection->prepare(
        <<<'SQL'
            SELECT enrolment.source_updated_at
            FROM enrolments AS enrolment
            INNER JOIN people AS person
                ON person.id = enrolment.person_id
            INNER JOIN courses AS course
                ON course.id = enrolment.course_id
            WHERE person.email_normalized = :email
              AND course.course_code = :course_code
            SQL
    );

    $statement->execute([
        'email' => $email,
        'course_code' => $courseCode,
    ]);

    $timestamp = $statement->fetchColumn();

    if ($timestamp === false) {
        throw new RuntimeException('Existing enrolment was not found.');
    }

    return (string) $timestamp;
}

/**
 * Removes test batches and their staged rows.
 */
function deleteBatch(PDO $connection, int $batchId): void
{
    $statement = $connection->prepare(
        'DELETE FROM import_batches WHERE id = :id'
    );

    $statement->execute(['id' => $batchId]);
}

/**
 * Removes test enrolments, people and courses.
 *
 * @param array<int, array{email: string, course_code: string}> $cleanup
 */
function cleanupFixtures(PDO $connection, array $cleanup): void
{
    foreach ($cleanup as $fixture) {
        $statement = $connection->prepare(
            <<<'SQL'
                DELETE FROM enrolments
                WHERE person_id = (
                    SELECT id
                    FROM people
                    WHERE email_normalized = :email
                )
                AND course_id = (
                    SELECT id
                    FROM courses
                    WHERE course_code = :course_code
                )
                SQL
        );

        $statement->execute([
            'email' => $fixture['email'],
            'course_code' => $fixture['course_code'],
        ]);

        $statement = $connection->prepare(
            'DELETE FROM people WHERE email_normalized = :email'
        );

        $statement->execute([
            'email' => $fixture['email'],
        ]);

        $statement = $connection->prepare(
            'DELETE FROM courses WHERE course_code = :course_code'
        );

        $statement->execute([
            'course_code' => $fixture['course_code'],
        ]);
    }
}

$batchIds = [];
$fixtures = [];

try {
    // Test 1: New enrolment.
    test(
        'new email and course combination is classified as create',
        function () use ($connection, $diffEngine, &$batchIds): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1);

            $diffEngine->classify($batchId);

            $row = getRow($connection, $batchId, 1);

            expect(
                $row['action'] === 'create'
                    && $row['reason'] === 'ok',
                'Expected create / ok for a new enrolment.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 2: Newer incoming data with changed fields.
    test(
        'newer incoming data with changed fields is classified as update',
        function () use (
            $connection,
            $diffEngine,
            &$batchIds,
            &$fixtures
        ): void {
            $fixture = createExistingEnrolment($connection, $fixtures);

            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1, [
                'normalized_email' => $fixture['email'],
                'course_code' => $fixture['course_code'],
                'starts_at' => '2026-04-11 09:00:00+00',
                'source_updated_at' => '2026-03-11 08:00:00+00',
            ]);

            $diffEngine->classify($batchId);

            $row = getRow($connection, $batchId, 1);

            expect(
                $row['action'] === 'update'
                    && $row['reason'] === 'ok',
                'Expected update / ok for newer changed data.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 3: Identical existing data.
    test(
        'identical data and timestamp are classified as unchanged',
        function () use (
            $connection,
            $diffEngine,
            &$batchIds,
            &$fixtures
        ): void {
            $fixture = createExistingEnrolment($connection, $fixtures);

            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1, [
                'normalized_email' => $fixture['email'],
                'course_code' => $fixture['course_code'],
            ]);

            $diffEngine->classify($batchId);

            $row = getRow($connection, $batchId, 1);

            expect(
                $row['action'] === 'unchanged'
                    && $row['reason'] === 'ok',
                'Expected unchanged / ok for identical data.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 4: Older incoming source timestamp.
    test(
        'older incoming data is skipped as stale_source',
        function () use (
            $connection,
            $diffEngine,
            &$batchIds,
            &$fixtures
        ): void {
            $fixture = createExistingEnrolment(
                $connection,
                $fixtures,
                [
                    'source_updated_at' => '2026-05-11 08:00:00+00',
                ]
            );

            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1, [
                'normalized_email' => $fixture['email'],
                'course_code' => $fixture['course_code'],
                'starts_at' => '2026-04-11 09:00:00+00',
                'source_updated_at' => '2026-03-11 08:00:00+00',
            ]);

            $diffEngine->classify($batchId);

            $row = getRow($connection, $batchId, 1);

            expect(
                $row['action'] === 'skip'
                    && $row['reason'] === 'stale_source',
                'Expected skip / stale_source for older incoming data.'
            );

            $storedTimestamp = getStoredSourceTimestamp(
                $connection,
                $fixture['email'],
                $fixture['course_code']
            );

            expect(
                str_contains($storedTimestamp, '2026-05-11'),
                'The stored source timestamp must not be overwritten.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 5: Equal timestamp with changed data.
    test(
        'equal timestamp with changed data is classified as update',
        function () use (
            $connection,
            $diffEngine,
            &$batchIds,
            &$fixtures
        ): void {
            $fixture = createExistingEnrolment($connection, $fixtures);

            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1, [
                'normalized_email' => $fixture['email'],
                'course_code' => $fixture['course_code'],
                'starts_at' => '2026-04-11 09:00:00+00',
            ]);

            $diffEngine->classify($batchId);

            $row = getRow($connection, $batchId, 1);

            expect(
                $row['action'] === 'update'
                    && $row['reason'] === 'ok',
                'Expected update / ok when equal timestamps have changed data.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 6: Existing classifications must not be changed.
    test(
        'previously classified rows are not reclassified',
        function () use (
            $connection,
            $diffEngine,
            &$batchIds
        ): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1, [
                'action' => 'skip',
                'reason' => 'invalid_email',
            ]);

            insertRow($connection, $batchId, 2, [
                'action' => 'conflict',
                'reason' => 'role_conflict_in_file',
            ]);

            insertRow($connection, $batchId, 3);

            $diffEngine->classify($batchId);

            $invalid = getRow($connection, $batchId, 1);
            $conflict = getRow($connection, $batchId, 2);
            $valid = getRow($connection, $batchId, 3);

            expect(
                $invalid['action'] === 'skip'
                    && $invalid['reason'] === 'invalid_email',
                'The invalid row must remain unchanged.'
            );

            expect(
                $conflict['action'] === 'conflict'
                    && $conflict['reason'] === 'role_conflict_in_file',
                'The conflict row must remain unchanged.'
            );

            expect(
                $valid['action'] === 'create'
                    && $valid['reason'] === 'ok',
                'The valid row should still be classified.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 7: Batch isolation.
    test(
        'classifying one batch does not modify another batch',
        function () use (
            $connection,
            $diffEngine,
            &$batchIds
        ): void {
            $firstBatch = createBatch($connection);
            $secondBatch = createBatch($connection);

            $batchIds[] = $firstBatch;
            $batchIds[] = $secondBatch;

            insertRow($connection, $firstBatch, 1);

            insertRow($connection, $secondBatch, 1);

            $diffEngine->classify($firstBatch);

            $firstRow = getRow($connection, $firstBatch, 1);
            $secondRow = getRow($connection, $secondBatch, 1);

            expect(
                $firstRow['action'] === 'create'
                    && $firstRow['reason'] === 'ok',
                'The target batch should be classified.'
            );

            expect(
                $secondRow['action'] === null
                    && $secondRow['reason'] === 'ok',
                'The other batch must remain untouched.'
            );
        },
        $testsPassed,
        $testsFailed
    );
} finally {
    foreach (array_unique($batchIds) as $batchId) {
        deleteBatch($connection, $batchId);
    }

    cleanupFixtures($connection, $fixtures);
}

echo PHP_EOL;
echo "Passed: {$testsPassed}" . PHP_EOL;
echo "Failed: {$testsFailed}" . PHP_EOL;

exit($testsFailed === 0 ? 0 : 1);
