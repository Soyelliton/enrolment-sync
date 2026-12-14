<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Validation;

use EnrolmentSync\Import\Csv\CsvRecord;

final readonly class RowValidator
{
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
                    'missing_field',
                    "Required field '{$field}' is missing."
                );
            }
        }

        $email = $this->emailNormalizer->normalize(
            $record->get('email')
        );

        if (!$this->emailNormalizer->isValid($email)) {
            return ValidationResult::invalid(
                'invalid_email',
                'The email address is invalid.'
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
                'bad_date',
                'One or more timestamps are invalid or ambiguous.'
            );
        }

        if ($endsAt < $startsAt) {
            return ValidationResult::invalid(
                'ends_before_start',
                'The enrolment end date is before its start date.'
            );
        }

        $role = strtolower(trim($record->get('role') ?? ''));
        $status = strtolower(trim($record->get('status') ?? ''));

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