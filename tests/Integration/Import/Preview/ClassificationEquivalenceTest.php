<?php

declare(strict_types=1);

/*
 * End-to-end classification equivalence test.
 *
 * Generates CSV files containing every classification case (invalid rows,
 * in-file duplicates with older/equal/newer timestamps, role conflicts,
 * creates, updates, unchanged rows and rows that are stale against the
 * database), runs them through the real preview, apply and dry-run
 * services, and compares every row with an independent in-memory PHP
 * model of the documented business rules.
 *
 * It guards the performance changes (temporary staging table, COPY
 * staging, planner statistics, apply refresh filter, SQL-side counting)
 * against any change in behaviour.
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

require dirname(__DIR__, 4) . '/vendor/autoload.php';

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

function newValidator(): RowValidator
{
    return new RowValidator(new EmailNormalizer(), new NameNormalizer(), new LocalDateTimeParser());
}

function previewService(PDO $connection): ImportPreviewService
{
    return new ImportPreviewService(
        $connection,
        new CsvReader(),
        newValidator(),
        new InFileClassifier($connection),
        new DatabaseDiffEngine($connection),
    );
}

function dryRunService(PDO $connection): DryRunPreviewService
{
    return new DryRunPreviewService(
        $connection,
        new CsvReader(),
        newValidator(),
        new InFileClassifier($connection),
        new DatabaseDiffEngine($connection),
    );
}

/**
 * Builds the base CSV rows for a run. Emails and course codes contain the
 * run token, so the database state for them starts empty.
 *
 * @return list<array<string, string>>
 */
function buildBaseRows(string $token, int $count): array
{
    mt_srand(20261216);

    $rows = [];
    $identities = [];
    $roles = ['student', 'teacher', 'assistant'];
    $notes = ["plain", "tab\there", "new\nline", "back\\slash", 'quote "q"', 'unicode ā ē ī ō ū ✓', '', "\\N", "a,b;c"];
    $fmt = static fn (int $ts): string => gmdate('Y-m-d\TH:i:s', $ts);
    $base = gmmktime(0, 0, 0, 3, 1, 2026);

    for ($i = 0; $i < $count; $i++) {
        $start = $base + mt_rand(0, 150) * 86400 + 9 * 3600;
        $end = $start + mt_rand(30, 200) * 86400;
        $updated = $start - mt_rand(1, 50) * 86400 + mt_rand(0, 3) * 3600;
        $row = [
            'email' => '',
            'first_name' => ['Aroha', ' Mary  Jane ', 'Linh', 'Omar'][mt_rand(0, 3)],
            'last_name' => ['Smith', "O'Brien", 'Ngata', 'Tran'][mt_rand(0, 3)],
            'course_code' => '',
            'role' => '',
            'starts_at' => $fmt($start),
            'ends_at' => $fmt($end),
            'status' => mt_rand(0, 9) === 0 ? 'suspended' : 'active',
            'source_updated_at' => $fmt($updated),
            'notes' => $notes[$i % count($notes)],
        ];
        $roll = mt_rand(1, 100);

        if ($roll <= 3) {
            $row['email'] = "invalid{$i}@{$token}.example";
            $row['course_code'] = "EQ{$token}-C" . ($i % 7);
            $row['role'] = 'student';

            match ($i % 5) {
                0 => $row['email'] = "not-an-email-{$i}",
                1 => $row['last_name'] = '  ',
                2 => $row['starts_at'] = '2026-09-27T02:30:00', // Auckland DST gap.
                3 => $row['ends_at'] = $fmt($start - 86400),
                4 => $row['source_updated_at'] = '2026-04-05T02:30:00', // Auckland DST overlap.
            };
        } elseif ($roll <= 15 && $identities !== []) {
            [$email, $course, $role] = $identities[mt_rand(0, count($identities) - 1)];
            $row['email'] = match ($i % 3) {
                0 => strtoupper($email),
                1 => "  {$email} ",
                default => $email,
            };
            $row['course_code'] = $course;
            $row['role'] = $role;
            // Older, equal and newer timestamps than the first occurrence.
            $row['source_updated_at'] = match ($i % 3) {
                0 => '2025-01-01T10:00:00',
                1 => $row['source_updated_at'],
                default => '2026-12-01T10:00:00',
            };
        } elseif ($roll <= 18 && $identities !== []) {
            [$email, $course, $role] = $identities[mt_rand(0, count($identities) - 1)];
            $row['email'] = $email;
            $row['course_code'] = $course;
            $row['role'] = $roles[(array_search($role, $roles, true) + 1) % 3];
        } else {
            $email = "person{$i}@{$token}.example";
            $course = "EQ{$token}-C" . mt_rand(0, 6);
            $role = $roles[mt_rand(0, 2)];
            $identities[] = [$email, $course, $role];
            $row['email'] = $email;
            $row['course_code'] = $course;
            $row['role'] = $role;
        }

        $rows[] = $row;
    }

    return $rows;
}

