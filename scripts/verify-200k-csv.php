<?php

declare(strict_types=1);

// Usage: php scripts/verify-200k-csv.php [csv-path]
// Streams the file; only the two uniqueness sets are held in memory.

use EnrolmentSync\Import\Validation\LocalDateTimeParser;

// Reuse the application's own date rules so the two cannot drift apart.
require dirname(__DIR__) . '/src/Import/Validation/LocalDateTimeParser.php';

const EXPECTED_ROWS = 200_000;
const HEADER = ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at',
    'ends_at', 'status', 'source_updated_at', 'notes'];

function fail(string $message): never
{
    fwrite(STDERR, "Verification result: FAIL - {$message}\n");
    exit(1);
}

$path = $argv[1] ?? dirname(__DIR__) . '/sample/enrolments_200k.csv';

if (!is_file($path) || !is_readable($path)) {
    fail("file does not exist or is not readable: {$path}");
}

$handle = fopen($path, 'rb');

if ($handle === false) {
    fail("unable to open: {$path}");
}

if (fgetcsv($handle, null, ',', '"', '') !== HEADER) {
    fail('header does not match: ' . implode(',', HEADER));
}

$parser = new LocalDateTimeParser();
$emails = [];
$identities = [];
$rows = $invalid = $duplicateEmails = $duplicateIdentities = $duplicatePairs = 0;
$pairs = [];
$shown = 0;

while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
    $rows++;
    $errors = [];

    if (count($values) !== count(HEADER)) {
        $errors[] = 'wrong column count';
        $values = array_slice(array_pad($values, count(HEADER), ''), 0, count(HEADER));
    }

    $row = array_combine(HEADER, array_map(static fn ($v): string => trim((string) $v), $values));

    foreach (array_slice(HEADER, 0, 9) as $field) { // notes is optional
        if ($row[$field] === '') {
            $errors[] = "missing {$field}";
        }
    }

    $email = strtolower($row['email']);
    $role = strtolower($row['role']);
    $course = $row['course_code'];

    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'invalid email';
    }
    if (strlen($course) > 100 || mb_strlen($row['first_name']) > 255 || mb_strlen($row['last_name']) > 255) {
        $errors[] = 'value too long for database column';
    }
    if (!in_array($role, ['student', 'teacher', 'assistant'], true)) {
        $errors[] = 'invalid role';
    }
    if (!in_array(strtolower($row['status']), ['active', 'suspended'], true)) {
        $errors[] = 'invalid status';
    }

    $startsAt = $parser->parse($row['starts_at']);
    $endsAt = $parser->parse($row['ends_at']);

    if ($startsAt === null || $endsAt === null || $parser->parse($row['source_updated_at']) === null) {
        $errors[] = 'bad, ambiguous or nonexistent timestamp';
    } elseif ($endsAt < $startsAt) {
        $errors[] = 'ends_at precedes starts_at';
    }

    if (isset($emails[$email])) {
        $duplicateEmails++;
    }
    $emails[$email] = true;

    $pair = $email . "\0" . $course;
    if (isset($pairs[$pair])) {
        $duplicatePairs++;
    }
    $pairs[$pair] = true;

    $identity = $pair . "\0" . $role;
    if (isset($identities[$identity])) {
        $duplicateIdentities++;
    }
    $identities[$identity] = true;

    if ($errors !== []) {
        $invalid++;
        if ($shown++ < 10) {
            fwrite(STDERR, "Data row {$rows}: " . implode('; ', $errors) . "\n");
        }
    }
}

fclose($handle);

$passed = $rows === EXPECTED_ROWS && $invalid === 0
    && $duplicateEmails === 0 && $duplicatePairs === 0 && $duplicateIdentities === 0;

echo "Total data rows: {$rows}\n";
echo 'Unique email count: ' . count($emails) . "\n";
echo 'Unique enrolment identity count: ' . count($identities) . "\n";
echo "Invalid row count: {$invalid}\n";
echo "Duplicate emails: {$duplicateEmails}\n";
echo "Duplicate email/course pairs: {$duplicatePairs}\n";
echo "Duplicate enrolment identities: {$duplicateIdentities}\n";
printf("Peak PHP memory: %.1f MB\n", memory_get_peak_usage(true) / 1048576);
echo 'Verification result: ' . ($passed ? 'PASS' : 'FAIL') . "\n";

exit($passed ? 0 : 1);
