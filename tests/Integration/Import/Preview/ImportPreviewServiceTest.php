<?php

declare(strict_types=1);

use EnrolmentSync\Import\Classification\DatabaseDiffEngine;
use EnrolmentSync\Import\Classification\InFileClassifier;
use EnrolmentSync\Import\Preview\ImportPreviewService;
use EnrolmentSync\Import\Csv\CsvReader;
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

$service = new ImportPreviewService(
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
    $path = tempnam(sys_get_temp_dir(), 'enrolment-preview-');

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
 * Returns a staged row.
 *
 * @return array<string, mixed>
 */
function getStagedRow(
    PDO $connection,
    int $batchId,
    int $lineNumber
): array {
    $statement = $connection->prepare(
        <<<'SQL'
            SELECT
                line_number,
                normalized_email,
                course_code,
                role,
                action,
                reason,
                raw_row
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
 * Checks whether a batch exists for a file checksum.
 */
function batchExists(PDO $connection, string $fileHash): bool
{
    $statement = $connection->prepare(
        <<<'SQL'
            SELECT COUNT(*)
            FROM import_batches
            WHERE file_sha256 = :file_hash
            SQL
    );

    $statement->execute([
        'file_hash' => $fileHash,
    ]);

    return (int) $statement->fetchColumn() > 0;
}

/**
 * Deletes a test batch and its staged rows.
 */
function deleteBatch(PDO $connection, int $batchId): void
{
    $statement = $connection->prepare(
        'DELETE FROM import_batches WHERE id = :id'
    );

    $statement->execute([
        'id' => $batchId,
    ]);
}

/**
 * Executes a callback and verifies the expected exception.
 *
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

$batchIds = [];
$tempFiles = [];

try {
    // Test 1: Valid CSV produces a create preview.
    test(
        'valid CSV produces a create preview with normalized data',
        function () use (
            $connection,
            $service,
            &$batchIds,
            &$tempFiles
        ): void {
            $path = createCsvFile([
                csvRow([
                    'email' => 'NEW-STUDENT@example.com',
                ]),
            ]);

            $tempFiles[] = $path;

            $result = $service->preview($path);
            $batchIds[] = $result['batch_id'];

            expect(
                $result['total_rows'] === 1,
                'Expected one processed row.'
            );

            expect(
                $result['created'] === 1,
                'Expected one create classification.'
            );

            expect(
                $result['updated'] === 0
                    && $result['unchanged'] === 0
                    && $result['skipped'] === 0
                    && $result['conflicts'] === 0,
                'Unexpected preview classification counts.'
            );

            $row = getStagedRow(
                $connection,
                $result['batch_id'],
                1
            );

            expect(
                $row['normalized_email'] === 'new-student@example.com',
                'Email should be normalized to lowercase.'
            );

            expect(
                $row['action'] === 'create'
                    && $row['reason'] === 'ok',
                'Expected create / ok classification.'
            );

            $rawRow = json_decode(
                $row['raw_row'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            expect(
                $rawRow['first_name'] === 'Linh'
                    && $rawRow['last_name'] === 'Nakamura',
                'Normalized display names should be stored in raw_row.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 2: Invalid email is staged as skip.
    test(
        'invalid email is staged as skip with invalid_email reason',
        function () use (
            $connection,
            $service,
            &$batchIds,
            &$tempFiles
        ): void {
            $path = createCsvFile([
                csvRow([
                    'email' => 'not-an-email',
                ]),
            ]);

            $tempFiles[] = $path;

            $result = $service->preview($path);
            $batchIds[] = $result['batch_id'];

            expect(
                $result['skipped'] === 1,
                'Expected one skipped row.'
            );

            $row = getStagedRow(
                $connection,
                $result['batch_id'],
                1
            );

            expect(
                $row['action'] === 'skip'
                    && $row['reason'] === 'invalid_email',
                'Expected skip / invalid_email.'
            );

            expect(
                $row['normalized_email'] === null,
                'Invalid email must not be staged as normalized email.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 3: Duplicate rows are classified.
    test(
        'later duplicate row is skipped as duplicate_in_file',
        function () use (
            $connection,
            $service,
            &$batchIds,
            &$tempFiles
        ): void {
            $path = createCsvFile([
                csvRow([
                    'email' => 'duplicate@example.com',
                    'source_updated_at' => '2026-02-11T08:00:00',
                ]),
                csvRow([
                    'email' => 'duplicate@example.com',
                    'source_updated_at' => '2026-02-11T09:00:00',
                ]),
            ]);

            $tempFiles[] = $path;

            $result = $service->preview($path);
            $batchIds[] = $result['batch_id'];

            expect(
                $result['created'] === 1
                    && $result['skipped'] === 1,
                'Expected one create and one skipped row.'
            );

            $first = getStagedRow(
                $connection,
                $result['batch_id'],
                1
            );

            $second = getStagedRow(
                $connection,
                $result['batch_id'],
                2
            );

            expect(
                $first['action'] === 'create',
                'First occurrence should be retained.'
            );

            expect(
                $second['action'] === 'skip'
                    && $second['reason'] === 'duplicate_in_file',
                'Later occurrence should be skipped as duplicate.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 4: Different roles for the same email/course conflict.
    test(
        'different roles for the same email and course produce conflicts',
        function () use (
            $connection,
            $service,
            &$batchIds,
            &$tempFiles
        ): void {
            $path = createCsvFile([
                csvRow([
                    'email' => 'role-conflict@example.com',
                    'role' => 'student',
                ]),
                csvRow([
                    'email' => 'role-conflict@example.com',
                    'role' => 'teacher',
                ]),
            ]);

            $tempFiles[] = $path;

            $result = $service->preview($path);
            $batchIds[] = $result['batch_id'];

            expect(
                $result['conflicts'] === 2,
                'Both rows should be classified as conflicts.'
            );

            foreach ([1, 2] as $lineNumber) {
                $row = getStagedRow(
                    $connection,
                    $result['batch_id'],
                    $lineNumber
                );

                expect(
                    $row['action'] === 'conflict'
                        && $row['reason'] === 'role_conflict_in_file',
                    "Row {$lineNumber} should be a role conflict."
                );
            }
        },
        $testsPassed,
        $testsFailed
    );

    // Test 5: Unsupported role is a controlled file error.
    test(
        'unsupported role reports its CSV row and rolls back the batch',
        function () use (
            $connection,
            $service,
            &$tempFiles
        ): void {
            $path = createCsvFile([
                csvRow([
                    'email' => 'valid-before-error@example.com',
                ]),
                csvRow([
                    'email' => 'invalid-role@example.com',
                    'role' => 'administrator',
                ]),
            ]);

            $tempFiles[] = $path;

            $fileHash = hash_file('sha256', $path);

            if ($fileHash === false) {
                throw new RuntimeException(
                    'Unable to calculate test file checksum.'
                );
            }

            expect(
                !batchExists($connection, $fileHash),
                'Test checksum unexpectedly already exists.'
            );

            expectException(
                RuntimeException::class,
                fn () => $service->preview($path),
                'Expected unsupported role to abort the preview.'
            );

            expect(
                !batchExists($connection, $fileHash),
                'Failed preview must roll back its batch.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 6: Malformed CSV is rolled back.
    test(
        'malformed CSV rolls back its partially staged batch',
        function () use (
            $connection,
            $service,
            &$tempFiles
        ): void {
            $path = tempnam(
                sys_get_temp_dir(),
                'enrolment-malformed-'
            );

            if ($path === false) {
                throw new RuntimeException(
                    'Unable to create malformed CSV fixture.'
                );
            }

            $tempFiles[] = $path;

            $content = implode(',', [
                'email',
                'first_name',
                'last_name',
                'course_code',
                'role',
                'starts_at',
                'ends_at',
                'status',
                'source_updated_at',
            ]) . PHP_EOL;

            $content .= implode(',', array_values(csvRow())) . PHP_EOL;

            // One additional value makes this CSV record malformed.
            $content .= implode(',', array_values(csvRow())) . ',unexpected'
                . PHP_EOL;

            file_put_contents($path, $content);

            $fileHash = hash_file('sha256', $path);

            if ($fileHash === false) {
                throw new RuntimeException(
                    'Unable to calculate test file checksum.'
                );
            }

            expect(
                !batchExists($connection, $fileHash),
                'Test checksum unexpectedly already exists.'
            );

            expectException(
                RuntimeException::class,
                fn () => $service->preview($path),
                'Expected malformed CSV to abort the preview.'
            );

            expect(
                !batchExists($connection, $fileHash),
                'Malformed preview must roll back its batch.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 7: Header-only CSV is rejected.
    test(
        'CSV containing only a header is rejected',
        function () use (
            $connection,
            $service,
            &$tempFiles
        ): void {
            $path = createCsvFile([]);

            $tempFiles[] = $path;

            $fileHash = hash_file('sha256', $path);

            if ($fileHash === false) {
                throw new RuntimeException(
                    'Unable to calculate test file checksum.'
                );
            }

            expect(
                !batchExists($connection, $fileHash),
                'Test checksum unexpectedly already exists.'
            );

            expectException(
                RuntimeException::class,
                fn () => $service->preview($path),
                'Expected an empty data file to be rejected.'
            );

            expect(
                !batchExists($connection, $fileHash),
                'Empty preview must roll back its batch.'
            );
        },
        $testsPassed,
        $testsFailed
    );
} finally {
    foreach (array_unique($batchIds) as $batchId) {
        deleteBatch($connection, $batchId);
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