/**
 * Re-import variant: newer timestamps with changes (update), older
 * timestamps (stale against the database), untouched rows (unchanged),
 * plus brand new rows (create).
 *
 * @param list<array<string, string>> $rows
 * @return list<array<string, string>>
 */
function buildSecondRows(string $token, array $rows): array
{
    $shift = static fn (string $value, int $days): string => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $value)
        ? gmdate('Y-m-d\TH:i:s', strtotime($value . 'Z') + $days * 86400)
        : $value;

    foreach ($rows as $i => &$row) {
        if ($i % 10 === 0) {
            $row['source_updated_at'] = $shift($row['source_updated_at'], 20);
            $row['status'] = $row['status'] === 'active' ? 'suspended' : 'active';
        } elseif ($i % 10 === 1) {
            $row['source_updated_at'] = $shift($row['source_updated_at'], -20);
            $row['status'] = $row['status'] === 'active' ? 'suspended' : 'active';
        } elseif ($i % 10 === 2) {
            // Same timestamp, different data: still an update.
            $row['ends_at'] = $shift($row['ends_at'], 1);
        }
    }

    unset($row);

    for ($j = 0; $j < 300; $j++) {
        $rows[] = [
            'email' => "late{$j}@{$token}.example",
            'first_name' => 'Late',
            'last_name' => 'Comer',
            'course_code' => "EQ{$token}-C" . ($j % 7),
            'role' => 'student',
            'starts_at' => '2026-05-01T09:00:00',
            'ends_at' => '2026-10-01T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-04-20T10:00:00',
            'notes' => 'late',
        ];
    }

    return $rows;
}

/**
 * @param list<array<string, string>> $rows
 */
function writeCsv(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'enrolment-equivalence-');

    if ($path === false) {
        throw new RuntimeException('Unable to create a temporary CSV file.');
    }

    $handle = fopen($path, 'wb');
    fputcsv($handle, array_keys($rows[0]), ',', '"', '', "\r\n");

    foreach ($rows as $row) {
        fputcsv($handle, array_values($row), ',', '"', '', "\r\n");
    }

    fclose($handle);

    return $path;
}

/**
 * Loads current enrolments for the run's courses.
 *
 * @return array<string, array{role: string, starts: int, ends: int, status: string, src: int}>
 */
function loadDatabaseState(PDO $connection, string $token): array
{
    $statement = $connection->prepare(
        <<<'SQL'
            SELECT
                person.email_normalized AS email,
                course.course_code,
                enrolment.role,
                EXTRACT(EPOCH FROM enrolment.starts_at)::bigint AS starts,
                EXTRACT(EPOCH FROM enrolment.ends_at)::bigint AS ends,
                enrolment.status,
                EXTRACT(EPOCH FROM enrolment.source_updated_at)::bigint AS src
            FROM enrolments AS enrolment
            INNER JOIN people AS person ON person.id = enrolment.person_id
            INNER JOIN courses AS course ON course.id = enrolment.course_id
            WHERE course.course_code LIKE :prefix
            SQL
    );
    $statement->execute(['prefix' => "EQ{$token}-%"]);

    $state = [];

    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $state[$row['email'] . '|' . $row['course_code']] = [
            'role' => $row['role'],
            'starts' => (int) $row['starts'],
            'ends' => (int) $row['ends'],
            'status' => $row['status'],
            'src' => (int) $row['src'],
        ];
    }

    return $state;
}

