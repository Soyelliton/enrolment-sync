<?php

declare(strict_types=1);

use EnrolmentSync\Import\Classification\InFileClassifier;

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

$classifier = new InFileClassifier($connection);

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

    $unique = bin2hex(random_bytes(16));

    $statement->execute([
        'original_filename' => 'classifier-test-' . $unique . '.csv',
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
        'source_updated_at' => '2026-02-11 08:00:00+00',
        'action' => null,
        'reason' => null,
        'error_details' => null,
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
                source_updated_at,
                action,
                reason,
                error_details
            )
            VALUES (
                :batch_id,
                :line_number,
                CAST(:raw_row AS jsonb),
                :normalized_email,
                :course_code,
                :role,
                :source_updated_at,
                :action,
                :reason,
                CAST(:error_details AS jsonb)
            )
            SQL
    );

    $statement->execute([
        'batch_id' => $batchId,
        'line_number' => $lineNumber,
        'raw_row' => json_encode(
            $data,
            JSON_THROW_ON_ERROR
        ),
        'normalized_email' => $data['normalized_email'],
        'course_code' => $data['course_code'],
        'role' => $data['role'],
        'source_updated_at' => $data['source_updated_at'],
        'action' => $data['action'],
        'reason' => $data['reason'],
        'error_details' => $data['error_details'] === null
            ? null
            : json_encode($data['error_details'], JSON_THROW_ON_ERROR),
    ]);
}

/**
 * Retrieves a staged row by batch and CSV data-row number.
 *
 * @return array<string, mixed>
 */
function getRow(PDO $connection, int $batchId, int $lineNumber): array
{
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
 * Removes test batches and their staged rows.
 */
function deleteBatch(PDO $connection, int $batchId): void
{
    $statement = $connection->prepare(
        'DELETE FROM import_batches WHERE id = :id'
    );

    $statement->execute(['id' => $batchId]);
}

$batchIds = [];

try {
    // Test 1: First occurrence wins.
    test(
        'first occurrence is retained and later duplicates are skipped',
        function () use ($connection, $classifier, &$batchIds): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1);

            insertRow($connection, $batchId, 2, [
                'source_updated_at' => '2026-02-11 09:00:00+00',
            ]);

            insertRow($connection, $batchId, 3, [
                'source_updated_at' => '2026-02-11 10:00:00+00',
            ]);

            $classifier->classify($batchId);

            $first = getRow($connection, $batchId, 1);
            $second = getRow($connection, $batchId, 2);
            $third = getRow($connection, $batchId, 3);

            expect(
                $first['action'] === null
                    && $first['reason'] === 'ok',
                'The first occurrence should be retained.'
            );

            expect(
                $second['action'] === 'skip'
                    && $second['reason'] === 'duplicate_in_file',
                'The second occurrence should be skipped as duplicate.'
            );

            expect(
                $third['action'] === 'skip'
                    && $third['reason'] === 'duplicate_in_file',
                'The third occurrence should be skipped as duplicate.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 2: Older duplicate is stale.
    test(
        'older duplicate timestamp is classified as stale_source',
        function () use ($connection, $classifier, &$batchIds): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1, [
                'source_updated_at' => '2026-02-11 10:00:00+00',
            ]);

            insertRow($connection, $batchId, 2, [
                'source_updated_at' => '2026-02-11 08:00:00+00',
            ]);

            $classifier->classify($batchId);

            $row = getRow($connection, $batchId, 2);

            expect(
                $row['action'] === 'skip'
                    && $row['reason'] === 'stale_source',
                'Expected stale_source for the older duplicate.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 3: Equal timestamp is a duplicate, not stale.
    test(
        'equal duplicate timestamp is classified as duplicate_in_file',
        function () use ($connection, $classifier, &$batchIds): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1);

            insertRow($connection, $batchId, 2);

            $classifier->classify($batchId);

            $row = getRow($connection, $batchId, 2);

            expect(
                $row['action'] === 'skip'
                    && $row['reason'] === 'duplicate_in_file',
                'Expected duplicate_in_file for an equal timestamp.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 4: Every participant in a role conflict is marked.
    test(
        'all rows in a role conflict group are marked as conflicts',
        function () use ($connection, $classifier, &$batchIds): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1, [
                'role' => 'student',
            ]);

            insertRow($connection, $batchId, 2, [
                'role' => 'teacher',
            ]);

            insertRow($connection, $batchId, 3, [
                'role' => 'assistant',
            ]);

            $classifier->classify($batchId);

            foreach ([1, 2, 3] as $lineNumber) {
                $row = getRow($connection, $batchId, $lineNumber);

                expect(
                    $row['action'] === 'conflict'
                        && $row['reason'] === 'role_conflict_in_file',
                    "Row {$lineNumber} should be marked as a role conflict."
                );
            }
        },
        $testsPassed,
        $testsFailed
    );

    // Test 5: Invalid rows are not reclassified.
    test(
        'invalid rows retain their existing validation result',
        function () use ($connection, $classifier, &$batchIds): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1, [
                'action' => 'skip',
                'reason' => 'invalid_email',
            ]);

            insertRow($connection, $batchId, 2);

            $classifier->classify($batchId);

            $invalid = getRow($connection, $batchId, 1);

            expect(
                $invalid['action'] === 'skip'
                    && $invalid['reason'] === 'invalid_email',
                'The invalid row must not be modified.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 6: Different courses are independent.
    test(
        'same email with different courses remains independent',
        function () use ($connection, $classifier, &$batchIds): void {
            $batchId = createBatch($connection);
            $batchIds[] = $batchId;

            insertRow($connection, $batchId, 1, [
                'course_code' => 'PHY210',
            ]);

            insertRow($connection, $batchId, 2, [
                'course_code' => 'MAT110',
            ]);

            $classifier->classify($batchId);

            foreach ([1, 2] as $lineNumber) {
                $row = getRow($connection, $batchId, $lineNumber);

                expect(
                    $row['action'] === null
                        && $row['reason'] === 'ok',
                    "Row {$lineNumber} should remain eligible for DB diff."
                );
            }
        },
        $testsPassed,
        $testsFailed
    );

    // Test 7: Classifying one batch must not affect another.
    test(
        'classification does not modify rows in another batch',
        function () use ($connection, $classifier, &$batchIds): void {
            $firstBatch = createBatch($connection);
            $secondBatch = createBatch($connection);

            $batchIds[] = $firstBatch;
            $batchIds[] = $secondBatch;

            insertRow($connection, $firstBatch, 1);

            insertRow($connection, $secondBatch, 1, [
                'action' => 'skip',
                'reason' => 'invalid_email',
            ]);

            $classifier->classify($firstBatch);

            $otherBatchRow = getRow(
                $connection,
                $secondBatch,
                1
            );

            expect(
                $otherBatchRow['action'] === 'skip'
                    && $otherBatchRow['reason'] === 'invalid_email',
                'Classification modified another batch.'
            );
        },
        $testsPassed,
        $testsFailed
    );
} finally {
    foreach (array_unique($batchIds) as $batchId) {
        deleteBatch($connection, $batchId);
    }
}

echo PHP_EOL;
echo "Passed: {$testsPassed}" . PHP_EOL;
echo "Failed: {$testsFailed}" . PHP_EOL;

exit($testsFailed === 0 ? 0 : 1);
