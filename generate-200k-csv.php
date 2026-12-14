<?php

declare(strict_types=1);

// Usage: php generate-200k-csv.php [output-path]
// Deterministic: the same seed gives a byte-identical file. Refuses to overwrite.

use Random\Engine\Mt19937;
use Random\Randomizer;

const ROWS = 200_000;
const SEED = 20260101;

$path = $argv[1] ?? 'sample/enrolments_200k.csv';
$out = @fopen($path, 'xb');

if ($out === false) {
    fwrite(STDERR, "Cannot create {$path} (it may already exist).\n");
    exit(1);
}

$random = new Randomizer(new Mt19937(SEED));
$pick = static fn (array $list): string => $list[$random->getInt(0, count($list) - 1)];

$firstNames = ['Aroha', 'Wiremu', 'Linh', 'Minh', 'Omar', 'Mei', 'Sofia', 'Priya', 'Jane', 'John',
    'Ana', 'Tane', 'Ravi', 'Hana', 'Lucas', 'Amara', 'Noah', 'Isla', 'Kenji', 'Leila'];
$lastNames = ['Nakamura', 'Smith', 'Tran', 'Patel', 'Garcia', 'Kowalski', 'Williams', 'Doe',
    'Ngata', 'Parata', 'Chen', 'Kaur', 'Brown', 'Silva', 'Novak', 'Haddad', 'Okafor', 'Larsen'];

$courses = [];
foreach (['BIO', 'CHEM', 'CS', 'ECON', 'ENG', 'HIST', 'MATH', 'PHY', 'PSY', 'STAT'] as $subject) {
    foreach ([101, 120, 150, 200, 210, 250, 300, 310, 350, 400] as $number) {
        $courses[] = $subject . $number;
    }
}

fputcsv($out, ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at',
    'ends_at', 'status', 'source_updated_at', 'notes'], ',', '"', '', "\r\n");

$utc = new DateTimeZone('UTC'); // used only for calendar arithmetic
$base = new DateTimeImmutable('2026-01-12', $utc);

for ($i = 1; $i <= ROWS; $i++) {
    $roleRoll = $random->getInt(1, 100);
    $role = $roleRoll <= 85 ? 'student' : ($roleRoll <= 95 ? 'assistant' : 'teacher');
    $status = $random->getInt(1, 100) <= 90 ? 'active' : 'suspended';

    $start = $base->modify('+' . $random->getInt(0, 180) . ' days');
    $end = $start->modify('+' . $random->getInt(30, 300) . ' days');
    $updated = $start->modify('-' . $random->getInt(1, 60) . ' days');

    // Hours 08:00-18:59 never touch Auckland DST transitions (02:00-03:00).
    $updatedTime = sprintf(
        '%02d:%02d:%02d',
        $random->getInt(8, 18),
        $random->getInt(0, 59),
        $random->getInt(0, 59)
    );

    fputcsv($out, [
        sprintf('bench%06d@example.com', $i),
        $pick($firstNames),
        $pick($lastNames),
        $pick($courses),
        $role,
        $start->format('Y-m-d') . 'T09:00:00',
        $end->format('Y-m-d') . 'T17:00:00',
        $status,
        $updated->format('Y-m-d') . 'T' . $updatedTime,
        '',
    ], ',', '"', '', "\r\n");
}

fclose($out);
echo 'Wrote ' . ROWS . " rows to {$path}\n";
