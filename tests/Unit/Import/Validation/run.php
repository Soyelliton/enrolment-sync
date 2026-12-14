<?php

declare(strict_types=1);

use EnrolmentSync\Import\Csv\CsvRecord;
use EnrolmentSync\Import\Validation\EmailNormalizer;
use EnrolmentSync\Import\Validation\LocalDateTimeParser;
use EnrolmentSync\Import\Validation\NameNormalizer;
use EnrolmentSync\Import\Validation\RowValidator;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$validator = new RowValidator(
    new EmailNormalizer(),
    new NameNormalizer(),
    new LocalDateTimeParser()
);

$testsPassed = 0;
$testsFailed = 0;

function test(
    string $name,
    callable $callback,
    int &$passed,
    int &$failed
): void {
    try {
        $callback();
        $passed++;

        echo "[PASS] {$name}" . PHP_EOL;
    } catch (Throwable $exception) {
        $failed++;

        echo "[FAIL] {$name}: {$exception->getMessage()}" . PHP_EOL;
    }
}

function record(array $overrides = []): CsvRecord
{
    return new CsvRecord(
        rowNumber: 1,
        values: array_merge([
            'email' => 'USER@example.com',
            'first_name' => '  Linh   ',
            'last_name' => ' Nakamura ',
            'course_code' => ' PHY210 ',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ], $overrides)
    );
}

test('valid row is normalized and converted to UTC', function () use ($validator): void {
    $result = $validator->validate(record());

    if (!$result->valid) {
        throw new RuntimeException($result->details);
    }

    assert($result->data['email'] === 'user@example.com');
    assert($result->data['first_name'] === 'Linh');
    assert($result->data['course_code'] === 'PHY210');
    assert(
        $result->data['starts_at']->format('Y-m-d H:i:s') === '2026-03-10 20:00:00'
    );
    assert($result->data['starts_at']->getTimezone()->getName() === 'UTC');
}, $testsPassed, $testsFailed);

test('invalid email is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['email' => 'john@example.com@example.com'])
    );

    assert(!$result->valid);
    assert($result->reason === 'invalid_email');
}, $testsPassed, $testsFailed);

test('missing required field is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['last_name' => ''])
    );

    assert(!$result->valid);
    assert($result->reason === 'missing_field');
}, $testsPassed, $testsFailed);

test('invalid calendar date is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['starts_at' => '2026-02-30T09:00:00'])
    );

    assert(!$result->valid);
    assert($result->reason === 'bad_date');
}, $testsPassed, $testsFailed);

test('explicit timezone offset is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['starts_at' => '2026-03-11T09:00:00+13:00'])
    );

    assert(!$result->valid);
    assert($result->reason === 'bad_date');
}, $testsPassed, $testsFailed);

test('end before start is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record([
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-03-10T09:00:00',
        ])
    );

    assert(!$result->valid);
    assert($result->reason === 'ends_before_start');
}, $testsPassed, $testsFailed);

test('nonexistent Auckland DST time is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['starts_at' => '2026-09-27T02:30:00'])
    );

    assert(!$result->valid);
    assert($result->reason === 'bad_date');
}, $testsPassed, $testsFailed);

test('ambiguous Auckland DST time is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['starts_at' => '2026-04-05T02:30:00'])
    );

    assert(!$result->valid);
    assert($result->reason === 'bad_date');
}, $testsPassed, $testsFailed);

echo PHP_EOL;
echo "Passed: {$testsPassed}" . PHP_EOL;
echo "Failed: {$testsFailed}" . PHP_EOL;

exit($testsFailed === 0 ? 0 : 1);