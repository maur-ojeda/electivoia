<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/** The screen each role starts on. */
final class HomeRoute
{
    /** Ordered by priority: a user with several roles lands on the first match. */
    private const ROUTES = [
        'ROLE_SUPER_ADMIN' => 'super_admin_dashboard',
        'ROLE_ADMIN' => 'admin',
        'ROLE_TEACHER' => 'teacher_courses',
        'ROLE_STUDENT' => 'student_courses',
        'ROLE_GUARDIAN' => 'guardian_dashboard',
    ];

    /** Null when the account has no role, as a deactivated one. */
    public static function for(UserInterface $user): ?string
    {
        foreach (self::ROUTES as $role => $route) {
            if (\in_array($role, $user->getRoles(), true)) {
                return $route;
            }
        }

        return null;
    }
}
