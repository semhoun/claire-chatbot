<?php

declare(strict_types=1);

namespace App\Test\Support;

require_once __DIR__ . '/../Support/StorageMigrationFixtures.php';

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Migrations\Version20260912130000;
use App\Test\Support\BackfillDeliveries;
use App\Test\Support\VerifyDeliveries;
use Psr\Log\NullLogger;

/** Uses the actual migration SQL, only on connections explicitly supplied by tests. */
final class TelegramSqlSchema
{
    private const array VERSIONS = [Version20260912130000::class, BackfillDeliveries::class,
        VerifyDeliveries::class];

    public static function create(Connection $connection, bool $temporary = false): void
    {
        foreach (self::VERSIONS as $class) {
            self::migrate($connection, $class, true, $temporary);
        }
    }

    public static function drop(Connection $connection): void
    {
        foreach (array_reverse(self::VERSIONS) as $class) {
            self::migrate($connection, $class, false);
        }
    }

    /** @param class-string<AbstractMigration> $class */
    public static function migrate(
        Connection $connection,
        string $class,
        bool $up = true,
        bool $temporary = false,
    ): void {
        $migration = new $class($connection, new NullLogger());
        if ($up) {
            $migration->up(new Schema());
        } else {
            $migration->down(new Schema());
        }
        foreach ($migration->getSql() as $query) {
            $sql = $query->getStatement();
            if ($temporary) {
                $sql = str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $sql);
                // InnoDB temporary tables cannot carry foreign keys.
                if ($connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
                    $sql = str_replace(', FOREIGN KEY (generation_id) REFERENCES telegram_generation (id)', '', $sql);
                }
            }
            $connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
        }
    }
}
