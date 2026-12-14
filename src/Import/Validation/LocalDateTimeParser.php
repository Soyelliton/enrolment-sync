<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Validation;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class LocalDateTimeParser
{
    private const FORMAT = 'Y-m-d\TH:i:s';

    private DateTimeZone $timezone;

    public function __construct()
    {
        $this->timezone = new DateTimeZone('Pacific/Auckland');
    }

    public function parse(?string $value): ?DateTimeImmutable
    {
        $value = trim($value ?? '');

        if ($value === '') {
            return null;
        }

        // The source format is a local ISO-8601 datetime without an offset.
        if (!preg_match(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/',
            $value
        )) {
            return null;
        }

        // Treat the supplied wall-clock time as UTC temporarily.
        // This gives us a timezone-independent numeric representation.
        $wallClock = DateTimeImmutable::createFromFormat(
            '!' . self::FORMAT,
            $value,
            new DateTimeZone('UTC')
        );

        $errors = DateTimeImmutable::getLastErrors();

        if (
            $wallClock === false
            || (
                $errors !== false
                && (
                    $errors['warning_count'] > 0
                    || $errors['error_count'] > 0
                )
            )
            || $wallClock->format(self::FORMAT) !== $value
        ) {
            return null;
        }

        $wallTimestamp = $wallClock->getTimestamp();

        // Gather all offsets that could apply near this local time.
        $transitions = $this->timezone->getTransitions(
            $wallTimestamp - 172800,
            $wallTimestamp + 172800
        );

        if ($transitions === false) {
            return null;
        }

        $offsets = [];

        foreach ($transitions as $transition) {
            $offsets[$transition['offset']] = true;
        }

        $candidates = [];

        foreach (array_keys($offsets) as $offset) {
            $utcTimestamp = $wallTimestamp - $offset;

            $candidate = (new DateTimeImmutable('@' . $utcTimestamp))
                ->setTimezone($this->timezone);

            if ($candidate->format(self::FORMAT) === $value) {
                $candidates[$utcTimestamp] = true;
            }
        }

        // No candidate: nonexistent local time during a DST transition.
        // Multiple candidates: ambiguous local time during a DST transition.
        if (count($candidates) !== 1) {
            return null;
        }

        $utcTimestamp = (int) array_key_first($candidates);

        return (new DateTimeImmutable('@' . $utcTimestamp))
            ->setTimezone(new DateTimeZone('UTC'));
    }
}