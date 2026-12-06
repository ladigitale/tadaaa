<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Artefacts : statistiques d’usage anonymes (comptages par jour) et messages des visiteurs';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE artifact_stat_days (
                id UUID NOT NULL,
                artifact_id UUID NOT NULL,
                day DATE NOT NULL,
                metric VARCHAR(40) NOT NULL,
                value VARCHAR(64) NOT NULL,
                count INT NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_artifact_stat_day ON artifact_stat_days (artifact_id, day, metric, value)');
        $this->addSql('ALTER TABLE artifact_stat_days ADD CONSTRAINT FK_ARTIFACT_STAT_DAY_ARTIFACT FOREIGN KEY (artifact_id) REFERENCES artifacts (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');

        $this->addSql(<<<'SQL'
            CREATE TABLE artifact_messages (
                id UUID NOT NULL,
                artifact_id UUID NOT NULL,
                text TEXT NOT NULL,
                contact VARCHAR(120) DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                read_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX idx_artifact_message_created ON artifact_messages (artifact_id, created_at)');
        $this->addSql('ALTER TABLE artifact_messages ADD CONSTRAINT FK_ARTIFACT_MESSAGE_ARTIFACT FOREIGN KEY (artifact_id) REFERENCES artifacts (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE artifact_messages');
        $this->addSql('DROP TABLE artifact_stat_days');
    }
}
