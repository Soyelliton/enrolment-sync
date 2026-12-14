<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Validation;

final class NameNormalizer
{
    public function normalize(?string $name): string
    {
        $name = trim($name ?? '');

        $normalized = preg_replace('/\s+/u', ' ', $name);

        return $normalized ?? $name;
    }
}