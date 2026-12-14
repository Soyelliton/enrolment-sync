<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Validation;

use EnrolmentSync\Import\Classification\ImportReason;

final readonly class ValidationResult
{
    /**
     * @param array<string, mixed>|null $data
     */
    private function __construct(
        public bool $valid,
        public ImportReason $reason,
        public ?string $details,
        public ?array $data,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function valid(array $data): self
    {
        return new self(
            true,
            ImportReason::OK,
            null,
            $data,
        );
    }

    public static function invalid(
        ImportReason $reason,
        string $details,
    ): self {
        if ($reason === ImportReason::OK) {
            throw new \InvalidArgumentException(
                'An invalid result cannot have the OK reason.'
            );
        }

        return new self(
            false,
            $reason,
            $details,
            null,
        );
    }
}