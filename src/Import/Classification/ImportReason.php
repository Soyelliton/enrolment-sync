<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Classification;

enum ImportReason: string
{
    case OK = 'ok';
    case INVALID_EMAIL = 'invalid_email';
    case MISSING_FIELD = 'missing_field';
    case BAD_DATE = 'bad_date';
    case ENDS_BEFORE_START = 'ends_before_start';
    case ROLE_CONFLICT_IN_FILE = 'role_conflict_in_file';
    case STALE_SOURCE = 'stale_source';
    case DUPLICATE_IN_FILE = 'duplicate_in_file';
}