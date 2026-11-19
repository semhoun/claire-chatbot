<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Services\Settings;
use DI\ContainerBuilder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Semhoun\SlimSession\Http\HttpConfig;
use Semhoun\SlimSession\SessionConfig;

final class CompiledContainerTest extends TestCase
{
    public function testProductionFactoriesKeepTheirImportedClasses(): void
    {
        $className = 'ClaireTestContainer' . bin2hex(random_bytes(8));
        $directory = sys_get_temp_dir() . '/' . $className;
        mkdir($directory);

        try {
            $builder = new ContainerBuilder();
            $builder->addDefinitions(Settings::getAppRoot() . '/config/dependencies.php');
            $builder->enableCompilation($directory, $className);
            $container = $builder->build();
            $container->set(Settings::class, new Settings([
                'debug' => false,
                'cache_dir' => $directory,
                'session' => [
                    'namespace' => 'compiled-test',
                    'idle_lifetime' => 86400,
                    'absolute_lifetime' => 604800,
                    'canonical_origin' => 'https://example.com',
                ],
                'database' => [
                    'driver' => 'sqlite',
                    'path' => ':memory:',
                    'doctrine' => ['entity_path' => [Settings::getAppRoot() . '/src/Entity']],
                ],
            ]));

            self::assertSame('compiled-test', $container->get(SessionConfig::class)->namespace);
            self::assertInstanceOf(HttpConfig::class, $container->get(HttpConfig::class));
            $entityManager = $container->get(EntityManager::class);
            self::assertSame($container->get(Configuration::class), $entityManager->getConfiguration());
            self::assertSame($container->get(Connection::class), $entityManager->getConnection());
            self::assertSame($entityManager, $container->get(EntityManagerInterface::class));
        } finally {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($directory);
        }
    }
}
