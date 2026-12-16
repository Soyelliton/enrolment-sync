<?php

declare(strict_types=1);

/*
 * Regression guard for the quadratic classification plans.
 *
 * Before the fix, the in-file classification UPDATE statements ran as
 * nested loops that re-executed the grouped subquery for every staged row,
 * because the planner estimated about one row for a freshly staged batch.
 * A 10,000-row preview took about 146 seconds and grew with the square of
 * the row count (25,000 rows would take roughly 15 minutes).
 *
 * This test previews 25,000 rows containing duplicates and role conflicts
 * and fails if it takes longer than a generous linear-time bound.
 */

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

const ROWS = 25_000;
const MAX_SECONDS = 60.0;

$connection = ConnectionFactory::create();
$token = bin2hex(random_bytes(4));
$path = tempnam(sys_get_temp_dir(), 'enrolment-large-');
$handle = fopen($path, 'wb');
fputcsv($handle, ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'], ',', '"', '');

for ($i = 0; $i < ROWS; $i++) {
    // Every 10th row duplicates, every 25th row conflicts with an earlier identity.
    $person = $i % 10 === 9 ? $i - 1 : $i;
    $role = $i % 25 === 24 ? 'teacher' : 'student';
    fputcsv($handle, [
        "p{$person}@{$token}.example", 'Ann', 'Lee', "LB{$token}-" . ($person % 20), $role,
        '2026-03-01T09:00:00', '2026-11-01T17:00:00', 'active', gmdate('Y-m-d\TH:i:s', gmmktime(10, 0, 0, 2, 1, 2026) + $i),
    ], ',', '"', '');
}

fclose($handle);

$passed = 0;
$failed = 0;
$batchId = null;

try {
    $service = new ImportPreviewService(
        $connection,
        new CsvReader(),
        new RowValidator(new EmailNormalizer(), new NameNormalizer(), new LocalDateTimeParser()),
        new InFileClassifier($connection),
        new DatabaseDiffEngine($connection),
    );

    $startedAt = hrtime(true);
    $summary = $service->preview($path);
    $elapsed = (hrtime(true) - $startedAt) / 1e9;
    $batchId = $summary['batch_id'];

    $ok = $elapsed < MAX_SECONDS
        && $summary['total_rows'] === ROWS
        && $summary['conflicts'] > 0
        && $summary['skipped'] > 0;

    $message = sprintf('preview of %d rows finished in %.2f s (limit %.0f s), conflicts=%d skipped=%d', ROWS, $elapsed, MAX_SECONDS, $summary['conflicts'], $summary['skipped']);

    if ($ok) {
        $passed++;
        echo "[PASS] {$message}" . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$message}" . PHP_EOL;
    }
} catch (Throwable $exception) {
    $failed++;
    echo "[FAIL] large preview: {$exception->getMessage()}" . PHP_EOL;
} finally {
    if ($batchId !== null) {
        $connection->prepare('DELETE FROM import_batches WHERE id = :id')->execute(['id' => $batchId]);
    }

    unlink($path);
}

echo PHP_EOL;
echo "Passed: {$passed}" . PHP_EOL;
echo "Failed: {$failed}" . PHP_EOL;

exit($failed === 0 ? 0 : 1);
