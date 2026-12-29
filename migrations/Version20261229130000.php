<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Período de registro libre de alumnos por colegio';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE school ADD registration_start TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE school ADD registration_end TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('COMMENT ON COLUMN school.registration_start IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN school.registration_end IS \'(DC2Type:datetime_immutable)\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE school DROP registration_start');
        $this->addSql('ALTER TABLE school DROP registration_end');
    }
}
