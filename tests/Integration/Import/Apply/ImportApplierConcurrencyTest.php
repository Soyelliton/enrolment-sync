<?php

declare(strict_types=1);

require dirname(__DIR__, 4) . '/vendor/autoload.php';

use EnrolmentSync\Import\Apply\ImportApplier;
use EnrolmentSync\Import\Classification\DatabaseDiffEngine;
use EnrolmentSync\Import\Classification\InFileClassifier;
use EnrolmentSync\Import\Csv\CsvReader;
use EnrolmentSync\Import\Preview\ImportPreviewService;
use EnrolmentSync\Import\Validation\EmailNormalizer;
use EnrolmentSync\Import\Validation\LocalDateTimeParser;
use EnrolmentSync\Import\Validation\NameNormalizer;
use EnrolmentSync\Import\Validation\RowValidator;
use EnrolmentSync\Infrastructure\Database\ConnectionFactory;

const APPLY_LOCK_ID = 741852963;
const WORKER_APPLICATION_NAME = 'enrolment-sync-concurrency-test';

/**
 * Connects to PostgreSQL.
 */
function connectDatabase(): PDO
{
    return ConnectionFactory::create();
}

/**
 * Creates the same preview dependencies used by the application.
 */
function createPreviewService(PDO $connection): ImportPreviewService
{
    return new ImportPreviewService(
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
}

/**
 * Writes a one-row CSV fixture.
 */
function createCsvFixture(
    string $email,
    string $courseCode,
    string $sourceUpdatedAt,
    string $firstName
): string {
    $path = tempnam(sys_get_temp_dir(), 'enrolment-concurrency-');

    if ($path === false) {
        throw new RuntimeException('Unable to create CSV fixture.');
    }

    $handle = fopen($path, 'wb');

    if ($handle === false) {
        throw new RuntimeException('Unable to open CSV fixture.');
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

        fputcsv($handle, [
            $email,
            $firstName,
            'Concurrency',
            $courseCode,
            'student',
            '2026-03-11T09:00:00',
            '2026-11-11T17:00:00',
            'active',
            $sourceUpdatedAt,
        ], ',', '"', '');
    } finally {
        fclose($handle);
    }

    return $path;
}

/**
 * Runs one worker process.
 *
 * Worker output is JSON so the parent can verify its result.
 */
function runWorker(int $batchId): never
{
    try {
        $connection = connectDatabase();

        $connection->exec(
            "SET application_name = '" . WORKER_APPLICATION_NAME . "'"
        );

        $result = (new ImportApplier($connection))->apply($batchId);

        echo json_encode([
            'success' => true,
            'batch_id' => $batchId,
            'result' => $result,
        ], JSON_THROW_ON_ERROR);

        exit(0);
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception::class . ': ' . $exception->getMessage());
        exit(1);
    }
}

/**
 * Starts a worker as an independent PHP process.
 *
 * @return array{
 *     process: resource,
 *     stdout: resource,
 *     stderr: resource
 * }
 */
function startWorker(int $batchId): array
{
    $command = [
        PHP_BINARY,
        __FILE__,
        '--worker',
        (string) $batchId,
    ];

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open($command, $descriptors, $pipes);

    if (!is_resource($process)) {
        throw new RuntimeException(
            "Unable to start worker for batch {$batchId}."
        );
    }

    fclose($pipes[0]);

    return [
        'process' => $process,
        'stdout' => $pipes[1],
        'stderr' => $pipes[2],
    ];
}

/**
 * Waits until both workers are blocked on the advisory lock.
 */
