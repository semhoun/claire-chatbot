<?php

declare(strict_types=1);

namespace App\Test\Support;

use Doctrine\DBAL\Schema\Schema;
use Migrations\Version20261225120000;
use Migrations\Version20261225120001;

// Small test databases only contain the tables of the domain under test.
final class BackfillMessages extends Version20261225120000
{
    public function up(Schema $schema): void
    {
        $this->upMessages();
    }

    public function down(Schema $schema): void
    {
        $this->downMessages();
    }
}

final class BackfillPreferences extends Version20261225120000
{
    public function up(Schema $schema): void
    {
        $this->upPreferences();
    }

    public function down(Schema $schema): void
    {
        $this->downPreferences();
    }
}

final class BackfillAddons extends Version20261225120000
{
    public function up(Schema $schema): void
    {
        $this->upAddons();
    }

    public function down(Schema $schema): void
    {
        $this->downAddons();
    }
}

final class BackfillDeliveries extends Version20261225120000
{
    public function up(Schema $schema): void
    {
        $this->upDeliveries();
    }

    public function down(Schema $schema): void
    {
        $this->downDeliveries();
    }
}

final class BackfillSources extends Version20261225120000
{
    public function up(Schema $schema): void
    {
        $this->upSources();
    }

    public function down(Schema $schema): void
    {
        $this->downSources();
    }
}

final class BackfillNotifications extends Version20261225120000
{
    public function up(Schema $schema): void
    {
        $this->upNotifications();
    }

    public function down(Schema $schema): void
    {
        $this->downNotifications();
    }
}

final class VerifyMessages extends Version20261225120001
{
    public function up(Schema $schema): void
    {
        $this->upMessages();
    }

    public function down(Schema $schema): void
    {
        $this->downMessages();
    }
}

final class VerifyPreferences extends Version20261225120001
{
    public function up(Schema $schema): void
    {
        $this->upPreferences();
    }

    public function down(Schema $schema): void
    {
        $this->downPreferences();
    }
}

final class VerifyAddons extends Version20261225120001
{
    public function up(Schema $schema): void
    {
        $this->upAddons();
    }

    public function down(Schema $schema): void
    {
        $this->downAddons();
    }
}

final class VerifyDeliveries extends Version20261225120001
{
    public function up(Schema $schema): void
    {
        $this->upDeliveries();
    }

    public function down(Schema $schema): void
    {
        $this->downDeliveries();
    }
}

final class VerifySources extends Version20261225120001
{
    public function up(Schema $schema): void
    {
        $this->upSources();
    }

    public function down(Schema $schema): void
    {
        $this->downSources();
    }
}

final class VerifyNotifications extends Version20261225120001
{
    public function up(Schema $schema): void
    {
        $this->upNotifications();
    }

    public function down(Schema $schema): void
    {
        $this->downNotifications();
    }
}
