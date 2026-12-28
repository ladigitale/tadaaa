<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Collectes validées : envoi en attente (artifact_records.pending)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE artifact_records ADD pending BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE artifact_records DROP pending');
    }
}