function waitForBothWorkers(PDO $connection): void
{
    $deadline = microtime(true) + 20;

    $statement = $connection->prepare(
        <<<'SQL'
            SELECT COUNT(*)
            FROM pg_stat_activity
            WHERE application_name = :application_name
              AND wait_event_type = 'Lock'
              AND wait_event = 'advisory'
            SQL
    );

    do {
        $statement->execute([
            'application_name' => WORKER_APPLICATION_NAME,
        ]);

        if ((int) $statement->fetchColumn() === 2) {
            return;
        }

        usleep(100_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException(
        'Both workers did not reach the advisory lock within 20 seconds.'
    );
}

/**
 * Collects a worker's output and exit status.
 *
 * @param array{
 *     process: resource,
 *     stdout: resource,
 *     stderr: resource
 * } $worker
 */
function collectWorker(array $worker): array
{
    $stdout = stream_get_contents($worker['stdout']);
    $stderr = stream_get_contents($worker['stderr']);

    fclose($worker['stdout']);
    fclose($worker['stderr']);

    $exitCode = proc_close($worker['process']);

    if ($exitCode !== 0) {
        throw new RuntimeException(
            'Concurrency worker failed: ' . trim($stderr)
        );
    }

    $result = json_decode(
        $stdout,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (($result['success'] ?? false) !== true) {
        throw new RuntimeException(
            'Concurrency worker returned an unsuccessful result.'
        );
    }

    return $result;
}

/**
 * Reads the final enrolment for a student/course pair.
 */
function getFinalEnrolment(
    PDO $connection,
    string $email,
    string $courseCode
): array {
    $statement = $connection->prepare(
        <<<'SQL'
            SELECT
                enrolment.role,
                enrolment.source_updated_at,
                enrolment.status,
                enrolment.starts_at,
                enrolment.ends_at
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

    $row = $statement->fetch(PDO::FETCH_ASSOC);

    if ($row === false) {
        throw new RuntimeException(
            'Expected enrolment was not created.'
        );
    }

    return $row;
}

/**
 * Counts enrolments for a student/course pair.
 */
function countMatchingEnrolments(
    PDO $connection,
    string $email,
    string $courseCode
): int {
    $statement = $connection->prepare(
        <<<'SQL'
            SELECT COUNT(*)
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

    return (int) $statement->fetchColumn();
}

/**
 * Checks the final status of a batch.
 */
function getBatchStatus(PDO $connection, int $batchId): string
{
    $statement = $connection->prepare(
        'SELECT status FROM import_batches WHERE id = :batch_id'
    );

    $statement->execute([
        'batch_id' => $batchId,
    ]);

    $status = $statement->fetchColumn();

    if ($status === false) {
        throw new RuntimeException(
            "Batch {$batchId} does not exist."
        );
    }

    return (string) $status;
}

/**
 * Removes test data.
 */
function cleanupTestData(
    PDO $connection,
    array $batchIds,
    string $email,
    string $courseCode
): void {
    if ($batchIds !== []) {
        $statement = $connection->prepare(
            'DELETE FROM import_batches WHERE id = :batch_id'
        );

        foreach ($batchIds as $batchId) {
            $statement->execute([
                'batch_id' => $batchId,
            ]);
        }
    }

    $statement = $connection->prepare(
        <<<'SQL'
            DELETE FROM enrolments
            USING people, courses
            WHERE enrolments.person_id = people.id
              AND enrolments.course_id = courses.id
              AND people.email_normalized = :email
              AND courses.course_code = :course_code
            SQL
    );

    $statement->execute([
        'email' => $email,
        'course_code' => $courseCode,
    ]);

    $statement = $connection->prepare(
        'DELETE FROM people WHERE email_normalized = :email'
    );

    $statement->execute([
        'email' => $email,
    ]);

    $statement = $connection->prepare(
        'DELETE FROM courses WHERE course_code = :course_code'
    );

    $statement->execute([
        'course_code' => $courseCode,
    ]);
}

/**
 * Worker entry point.
 */
if (($argv[1] ?? null) === '--worker') {
    $batchId = filter_var(
        $argv[2] ?? null,
        FILTER_VALIDATE_INT
    );

    if ($batchId === false || $batchId <= 0) {
        fwrite(STDERR, 'Invalid worker batch ID.');
        exit(2);
    }

    runWorker($batchId);
}

/*
|--------------------------------------------------------------------------
| Integration test
|--------------------------------------------------------------------------
*/

$connection = connectDatabase();

$uniqueId = bin2hex(random_bytes(6));
$email = "concurrency-{$uniqueId}@example.com";
$courseCode = "CONC-{$uniqueId}";

$olderCsv = null;
$newerCsv = null;
$batchIds = [];
$workers = [];

$lockAcquired = false;
$testsPassed = 0;
$testsFailed = 0;

try {
    $olderCsv = createCsvFixture(
        $email,
        $courseCode,
        '2026-02-11T08:00:00',
        'Older'
    );

    $newerCsv = createCsvFixture(
        $email,
        $courseCode,
        '2026-02-12T08:00:00',
        'Newer'
    );

    $previewService = createPreviewService($connection);

    $olderPreview = $previewService->preview($olderCsv);
    $newerPreview = $previewService->preview($newerCsv);

    $batchIds = [
        $olderPreview['batch_id'],
        $newerPreview['batch_id'],
    ];

    if (
        $olderPreview['created'] !== 1
        || $newerPreview['created'] !== 1
    ) {
        throw new RuntimeException(
            'Both previews should initially classify the row as create.'
        );
    }

    /*
     * Hold the same advisory lock used by ImportApplier.
     * Both child workers must wait for this lock before applying.
     */
    $connection->query(
        'SELECT pg_advisory_lock(' . APPLY_LOCK_ID . ')'
    );

    $lockAcquired = true;

    $workers[] = startWorker($olderPreview['batch_id']);
    $workers[] = startWorker($newerPreview['batch_id']);

    waitForBothWorkers($connection);

    /*
     * Release the lock. PostgreSQL decides which worker proceeds first.
     */
    $connection->query(
        'SELECT pg_advisory_unlock(' . APPLY_LOCK_ID . ')'
    );

    $lockAcquired = false;

    $olderResult = collectWorker($workers[0]);
    $newerResult = collectWorker($workers[1]);

    $workers = [];

    if (
        getBatchStatus($connection, $olderPreview['batch_id'])
            !== 'completed'
        || getBatchStatus($connection, $newerPreview['batch_id'])
            !== 'completed'
    ) {
        throw new RuntimeException(
            'Both concurrent batches should complete successfully.'
        );
    }

    $finalEnrolment = getFinalEnrolment(
        $connection,
        $email,
        $courseCode
    );

    if (
        countMatchingEnrolments(
            $connection,
            $email,
            $courseCode
        ) !== 1
    ) {
        throw new RuntimeException(
            'Concurrent imports created duplicate enrolments.'
        );
    }

    $actualTimestamp = strtotime($finalEnrolment['source_updated_at']);
    $expectedTimestamp = strtotime('2026-02-11 19:00:00');

    if (
        $actualTimestamp === false
        || $actualTimestamp !== $expectedTimestamp
    ) {
        throw new RuntimeException(
            'The newer source timestamp was not preserved.'
        );
    }

    echo "[PASS] both concurrent workers completed successfully\n";
    echo "[PASS] both batches reached completed status\n";
    echo "[PASS] only one enrolment exists for the student/course pair\n";
    echo "[PASS] the newer source version was preserved\n";

    $testsPassed = 4;
} catch (Throwable $exception) {
    $testsFailed++;

    fwrite(
        STDERR,
        '[FAIL] ' . $exception::class . ': '
        . $exception->getMessage() . PHP_EOL
    );
} finally {
    if ($lockAcquired) {
        $connection->query(
            'SELECT pg_advisory_unlock(' . APPLY_LOCK_ID . ')'
        );
    }

    foreach ($workers as $worker) {
        @proc_terminate($worker['process']);

        @fclose($worker['stdout']);
        @fclose($worker['stderr']);

        @proc_close($worker['process']);
    }

    try {
        cleanupTestData(
            $connection,
            $batchIds,
            $email,
            $courseCode
        );
    } catch (Throwable $cleanupException) {
        fwrite(
            STDERR,
            '[CLEANUP ERROR] ' . $cleanupException->getMessage()
            . PHP_EOL
        );

        $testsFailed++;
    }

    foreach ([$olderCsv, $newerCsv] as $path) {
        if ($path !== null && is_file($path)) {
            unlink($path);
        }
    }
}

echo PHP_EOL;
echo "Passed: {$testsPassed}" . PHP_EOL;
echo "Failed: {$testsFailed}" . PHP_EOL;

exit($testsFailed === 0 ? 0 : 1);
