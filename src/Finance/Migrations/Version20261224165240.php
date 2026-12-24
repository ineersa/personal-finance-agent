<?php

declare(strict_types=1);

namespace App\Finance\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261224165240 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            CREATE TABLE rule (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL --Primary key within this tenant database.
                ,
                text VARCHAR(300) NOT NULL --What the owner says is true about their money.
                ,
                source_id INTEGER DEFAULT NULL --The account or card it is about; empty for all.
                ,
                CONSTRAINT FK_46D8ACCC953C1C61 FOREIGN KEY (source_id) REFERENCES source (id) NOT DEFERRABLE INITIALLY IMMEDIATE
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_46D8ACCC953C1C61 ON rule (source_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE rule');
    }
}
