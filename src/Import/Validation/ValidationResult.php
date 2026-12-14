<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Validation;

use DateTimeImmutable;

final readonly class ValidationResult
{
    /**
     * @param array<string, mixed>|null $data
     */
    private function __construct(
        public bool $valid,
        public ?string $reason,
        public ?string $details,
        public ?array $data,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function valid(array $data): self
    {
        return new self(true, 'ok', null, $data);
    }

    public static function invalid(
        string $reason,
        string $details
    ): self {
        return new self(false, $reason, $details, null);
    }
}