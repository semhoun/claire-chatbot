<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

require_once __DIR__ . '/../../Support/StorageMigrationFixtures.php';

use App\Brain\BrainRegistry;
use App\Entity\Addon;
use App\Entity\Theme;
use App\Services\ComfyUIWorkflowRegistry;
use App\Services\Session\SessionInterface;
use App\Services\Settings;
use App\Services\ThemeRegistry;
use App\Services\ThemeValidator;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use InvalidArgumentException;
use Migrations\Version20261223220000;
use Migrations\Version20261223220100;
use Migrations\Version20261224173000;
use Migrations\Version20261224210000;
use Migrations\Version20261224210100;
use App\Test\Support\BackfillAddons;
use App\Test\Support\VerifyAddons;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

final class AddonRegistryTest extends TestCase
{
    public function testLiveDefinitionsAndInstanceGuards(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $config = ORMSetup::createAttributeMetadataConfiguration([Settings::getAppRoot() . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($db, $config);
        $versions = [Version20261223220000::class, Version20261223220100::class, Version20261224173000::class,
            Version20261224210000::class, Version20261224210100::class,
            BackfillAddons::class, VerifyAddons::class, \Migrations\Version20261225213000::class];
        foreach ($versions as $version) {
            $migration = new $version($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $query) {
                $db->executeStatement($query->getStatement(), $query->getParameters());
            }
        }

        $addons = $em->getRepository(Addon::class);
        $settings = new Settings([
            'tools' => ['comfyui' => ['enabled' => true, 'default_workflow' => 'zit']],
        ]);
        $themes = new ThemeRegistry($em->getRepository(Theme::class), new ThemeValidator(), new NullLogger());
        $brains = new BrainRegistry($settings, $this->createStub(ContainerInterface::class), $themes, $addons);
        $workflows = new ComfyUIWorkflowRegistry($settings, $addons);
        self::assertSame(['calliope', 'claire', 'coach', 'einstein', 'thanos', 'waifu'],
            array_column($brains->list(), 'slug'));
        self::assertSame(['flux', 'zit'], array_column($workflows->list(), 'slug'));
        $validator = new \App\Services\AddonValidator($themes, new \App\Services\AvatarLibrary($db));
        self::assertSame('', $brains->getMeta('claire')['avatar']);
        foreach (['claire' => 'cyberpunk', 'einstein' => 'neon'] as $slug => $preset) {
            $row = $addons->active('brain')[$slug];
            self::assertSame([], $validator->errors('brain', $row['definition']), $slug);
            self::assertSame($preset, $brains->getMeta($slug)['theme']['preset']);
            self::assertSame('agent', $brains->getMeta($slug)['type']);
            $definition = ['type' => 'rag'] + $row['definition'];
            $addons->revise($row['id'], 1, true, $definition);
            self::assertSame('rag', $brains->getMeta($slug)['type']);
            $addons->revise($row['id'], 2, false, $definition);
            self::assertFalse($brains->has($slug));
        }
        self::assertSame('light', $brains->getMeta('calliope')['theme']['preset']);
        self::assertSame('zit', $workflows->getDefaultSlug());
        foreach (['flux', 'zit'] as $slug) {
            self::assertStringContainsString('{{PROMPT}}', $workflows->getWorkflow($slug));
            self::assertStringContainsString('{{SEED}}', $workflows->getWorkflow($slug));
        }

        $brainId = $brains->instanceId('coach');
        $workflowId = $workflows->instanceId('zit');
        foreach ([$brainId, $workflowId] as $id) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $id);
            $db->update('addon', ['active' => 0], ['id' => $id]);
        }
        self::assertNull($brains->instanceId('coach'));
        self::assertNull($workflows->instanceId('zit'));
        self::assertSame('flux', $workflows->getDefaultSlug());
        $addons->revise($brainId, 1, true, ['name' => 'Edited', 'instruction' => 'Test']);
        $addons->revise($workflowId, 1, true, ['label' => 'Edited', 'workflow' => 'Updated graph']);
        self::assertSame('Edited', $brains->getMeta('coach', $brainId)['name']);
        self::assertSame('Updated graph', $workflows->getWorkflow('zit', $workflowId));

        foreach ([$brainId, $workflowId] as $id) {
            $db->update('addon', ['id' => bin2hex(random_bytes(16))], ['id' => $id]);
        }
        $session = $this->createStub(SessionInterface::class);
        foreach ([
            fn () => $brains->getMeta('claire', $brainId),
            fn () => $brains->getMeta('coach', $brainId),
            fn () => $brains->get('coach', $session, instanceId: $brainId),
            fn () => $workflows->getWorkflow('zit', $workflowId),
            fn () => $brains->getMeta('absent'),
            fn () => $workflows->getMeta('absent'),
        ] as $lookup) {
            try {
                $lookup();
                self::fail('Unavailable instance accepted');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('inconnu', $exception->getMessage());
            }
        }
        $disabled = new ComfyUIWorkflowRegistry(new Settings(['tools' => ['comfyui' => ['enabled' => false]]]), $addons);
        self::assertSame([], $disabled->list());
        self::assertNull($disabled->instanceId('flux'));
        self::assertNull($disabled->getDefaultSlug());
    }
}
