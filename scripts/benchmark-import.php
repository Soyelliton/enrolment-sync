<?php

declare(strict_types=1);

/*
 * Import benchmark: runs the real preview (+ apply) or dry-run services
 * on a CSV and prints one JSON line with timings and memory.
 *
 * Usage:
 *   php -d memory_limit=128M scripts/benchmark-import.php <csv> [--no-apply] [--dry-run]
 *
 * Docker:
 *   docker compose exec -e IMPORT_CLASSIFIER_DIAGNOSTICS=1 api \
 *       php -d memory_limit=128M scripts/benchmark-import.php sample/enrolments_200k.csv
 *
 * Generate larger inputs with scripts/generate-benchmark-csv.php.
 *
 * Per-stage timings (staging, in-file classification, diff, persist) are
 * written to stderr by ImportPreviewService; set
 * IMPORT_CLASSIFIER_DIAGNOSTICS=1 to also log each classification
 * statement's duration and estimated plan.
 *
 * PHP memory figures are the PHP allocator's numbers, not process RSS.
 * Use `docker stats` for container memory. PostgreSQL backend CPU is only
 * reported when the database runs on the same host (not across Docker
 * containers).
 *
 * Applying a benchmark import writes real people, courses and enrolments.
 * Run it against a disposable database.
 */

use EnrolmentSync\Import\Apply\ImportApplier;
use EnrolmentSync\Import\Classification\DatabaseDiffEngine;
use EnrolmentSync\Import\Classification\InFileClassifier;
use EnrolmentSync\Import\Csv\CsvReader;
use EnrolmentSync\Import\Preview\DryRunPreviewService;
use EnrolmentSync\Import\Preview\ImportPreviewService;
use EnrolmentSync\Import\Validation\EmailNormalizer;
use EnrolmentSync\Import\Validation\LocalDateTimeParser;
use EnrolmentSync\Import\Validation\NameNormalizer;
use EnrolmentSync\Import\Validation\RowValidator;
use EnrolmentSync\Infrastructure\Database\ConnectionFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

$csv = $argv[1] ?? '';
$apply = !in_array('--no-apply', $argv, true);
$dryRun = in_array('--dry-run', $argv, true);

if ($csv === '' || !is_file($csv)) {
    fwrite(STDERR, "Usage: php scripts/benchmark-import.php <csv> [--no-apply] [--dry-run]\n");
    exit(2);
}

$pdo = ConnectionFactory::create();
$backendPid = (int) $pdo->query('SELECT pg_backend_pid()')->fetchColumn();

// Only trust /proc when it really is the PostgreSQL backend on this host.
$backendCpu = static function () use ($backendPid): ?float {
    $comm = @file_get_contents("/proc/{$backendPid}/comm");
    $stat = @file_get_contents("/proc/{$backendPid}/stat");

    if ($comm === false || $stat === false || trim($comm) !== 'postgres') {
        return null;
    }

    $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));

    return ((int) $fields[11] + (int) $fields[12]) / 100;
};

$validator = new RowValidator(new EmailNormalizer(), new NameNormalizer(), new LocalDateTimeParser());
$classifier = new InFileClassifier($pdo);
$diff = new DatabaseDiffEngine($pdo);

$result = [
    'csv' => basename($csv),
    'csv_mb' => round(filesize($csv) / 1048576, 1),
];

$cpuStart = $backendCpu();
$startedAt = hrtime(true);

if ($dryRun) {
    $rows = 0;
    $summary = (new DryRunPreviewService($pdo, new CsvReader(), $validator, $classifier, $diff))
        ->preview($csv, static function (array $row) use (&$rows): void {
            $rows++;
        });
    $result['dry_run_seconds'] = round((hrtime(true) - $startedAt) / 1e9, 2);
    $result['streamed_rows'] = $rows;
    $result['summary'] = array_diff_key($summary, ['file_sha256' => true]);
} else {
    $summary = (new ImportPreviewService($pdo, new CsvReader(), $validator, $classifier, $diff))->preview($csv);
    $result['preview_seconds'] = round((hrtime(true) - $startedAt) / 1e9, 2);
    $result['summary'] = array_diff_key($summary, ['file_sha256' => true, 'filename' => true]);

    if ($apply) {
        $applyStartedAt = hrtime(true);
        $result['apply'] = (new ImportApplier($pdo))->apply($summary['batch_id']);
        $result['apply_seconds'] = round((hrtime(true) - $applyStartedAt) / 1e9, 2);
    }
}

$cpuEnd = $backendCpu();

$result['total_seconds'] = round((hrtime(true) - $startedAt) / 1e9, 2);
$result['postgres_backend_cpu_seconds'] = ($cpuStart !== null && $cpuEnd !== null) ? round($cpuEnd - $cpuStart, 2) : null;
$result['php_peak_memory_mb'] = round(memory_get_peak_usage(true) / 1048576, 1);
$result['php_memory_limit'] = ini_get('memory_limit');

$status = @file_get_contents('/proc/self/status');
$result['php_process_peak_rss_mb'] = ($status !== false && preg_match('/VmHWM:\s+(\d+)/', $status, $match) === 1)
    ? round((int) $match[1] / 1024, 1)
    : null;

echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), PHP_EOL;
