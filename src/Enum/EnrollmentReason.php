<?php

namespace App\Enum;

enum EnrollmentReason: string
{
    case ENROLLED = 'enrolled';
    case DISPLACED_OTHER = 'displaced_other';
    case ALREADY_ENROLLED = 'already_enrolled';
    case PERIOD_CLOSED = 'period_closed';
    case DEADLINE_PASSED = 'deadline_passed';
    case NO_AVERAGE = 'no_average';
    case NO_CAPACITY = 'no_capacity';
    case NOT_FOUND = 'not_found';
    case WITHDRAWN = 'withdrawn';
    case NOT_ENROLLED = 'not_enrolled';
}
