<?php

declare(strict_types=1);

use EnrolmentSync\Infrastructure\Database\ConnectionFactory;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$connection = ConnectionFactory::create();

$projectRoot = dirname(__DIR__, 3);
$commandPath = $projectRoot . '/bin/sync';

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
 * Executes bin/sync in a separate PHP process.
 *
 * @param array<int, string> $arguments
 *
 * @return array{
 *     exit_code: int,
 *     stdout: string,
 *     stderr: string
 * }
 */
function runSyncCommand(array $arguments): array
{
    global $projectRoot, $commandPath;

    $command = array_merge(
        [PHP_BINARY, $commandPath],
        $arguments
    );

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open(
        $command,
        $descriptors,
        $pipes,
        $projectRoot
    );

    if (!is_resource($process)) {
        throw new RuntimeException(
            'Unable to start the sync CLI process.'
        );
    }

    fclose($pipes[0]);

    $stdout = stream_get_contents($pipes[1]);

    if ($stdout === false) {
        throw new RuntimeException(
            'Unable to read CLI standard output.'
        );
    }

    fclose($pipes[1]);

    $stderr = stream_get_contents($pipes[2]);

    if ($stderr === false) {
        throw new RuntimeException(
            'Unable to read CLI standard error.'
        );
    }

    fclose($pipes[2]);

    $exitCode = proc_close($process);

    return [
        'exit_code' => $exitCode,
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

/**
 * Creates a temporary CSV fixture.
 *
 * @param array<int, array<string, string>> $rows
 */
function createCsvFile(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'sync-cli-');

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
        fputcsv(
            $handle,
            [
                'email',
                'first_name',
                'last_name',
                'course_code',
                'role',
                'starts_at',
                'ends_at',
                'status',
                'source_updated_at',
            ],
            ',',
            '"',
            ''
        );

        foreach ($rows as $row) {
            fputcsv(
                $handle,
                array_values($row),
                ',',
                '"',
                ''
            );
        }
    } finally {
        fclose($handle);
    }

    return $path;
}

/**
 * Returns a valid CSV row with unique identity values.
 *
 * @return array<string, string>
 */
function validCsvRow(string $suffix): array
{
    return [
        'email' => "cli-test-{$suffix}@example.com",
        'first_name' => 'CLI',
        'last_name' => 'Test',
        'course_code' => "CLI-{$suffix}",
        'role' => 'student',
        'starts_at' => '2026-03-11T09:00:00',
        'ends_at' => '2026-11-11T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-11T08:00:00',
    ];
}

/**
 * Returns permanent database table row counts.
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
        $statement = $connection->query(
            "SELECT COUNT(*) FROM {$table}"
        );

        if ($statement === false) {
            throw new RuntimeException(
                "Unable to count rows in {$table}."
            );
        }

        $counts[$table] = (int) $statement->fetchColumn();
    }

    return $counts;
}

/**
 * Returns whether a person exists.
 */
function personExists(PDO $connection, string $email): bool
{
    $statement = $connection->prepare(
        <<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM people
                WHERE email_normalized = :email
            )
            SQL
    );

    $statement->execute([
        'email' => $email,
    ]);

    return $statement->fetchColumn() === true
        || $statement->fetchColumn() === 't';
}

/**
 * Removes a temporary CSV file.
 */
function removeCsvFile(string $path): void
{
    if (is_file($path)) {
        unlink($path);
    }
}

$tempFiles = [];

