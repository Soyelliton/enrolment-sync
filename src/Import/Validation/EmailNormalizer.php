<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Validation;

final class EmailNormalizer
{
    public function normalize(?string $email): string
    {
        return strtolower(trim($email ?? ''));
    }

    public function isValid(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}