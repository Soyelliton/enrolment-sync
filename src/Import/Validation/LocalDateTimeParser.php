<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Validation;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class LocalDateTimeParser
{
    private const FORMAT = 'Y-m-d\TH:i:s';

    /**
     * Bound for the parsed-value memo. Large imports repeat the same
     * timestamps (course start/end times) many times; the memo is
     * cleared when full so memory stays bounded for any file size.
     */
    private const int RESULT_CACHE_LIMIT = 4096;

    private DateTimeZone $timezone;

    private DateTimeZone $utc;

    /**
     * Memo of input string => parsed UTC result (null for rejected
     * values). parse() is a pure function of its input and the returned
     * DateTimeImmutable cannot be mutated, so sharing results is safe.
     *
     * @var array<string, DateTimeImmutable|null>
     */
    private array $resultCache = [];

    /**
     * UTC offsets observed around each wall-clock day, keyed by day number.
     *
     * @var array<int, list<int>|false>
     */
    private array $offsetCache = [];

    public function __construct()
    {
        $this->timezone = new DateTimeZone('Pacific/Auckland');
        $this->utc = new DateTimeZone('UTC');
    }

    public function parse(?string $value): ?DateTimeImmutable
    {
        $value = trim($value ?? '');

        if ($value === '') {
            return null;
        }

        if (array_key_exists($value, $this->resultCache)) {
            return $this->resultCache[$value];
        }

        if (count($this->resultCache) >= self::RESULT_CACHE_LIMIT) {
            $this->resultCache = [];
        }

        return $this->resultCache[$value] = $this->parseUncached($value);
    }

    private function parseUncached(string $value): ?DateTimeImmutable
    {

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
            $this->utc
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
        $offsets = $this->offsetsNear($wallTimestamp);

        if ($offsets === false) {
            return null;
        }

        $candidates = [];

        foreach ($offsets as $offset) {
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
            ->setTimezone($this->utc);
    }

    /**
     * Returns the distinct UTC offsets in effect around a wall-clock time.
     *
     * Offsets are cached per wall-clock day. The cached window covers
     * [day start - 2 days, day end + 2 days], a superset of the original
     * [wall time - 2 days, wall time + 2 days] window. Every candidate is
     * verified by the round-trip check in parse(), so an extra offset can
     * never produce a false match; and the offset actually in effect at any
     * valid interpretation is always inside both windows. Results are
     * therefore identical to querying the window per value.
     *
     * @return list<int>|false
     */
    private function offsetsNear(int $wallTimestamp): array|false
    {
        $day = intdiv($wallTimestamp, 86400) - ($wallTimestamp % 86400 < 0 ? 1 : 0);

        if (array_key_exists($day, $this->offsetCache)) {
            return $this->offsetCache[$day];
        }

        if (count($this->offsetCache) >= self::RESULT_CACHE_LIMIT) {
            $this->offsetCache = [];
        }

        $dayStart = $day * 86400;

        $transitions = $this->timezone->getTransitions(
            $dayStart - 172800,
            $dayStart + 86400 + 172800
        );

        if ($transitions === false) {
            return $this->offsetCache[$day] = false;
        }

        $offsets = [];

        foreach ($transitions as $transition) {
            $offsets[$transition['offset']] = true;
        }

        return $this->offsetCache[$day] = array_keys($offsets);
    }
}