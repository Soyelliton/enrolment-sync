<?php

declare(strict_types=1);

use EnrolmentSync\Import\Apply\ImportApplier;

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

$applier = new ImportApplier($connection);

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
 * Creates a previewed import batch.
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
        'original_filename' => 'import-applier-test-' . $unique . '.csv',
        'file_sha256' => hash('sha256', $unique),
    ]);

    return (int) $statement->fetchColumn();
}

/**
 * Inserts a staged row with a specified action.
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
        'first_name' => 'Test',
        'last_name' => 'Student',
        'course_code' => 'PHY210',
        'role' => 'student',
        'starts_at' => '2026-03-11 09:00:00+00',
        'ends_at' => '2026-11-11 17:00:00+00',
        'status' => 'active',
        'source_updated_at' => '2026-02-11 08:00:00+00',
        'action' => 'create',
        'reason' => 'ok',
    ], $overrides);

    $statement = $connection->prepare(
        <<<'SQL'
            INSERT INTO import_rows (
                batch_id,
                line_number,
                raw_row,
                normalized_email,
                first_name,
                last_name,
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
                :first_name,
                :last_name,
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
        'first_name' => $data['first_name'],
        'last_name' => $data['last_name'],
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
    array &$fixtures,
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
                'Existing',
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

    $fixtures[] = [
        'email' => $email,
        'course_code' => $courseCode,
    ];

    return [
        'email' => $email,
        'course_code' => $courseCode,
    ];
}

/**
 * Retrieves an enrolment.
 *
 * @return array<string, mixed>
 */
