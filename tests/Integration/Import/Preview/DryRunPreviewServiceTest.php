<?php

declare(strict_types=1);

use EnrolmentSync\Import\Classification\DatabaseDiffEngine;
use EnrolmentSync\Import\Classification\InFileClassifier;
use EnrolmentSync\Import\Csv\CsvReader;
use EnrolmentSync\Import\Preview\DryRunPreviewService;
use EnrolmentSync\Import\Validation\EmailNormalizer;
use EnrolmentSync\Import\Validation\LocalDateTimeParser;
use EnrolmentSync\Import\Validation\NameNormalizer;
use EnrolmentSync\Import\Validation\RowValidator;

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
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);

$service = new DryRunPreviewService(
    $connection,
    new CsvReader(),
    new RowValidator(
        new EmailNormalizer(),
        new NameNormalizer(),
        new LocalDateTimeParser()
    ),
    new InFileClassifier($connection),
    new DatabaseDiffEngine($connection)
);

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
 * @param array<string, mixed> $overrides
 * @return array<string, string>
 */
function csvRow(array $overrides = []): array
{
    return array_merge([
        'email' => 'student@example.com',
        'first_name' => '  Linh   ',
        'last_name' => ' Nakamura ',
        'course_code' => ' PHY210 ',
        'role' => 'student',
        'starts_at' => '2026-03-11T09:00:00',
        'ends_at' => '2026-11-11T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-11T08:00:00',
    ], $overrides);
}

/**
 * Creates a CSV file for a test.
 *
 * @param array<int, array<string, string>> $rows
 */
function createCsvFile(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'enrolment-dry-run-');

    if ($path === false) {
        throw new RuntimeException(
            'Unable to create a temporary CSV file.'
        );
    }

    $handle = fopen($path, 'wb');

    if ($handle === false) {
        unlink($path);

        throw new RuntimeException(
            'Unable to open the temporary CSV file.'
        );
    }

    try {
        fputcsv($handle, [
            'email',
            'first_name',
            'last_name',
            'course_code',
            'role',
            'starts_at',
            'ends_at',
            'status',
            'source_updated_at',
        ], ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($handle, array_values($row), ',', '"', '');
        }
    } finally {
        fclose($handle);
    }

    return $path;
}

/**
 * Returns row counts for permanent tables.
 *
 * @return array<string, int>
 */
function getPermanentTableCounts(PDO $connection): array
{
    $tables = [
        'people',
        'courses',
        'enrolments',
        'import_batches',
        'import_rows',
    ];

    $counts = [];

    foreach ($tables as $table) {
        // Table names come exclusively from the fixed list above.
        $counts[$table] = (int) $connection
            ->query("SELECT COUNT(*) FROM {$table}")
            ->fetchColumn();
    }

    return $counts;
}

/**
 * Seeds an existing person, course, and enrolment.
 *
 * The supplied email and course code must be unique to this test.
 */
function seedExistingEnrolment(
    PDO $connection,
    string $email,
    string $courseCode,
    string $role = 'student',
    string $status = 'active',
    string $sourceUpdatedAt = '2026-02-10 19:00:00+00',
): void {
    $connection->beginTransaction();

    try {
        $personStatement = $connection->prepare(
            <<<'SQL'
                INSERT INTO people (
                    email_normalized,
                    first_name,
                    last_name
                )
                VALUES (
                    :email,
                    'Linh',
                    'Nakamura'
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
                    '2026-03-10 20:00:00+00',
                    '2026-11-11 04:00:00+00',
                    :status,
                    :source_updated_at
                )
                SQL
        );

        $enrolmentStatement->execute([
            'person_id' => $personId,
            'course_id' => $courseId,
            'role' => $role,
            'status' => $status,
            'source_updated_at' => $sourceUpdatedAt,
        ]);

        $connection->commit();
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }

        throw $exception;
    }
}

/**
 * Removes seeded enrolment, person, and course records.
 */
