<?php

declare(strict_types=1);

namespace App\Test\Unit\Controller;

use DomainException;
use DI\Bridge\Slim\Bridge;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use App\Controller\ThemeController;
use App\Entity\Addon;
use App\Entity\AddonWelcome;
use App\Entity\Theme;
use App\Repository\AddonRepository;
use App\Repository\ThemeRepository;
use App\Services\Settings;
use App\Services\ThemeValidator;

final class ThemeControllerTest extends TestCase
{
    private Connection $db;
    private ThemeRepository $themes;
    private AddonRepository $addons;
    private ThemeController $controller;
    private array $input;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $config = ORMSetup::createAttributeMetadataConfiguration([Settings::getAppRoot() . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($this->db, $config);
        (new SchemaTool($em))->createSchema(array_map(
            $em->getClassMetadata(...), [Theme::class, Addon::class, AddonWelcome::class,
                \App\Entity\Avatar::class, \App\Entity\AvatarImportPending::class],
        ));
        $this->themes = $em->getRepository(Theme::class);
        $this->addons = $em->getRepository(Addon::class);
        $this->controller = new ThemeController($this->themes, new ThemeValidator());
        $this->input = [
            'slug' => 'neon', 'active' => true, 'definition' => ['tokens' => (object) [], 'variants' => (object) []],
        ];
    }

    private function send(int $status, string $method, array $data = [], string $id = ''): ?object
    {
        $app = Bridge::create();
        $app->get('/admin/themes', [$this->controller, 'index']);
        $app->post('/admin/themes', [$this->controller, 'create']);
        $app->map(['PUT', 'DELETE'], '/admin/themes/{id}', [$this->controller, 'change']);
        $path = $id === '' ? '/admin/themes' : '/admin/themes/' . $id;
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        $request->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));
        $response = $app->handle($request);
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));

        return $status === 204 ? null : json_decode((string) $response->getBody(), flags: JSON_THROW_ON_ERROR);
    }

    public function testRoutesRequireAnAdminSession(): void
    {
        $app = AppFactory::create();
        (require Settings::getAppRoot() . '/config/routes/admin.php')($app);
        foreach (['GET' => '', 'POST' => '', 'PUT' => '/abc', 'DELETE' => '/abc'] as $method => $suffix) {
            $request = (new ServerRequestFactory())->createServerRequest($method, '/admin/themes' . $suffix);
            self::assertSame(401, $app->handle($request)->getStatusCode());
        }
    }

    public function testStrictShapeAndFieldErrors(): void
    {
        foreach (['bad_slug', 'A', "abc\n", str_repeat('a', 65)] as $slug) {
            self::assertObjectHasProperty('slug', $this->send(422, 'POST', compact('slug') + $this->input)->errors);
        }
        foreach (['tokens', 'variants'] as $section) {
            $data = $this->input;
            $data['definition'][$section] = [];
            self::assertObjectHasProperty($section, $this->send(422, 'POST', $data)->errors);
        }
        $data = $this->input;
        $data['definition']['tokens'] = ['--claire-accent' => 'url(https://example.org)'];
        self::assertObjectHasProperty('tokens.--claire-accent', $this->send(422, 'POST', $data)->errors);
        self::assertSame([], $this->themes->active());
    }

    public function testOptimisticWritesAndEmptyObjectRoundTrip(): void
    {
        $row = $this->send(201, 'POST', $this->input);
        self::assertSame(1, $row->version);
        self::assertIsObject($row->definition->tokens);
        self::assertIsObject($this->send(200, 'GET')->themes[0]->definition->variants);
        self::assertSame(['tokens' => [], 'variants' => []], $this->themes->active()['neon']);
        $this->send(409, 'POST', $this->input);
        $edit = ['version' => 1, 'active' => false] + $this->input;
        $this->send(422, 'PUT', ['slug' => 'changed'] + $edit, $row->id);
        $this->send(204, 'PUT', $edit, $row->id);
        self::assertSame([], $this->themes->active());
        $this->send(409, 'PUT', $edit, $row->id);
        $this->send(409, 'DELETE', ['version' => 1, 'confirm' => 'neon'], $row->id);
        $this->send(422, 'DELETE', ['version' => 2, 'confirm' => 'Neon'], $row->id);
        $this->send(204, 'DELETE', ['version' => 2, 'confirm' => 'neon'], $row->id);
        self::assertNotSame($row->id, $this->send(201, 'POST', $this->input)->id);
    }

    public function testDefaultAndReferencedThemesStayActiveUntilReassignment(): void
    {
        $default = $this->send(201, 'POST', ['slug' => 'cyberpunk'] + $this->input);
        $this->send(204, 'PUT', ['version' => 1, 'slug' => 'cyberpunk'] + $this->input, $default->id);
        $this->send(409, 'DELETE', ['version' => 2, 'confirm' => 'cyberpunk'], $default->id);
        $edit = ['version' => 2, 'active' => false, 'slug' => 'cyberpunk'] + $this->input;
        $this->send(409, 'PUT', $edit, $default->id);
        $row = $this->send(201, 'POST', $this->input);
        $this->addons->create('brain', 'implicit', true, []);
        $agent = $this->addons->create('brain', 'paused', false, ['theme' => 'neon']);
        $themes = $this->send(200, 'GET')->themes;
        self::assertTrue($themes[0]->usages[0]->default);
        self::assertSame(['slug' => 'paused', 'active' => false, 'default' => false], (array) $themes[1]->usages[0]);
        $delete = ['version' => 1, 'confirm' => 'neon'];
        self::assertEquals($themes[1]->usages, $this->send(409, 'DELETE', $delete, $row->id)->usages);
        $this->send(409, 'PUT', ['version' => 1, 'active' => false] + $this->input, $row->id);
        self::assertTrue($this->addons->revise($agent['id'], 1, false, ['theme' => 'cyberpunk']));
        $this->send(204, 'DELETE', $delete, $row->id);
        self::assertFalse($this->send(200, 'GET')->themes[0]->usages[1]->default);
    }

    public function testActiveReadIsolatesCorruptRows(): void
    {
        $this->send(201, 'POST', $this->input);
        foreach (['broken' => '{', 'list' => '{"tokens":[],"variants":{}}'] as $slug => $definition) {
            $this->db->insert('theme', compact('slug', 'definition') + ['id' => $slug, 'active' => 1, 'version' => 1]);
        }
        self::assertSame([
            'broken' => null, 'list' => null, 'neon' => ['tokens' => [], 'variants' => []],
        ], $this->themes->active());
    }

    public function testDeletionChecksReferencesAfterLock(): void
    {
        $theme = $this->send(201, 'POST', $this->input);
        $this->addons->create('brain', 'late', false, []);
        $this->db->executeStatement(<<<'SQL'
            CREATE TRIGGER assign AFTER UPDATE OF version ON theme
            BEGIN UPDATE addon SET theme_id = NEW.id WHERE slug = 'late'; END
            SQL);

        $conflict = $this->send(409, 'DELETE', ['version' => 1, 'confirm' => 'neon'], $theme->id);
        self::assertSame('late', $conflict->usages[0]->slug);
        self::assertArrayHasKey('neon', $this->themes->active());
    }

    public function testAssignmentChecksStateAfterLockAndRollsBackOnFailure(): void
    {
        $this->send(201, 'POST', $this->input);
        $agent = $this->addons->create('brain', 'existing', true, []);
        $this->db->executeStatement('CREATE TRIGGER retire AFTER UPDATE OF version ON theme
            BEGIN UPDATE theme SET active = 0 WHERE id = NEW.id; END');
        foreach (['create', 'revise'] as $action) {
            try {
                if ($action === 'create') {
                    $this->addons->create('brain', 'other', false, ['theme' => 'neon']);
                } else {
                    $this->addons->revise($agent['id'], 1, true, ['theme' => 'neon']);
                }
                self::fail('Assignment should have failed.');
            } catch (DomainException) {
                self::assertArrayHasKey('neon', $this->themes->active());
                self::assertCount(1, $this->addons->catalog());
                self::assertSame(1, $this->addons->byId($agent['id'])['version']);
            }
        }
    }
}