/**
 * Independent model of the classification rules.
 *
 * @param array<string, array{role: string, starts: int, ends: int, status: string, src: int}> $database
 * @return array{rows: array<int, string>, expected_state: array<string, array<string, int|string>>, expected_raw: array<int, array<string, mixed>>}
 */
function modelClassify(string $csvPath, array $database): array
{
    $validator = newValidator();
    $valid = [];
    $result = [];
    $raw = [];

    foreach ((new CsvReader())->read($csvPath) as $record) {
        $validation = $validator->validate($record);
        $values = $record->values;

        if (!$validation->valid) {
            $result[$record->rowNumber] = 'skip:' . $validation->reason->value;
            $raw[$record->rowNumber] = $values;
            continue;
        }

        $data = $validation->data;
        $values['first_name'] = $data['first_name'];
        $values['last_name'] = $data['last_name'];
        $raw[$record->rowNumber] = $values;
        $valid[$record->rowNumber] = [
            'email' => $data['email'],
            'course' => $data['course_code'],
            'role' => $data['role'],
            'starts' => $data['starts_at']->getTimestamp(),
            'ends' => $data['ends_at']->getTimestamp(),
            'status' => $data['status'],
            'src' => $data['source_updated_at']->getTimestamp(),
        ];
    }

    // Role conflicts: every row of an (email, course) group with more than one role.
    $roles = [];

    foreach ($valid as $row) {
        $roles[$row['email'] . '|' . $row['course']][$row['role']] = true;
    }

    // Duplicates: first occurrence per (email, course, role) wins.
    $first = [];
    $remaining = [];

    foreach ($valid as $line => $row) {
        $group = $row['email'] . '|' . $row['course'];

        if (count($roles[$group]) > 1) {
            $result[$line] = 'conflict:role_conflict_in_file';
            continue;
        }

        $identity = $group . '|' . $row['role'];

        if (isset($first[$identity])) {
            $result[$line] = $first[$identity] > $row['src']
                ? 'skip:stale_source'
                : 'skip:duplicate_in_file';
            continue;
        }

        $first[$identity] = $row['src'];
        $remaining[$line] = $row;
    }

    // Database diff.
    $state = $database;

    foreach ($remaining as $line => $row) {
        $key = $row['email'] . '|' . $row['course'];
        $existing = $database[$key] ?? null;
        $incoming = [
            'role' => $row['role'],
            'starts' => $row['starts'],
            'ends' => $row['ends'],
            'status' => $row['status'],
            'src' => $row['src'],
        ];

        if ($existing === null) {
            $result[$line] = 'create:ok';
            $state[$key] = $incoming;
        } elseif ($row['src'] < $existing['src']) {
            $result[$line] = 'skip:stale_source';
        } elseif ($existing !== $incoming) {
            $result[$line] = 'update:ok';
            $state[$key] = $incoming;
        } else {
            $result[$line] = 'unchanged:ok';
        }
    }

    ksort($result);

    return ['rows' => $result, 'expected_state' => $state, 'expected_raw' => $raw];
}

/**
 * @return array<int, string>
 */
function loadStagedClassifications(PDO $connection, int $batchId): array
{
    $statement = $connection->prepare(
        'SELECT line_number, action, reason FROM import_rows WHERE batch_id = :batch_id ORDER BY line_number'
    );
    $statement->execute(['batch_id' => $batchId]);

    $rows = [];

    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[(int) $row['line_number']] = $row['action'] . ':' . $row['reason'];
    }

    return $rows;
}

/**
 * @param array<int, string> $expected
 * @param array<int, string> $actual
 */
