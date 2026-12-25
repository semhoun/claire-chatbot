<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;

final class Version20261224210000 extends BaseMigration
{
    public function getDescription(): string
    {
        return 'Create versioned shared themes outside the addon family constraint';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE theme (
                id VARCHAR(32) NOT NULL PRIMARY KEY,
                slug VARCHAR(64) NOT NULL,
                active BOOLEAN NOT NULL,
                definition JSON NOT NULL,
                version INTEGER NOT NULL,
                CONSTRAINT uniq_theme_slug UNIQUE (slug)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Keep the theme table and export edits before rollback.');
    }
}