function getEnrolment(
    PDO $connection,
    string $email,
    string $courseCode
): array {
    $statement = $connection->prepare(
        <<<'SQL'
            SELECT
                enrolment.role,
                enrolment.starts_at,
                enrolment.ends_at,
                enrolment.status,
                enrolment.source_updated_at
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

    $row = $statement->fetch();

    if ($row === false) {
        throw new RuntimeException('Enrolment was not found.');
    }

    return $row;
}

/**
 * Retrieves a batch.
 *
 * @return array<string, mixed>
 */
function getBatch(PDO $connection, int $batchId): array
{
    $statement = $connection->prepare(
        <<<'SQL'
            SELECT
                status,
                created_rows,
                updated_rows,
                unchanged_rows,
                skipped_rows,
                conflict_rows
            FROM import_batches
            WHERE id = :batch_id
            SQL
    );

    $statement->execute([
        'batch_id' => $batchId,
    ]);

    $row = $statement->fetch();

    if ($row === false) {
        throw new RuntimeException('Import batch was not found.');
    }

    return $row;
}

/**
 * Checks whether a person exists.
 */
function personExists(PDO $connection, string $email): bool
{
    $statement = $connection->prepare(
        'SELECT EXISTS (
            SELECT 1 FROM people WHERE email_normalized = :email
        )'
    );

    $statement->execute(['email' => $email]);

    return $statement->fetchColumn() === true
        || $statement->fetchColumn() === 't';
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
 * @param array<int, array{email: string, course_code: string}> $fixtures
 */
function cleanupFixtures(PDO $connection, array $fixtures): void
{
    foreach ($fixtures as $fixture) {
        $statement = $connection->prepare(
            <<<'SQL'
                DELETE FROM enrolments
                WHERE person_id = (
                    SELECT id FROM people
                    WHERE email_normalized = :email
                )
                AND course_id = (
                    SELECT id FROM courses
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
    // Test 1: Create a new enrolment.
    test(
        'creates a new person, course and enrolment',
        function () use (
            $connection,
            $applier,
            &$batchIds
        ): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            $email = 'new-' . bin2hex(random_bytes(8)) . '@example.com';
            $courseCode = 'NEW' . strtoupper(bin2hex(random_bytes(4)));

            insertRow($connection, $batchId, 1, [
                'normalized_email' => $email,
                'course_code' => $courseCode,
            ]);

            $result = $applier->apply($batchId);

            expect($result['created'] === 1, 'Expected one created row.');
            expect($result['updated'] === 0, 'Expected zero updates.');

            $enrolment = getEnrolment(
                $connection,
                $email,
                $courseCode
            );

            expect(
                $enrolment['role'] === 'student',
                'The enrolment role was not saved.'
            );

            expect(
                getBatch($connection, $batchId)['status'] === 'completed',
                'The batch should be completed.'
            );

            $fixtures = [];
            $fixtures[] = [
                'email' => $email,
                'course_code' => $courseCode,
            ];
        },
        $testsPassed,
        $testsFailed
    );

    // Test 2: Update an existing enrolment.
    test(
        'updates an existing enrolment with newer source data',
        function () use (
            $connection,
            $applier,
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
                'action' => 'update',
            ]);

            $result = $applier->apply($batchId);

            expect($result['updated'] === 1, 'Expected one updated row.');

            $enrolment = getEnrolment(
                $connection,
                $fixture['email'],
                $fixture['course_code']
            );

            expect(
                str_contains($enrolment['starts_at'], '2026-04-11'),
                'The enrolment start date was not updated.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 3: Preserve unchanged rows.
    test(
        'does not modify unchanged enrolments',
        function () use (
            $connection,
            $applier,
            &$batchIds,
            &$fixtures
        ): void {
            $fixture = createExistingEnrolment($connection, $fixtures);

            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1, [
                'normalized_email' => $fixture['email'],
                'course_code' => $fixture['course_code'],
                'action' => 'unchanged',
            ]);

            $result = $applier->apply($batchId);

            expect(
                $result['created'] === 0 && $result['updated'] === 0,
                'An unchanged row must not be written.'
            );

            expect(
                $result['unchanged'] === 1,
                'Expected one unchanged row.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 4: Preserve newer database data.
    test(
        'does not overwrite an enrolment with newer stored source data',
        function () use (
            $connection,
            $applier,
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
                'action' => 'update',
            ]);

            $result = $applier->apply($batchId);

            expect(
                $result['updated'] === 0,
                'Older incoming data must not update the enrolment.'
            );

            expect(
                $result['skipped'] === 1,
                'The unapplied row should be counted as skipped.'
            );

            $enrolment = getEnrolment(
                $connection,
                $fixture['email'],
                $fixture['course_code']
            );

            expect(
                str_contains(
                    $enrolment['starts_at'],
                    '2026-03-11'
                ),
                'The stored start date must remain unchanged.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 5: Existing skip and conflict rows are not applied.
    test(
        'does not apply skipped or conflicting rows',
        function () use (
            $connection,
            $applier,
            &$batchIds
        ): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            $email = 'rejected-' . bin2hex(random_bytes(8))
                . '@example.com';

            insertRow($connection, $batchId, 1, [
                'normalized_email' => $email,
                'action' => 'skip',
                'reason' => 'invalid_email',
            ]);

            insertRow($connection, $batchId, 2, [
                'normalized_email' => $email,
                'course_code' => 'CONFLICT101',
                'action' => 'conflict',
                'reason' => 'role_conflict_in_file',
            ]);

            $result = $applier->apply($batchId);

            expect($result['created'] === 0, 'No rows should be created.');
            expect($result['updated'] === 0, 'No rows should be updated.');
            expect($result['skipped'] === 1, 'Expected one skipped row.');
            expect($result['conflicts'] === 1, 'Expected one conflict.');

            $statement = $connection->prepare(
                'SELECT COUNT(*) FROM people WHERE email_normalized = :email'
            );

            $statement->execute(['email' => $email]);

            expect(
                (int) $statement->fetchColumn() === 0,
                'Rejected rows must not create people.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 6: A completed batch cannot be applied again.
    test(
        'prevents applying the same completed batch twice',
        function () use (
            $connection,
            $applier,
            &$batchIds
        ): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            $email = 'repeat-' . bin2hex(random_bytes(8))
                . '@example.com';

            $courseCode = 'REP' . strtoupper(bin2hex(random_bytes(4)));

            insertRow($connection, $batchId, 1, [
                'normalized_email' => $email,
                'course_code' => $courseCode,
            ]);

            $firstResult = $applier->apply($batchId);

            expect(
                $firstResult['created'] === 1,
                'The first apply should create one enrolment.'
            );

            $secondApplyRejected = false;

            try {
                $applier->apply($batchId);
            } catch (RuntimeException) {
                $secondApplyRejected = true;
            }

            expect(
                $secondApplyRejected,
                'A completed batch must not be applied again.'
            );

            $fixtures[] = [
                'email' => $email,
                'course_code' => $courseCode,
            ];
        },
        $testsPassed,
        $testsFailed
    );

    // Test 7: Database failure rolls back the entire apply.
    test(
        'rolls back all database changes when apply fails',
        function () use (
            $connection,
            $applier,
            &$batchIds
        ): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            $email = 'rollback-' . bin2hex(random_bytes(8))
                . '@example.com';

            $courseCode = 'ROLL' . strtoupper(bin2hex(random_bytes(4)));

            insertRow($connection, $batchId, 1, [
                'normalized_email' => $email,
                'course_code' => $courseCode,
                'role' => 'invalid-role',
            ]);

            $applyFailed = false;

            try {
                $applier->apply($batchId);
            } catch (PDOException) {
                $applyFailed = true;
            }

            expect(
                $applyFailed,
                'Expected the invalid role to cause a database error.'
            );

            $statement = $connection->prepare(
                'SELECT COUNT(*) FROM people WHERE email_normalized = :email'
            );

            $statement->execute(['email' => $email]);

            expect(
                (int) $statement->fetchColumn() === 0,
                'Person insertion should have been rolled back.'
            );

            $statement = $connection->prepare(
                'SELECT COUNT(*) FROM courses WHERE course_code = :course_code'
            );

            $statement->execute(['course_code' => $courseCode]);

            expect(
                (int) $statement->fetchColumn() === 0,
                'Course insertion should have been rolled back.'
            );

            expect(
                getBatch($connection, $batchId)['status'] === 'previewed',
                'The batch status should return to previewed after rollback.'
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
