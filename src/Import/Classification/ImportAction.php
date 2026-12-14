<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Classification;

enum ImportAction: string
{
    case CREATE = 'create';
    case UPDATE = 'update';
    case UNCHANGED = 'unchanged';
    case SKIP = 'skip';
    case CONFLICT = 'conflict';
}