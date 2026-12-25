<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use App\Brain\BrainRegistry;
use App\Entity\Addon;
use App\Entity\AddonWelcome;
use App\Entity\Theme;
use App\Repository\ThemeRepository;
use App\Services\Audio\AudioServiceInterface;
use App\Services\ComfyUIWorkflowRegistry;
use App\Services\FrontendConfigFactory;
use App\Services\Session\InMemorySession;
use App\Services\Settings;
use App\Services\ThemeRegistry;
use App\Services\ThemeValidator;

final class ThemeRegistryTest extends TestCase
{
    private static function definition(string $accent): array
    {
        return ['tokens' => ['--claire-accent' => $accent], 'variants' => []];
    }

    public function testOneSnapshotFiltersCorruptionAndNeverMergesObjects(): void
    {
        $themes = $this->createMock(ThemeRepository::class);
        $themes->expects(self::exactly(2))->method('active')->willReturn(
            ['cyberpunk' => self::definition('red'), 'bad' => self::definition('URL(x)'), 'broken' => null],
            [],
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('warning');
        $registry = new ThemeRegistry($themes, new ThemeValidator(), $logger);
        $fallback = ['preset' => 'cyberpunk'] + self::definition('red');
        self::assertSame(array_fill(0, 4, $fallback), $registry->resolveMany([
            null, 'bad', 'missing', ['preset' => 'cyberpunk'] + self::definition('blue'),
        ]));
        self::assertSame(['preset' => 'cyberpunk', 'tokens' => [], 'variants' => []], $registry->resolve('missing'));
    }

    public function testCssContract(): void
    {
        $validator = new ThemeValidator();
        foreach (['', 123, 'red;', '.app', 'a:hover', 'body{}', 'u/**/rl(x)', 'u\\72l(x)', 'URL(x)',
            'image-set("x")', 'var(--private)', 'var(--claire-accent, image("x"))', 'expression(x)',
            'rgb(1 2 3', 'red !important', str_repeat('a', 1025)] as $bad) {
            $errors = $validator->errors(['tokens' => ['--claire-accent' => $bad], 'variants' => []]);
            self::assertArrayHasKey('tokens.--claire-accent', $errors, (string) $bad);
        }
        self::assertSame([], $validator->errors(self::definition('color-mix(in srgb, var(--claire-text-secondary), red)')));
    }

    #[TestWith(['normal'])]
    #[TestWith(['embed'])]
    public function testSharedChangesAndIndependentCloneAtNextBootstrap(string $mode): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $config = ORMSetup::createAttributeMetadataConfiguration([Settings::getAppRoot() . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($db, $config);
        (new SchemaTool($em))->createSchema(array_map(
            $em->getClassMetadata(...), [Addon::class, AddonWelcome::class, Theme::class],
        ));
        $themes = $em->getRepository(Theme::class);
        $addons = $em->getRepository(Addon::class);
        $neon = $themes->create('neon', true, self::definition('red'));
        $agent = ['name' => 'Test', 'theme' => 'neon', 'type' => 'agent', 'instruction' => 'Test'];
        $addons->create('brain', 'first', true, $agent);
        $second = $addons->create('brain', 'second', true, $agent);
        $settings = new Settings([
            'tools' => ['comfyui' => ['enabled' => false]],
            'files' => ['upload' => ['acceptedExt' => '.txt']],
            'session' => ['refresh_before_expire' => 120, 'refresh_min_interval' => 30],
        ]);
        $registry = new ThemeRegistry($themes, new ThemeValidator(), new NullLogger());
        $factory = new FrontendConfigFactory(
            new BrainRegistry($settings, $this->createStub(ContainerInterface::class), $registry, $addons),
            new ComfyUIWorkflowRegistry($settings, $addons), $settings, $this->createStub(AudioServiceInterface::class),
        );
        $session = new InMemorySession(['brain_avatar' => 'second']);
        $check = static function (string $first, string $second) use ($factory, $session, $mode): void {
            $payload = $factory->create($session, $mode, 'thread', 'tab');
            $agents = array_column($payload['brains'], 'theme', 'slug');
            self::assertSame($first, $agents['first']['tokens']->{'--claire-accent'});
            self::assertSame($second, $agents['second']['tokens']->{'--claire-accent'});
            self::assertEquals($agents['second'], $payload['brainInfo']['theme']);
        };
        $check('red', 'red');
        self::assertNull($themes->change($neon['id'], 1, true, self::definition('blue')));
        $check('blue', 'blue');
        $themes->create('neon-copie', true, $themes->active()['neon']);
        $agent['theme'] = 'neon-copie';
        self::assertTrue($addons->revise($second['id'], 1, true, $agent));
        self::assertNull($themes->change($neon['id'], 2, true, self::definition('green')));
        $check('green', 'blue');
    }
}
