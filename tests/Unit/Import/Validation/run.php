<?php

declare(strict_types=1);

use EnrolmentSync\Import\Classification\ImportReason;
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

/**
 * @param callable(): void $callback
 */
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

/**
 * @param array<string, string> $overrides
 */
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

/**
 * @throws RuntimeException
 */
function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

test('valid row is normalized and converted to UTC', function () use ($validator): void {
    $result = $validator->validate(record());

    expect($result->valid, $result->details ?? 'Expected a valid result.');
    expect($result->reason === ImportReason::OK, 'Expected OK reason.');
    expect($result->data !== null, 'Expected normalized data.');

    expect(
        $result->data['email'] === 'user@example.com',
        'Email was not normalized.'
    );

    expect(
        $result->data['first_name'] === 'Linh',
        'First name was not normalized.'
    );

    expect(
        $result->data['course_code'] === 'PHY210',
        'Course code was not trimmed.'
    );

    expect(
        $result->data['starts_at']->format('Y-m-d H:i:s') === '2026-03-10 20:00:00',
        'Start timestamp was not converted to the expected UTC value.'
    );

    expect(
        $result->data['starts_at']->getTimezone()->getName() === 'UTC',
        'Start timestamp timezone is not UTC.'
    );
}, $testsPassed, $testsFailed);

test('invalid email is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['email' => 'john@example.com@example.com'])
    );

    expect(!$result->valid, 'Expected invalid email to be rejected.');
    expect(
        $result->reason === ImportReason::INVALID_EMAIL,
        'Expected INVALID_EMAIL reason.'
    );
}, $testsPassed, $testsFailed);

test('missing required field is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['last_name' => ''])
    );

    expect(!$result->valid, 'Expected missing field to be rejected.');
    expect(
        $result->reason === ImportReason::MISSING_FIELD,
        'Expected MISSING_FIELD reason.'
    );
}, $testsPassed, $testsFailed);

test('invalid calendar date is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['starts_at' => '2026-02-30T09:00:00'])
    );

    expect(!$result->valid, 'Expected invalid calendar date to be rejected.');
    expect(
        $result->reason === ImportReason::BAD_DATE,
        'Expected BAD_DATE reason.'
    );
}, $testsPassed, $testsFailed);

test('explicit timezone offset is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['starts_at' => '2026-03-11T09:00:00+13:00'])
    );

    expect(!$result->valid, 'Expected explicit timezone offset to be rejected.');
    expect(
        $result->reason === ImportReason::BAD_DATE,
        'Expected BAD_DATE reason.'
    );
}, $testsPassed, $testsFailed);

test('end before start is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record([
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-03-10T09:00:00',
        ])
    );

    expect(!$result->valid, 'Expected end-before-start to be rejected.');
    expect(
        $result->reason === ImportReason::ENDS_BEFORE_START,
        'Expected ENDS_BEFORE_START reason.'
    );
}, $testsPassed, $testsFailed);

test('nonexistent Auckland DST time is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['starts_at' => '2026-09-27T02:30:00'])
    );

    expect(!$result->valid, 'Expected nonexistent DST time to be rejected.');
    expect(
        $result->reason === ImportReason::BAD_DATE,
        'Expected BAD_DATE reason.'
    );
}, $testsPassed, $testsFailed);

test('ambiguous Auckland DST time is rejected', function () use ($validator): void {
    $result = $validator->validate(
        record(['starts_at' => '2026-04-05T02:30:00'])
    );

    expect(!$result->valid, 'Expected ambiguous DST time to be rejected.');
    expect(
        $result->reason === ImportReason::BAD_DATE,
        'Expected BAD_DATE reason.'
    );
}, $testsPassed, $testsFailed);

test('unsupported role throws an exception', function () use ($validator): void {
    try {
        $validator->validate(
            record(['role' => 'admin'])
        );
    } catch (InvalidArgumentException $exception) {
        expect(
            str_contains($exception->getMessage(), 'Unsupported role'),
            'Unexpected exception message for unsupported role.'
        );

        return;
    }

    throw new RuntimeException(
        'Expected InvalidArgumentException for unsupported role.'
    );
}, $testsPassed, $testsFailed);

test('unsupported status throws an exception', function () use ($validator): void {
    try {
        $validator->validate(
            record(['status' => 'pending'])
        );
    } catch (InvalidArgumentException $exception) {
        expect(
            str_contains($exception->getMessage(), 'Unsupported status'),
            'Unexpected exception message for unsupported status.'
        );

        return;
    }

    throw new RuntimeException(
        'Expected InvalidArgumentException for unsupported status.'
    );
}, $testsPassed, $testsFailed);

test('role and status are normalized to lowercase', function () use ($validator): void {
    $result = $validator->validate(
        record([
            'role' => 'STUDENT',
            'status' => 'ACTIVE',
        ])
    );

    expect($result->valid, $result->details ?? 'Expected a valid result.');
    expect($result->data !== null, 'Expected normalized data.');

    expect(
        $result->data['role'] === 'student',
        'Role was not normalized to lowercase.'
    );

    expect(
        $result->data['status'] === 'active',
        'Status was not normalized to lowercase.'
    );
}, $testsPassed, $testsFailed);

echo PHP_EOL;
echo "Passed: {$testsPassed}" . PHP_EOL;
echo "Failed: {$testsFailed}" . PHP_EOL;

exit($testsFailed === 0 ? 0 : 1);