try {
    // Test 1: Help output.
    test(
        'help command displays CLI usage',
        function (): void {
            $result = runSyncCommand(['--help']);

            expect(
                $result['exit_code'] === 0,
                'Help command should exit with code 0.'
            );

            expect(
                str_contains($result['stdout'], 'Enrolment Sync CLI'),
                'Help output should contain the application name.'
            );

            expect(
                str_contains($result['stdout'], 'create-schema'),
                'Help output should document create-schema.'
            );

            expect(
                str_contains($result['stdout'], 'import --file'),
                'Help output should document import.'
            );

            expect(
                $result['stderr'] === '',
                'Help command should not write errors to stderr.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 2: Missing file argument.
    test(
        'missing file argument returns invalid argument exit code',
        function (): void {
            $result = runSyncCommand(['import']);

            expect(
                $result['exit_code'] === 2,
                'Expected exit code 2 for invalid arguments.'
            );

            expect(
                str_contains($result['stderr'], '--file option is required'),
                'Expected missing file error on stderr.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 3: Invalid output format.
    test(
        'unsupported output format is rejected',
        function (): void {
            $result = runSyncCommand([
                'import',
                '--file',
                'test.csv',
                '--format=xml',
            ]);

            expect(
                $result['exit_code'] === 2,
                'Expected exit code 2 for unsupported format.'
            );

            expect(
                str_contains($result['stderr'], 'Invalid output format'),
                'Expected format error on stderr.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 4: Missing CSV file.
    test(
        'missing CSV file returns an error without crashing',
        function (): void {
            $result = runSyncCommand([
                'import',
                '--file',
                'missing-sync-test-file.csv',
                '--dry-run',
            ]);

            expect(
                $result['exit_code'] === 1,
                'Expected exit code 1 for a missing file.'
            );

            expect(
                str_contains($result['stderr'], 'CSV file'),
                'Expected CSV file error on stderr.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 5: JSON dry-run output.
    test(
        'JSON dry-run prints the exact required rows structure',
        function () use (&$tempFiles): void {
            $suffix = bin2hex(random_bytes(8));
            $row = validCsvRow($suffix);

            $path = createCsvFile([$row]);
            $tempFiles[] = $path;

            $result = runSyncCommand([
                'import',
                '--file',
                $path,
                '--dry-run',
                '--format=json',
            ]);

            expect(
                $result['exit_code'] === 0,
                'JSON dry-run should exit successfully. '
                . $result['stderr']
            );

            expect(
                $result['stderr'] === '',
                'JSON dry-run should not write diagnostics to stderr.'
            );

            $decoded = json_decode(
                $result['stdout'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            expect(
                is_array($decoded)
                    && array_keys($decoded) === ['rows'],
                'JSON output must contain only the rows property.'
            );

            expect(
                count($decoded['rows']) === 1,
                'Expected exactly one classified CSV row.'
            );

            $classifiedRow = $decoded['rows'][0];

            expect(
                array_keys($classifiedRow) === [
                    'line',
                    'action',
                    'reason',
                ],
                'Each JSON row must contain exactly line, action and reason.'
            );

            expect(
                $classifiedRow === [
                    'line' => 1,
                    'action' => 'create',
                    'reason' => 'ok',
                ],
                'Unexpected JSON classification.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 6: Text dry-run output.
    test(
        'text dry-run prints readable classifications',
        function () use (&$tempFiles): void {
            $path = createCsvFile([
                validCsvRow(bin2hex(random_bytes(8))),
            ]);

            $tempFiles[] = $path;

            $result = runSyncCommand([
                'import',
                '--file',
                $path,
                '--dry-run',
                '--format=text',
            ]);

            expect(
                $result['exit_code'] === 0,
                'Text dry-run should exit successfully. '
                . $result['stderr']
            );

            expect(
                str_contains($result['stdout'], 'Row 1:'),
                'Expected row number in text output.'
            );

            expect(
                str_contains($result['stdout'], 'create')
                    && str_contains($result['stdout'], 'ok'),
                'Expected create / ok classification.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 7: Dry-run must not modify permanent database tables.
    test(
        'JSON dry-run leaves permanent database row counts unchanged',
        function () use (
            $connection,
            &$tempFiles
        ): void {
            $row = validCsvRow(bin2hex(random_bytes(8)));

            $path = createCsvFile([$row]);
            $tempFiles[] = $path;

            $before = getPermanentTableCounts($connection);

            $result = runSyncCommand([
                'import',
                '--file',
                $path,
                '--dry-run',
                '--format=json',
            ]);

            $after = getPermanentTableCounts($connection);

            expect(
                $result['exit_code'] === 0,
                'Dry-run failed. ' . $result['stderr']
            );

            expect(
                $before === $after,
                'Dry-run modified permanent database table row counts.'
            );

            expect(
                !personExists($connection, $row['email']),
                'Dry-run unexpectedly inserted a person.'
            );
        },
        $testsPassed,
        $testsFailed
    );

    // Test 8: Repeated dry-run produces the same classification.
    test(
        'repeated dry-run produces identical classifications',
        function () use (&$tempFiles): void {
            $path = createCsvFile([
                validCsvRow(bin2hex(random_bytes(8))),
            ]);

            $tempFiles[] = $path;

            $arguments = [
                'import',
                '--file',
                $path,
                '--dry-run',
                '--format=json',
            ];

            $first = runSyncCommand($arguments);
            $second = runSyncCommand($arguments);

            expect(
                $first['exit_code'] === 0
                    && $second['exit_code'] === 0,
                'Both dry-run commands should succeed.'
            );

            $firstOutput = json_decode(
                $first['stdout'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $secondOutput = json_decode(
                $second['stdout'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            expect(
                $firstOutput === $secondOutput,
                'Repeated dry-run classifications should be identical.'
            );
        },
        $testsPassed,
        $testsFailed
    );

} finally {
    foreach (array_unique($tempFiles) as $path) {
        removeCsvFile($path);
    }
}

echo PHP_EOL;
echo "Passed: {$testsPassed}" . PHP_EOL;
echo "Failed: {$testsFailed}" . PHP_EOL;

exit($testsFailed === 0 ? 0 : 1);
