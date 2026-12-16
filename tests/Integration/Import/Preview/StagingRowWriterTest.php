<?php

declare(strict_types=1);

/*
 * COPY staging writer tests: escaping round trip, NULL handling,
 * buffering across flushes and rollback on failure.
 */

use EnrolmentSync\Import\Preview\StagingRowWriter;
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

function createScratchTable(PDO $connection): void
{
    $connection->exec(
        'CREATE TEMPORARY TABLE copy_writer_test (
            id INTEGER NOT NULL,
            label TEXT,
            payload JSONB,
            short_code VARCHAR(5)
        ) ON COMMIT DROP'
    );
}

test(
    'special characters, empty strings and NULL round-trip exactly',
    function () use ($connection): void {
        $connection->beginTransaction();

        try {
            createScratchTable($connection);

            $labels = [
                'plain',
                "tab\tinside",
                "line\nfeed",
                "carriage\rreturn",
                "crlf\r\nend",
                'back\\slash',
                '\\N',
                '\\\\N',
                'trailing backslash\\',
                '',
                null,
                'quote " and \' apostrophe',
                'unicode ā ✓ 漢字',
                "\\t literal",
            ];

            $writer = new StagingRowWriter($connection, 'copy_writer_test', ['id', 'label', 'payload', 'short_code']);

            foreach ($labels as $index => $label) {
                $writer->add([
                    $index,
                    $label,
                    json_encode(['label' => $label, 'nested' => "a\tb\\c\n"], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    null,
                ]);
            }

            $writer->flush();

            $rows = $connection->query('SELECT id, label, payload::text AS payload, short_code FROM copy_writer_test ORDER BY id')
                ->fetchAll(PDO::FETCH_ASSOC);

            expect(count($rows) === count($labels), 'Row count mismatch.');
            expect($writer->written() === count($labels), 'written() must report the copied rows.');

            foreach ($rows as $row) {
                $expected = $labels[(int) $row['id']];
                expect($row['label'] === $expected, sprintf('Label %d: expected %s, got %s.', $row['id'], var_export($expected, true), var_export($row['label'], true)));

                $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
                expect($payload['label'] === $expected && $payload['nested'] === "a\tb\\c\n", "JSON payload {$row['id']} did not round-trip.");
                expect($row['short_code'] === null, 'NULL must stay NULL.');
            }
        } finally {
            $connection->rollBack();
        }
    },
    $testsPassed,
    $testsFailed
);

test(
    'rows are flushed in bounded chunks and keep their order',
    function () use ($connection): void {
        $connection->beginTransaction();

        try {
            createScratchTable($connection);

            $writer = new StagingRowWriter($connection, 'copy_writer_test', ['id', 'label', 'payload', 'short_code']);

            for ($i = 1; $i <= 4501; $i++) {
                $writer->add([$i, "row {$i}", '{}', 'ab']);

                if ($i === 2000) {
                    expect($writer->written() === 2000, 'The buffer must flush automatically at its bound.');
                }
            }

            $writer->flush();
            $writer->flush();

            $stats = $connection->query('SELECT COUNT(*) AS total, MIN(id) AS first, MAX(id) AS last, COUNT(DISTINCT id) AS distinct_ids FROM copy_writer_test')
                ->fetch(PDO::FETCH_ASSOC);

            expect((int) $stats['total'] === 4501 && (int) $stats['distinct_ids'] === 4501, 'Every row must be copied exactly once.');
            expect((int) $stats['first'] === 1 && (int) $stats['last'] === 4501, 'Copied ids are wrong.');
        } finally {
            $connection->rollBack();
        }
    },
    $testsPassed,
    $testsFailed
);

test(
    'a value the column rejects raises a PDOException and the transaction rolls back',
    function () use ($connection): void {
        $connection->beginTransaction();
        $raised = false;

        try {
            createScratchTable($connection);

            $writer = new StagingRowWriter($connection, 'copy_writer_test', ['id', 'label', 'payload', 'short_code']);
            $writer->add([1, 'ok', '{}', 'ab']);
            $writer->add([2, 'too long', '{}', 'abcdefghij']);
            $writer->flush();
        } catch (PDOException) {
            $raised = true;
        } finally {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        }

        expect($raised, 'A failing COPY must raise a PDOException.');
        expect(!$connection->inTransaction(), 'The transaction must be rolled back.');
        expect($connection->query("SELECT to_regclass('pg_temp.copy_writer_test')")->fetchColumn() === null, 'The rolled back table must be gone.');
    },
    $testsPassed,
    $testsFailed
);

test(
    'a row with the wrong number of values is rejected before reaching the database',
    function () use ($connection): void {
        $writer = new StagingRowWriter($connection, 'copy_writer_test', ['id', 'label']);

        try {
            $writer->add([1]);
        } catch (RuntimeException) {
            return;
        }

        throw new RuntimeException('Expected a RuntimeException.');
    },
    $testsPassed,
    $testsFailed
);

echo PHP_EOL;
echo "Passed: {$testsPassed}" . PHP_EOL;
echo "Failed: {$testsFailed}" . PHP_EOL;

exit($testsFailed === 0 ? 0 : 1);
