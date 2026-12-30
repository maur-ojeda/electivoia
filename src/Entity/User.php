<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert; // Importar la validación

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[UniqueEntity(fields: ['rut'], message: 'Ya existe un usuario con este RUT.')]
#[UniqueEntity(fields: ['email'], message: 'Ya existe un usuario con este correo.')]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_RUT', fields: ['rut'])] // Cambiar la restricción de unicidad al campo rut
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180, nullable: true, unique: true)]
    private ?string $email = null;

    /**
     * @var list<string> The user roles
     */
    #[ORM\Column]
    private array $roles = [];

    /**
     * @var string The hashed password
     */
    #[ORM\Column]
    private ?string $password = null;

    /**
     * @var Collection<int, Course>
     *                              Relación: Un profesor tiene muchos cursos
     */
    #[ORM\OneToMany(targetEntity: Course::class, mappedBy: 'teacher')]
    private Collection $coursesAsTeacher;

    /**
     * @var Collection<int, Enrollment>
     *                                  Relación: Un estudiante tiene muchas inscripciones
     *                                  NOTA: Esta propiedad fue la elegida para mantener la relación con Enrollment,
     *                                  eliminando la duplicada '$enrollments'
     */
    #[ORM\OneToMany(targetEntity: Enrollment::class, mappedBy: 'student')]
    private Collection $enrollmentsAsStudent;

    /**
     * @var ?InterestProfile
     *                       Relación: Un estudiante tiene un perfil de intereses (uno a uno)
     */
    #[ORM\OneToOne(mappedBy: 'student', targetEntity: InterestProfile::class, cascade: ['persist', 'remove'])]
    private ?InterestProfile $interestProfile = null;

    #[ORM\Column(nullable: true)]
    private ?float $averageGrade = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $grade = null;

    /**
     * @var Collection<int, self>
     */
    #[ORM\ManyToMany(targetEntity: self::class, inversedBy: 'guardians')]
    private Collection $guardianStudents;

    /**
     * @var Collection<int, self>
     */
    #[ORM\ManyToMany(targetEntity: self::class, mappedBy: 'guardianStudents')]
    private Collection $guardians;

    /**
     * @var Collection<int, Attendance>
     */
    #[ORM\OneToMany(targetEntity: Attendance::class, mappedBy: 'student')]
    private Collection $attendances;

    /**
     * @var Collection<int, AiSignal>
     */
    #[ORM\OneToMany(targetEntity: AiSignal::class, mappedBy: 'student')]
    private Collection $aiSignals;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column(options: ['default' => false])]
    private bool $mustChangePassword = false;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $fullName = null;

    #[Assert\Regex(
        pattern: '/^\d{7,8}-[\dKk]$/',
        message: 'El RUT debe tener el formato 12345678-9 o 12345678-K.'
    )]
    #[ORM\Column(length: 12, unique: true)] // Asegurar unicidad del RUT
    private ?string $rut = null;

    #[Assert\Choice(choices: ['M', 'F', 'Otro', 'Prefiero no decirlo'], message: 'El género debe ser M, F, Otro o Prefiero no decirlo.')]
    #[ORM\Column(length: 20, nullable: true)] // Puedes ajustar la longitud si es necesario
    private ?string $gender = null;

    #[ORM\ManyToOne(targetEntity: School::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?School $school = null;

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function isMustChangePassword(): bool
    {
        return $this->mustChangePassword;
    }

    public function setMustChangePassword(bool $mustChangePassword): static
    {
        $this->mustChangePassword = $mustChangePassword;

        return $this;
    }

    public function __construct()
    {
        $this->coursesAsTeacher = new ArrayCollection();
        $this->enrollmentsAsStudent = new ArrayCollection();

        $this->guardianStudents = new ArrayCollection();
        $this->guardians = new ArrayCollection();
        $this->attendances = new ArrayCollection();
        $this->aiSignals = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        return $this->rut; // Devolver el RUT como identificador
    }

    /**
     * @see UserInterface
     */
    public function getRoles(): array
    {
        if (!$this->active) {
            return []; // Usuario desactivado no tiene roles
        }
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles ?: ['ROLE_USER'];

        return $this;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    /**
     * Ensure the session doesn't contain actual password hashes by CRC32C-hashing them, as supported since Symfony 7.3.
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0".self::class."\0password"] = hash('crc32c', $this->password);

        return $data;
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
        // @deprecated, to be removed when upgrading to Symfony 8
    }

    // --- Relación con Course (profesor) ---

    /**
     * @return Collection<int, Course>
     */
    public function getCoursesAsTeacher(): Collection
    {
        return $this->coursesAsTeacher;
    }

    public function addCourseAsTeacher(Course $course): static
    {
        if (!$this->coursesAsTeacher->contains($course)) {
            $this->coursesAsTeacher->add($course);
            $course->setTeacher($this); // Establece el profesor en el curso
        }

        return $this;
    }

    public function removeCourseAsTeacher(Course $course): static
    {
        if ($this->coursesAsTeacher->removeElement($course)) {
            // Si el curso aún apunta a este usuario como profesor, lo reseteamos
            if ($course->getTeacher() === $this) {
                $course->setTeacher(null);
            }
        }

        return $this;
    }

    // --- Relación con Enrollment (estudiante) ---

    /**
     * @return Collection<int, Enrollment>
     */
    public function getEnrollmentsAsStudent(): Collection
    {
        return $this->enrollmentsAsStudent;
    }

    public function addEnrollmentAsStudent(Enrollment $enrollment): static
    {
        if (!$this->enrollmentsAsStudent->contains($enrollment)) {
            $this->enrollmentsAsStudent->add($enrollment);
            $enrollment->setStudent($this);
        }

        return $this;
    }

    public function removeEnrollmentAsStudent(Enrollment $enrollment): static
    {
        if ($this->enrollmentsAsStudent->removeElement($enrollment)) {
            // Si la inscripción aún apunta a este usuario como estudiante, lo reseteamos
            if ($enrollment->getStudent() === $this) {
                $enrollment->setStudent(null);
            }
        }

        return $this;
    }

    // --- Relación con InterestProfile ---

    public function getInterestProfile(): ?InterestProfile
    {
        return $this->interestProfile;
    }

    public function setInterestProfile(?InterestProfile $interestProfile): static
    {
        // Rompe relación inversa si ya existía
        if ($this->interestProfile) {
            $this->interestProfile->setStudent(null);
        }

        $this->interestProfile = $interestProfile;

        // Establece relación inversa
        if ($interestProfile) {
            $interestProfile->setStudent($this);
        }

        return $this;
    }

    // Se eliminaron los métodos getEnrollments(), addEnrollment() y removeEnrollment() duplicados.

    public function getAverageGrade(): ?float
    {
        return $this->averageGrade;
    }

    public function setAverageGrade(?float $averageGrade): static
    {
        $this->averageGrade = $averageGrade;

        return $this;
    }

    public function __toString(): string
    {
        return $this->fullName ?? $this->rut ?? 'Sin nombre';
    }

    public function getGrade(): ?string
    {
        return $this->grade;
    }

    public function setGrade(?string $grade): static
    {
        $this->grade = $grade;

        return $this;
    }

    /**
     * @return Collection<int, self>
     */
    public function getGuardianStudents(): Collection
    {
        return $this->guardianStudents;
    }

    public function addGuardianStudent(self $guardianStudent): static
    {
        if (!$this->guardianStudents->contains($guardianStudent)) {
            $this->guardianStudents->add($guardianStudent);
        }

        return $this;
    }

    public function removeGuardianStudent(self $guardianStudent): static
    {
        $this->guardianStudents->removeElement($guardianStudent);

        return $this;
    }

    /**
     * @return Collection<int, self>
     */
    public function getGuardians(): Collection
    {
        return $this->guardians;
    }

    public function addGuardian(self $guardian): static
    {
        if (!$this->guardians->contains($guardian)) {
            $this->guardians->add($guardian);
            $guardian->addGuardianStudent($this);
        }

        return $this;
    }

    public function removeGuardian(self $guardian): static
    {
        if ($this->guardians->removeElement($guardian)) {
            $guardian->removeGuardianStudent($this);
        }

        return $this;
    }

    /**
     * @return Collection<int, Attendance>
     */
    public function getAttendances(): Collection
    {
        return $this->attendances;
    }

    public function addAttendance(Attendance $attendance): static
    {
        if (!$this->attendances->contains($attendance)) {
            $this->attendances->add($attendance);
            $attendance->setStudent($this);
        }

        return $this;
    }

    public function removeAttendance(Attendance $attendance): static
    {
        if ($this->attendances->removeElement($attendance)) {
            // set the owning side to null (unless already changed)
            if ($attendance->getStudent() === $this) {
                $attendance->setStudent(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, AiSignal>
     */
    public function getAiSignals(): Collection
    {
        return $this->aiSignals;
    }

    public function getFullName(): ?string
    {
        return $this->fullName;
    }

    public function setFullName(string $fullName): static
    {
        $this->fullName = $fullName;

        return $this;
    }

    public function getRut(): ?string
    {
        return $this->rut;
    }

    public function setRut(string $rut): static
    {
        $this->rut = \App\Security\AppUserProvider::normalizeRut($rut);

        return $this;
    }

    // --- Métodos para el nuevo campo `gender` ---
    public function getGender(): ?string
    {
        return $this->gender;
    }

    public function setGender(?string $gender): static
    {
        $this->gender = $gender;

        return $this;
    }

    public function getSchool(): ?School
    {
        return $this->school;
    }

    public function setSchool(?School $school): static
    {
        $this->school = $school;

        return $this;
    }

    /**
     * Avatars are generated locally, on purpose (HU-S03).
     *
     * The previous version pointed every <img> to
     * https://avatar.iran.liara.run/public/{boy|girl}/?username=<RUT>, which sent
     * a minor's national ID to a third-party service on every render and broke
     * the image (502) whenever that service was down. This returns an inline SVG
     * data URI built from the initials, so nothing leaves the server.
     *
     * The colour is derived from the name, not from the RUT or the id, so it is
     * stable before the entity is persisted and never carries an identifier.
     */
    public function getAvatarUrl(?int $size = 200): string
    {
        $size = $size ?? 200;
        $initials = htmlspecialchars($this->avatarInitials(), \ENT_XML1 | \ENT_QUOTES, 'UTF-8');
        $colour = $this->avatarColour();
        $fontSize = (int) round($size * 0.4);

        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%1$d" height="%1$d" viewBox="0 0 %1$d %1$d">'
            .'<rect width="%1$d" height="%1$d" fill="%2$s"/>'
            .'<text x="50%%" y="50%%" dy=".35em" text-anchor="middle" '
            .'font-family="system-ui, -apple-system, Segoe UI, sans-serif" '
            .'font-size="%3$d" fill="#ffffff">%4$s</text></svg>',
            $size,
            $colour,
            $fontSize,
            $initials,
        );

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /**
     * First letter of up to two name parts, reduced to letters so a hostile or
     * malformed name cannot inject anything into the SVG.
     */
    private function avatarInitials(): string
    {
        $name = trim((string) $this->getFullName());
        if ('' === $name) {
            return '?';
        }

        $letters = [];
        foreach (preg_split('/\s+/u', $name) ?: [] as $part) {
            $first = mb_substr($part, 0, 1, 'UTF-8');
            if ('' !== $first && 1 === preg_match('/\p{L}/u', $first)) {
                $letters[] = mb_strtoupper($first, 'UTF-8');
            }
            if (2 === count($letters)) {
                break;
            }
        }

        return [] === $letters ? '?' : implode('', $letters);
    }

    /** Deterministic, accessible-on-white-text colours. */
    private function avatarColour(): string
    {
        $palette = ['#4f46e5', '#0e7490', '#047857', '#b45309', '#b91c1c', '#6d28d9', '#0f766e', '#4d7c0f'];

        $index = abs(crc32((string) $this->getFullName())) % count($palette);

        return $palette[$index];
    }
    // --- Fin del método de avatar ---
}
