<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;

final class Version20261223220000 extends BaseMigration
{
    public function getDescription(): string
    {
        return 'Create versioned instance-wide addons';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE addon (
                id VARCHAR(32) NOT NULL PRIMARY KEY,
                family VARCHAR(8) NOT NULL CHECK (family IN ('brain', 'workflow')),
                slug VARCHAR(64) NOT NULL,
                active BOOLEAN NOT NULL,
                definition JSON NOT NULL,
                version INTEGER NOT NULL,
                CONSTRAINT uniq_addon_family_slug UNIQUE (family, slug)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE addon');
    }
}
