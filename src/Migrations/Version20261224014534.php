<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261224014534 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE hatfield_chat ADD COLUMN favourite BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__hatfield_chat AS SELECT session_id, id, title, user_id FROM hatfield_chat');
        $this->addSql('DROP TABLE hatfield_chat');
        $this->addSql('CREATE TABLE hatfield_chat (session_id VARCHAR(255) DEFAULT NULL, id VARCHAR(36) NOT NULL, title VARCHAR(255) NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_3353BDC1A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO hatfield_chat (session_id, id, title, user_id) SELECT session_id, id, title, user_id FROM __temp__hatfield_chat');
        $this->addSql('DROP TABLE __temp__hatfield_chat');
        $this->addSql('CREATE INDEX IDX_3353BDC1A76ED395 ON hatfield_chat (user_id)');
    }
}
