<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224034241 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the old chat, its search index and the ChatGPT connection.';
    }

    public function up(Schema $schema): void
    {
        // The one line not generated: Doctrine cannot read FTS5 tables (owner-approved, ADR 0041). Its triggers go with their tables.
        $this->addSql('DROP TABLE chat_search');
        $this->addSql('DROP TABLE cache_items');
        $this->addSql('DROP TABLE chat_messages');
        $this->addSql('DROP TABLE chat_metadata');
        $this->addSql('DROP TABLE chat_search_document');
        $this->addSql('CREATE TEMPORARY TABLE __temp__user AS SELECT id, email, roles, password, reporting_currency, money_locale FROM user');
        $this->addSql('DROP TABLE user');
        $this->addSql('CREATE TABLE user (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, email VARCHAR(180) NOT NULL, roles CLOB NOT NULL, password VARCHAR(255) NOT NULL, reporting_currency VARCHAR(3) DEFAULT \'USD\' NOT NULL, money_locale VARCHAR(255) DEFAULT \'en_US\' NOT NULL)');
        $this->addSql('INSERT INTO user (id, email, roles, password, reporting_currency, money_locale) SELECT id, email, roles, password, reporting_currency, money_locale FROM __temp__user');
        $this->addSql('DROP TABLE __temp__user');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_IDENTIFIER_EMAIL ON user (email)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The old chats and their search index cannot be restored.');
    }
}
