<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20251101143218 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'No-op: duplicaba Version20251101141941';
    }

    // Kept so databases that already recorded this version stay consistent.
    public function up(Schema $schema): void
    {
    }

    public function down(Schema $schema): void
    {
    }
}
