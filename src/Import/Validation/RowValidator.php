<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Validation;

use EnrolmentSync\Import\Classification\ImportReason;
use EnrolmentSync\Import\Csv\CsvRecord;

final readonly class RowValidator
{
    private const ALLOWED_ROLES = [
        'student',
        'teacher',
        'assistant',
    ];

    private const ALLOWED_STATUSES = [
        'active',
        'suspended',
    ];

    public function __construct(
        private EmailNormalizer $emailNormalizer,
        private NameNormalizer $nameNormalizer,
        private LocalDateTimeParser $dateTimeParser,
    ) {
    }

    public function validate(CsvRecord $record): ValidationResult
    {
        $requiredFields = [
            'email',
            'first_name',
            'last_name',
            'course_code',
            'role',
            'starts_at',
            'ends_at',
            'status',
            'source_updated_at',
        ];

        foreach ($requiredFields as $field) {
            if (trim($record->get($field) ?? '') === '') {
                return ValidationResult::invalid(
                    ImportReason::MISSING_FIELD,
                    "Required field '{$field}' is missing."
                );
            }
        }

        $email = $this->emailNormalizer->normalize(
            $record->get('email')
        );

        if (!$this->emailNormalizer->isValid($email)) {
            return ValidationResult::invalid(
                ImportReason::INVALID_EMAIL,
                'The email address is invalid.'
            );
        }

        $role = strtolower(trim($record->get('role') ?? ''));
        $status = strtolower(trim($record->get('status') ?? ''));

        if (!in_array($role, self::ALLOWED_ROLES, true)) {
            throw new \InvalidArgumentException(
                "Unsupported role '{$role}'. Allowed values: "
                . implode(', ', self::ALLOWED_ROLES) . '.'
            );
        }

        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            throw new \InvalidArgumentException(
                "Unsupported status '{$status}'. Allowed values: "
                . implode(', ', self::ALLOWED_STATUSES) . '.'
            );
        }

        $startsAt = $this->dateTimeParser->parse(
            $record->get('starts_at')
        );

        $endsAt = $this->dateTimeParser->parse(
            $record->get('ends_at')
        );

        $sourceUpdatedAt = $this->dateTimeParser->parse(
            $record->get('source_updated_at')
        );

        if (
            $startsAt === null
            || $endsAt === null
            || $sourceUpdatedAt === null
        ) {
            return ValidationResult::invalid(
                ImportReason::BAD_DATE,
                'One or more timestamps are invalid or ambiguous.'
            );
        }

        if ($endsAt < $startsAt) {
            return ValidationResult::invalid(
                ImportReason::ENDS_BEFORE_START,
                'The enrolment end date is before its start date.'
            );
        }

        return ValidationResult::valid([
            'email' => $email,
            'first_name' => $this->nameNormalizer->normalize(
                $record->get('first_name')
            ),
            'last_name' => $this->nameNormalizer->normalize(
                $record->get('last_name')
            ),
            'course_code' => trim($record->get('course_code') ?? ''),
            'role' => $role,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'status' => $status,
            'source_updated_at' => $sourceUpdatedAt,
        ]);
    }
}