function expectSameClassifications(array $expected, array $actual, string $label): void
{
    expect(count($expected) === count($actual), sprintf('%s: expected %d rows, got %d.', $label, count($expected), count($actual)));

    foreach ($expected as $line => $classification) {
        $got = $actual[$line] ?? 'missing';

        if ($got !== $classification) {
            throw new RuntimeException("{$label}: line {$line} expected {$classification}, got {$got}.");
        }
    }
}

/**
 * @param array<int, string> $rows
 * @return array{created: int, updated: int, unchanged: int, skipped: int, conflicts: int}
 */
function summarize(array $rows): array
{
    $summary = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'conflicts' => 0];
    $map = ['create' => 'created', 'update' => 'updated', 'unchanged' => 'unchanged', 'skip' => 'skipped', 'conflict' => 'conflicts'];

    foreach ($rows as $classification) {
        $summary[$map[explode(':', $classification)[0]]]++;
    }

    return $summary;
}

/**
 * @return array<string, int>
 */
function permanentTableCounts(PDO $connection): array
{
    $counts = [];

    foreach (['import_batches', 'import_rows', 'people', 'courses', 'enrolments'] as $table) {
        $counts[$table] = (int) $connection->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }

    return $counts;
}

function cleanup(PDO $connection, string $token, array $batchIds): void
{
    foreach ($batchIds as $batchId) {
        $connection->prepare('DELETE FROM import_batches WHERE id = :id')->execute(['id' => $batchId]);
    }

    $connection->prepare(
        'DELETE FROM enrolments WHERE course_id IN (SELECT id FROM courses WHERE course_code LIKE :prefix)'
    )->execute(['prefix' => "EQ{$token}-%"]);
    $connection->prepare('DELETE FROM courses WHERE course_code LIKE :prefix')->execute(['prefix' => "EQ{$token}-%"]);
    $connection->prepare('DELETE FROM people WHERE email_normalized LIKE :suffix')->execute(['suffix' => "%@{$token}.example"]);
}

$token = bin2hex(random_bytes(4));
$batchIds = [];
$files = [];

