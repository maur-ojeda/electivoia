<?php

namespace App\Service;

use App\Enum\EnrollmentReason;

final class EnrollmentResult
{
    public function __construct(
        public readonly bool $success,
        public readonly EnrollmentReason $reason,
        public readonly string $message,
        public readonly string $courseName = '',
    ) {
    }
}
