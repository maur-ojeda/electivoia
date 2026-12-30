<?php

namespace App\Security;

use App\Entity\School;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Grants access only when the entity belongs to the same school as the
 * authenticated user.  ROLE_SUPER_ADMIN and school-less users always pass.
 */
class SameSchoolVoter extends Voter
{
    public const ATTRIBUTE = 'SAME_SCHOOL';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::ATTRIBUTE === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        // No record yet: EasyAdmin asks before building a "new" form. Nothing
        // belongs to another school at that point; the CRUD controllers assign
        // the school on save and scope every association field.
        if (null === $subject) {
            return true;
        }

        // Super admins bypass all school checks
        if (in_array('ROLE_SUPER_ADMIN', $token->getRoleNames(), true)) {
            return true;
        }

        $userSchool = $user->getSchool();
        if (null === $userSchool) {
            return true; // no school on user → global actor
        }

        $entitySchool = $this->resolveSchool($subject);
        if (null === $entitySchool) {
            return true; // entity has no school → tenant-agnostic
        }

        return $entitySchool->getId() === $userSchool->getId();
    }

    private function resolveSchool(mixed $entity): ?School
    {
        if (method_exists($entity, 'getSchool')) {
            return $entity->getSchool();
        }
        // Enrollment → Course → School
        if (method_exists($entity, 'getCourse') && null !== $entity->getCourse()) {
            return $entity->getCourse()->getSchool();
        }
        // InterestProfile → Student(User) → School
        if (method_exists($entity, 'getStudent') && null !== $entity->getStudent()) {
            return $entity->getStudent()->getSchool();
        }

        return null;
    }
}
