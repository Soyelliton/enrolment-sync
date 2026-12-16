<?php

declare(strict_types=1);

/*
 * Multi-process concurrency test for preview and apply.
 *
 * 1. Several previews of the same CSV run at the same time in separate
 *    processes (separate PostgreSQL sessions, each with its own temporary
 *    staging table). All must succeed with identical classifications.
 * 2. Two of those batches are applied at the same time. The advisory lock
 *    serialises them; the second apply re-classifies against the rows the
 *    first one wrote, so every enrolment is created exactly once.
 */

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

require dirname(__DIR__, 4) . '/vendor/autoload.php';

// Child process modes.
if (($argv[1] ?? '') === '--child-preview') {
    $connection = ConnectionFactory::create();
    $service = new ImportPreviewService(
        $connection,
        new CsvReader(),
        new RowValidator(new EmailNormalizer(), new NameNormalizer(), new LocalDateTimeParser()),
        new InFileClassifier($connection),
        new DatabaseDiffEngine($connection),
    );
    echo json_encode($service->preview($argv[2]), JSON_THROW_ON_ERROR);
    exit(0);
}

if (($argv[1] ?? '') === '--child-apply') {
    $connection = ConnectionFactory::create();
    echo json_encode((new ImportApplier($connection))->apply((int) $argv[2]), JSON_THROW_ON_ERROR);
    exit(0);
}

$connection = ConnectionFactory::create();

$testsPassed = 0;
$testsFailed = 0;

/**
 * @param callable(): void $callback
 */
function test(string $description, callable $callback, int &$passed, int &$failed): void
{
    try {
        $callback();
        $passed++;

        echo "[PASS] {$description}" . PHP_EOL;
    } catch (Throwable $exception) {
        $failed++;

        echo "[FAIL] {$description}: {$exception->getMessage()}" . PHP_EOL;
    }
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Starts child processes together and waits for all of them.
 *
 * @param list<list<string>> $argumentLists
 * @return list<array{exit: int, stdout: string, stderr: string}>
 */
function runConcurrently(array $argumentLists): array
{
    $processes = [];

    foreach ($argumentLists as $arguments) {
        $command = array_merge([PHP_BINARY, '-d', 'memory_limit=128M', __FILE__], $arguments);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start a child process.');
        }

        $processes[] = [$process, $pipes];
    }

    $results = [];

    foreach ($processes as [$process, $pipes]) {
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $results[] = ['exit' => proc_close($process), 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
    }

    return $results;
}

$token = bin2hex(random_bytes(4));
$rows = 5000;
$path = tempnam(sys_get_temp_dir(), 'enrolment-concurrent-');
$handle = fopen($path, 'wb');
fputcsv($handle, ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'], ',', '"', '');

for ($i = 0; $i < $rows; $i++) {
    fputcsv($handle, ["c{$i}@{$token}.example", 'Ann', 'Lee', "CC{$token}-" . ($i % 5), 'student', '2026-03-01T09:00:00', '2026-11-01T17:00:00', 'active', '2026-02-01T09:00:00'], ',', '"', '');
}

fclose($handle);

$batchIds = [];

try {
    test(
        'concurrent previews of the same file all succeed with identical results',
        function () use ($path, $rows, &$batchIds): void {
            $results = runConcurrently([['--child-preview', $path], ['--child-preview', $path], ['--child-preview', $path]]);

            $summaries = [];

            foreach ($results as $result) {
                expect($result['exit'] === 0, 'A concurrent preview failed: ' . trim($result['stderr']));
                $summary = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
                $batchIds[] = (int) $summary['batch_id'];
                unset($summary['batch_id']);
                $summaries[] = $summary;
            }

            expect(count(array_unique($batchIds)) === 3, 'Each preview must create its own batch.');
            expect($summaries[0] === $summaries[1] && $summaries[1] === $summaries[2], 'Concurrent previews disagree.');
            expect($summaries[0]['created'] === $rows, 'Every row must be a create.');
        },
        $testsPassed,
        $testsFailed
    );

    test(
        'concurrent applies of overlapping batches create each enrolment exactly once',
        function () use ($connection, $token, $rows, &$batchIds): void {
            $results = runConcurrently([['--child-apply', (string) $batchIds[0]], ['--child-apply', (string) $batchIds[1]]]);
            $created = 0;
            $unchanged = 0;

            foreach ($results as $result) {
                expect($result['exit'] === 0, 'A concurrent apply failed: ' . trim($result['stderr']));
                $applied = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
                expect($applied['updated'] === 0, 'No row should be an update.');
                $created += $applied['created'];
                $unchanged += $applied['unchanged'];
            }

            expect($created === $rows, "Expected {$rows} creates in total, got {$created}.");
            expect($unchanged === $rows, "The second apply must re-classify every row as unchanged, got {$unchanged}.");

            $statement = $connection->prepare(
                'SELECT COUNT(*) FROM enrolments e JOIN courses c ON c.id = e.course_id WHERE c.course_code LIKE :prefix'
            );
            $statement->execute(['prefix' => "CC{$token}-%"]);
            expect((int) $statement->fetchColumn() === $rows, 'Enrolment count mismatch.');

            $status = $connection->prepare('SELECT status FROM import_batches WHERE id IN (:a, :b)');
            $status->execute(['a' => $batchIds[0], 'b' => $batchIds[1]]);
            expect($status->fetchAll(PDO::FETCH_COLUMN) === ['completed', 'completed'], 'Both batches must be completed.');
        },
        $testsPassed,
        $testsFailed
    );
} finally {
    foreach ($batchIds as $batchId) {
        $connection->prepare('DELETE FROM import_batches WHERE id = :id')->execute(['id' => $batchId]);
    }

    $connection->prepare('DELETE FROM enrolments WHERE course_id IN (SELECT id FROM courses WHERE course_code LIKE :prefix)')
        ->execute(['prefix' => "CC{$token}-%"]);
    $connection->prepare('DELETE FROM courses WHERE course_code LIKE :prefix')->execute(['prefix' => "CC{$token}-%"]);
    $connection->prepare('DELETE FROM people WHERE email_normalized LIKE :suffix')->execute(['suffix' => "%@{$token}.example"]);
    unlink($path);
}

echo PHP_EOL;
echo "Passed: {$testsPassed}" . PHP_EOL;
echo "Failed: {$testsFailed}" . PHP_EOL;

exit($testsFailed === 0 ? 0 : 1);
