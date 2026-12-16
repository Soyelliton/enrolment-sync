<?php

declare(strict_types=1);

/*
 * Unit tests for the optimised CSV structure scan and the cached
 * Auckland date/time parser. Both must behave exactly like the original
 * per-byte scanner and uncached parser.
 */

use EnrolmentSync\Import\Csv\CsvFormatException;
use EnrolmentSync\Import\Csv\CsvReader;
use EnrolmentSync\Import\Validation\LocalDateTimeParser;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$testsPassed = 0;
$testsFailed = 0;360

/**
 * @param callable(): void $callback
 */
function test(string $name, callable $callback, int &$passed, int &$failed): void
{
    try {
        $callback();
        $passed++;

        echo "[PASS] {$name}" . PHP_EOL;
    } catch (Throwable $exception) {
        $failed++;

        echo "[FAIL] {$name}: {$exception->getMessage()}" . PHP_EOL;
    }
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function writeTemp(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'enrolment-scan-');
    file_put_contents($path, $content);

    return $path;
}

/**
 * Reads a file and returns 'ok:<rows>' or the CsvFormatException message.
 */
function readOutcome(string $content): string
{
    $path = writeTemp($content);

    try {
        $rows = 0;

        foreach ((new CsvReader())->read($path) as $record) {
            $rows++;
        }

        return "ok:{$rows}";
    } catch (CsvFormatException $exception) {
        return $exception->getMessage();
    } finally {
        unlink($path);
    }
}

$header = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n";
$row = "a@example.com,Ann,Lee,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T09:00:00\n";

test(
    'multiline quoted fields are accepted and counted as one record',
    function () use ($header, $row): void {
        $quoted = "b@example.com,\"Multi\nLine \"\"Name\"\"\",Lee,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T09:00:00\r\n";
        expect(readOutcome($header . $row . $quoted . $row) === 'ok:3', 'Expected three records.');
    },
    $testsPassed,
    $testsFailed
);

test(
    'unexpected quote reports the physical line after multiline fields',
    function () use ($header, $row): void {
        $quoted = "b@example.com,\"two\nphysical\nlines\",Lee,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T09:00:00\n";
        $bad = "c@exam\"ple.com,Ann,Lee,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T09:00:00\n";
        $message = readOutcome($header . $row . $quoted . $bad);
        expect($message === 'CSV contains an unexpected quote on physical line 6.', "Unexpected message: {$message}");
    },
    $testsPassed,
    $testsFailed
);

test(
    'data after a closing quote and unterminated quotes are still rejected',
    function () use ($header, $row): void {
        $afterQuote = readOutcome($header . "\"a@example.com\"x,Ann\n");
        expect($afterQuote === 'CSV contains unexpected data after a closing quote on physical line 2.', "Unexpected message: {$afterQuote}");

        $unterminated = readOutcome($header . $row . "\"open field\nstill open\n");
        expect($unterminated === 'CSV contains an unterminated quoted field near physical line 5.', "Unexpected message: {$unterminated}");
    },
    $testsPassed,
    $testsFailed
);

test(
    'quoted fields spanning the 64 KiB scan buffer boundary are handled',
    function () use ($header, $row): void {
        $long = str_repeat("x\n", 40000);
        $quoted = "b@example.com,\"{$long}\",Lee,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T09:00:00\n";
        expect(readOutcome($header . $row . $quoted . $row) === 'ok:3', 'Expected three records.');

        $bad = "c@exam\"ple.com,Ann,Lee,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T09:00:00\n";
        $message = readOutcome($header . $quoted . $bad);
        expect($message === 'CSV contains an unexpected quote on physical line 40003.', "Unexpected message: {$message}");
    },
    $testsPassed,
    $testsFailed
);

test(
    'cached parser returns identical results on repeated calls, including DST rejections',
    function (): void {
        $parser = new LocalDateTimeParser();

        foreach (['2026-03-01T09:00:00', '2026-09-27T02:30:00', '2026-04-05T02:30:00', '2026-04-05T03:30:00', '2026-02-30T10:00:00', ' 2026-03-01T09:00:00 '] as $value) {
            $first = $parser->parse($value);
            $second = $parser->parse($value);
            expect($first?->format('c') === $second?->format('c'), "Repeated parse of {$value} differs.");
            expect($first === null || $first->getTimezone()->getName() === 'UTC', 'Parsed values must be UTC.');
        }

        expect($parser->parse('2026-09-27T02:30:00') === null, 'Nonexistent DST time must be rejected.');
        expect($parser->parse('2026-04-05T02:30:00') === null, 'Ambiguous DST time must be rejected.');
        expect($parser->parse('2026-04-05T03:30:00')?->format('c') === '2026-04-04T15:30:00+00:00', 'Standard time after the overlap.');
        expect($parser->parse('2026-09-27T03:00:00')?->format('c') === '2026-09-26T14:00:00+00:00', 'First valid time after the gap.');
    },
    $testsPassed,
    $testsFailed
);

test(
    'cached parser stays correct after its caches are cleared',
    function (): void {
        $cached = new LocalDateTimeParser();
        $expected = [];

        for ($i = 0; $i < 10000; $i++) {
            $value = gmdate('Y-m-d\TH:i:s', gmmktime(0, 0, 0, 1, 1, 2020) + $i * 3643);
            $expected[$value] = (new LocalDateTimeParser())->parse($value)?->format('c');
            expect($cached->parse($value)?->format('c') === $expected[$value], "Mismatch for {$value}.");
        }

        foreach (array_slice($expected, 0, 50, true) as $value => $result) {
            expect($cached->parse($value)?->format('c') === $result, "Mismatch after eviction for {$value}.");
        }
    },
    $testsPassed,
    $testsFailed
);

echo PHP_EOL;
echo "Passed: {$testsPassed}" . PHP_EOL;
echo "Failed: {$testsFailed}" . PHP_EOL;

exit($testsFailed === 0 ? 0 : 1);
