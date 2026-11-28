<?php

namespace App\Command;

use App\Entity\Course;
use App\Entity\Enrollment;
use App\Service\LowEnrollmentAlertService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:alert-low-enrollment',
    description: 'Lista cursos con baja inscripción y marca los que cierran inscripción en la próxima semana.',
)]
class AlertLowEnrollmentCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $em,
        private LowEnrollmentAlertService $alertService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'threshold',
                't',
                InputOption::VALUE_OPTIONAL,
                'Porcentaje mínimo de ocupación (0-100). Cursos por debajo de este valor se reportan.',
                30
            )
            ->addOption(
                'urgent-only',
                'u',
                InputOption::VALUE_NONE,
                'Muestra solo los cursos que además cierran inscripción dentro de la ventana de alerta.'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $threshold = ((int) $input->getOption('threshold')) / 100;
        $urgentOnly = (bool) $input->getOption('urgent-only');
        $now = new \DateTimeImmutable();

        $courses = $this->em->getRepository(Course::class)->findBy(['isActive' => true]);

        $rows = [];
        $urgent = 0;
        foreach ($courses as $course) {
            $enrolled = $this->em->getRepository(Enrollment::class)->count(['course' => $course]);
            $evaluation = $this->alertService->evaluate(
                $enrolled,
                $course->getMaxCapacity(),
                $course->getEnrollmentDeadline(),
                $now,
                $threshold,
            );

            if (!$evaluation['below_threshold']) {
                continue;
            }

            if ($evaluation['alerting']) {
                ++$urgent;
            } elseif ($urgentOnly) {
                continue;
            }

            $days = $evaluation['days_to_deadline'];

            $rows[] = [
                $course->getId(),
                $course->getName(),
                $course->getTeacher()?->getFullName() ?? 'N/A',
                $course->getSchedule() ?? '—',
                $enrolled.'/'.$course->getMaxCapacity(),
                $evaluation['pct'].'%',
                null === $days
                    ? 'Sin límite'
                    : ($days < 0 ? 'Vencida' : $days.' día(s)'),
                $evaluation['alerting'] ? 'SÍ' : '—',
            ];
        }

        if (empty($rows)) {
            $io->success(sprintf(
                $urgentOnly
                    ? 'Ningún curso bajo el %d%% cierra inscripción en la próxima semana.'
                    : 'Ningún curso por debajo del %d%% de ocupación.',
                (int) ($threshold * 100)
            ));

            return Command::SUCCESS;
        }

        $io->warning(sprintf(
            '%d curso(s) con baja inscripción (< %d%%); %d cierran inscripción en %d días o menos:',
            count($rows),
            (int) ($threshold * 100),
            $urgent,
            LowEnrollmentAlertService::WINDOW_DAYS
        ));
        $io->table(
            ['ID', 'Curso', 'Profesor', 'Horario', 'Inscritos', '% Ocupación', 'Fecha límite', 'Urgente'],
            $rows
        );

        return Command::SUCCESS;
    }
}
