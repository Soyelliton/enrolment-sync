<?php

declare(strict_types=1);

/*
 * Deterministic benchmark CSV generator.
 *
 * Usage:
 *   php scripts/generate-benchmark-csv.php <rows> <output-path> [profile] [variant]
 *
 * Profiles:
 *   unique  - every row is a new (email, course) pair (all creates).
 *   mixed   - ~2% invalid rows, ~10% duplicates (half of them stale),
 *             ~2% role conflicts, remainder unique. Default.
 *   dupes   - ~50% duplicates of earlier rows (high duplicate ratio).
 *
 * Variant:
 *   1 (default) - base file.
 *   2           - the same file as variant 1 with deterministic changes, for
 *                 a second import against a database that already holds
 *                 variant 1: every 10th row gets a newer timestamp and a
 *                 flipped status (update), every 10th+1 row gets an older
 *                 timestamp (stale vs database), the rest are unchanged.
 *
 * The same arguments always produce a byte-identical file.
 * Memory is bounded: only a ring buffer of recent identities is kept.
 */

use Random\Engine\Mt19937;
use Random\Randomizer;

$rows = (int) ($argv[1] ?? 0);
$path = $argv[2] ?? '';
$profile = $argv[3] ?? 'mixed';
$variant = (int) ($argv[4] ?? 1);

if ($rows <= 0 || $path === '' || !in_array($profile, ['unique', 'mixed', 'dupes'], true)) {
    fwrite(STDERR, "Usage: php generate-benchmark-csv.php <rows> <output> [unique|mixed|dupes] [1|2]\n");
    exit(2);
}

$out = fopen($path, 'wb');

if ($out === false) {
    fwrite(STDERR, "Cannot create {$path}\n");
    exit(1);
}

$random = new Randomizer(new Mt19937(20261216 + crc32($profile)));

$firstNames = ['Aroha', 'Wiremu', 'Linh', 'Minh', 'Omar', 'Mei', 'Sofia', 'Priya', 'Jane', 'John'];
$lastNames = ['Nakamura', 'Smith', 'Tran', 'Patel', 'Garcia', "O'Brien", 'Ngata', 'Chen', 'Kaur', 'Silva'];
$roles = ['student', 'teacher', 'assistant'];

$courses = [];
foreach (['BIO', 'CHEM', 'CS', 'ECON', 'ENG', 'HIST', 'MATH', 'PHY', 'PSY', 'STAT'] as $subject) {
    foreach ([101, 120, 150, 200, 210, 250, 300, 310, 350, 400] as $number) {
        $courses[] = $subject . $number;
    }
}

$eol = "\r\n";
fputcsv($out, ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at',
    'ends_at', 'status', 'source_updated_at', 'notes'], ',', '"', '', $eol);

$ringSize = 50_000;
$ring = [];
$ringCount = 0;
$base = new DateTimeImmutable('2026-01-12 00:00:00', new DateTimeZone('UTC'));
$baseTs = $base->getTimestamp();

$fmt = static fn (int $ts): string => gmdate('Y-m-d\TH:i:s', $ts);

[$invalidPct, $dupPct, $conflictPct] = match ($profile) {
    'unique' => [0, 0, 0],
    'mixed' => [2, 10, 2],
    'dupes' => [1, 50, 1],
};

$counter = 0;

for ($i = 1; $i <= $rows; $i++) {
    $roll = $random->getInt(1, 100);
    $first = $firstNames[$random->getInt(0, 9)];
    $last = $lastNames[$random->getInt(0, 9)];
    $status = $random->getInt(1, 100) <= 90 ? 'active' : 'suspended';
    $startDays = $random->getInt(0, 180);
    $lenDays = $random->getInt(30, 300);
    $updOffset = $random->getInt(1, 60) * 86400 - $random->getInt(8, 18) * 3600 - $random->getInt(0, 3599);
    $startTs = $baseTs + $startDays * 86400 + 9 * 3600;
    $endTs = $startTs + $lenDays * 86400 + 8 * 3600;
    $updatedTs = $startTs - $updOffset;
    $pickRing = $ringCount > 0 ? $random->getInt(0, min($ringCount, $ringSize) - 1) : 0;

    $emailOut = null;
    $course = null;
    $role = null;
    $notes = '';

    if ($roll <= $invalidPct) {
        // Invalid rows of several kinds.
        $counter++;
        $email = sprintf('bench%07d@example.com', $counter);
        $course = $courses[$counter % 100];
        $role = 'student';
        $kind = $i % 5;
        $starts = $fmt($startTs);
        $ends = $fmt($endTs);
        $updated = $fmt($updatedTs);
        $emailOut = $email;

        match ($kind) {
            0 => $emailOut = 'not-an-email-' . $counter,
            1 => $first = '',
            2 => $starts = '2026-09-27T02:30:00', // Auckland DST gap.
            3 => $ends = $fmt($startTs - 86400),
            4 => $updated = '2026-13-45T99:00:00',
        };

        fputcsv($out, [$emailOut, $first, $last, $course, $role, $starts, $ends, $status, $updated, 'invalid'], ',', '"', '', $eol);
        continue;
    }

    if ($roll <= $invalidPct + $dupPct && $ringCount > 0) {
        // Duplicate identity of an earlier row; half older (stale), half newer/equal.
        [$email, $course, $role] = $ring[$pickRing];
        $updatedTs += ($i % 2 === 0) ? -400 * 86400 : 0;
        $emailOut = ($i % 3 === 0) ? strtoupper($email) : '  ' . $email . ' ';
        $notes = 'duplicate';
    } elseif ($roll <= $invalidPct + $dupPct + $conflictPct && $ringCount > 0) {
        // Same (email, course) as an earlier row with a different role.
        [$email, $course, $prevRole] = $ring[$pickRing];
        $role = $roles[(array_search($prevRole, $roles, true) + 1) % 3];
        $emailOut = $email;
        $notes = 'conflict, with "quotes"';
    } else {
        $counter++;
        $email = sprintf('bench%07d@example.com', $counter);
        $course = $courses[$random->getInt(0, 99)];
        $role = $random->getInt(1, 100) <= 85 ? 'student' : 'teacher';
        $emailOut = $email;
        $ring[$ringCount % $ringSize] = [$email, $course, $role];
        $ringCount++;
    }

    if ($variant === 2) {
        if ($i % 10 === 0) {
            $updatedTs += 86400 * 30;
            $status = $status === 'active' ? 'suspended' : 'active';
        } elseif ($i % 10 === 1) {
            $updatedTs -= 86400 * 30;
            $status = $status === 'active' ? 'suspended' : 'active';
        }
    }

    fputcsv($out, [$emailOut, $first, $last, $course, $role, $fmt($startTs), $fmt($endTs), $status, $fmt($updatedTs), $notes], ',', '"', '', $eol);
}

fclose($out);
fwrite(STDERR, "Wrote {$rows} rows ({$profile}, variant {$variant}) to {$path}\n");
