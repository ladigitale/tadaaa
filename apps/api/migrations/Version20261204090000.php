<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Appareils connectés : comptes fournisseurs des utilisateurs (LG ThinQ), jeton chiffré';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE device_accounts (
            id UUID NOT NULL,
            user_id UUID NOT NULL,
            provider VARCHAR(32) NOT NULL,
            token_cipher TEXT NOT NULL,
            token_hint VARCHAR(8) NOT NULL,
            country VARCHAR(2) NOT NULL,
            client_id VARCHAR(64) NOT NULL,
            updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            PRIMARY KEY(id)
        )');
        $this->addSql('CREATE INDEX IDX_DEVICE_ACCOUNTS_USER ON device_accounts (user_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_DEVICE_ACCOUNT_USER_PROVIDER ON device_accounts (user_id, provider)');
        $this->addSql('ALTER TABLE device_accounts ADD CONSTRAINT FK_DEVICE_ACCOUNTS_USER FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql("COMMENT ON COLUMN device_accounts.id IS '(DC2Type:uuid)'");
        $this->addSql("COMMENT ON COLUMN device_accounts.user_id IS '(DC2Type:uuid)'");
        $this->addSql("COMMENT ON COLUMN device_accounts.updated_at IS '(DC2Type:datetime_immutable)'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE device_accounts');
    }
}
