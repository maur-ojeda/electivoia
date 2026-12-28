<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20251022195758 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'No-op: duplicaba Version20251019104712 y Version20251022195445';
    }

    // Kept so databases that already recorded this version stay consistent.
    // Its statements recreated existing tables and broke any install from an empty database.
    public function up(Schema $schema): void
    {
    }

    public function down(Schema $schema): void
    {
    }
}
