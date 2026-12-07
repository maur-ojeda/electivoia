<?php

namespace App\Command;

use App\Entity\Course;
use App\Entity\Enrollment;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:enrollments:recount',
    description: 'Recalcula currentEnrollment en todos los cursos activos a partir de las inscripciones reales.',
)]
class EnrollmentRecountCommand extends Command
{
    public function __construct(private EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $courses = $this->em->getRepository(Course::class)->findBy(['isActive' => true]);
        $fixed = 0;

        foreach ($courses as $course) {
            $real = $this->em->getRepository(Enrollment::class)->count(['course' => $course]);
            if ($course->getCurrentEnrollment() !== $real) {
                $course->setCurrentEnrollment($real);
                ++$fixed;
            }
        }

        $this->em->flush();

        $io->success(sprintf('Recount completo: %d curso(s) corregido(s) de %d total.', $fixed, count($courses)));

        return Command::SUCCESS;
    }
}