function deleteSeededPerson(
    PDO $connection,
    string $email,
    string $courseCode
): void {
    $connection->beginTransaction();

    try {
        $deleteEnrolment = $connection->prepare(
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

        $deleteEnrolment->execute([
            'email' => $email,
            'course_code' => $courseCode,
        ]);

        $deletePerson = $connection->prepare(
            <<<'SQL'
                DELETE FROM people
                WHERE email_normalized = :email
                SQL
        );

        $deletePerson->execute([
            'email' => $email,
        ]);

        $deleteCourse = $connection->prepare(
            <<<'SQL'
                DELETE FROM courses
                WHERE course_code = :course_code
                SQL
        );

        $deleteCourse->execute([
            'course_code' => $courseCode,
        ]);

        $connection->commit();
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }

        throw $exception;
    }
}

/**
 * Verifies an expected classification.
 *
 * @param array<int, array{line: int, action: string, reason: string}> $rows
 */
function expectClassification(
    array $rows,
    int $line,
    string $action,
    string $reason
): void {
    foreach ($rows as $row) {
        if ($row['line'] !== $line) {
            continue;
        }

        expect(
            $row['action'] === $action
                && $row['reason'] === $reason,
            sprintf(
                'Row %d expected %s / %s, received %s / %s.',
                $line,
                $action,
                $reason,
                $row['action'],
                $row['reason']
            )
        );

        return;
    }

    throw new RuntimeException(
        "Classification for row {$line} was not returned."
    );
}

/**
 * @param class-string<Throwable> $exceptionClass
 */
function expectException(
    string $exceptionClass,
    callable $callback,
    string $message
): void {
    try {
        $callback();
    } catch (Throwable $exception) {
        if ($exception instanceof $exceptionClass) {
            return;
        }

        throw new RuntimeException(
            $message . ' Unexpected exception: '
            . $exception::class . ': ' . $exception->getMessage(),
            previous: $exception
        );
    }

    throw new RuntimeException($message);
}

$tempFiles = [];

$suffix = bin2hex(random_bytes(6));

$seededEmails = [
    "unchanged-{$suffix}@example.com",
    "update-{$suffix}@example.com",
    "stale-{$suffix}@example.com",
];