try {
    $baseRows = buildBaseRows($token, 6000);
    $secondRows = buildSecondRows($token, $baseRows);
    $files[] = $firstCsv = writeCsv($baseRows);
    $files[] = $secondCsv = writeCsv($secondRows);

    test(
        'first import: every row matches the reference model and raw rows round-trip through COPY',
        function () use ($connection, $token, $firstCsv, &$batchIds): void {
            $model = modelClassify($firstCsv, loadDatabaseState($connection, $token));
            $preview = previewService($connection)->preview($firstCsv);
            $batchIds[] = $preview['batch_id'];

            expectSameClassifications($model['rows'], loadStagedClassifications($connection, $preview['batch_id']), 'preview');

            $summary = summarize($model['rows']);

            foreach ($summary as $key => $value) {
                expect($preview[$key] === $value, "Preview summary {$key}: expected {$value}, got {$preview[$key]}.");
            }

            foreach (['created', 'conflicts', 'skipped'] as $key) {
                expect($summary[$key] > 0, "Fixture must contain {$key} rows.");
            }

            $statement = $connection->prepare('SELECT line_number, raw_row::text AS raw_row FROM import_rows WHERE batch_id = :batch_id');
            $statement->execute(['batch_id' => $preview['batch_id']]);

            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $stored = json_decode($row['raw_row'], true, 512, JSON_THROW_ON_ERROR);
                $expected = $model['expected_raw'][(int) $row['line_number']];
                ksort($stored);
                ksort($expected);
                expect($stored === $expected, "raw_row for line {$row['line_number']} did not round-trip.");
            }
        },
        $testsPassed,
        $testsFailed
    );

    test(
        'first apply: counts match the preview and the database matches the model',
        function () use ($connection, $token, $firstCsv, &$batchIds): void {
            $model = modelClassify($firstCsv, []);
            $result = (new ImportApplier($connection))->apply(end($batchIds));
            $summary = summarize($model['rows']);

            foreach ($summary as $key => $value) {
                expect($result[$key] === $value, "Apply {$key}: expected {$value}, got {$result[$key]}.");
            }

            expect(loadDatabaseState($connection, $token) == $model['expected_state'], 'Database state differs from the model after apply.');
        },
        $testsPassed,
        $testsFailed
    );

    test(
        'dry-run of the re-import matches the model and leaves permanent tables untouched',
        function () use ($connection, $token, $secondCsv): void {
            $model = modelClassify($secondCsv, loadDatabaseState($connection, $token));
            $before = permanentTableCounts($connection);
            $rows = [];
            $summary = dryRunService($connection)->preview($secondCsv, static function (array $row) use (&$rows): void {
                $rows[$row['line']] = $row['action'] . ':' . $row['reason'];
            });

            expect(permanentTableCounts($connection) === $before, 'Dry-run modified a permanent table.');
            expectSameClassifications($model['rows'], $rows, 'dry-run');
            expect(array_keys($rows) === range(1, count($rows)), 'Dry-run rows must be streamed in CSV order.');

            foreach (summarize($model['rows']) as $key => $value) {
                expect($summary[$key] === $value, "Dry-run summary {$key}: expected {$value}, got {$summary[$key]}.");
            }
        },
        $testsPassed,
        $testsFailed
    );

    test(
        're-import: creates, updates, unchanged and database-stale rows match the model',
        function () use ($connection, $token, $secondCsv, &$batchIds): void {
            $model = modelClassify($secondCsv, loadDatabaseState($connection, $token));
            $preview = previewService($connection)->preview($secondCsv);
            $batchIds[] = $preview['batch_id'];

            expectSameClassifications($model['rows'], loadStagedClassifications($connection, $preview['batch_id']), 're-import preview');

            $summary = summarize($model['rows']);

            foreach (['created', 'updated', 'unchanged', 'skipped', 'conflicts'] as $key) {
                expect($summary[$key] > 0, "Re-import fixture must contain {$key} rows.");
            }

            $result = (new ImportApplier($connection))->apply($preview['batch_id']);

            foreach ($summary as $key => $value) {
                expect($result[$key] === $value, "Re-import apply {$key}: expected {$value}, got {$result[$key]}.");
            }

            expect(loadDatabaseState($connection, $token) == $model['expected_state'], 'Database state differs from the model after re-import.');
        },
        $testsPassed,
        $testsFailed
    );

    test(
        'repeating the same import is idempotent',
        function () use ($connection, $token, $secondCsv, &$batchIds): void {
            $stateBefore = loadDatabaseState($connection, $token);
            $preview = previewService($connection)->preview($secondCsv);
            $batchIds[] = $preview['batch_id'];

            expect($preview['created'] === 0 && $preview['updated'] === 0, 'A repeated import must not create or update.');

            $result = (new ImportApplier($connection))->apply($preview['batch_id']);

            expect($result['created'] === 0 && $result['updated'] === 0, 'A repeated apply must not create or update.');
            expect(loadDatabaseState($connection, $token) == $stateBefore, 'A repeated import changed the database.');
        },
        $testsPassed,
        $testsFailed
    );

    test(
        'the session sees the permanent import_rows table again after a preview',
        function () use ($connection): void {
            $schema = $connection->query(
                "SELECT n.nspname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.oid = to_regclass('import_rows')"
            )->fetchColumn();

            expect(is_string($schema) && !str_starts_with($schema, 'pg_temp'), 'A temporary import_rows table is still visible.');
            expect(!$connection->inTransaction(), 'The preview left a transaction open.');
        },
        $testsPassed,
        $testsFailed
    );
} finally {
    cleanup($connection, $token, $batchIds);

    foreach ($files as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
}

echo PHP_EOL;
echo "Passed: {$testsPassed}" . PHP_EOL;
echo "Failed: {$testsFailed}" . PHP_EOL;

exit($testsFailed === 0 ? 0 : 1);