try {
    // Test 1: Valid rows are classified against an empty database.
    test(
        'valid CSV rows are classified as create against an empty database',
        function () use (
            $service,
            &$tempFiles,
            $suffix
        ): void {
            $path = createCsvFile([
                csvRow([
                    'email' => "new-1-{$suffix}@example.com",
                    'course_code' => "PHY-1-{$suffix}",
                ]),
                csvRow([
                    'email' => "new-2-{$suffix}@example.com",
                    'course_code' => "PHY-2-{$suffix}",
                ]),
            ]);

            $tempFiles[] = $path;

            $rows = [];

            $result = $service->preview(
                $path,
                function (array $row) use (&$rows): void {
                    $rows[] = $row;
                }
            );

            expect(
                $result['total_rows'] === 2,
                'Expected two processed rows.'
            );

            expect(
                $result['created'] === 2,
                'Expected two create classifications.'
            );

            expect(
                $result['updated'] === 0
                    && $result['unchanged'] === 0
                    && $result['skipped'] === 0
                    && $result['conflicts'] === 0,
                'Unexpected classification counts.'
            );

            expect(
                count($rows) === 2,
                'Expected two callback invocations.'
            );

            expectClassification($rows, 1, 'create', 'ok');
            expectClassification($rows, 2, 'create', 'ok');
        },
        $testsPassed,
        $testsFailed
    );

    // Test 2: Existing enrolments are diffed without being modified.
    test(
        'existing enrolments produce unchanged update and stale classifications',
        function () use (
            $connection,
            $service,
            &$tempFiles,
            $seededEmails,
            $suffix
        ): void {
            seedExistingEnrolment(
                $connection,
                $seededEmails[0],
                "UNCHANGED-{$suffix}"
            );

            seedExistingEnrolment(
                $connection,
                $seededEmails[1],
                "UPDATE-{$suffix}"
            );

            seedExistingEnrolment(
                $connection,
                $seededEmails[2],
                "STALE-{$suffix}",
                sourceUpdatedAt: '2026-02-12 19:00:00+00'
            );

            $path = createCsvFile([
                // Matches the stored enrolment.
                csvRow([
                    'email' => $seededEmails[0],
                    'course_code' => "UNCHANGED-{$suffix}",
                ]),

                // Newer source timestamp and changed status.
                csvRow([
                    'email' => $seededEmails[1],
                    'course_code' => "UPDATE-{$suffix}",
                    'status' => 'suspended',
                    'source_updated_at' => '2026-02-12T08:00:00',
                ]),

                // Older source timestamp than the stored enrolment.
                csvRow([
                    'email' => $seededEmails[2],
                    'course_code' => "STALE-{$suffix}",
                    'source_updated_at' => '2026-02-11T08:00:00',
                ]),
            ]);

            $tempFiles[] = $path;

            $before = getPermanentTableCounts($connection);

            $rows = [];

            $result = $service->preview(
                $path,
                function (array $row) use (&$rows): void {
                    $rows[] = $row;
                }
            );

            $after = getPermanentTableCounts($connection);

            expect(
                $result['unchanged'] === 1
                    && $result['updated'] === 1
                    && $result['skipped'] === 1,
                'Expected one unchanged, one update, and one skipped row.'
            );

            expect(
                $before === $after,
                'Dry-run changed permanent table row counts.'
            );

            expectClassification($rows, 1, 'unchanged', 'ok');
            expectClassification($rows, 2, 'update', 'ok');
            expectClassification($rows, 3, 'skip', 'stale_source');
        },
        $testsPassed,
        $testsFailed
    );

    // Test 3: Invalid and duplicate rows retain their classifications.
    test(
        'invalid and duplicate rows are classified correctly',
        function () use (
            $service,
            &$tempFiles,
            $suffix
        ): void {
            $path = createCsvFile([
                csvRow([
                    'email' => 'not-an-email',
                    'course_code' => "INVALID-{$suffix}",
                ]),
                csvRow([
                    'email' => "duplicate-{$suffix}@example.com",
                    'course_code' => "DUPLICATE-{$suffix}",
                    'source_updated_at' => '2026-02-11T08:00:00',
                ]),
                csvRow([
                    'email' => "duplicate-{$suffix}@example.com",
                    'course_code' => "DUPLICATE-{$suffix}",
                    'source_updated_at' => '2026-02-11T09:00:00',
                ]),
            ]);

            $tempFiles[] = $path;

            $rows = [];

            $result = $service->preview(
                $path,
                function (array $row) use (&$rows): void {
                    $rows[] = $row;
                }
            );

            expect(
                $result['created'] === 1
                    && $result['skipped'] === 2,
                'Expected one create and two skipped rows.'
            );

            expectClassification($rows, 1, 'skip', 'invalid_email');
            expectClassification($rows, 2, 'create', 'ok');
            expectClassification(
                $rows,
                3,
                'skip',
                'duplicate_in_file'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 4: Role conflicts classify every involved row.
    test(
        'role conflicts classify every matching row as conflict',
        function () use (
            $service,
            &$tempFiles,
            $suffix
        ): void {
            $email = "conflict-{$suffix}@example.com";
            $course = "CONFLICT-{$suffix}";

            $path = createCsvFile([
                csvRow([
                    'email' => $email,
                    'course_code' => $course,
                    'role' => 'student',
                ]),
                csvRow([
                    'email' => $email,
                    'course_code' => $course,
                    'role' => 'teacher',
                ]),
            ]);

            $tempFiles[] = $path;

            $rows = [];

            $result = $service->preview(
                $path,
                function (array $row) use (&$rows): void {
                    $rows[] = $row;
                }
            );

            expect(
                $result['conflicts'] === 2,
                'Expected both rows to be conflicts.'
            );

            expectClassification(
                $rows,
                1,
                'conflict',
                'role_conflict_in_file'
            );

            expectClassification(
                $rows,
                2,
                'conflict',
                'role_conflict_in_file'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 5: Callback rows must be emitted in CSV order.
    test(
        'callback receives classifications in CSV row order',
        function () use (
            $service,
            &$tempFiles,
            $suffix
        ): void {
            $path = createCsvFile([
                csvRow([
                    'email' => "order-1-{$suffix}@example.com",
                    'course_code' => "ORDER-1-{$suffix}",
                ]),
                csvRow([
                    'email' => 'invalid-email',
                    'course_code' => "ORDER-2-{$suffix}",
                ]),
                csvRow([
                    'email' => "order-3-{$suffix}@example.com",
                    'course_code' => "ORDER-3-{$suffix}",
                ]),
            ]);

            $tempFiles[] = $path;

            $lines = [];

            $service->preview(
                $path,
                function (array $row) use (&$lines): void {
                    $lines[] = $row['line'];
                }
            );

            expect(
                $lines === [1, 2, 3],
                'Callback rows were not returned in CSV order.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 6: Dry-run must not change permanent table counts.
    test(
        'dry-run leaves all permanent table row counts unchanged',
        function () use (
            $connection,
            $service,
            &$tempFiles,
            $suffix
        ): void {
            $path = createCsvFile([
                csvRow([
                    'email' => "no-write-{$suffix}@example.com",
                    'course_code' => "NO-WRITE-{$suffix}",
                ]),
            ]);

            $tempFiles[] = $path;

            $before = getPermanentTableCounts($connection);

            $service->preview(
                $path,
                static function (array $row): void {
                    // Consume the callback without storing results.
                }
            );

            $after = getPermanentTableCounts($connection);

            expect(
                $before === $after,
                'Dry-run changed one or more permanent table counts.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 7: Invalid input must roll back the temporary operation.
    test(
        'unsupported role aborts dry-run and leaves no open transaction',
        function () use (
            $connection,
            $service,
            &$tempFiles,
            $suffix
        ): void {
            $path = createCsvFile([
                csvRow([
                    'email' => "invalid-role-{$suffix}@example.com",
                    'course_code' => "INVALID-ROLE-{$suffix}",
                    'role' => 'administrator',
                ]),
            ]);

            $tempFiles[] = $path;

            $before = getPermanentTableCounts($connection);

            expectException(
                RuntimeException::class,
                fn () => $service->preview(
                    $path,
                    static function (array $row): void {
                    }
                ),
                'Expected unsupported role to abort dry-run.'
            );

            expect(
                !$connection->inTransaction(),
                'The failed dry-run left a transaction open.'
            );

            $after = getPermanentTableCounts($connection);

            expect(
                $before === $after,
                'Failed dry-run changed permanent table counts.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 8: Missing files must fail before opening a transaction.
    test(
        'missing CSV file is rejected without opening a transaction',
        function () use (
            $connection,
            $service
        ): void {
            expectException(
                RuntimeException::class,
                fn () => $service->preview(
                    sys_get_temp_dir() . '/missing-dry-run-file.csv',
                    static function (array $row): void {
                    }
                ),
                'Expected missing CSV file to be rejected.'
            );

            expect(
                !$connection->inTransaction(),
                'Missing file check unexpectedly opened a transaction.'
            );
        },
        $testsPassed,
        $testsFailed
    );
} finally {
    $seededCourses = [
        "UNCHANGED-{$suffix}",
        "UPDATE-{$suffix}",
        "STALE-{$suffix}",
    ];

    foreach ($seededEmails as $index => $email) {
        deleteSeededPerson(
            $connection,
            $email,
            $seededCourses[$index]
        );
    }

    foreach (array_unique($tempFiles) as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

echo PHP_EOL;
echo "Passed: {$testsPassed}" . PHP_EOL;
echo "Failed: {$testsFailed}" . PHP_EOL;

exit($testsFailed === 0 ? 0 : 1);
