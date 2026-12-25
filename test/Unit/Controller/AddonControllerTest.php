<?php

declare(strict_types=1);

namespace App\Test\Unit\Controller;

use DI\Bridge\Slim\Bridge;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use App\Controller\AddonController;
use App\Entity\Addon;
use App\Entity\AddonWelcome;
use App\Entity\TelegramSession;
use App\Entity\Theme;
use App\Entity\User;
use App\Repository\AddonRepository;
use App\Services\AddonValidator;
use App\Services\AvatarLibrary;
use App\Services\Settings;
use App\Test\Support\FixtureThemes;

require_once __DIR__ . '/../../Support/FixtureThemes.php';

final class AddonControllerTest extends TestCase
{
    private const array INPUT = [
        'family' => 'brain', 'slug' => 'custom', 'active' => true,
        'definition' => ['name' => 'Test', 'instruction' => 'Test'],
    ];

    private EntityManager $em;
    private AddonController $controller;
    private AddonRepository $addons;
    private AvatarLibrary $avatars;
    private string $dataPath;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $config = ORMSetup::createAttributeMetadataConfiguration([Settings::getAppRoot() . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $this->em = new EntityManager($db, $config);
        (new SchemaTool($this->em))->createSchema(array_map(
            $this->em->getClassMetadata(...),
            [Addon::class, AddonWelcome::class, Theme::class, User::class, TelegramSession::class,
                \App\Entity\Avatar::class, \App\Entity\AvatarImportPending::class,
                \App\Entity\AccountPreference::class],
        ));
        $this->addons = $this->em->getRepository(Addon::class);
        $settings = new Settings([
            'session' => ['defaultParams' => ['brain_avatar' => 'default', 'comfyui_workflow' => null]],
            'tools' => ['comfyui' => ['default_workflow' => 'flux']],
        ]);
        $themes = FixtureThemes::registry(array_fill_keys(['neon', 'cyberpunk'], ['tokens' => [], 'variants' => []]));
        $this->dataPath = sys_get_temp_dir() . '/addon-' . bin2hex(random_bytes(8));
        $this->avatars = new AvatarLibrary($db, $this->dataPath);
        $validator = new AddonValidator($themes, $this->avatars);
        $this->controller = new AddonController($this->addons, $validator, $settings, $themes);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dataPath)) {
            foreach (glob($this->dataPath . '/avatars/*') as $path) {
                unlink($path);
            }
            rmdir($this->dataPath . '/avatars');
            rmdir($this->dataPath);
        }
    }

    public function testPortraitOmissionReplacementAndRemovalAreVersioned(): void
    {
        $db = $this->em->getConnection();
        $bytes = base64_decode(\Migrations\Version20261225213000::THANOS_PNG_BASE64, true);
        $portrait = $this->avatars->import($bytes, 'agent.png')['id'];
        $input = self::INPUT;
        $input['definition']['avatar'] = 'https://example.org/private';
        self::assertSame(422, $this->send('POST', $input)->getStatusCode());
        $id = $this->addons->create('brain', 'custom', true, self::INPUT['definition'])['id'];
        $db->insert('avatar_import_pending', ['addon_id' => $id, 'source' => 'secret-source']);
        self::assertSame(204, $this->send('PUT', ['version' => 1] + self::INPUT, $id)->getStatusCode());
        $row = $this->addons->catalog()[0];
        self::assertTrue($row['avatarImportPending']);
        self::assertStringNotContainsString('secret-source', json_encode($row, JSON_THROW_ON_ERROR));
        $edit = self::INPUT;
        $edit['definition']['avatarId'] = $portrait;
        self::assertSame(409, $this->send('PUT', ['version' => 1] + $edit, $id)->getStatusCode());
        self::assertTrue($this->addons->catalog()[0]['avatarImportPending']);
        self::assertSame(204, $this->send('PUT', ['version' => 2] + $edit, $id)->getStatusCode());
        self::assertFalse($this->addons->catalog()[0]['avatarImportPending']);
        self::assertSame(204, $this->send('PUT', ['version' => 3] + self::INPUT, $id)->getStatusCode());
        self::assertSame($portrait, $this->addons->byId($id)['definition']['avatarId']);
        $edit['definition']['avatarId'] = null;
        self::assertSame(204, $this->send('PUT', ['version' => 4] + $edit, $id)->getStatusCode());
        self::assertNull($this->addons->byId($id)['definition']['avatarId']);
        $db->insert('avatar_import_pending', ['addon_id' => $id, 'source' => 'unavailable']);
        self::assertSame(204, $this->send('PUT', ['version' => 5] + $edit, $id)->getStatusCode());
        self::assertFalse($this->addons->catalog()[0]['avatarImportPending']);
    }

    public function testRejectsEvenAnObjectContainingOnlyAnActivePreset(): void
    {
        $data = self::INPUT;
        $data['definition']['theme'] = ['preset' => 'neon'];
        self::assertSame(422, $this->send('POST', $data)->getStatusCode());
    }

    public function testCatalogListsAvailableThemePresets(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/admin/addons');
        $response = $this->controller->index($request, new Response());
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('neon', $data['themes']);
        self::assertContains('cyberpunk', $data['themes']);
    }

    private function send(string $method, array $data, string $id = ''): ResponseInterface
    {
        $app = Bridge::create();
        $app->post('/admin/addons', [$this->controller, 'create']);
        $app->map(['PUT', 'DELETE'], '/admin/addons/{id}', [$this->controller, 'change']);
        $path = $id === '' ? '/admin/addons' : '/admin/addons/' . $id;
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)->withParsedBody($data);
        return $app->handle($request);
    }

    public function testCollisionAndOptimisticWrites(): void
    {
        self::assertSame(409, $this->send('POST', ['slug' => 'reset'] + self::INPUT)->getStatusCode());
        self::assertSame(422, $this->send('POST', ['definition' => []] + self::INPUT)->getStatusCode());
        self::assertSame(201, $this->send('POST', self::INPUT)->getStatusCode());
        self::assertSame(409, $this->send('POST', self::INPUT)->getStatusCode());
        $id = $this->addons->active('brain')['custom']['id'];
        $edit = ['version' => 1, 'active' => false] + self::INPUT;
        self::assertSame(422, $this->send('PUT', ['slug' => 'other'] + $edit, $id)->getStatusCode());
        self::assertSame(204, $this->send('PUT', $edit, $id)->getStatusCode());
        self::assertSame([], $this->addons->active('brain'));
        self::assertSame(409, $this->send('PUT', $edit, $id)->getStatusCode());
        self::assertSame(409, $this->send('DELETE', ['confirm' => 'custom'] + $edit, $id)->getStatusCode());
        self::assertSame(204, $this->send('PUT', ['version' => 2] + self::INPUT, $id)->getStatusCode());
        self::assertSame(3, $this->addons->active('brain')['custom']['version']);
    }

    public function testModesAreEditableAndOldClientsCannotResetThem(): void
    {
        $input = ['slug' => 'claire'] + self::INPUT;
        self::assertSame(201, $this->send('POST', $input)->getStatusCode());
        $row = $this->addons->active('brain')['claire'];
        self::assertSame('agent', $row['definition']['type']);
        $edit = ['version' => 1] + $input;
        foreach (['AGENT', 'other', null, [], false] as $type) {
            $edit['definition']['type'] = $type;
            self::assertSame(422, $this->send('PUT', $edit, $row['id'])->getStatusCode());
        }
        $edit['definition']['type'] = 'rag';
        self::assertSame(204, $this->send('PUT', $edit, $row['id'])->getStatusCode());
        self::assertSame(204, $this->send('PUT', ['version' => 2] + $input, $row['id'])->getStatusCode());
        self::assertSame('rag', $this->addons->byId($row['id'])['definition']['type']);
    }

    public function testDeleteChecksAllLiveReferencesAndNeverReusesIdentity(): void
    {
        $db = $this->em->getConnection();
        $id = $this->addons->create('brain', 'custom', true, self::INPUT['definition'])['id'];
        $default = $this->addons->create('brain', 'default', true, self::INPUT['definition']);
        $confirm = ['version' => 1, 'confirm' => 'custom'];
        self::assertSame(422, $this->send('DELETE', ['version' => 1], $id)->getStatusCode());
        self::assertSame(409, $this->send('DELETE', ['confirm' => 'default'] + $confirm, $default['id'])->getStatusCode());
        $user = new User();
        $user->setId('u');
        $this->em->persist($user);
        $this->em->flush();
        self::assertTrue(AddonRepository::selectActive($db, $id, function () use ($user): void {
            $user->setParams(['brain_avatar' => 'custom']);
            $this->em->flush();
        }));
        self::assertSame(409, $this->send('DELETE', $confirm, $id)->getStatusCode());
        $db->update('account_preference', ['brain_avatar' => null], ['account_id' => 'u']);
        $session = new TelegramSession();
        $session->setTelegramId('1');
        $session->setSessionData(['brain_avatar' => 'custom']);
        $this->em->persist($session);
        $this->em->flush();
        self::assertSame(409, $this->send('DELETE', $confirm, $id)->getStatusCode());
        $session->setSessionData([]);
        $this->em->flush();
        self::assertSame(204, $this->send('DELETE', $confirm, $id)->getStatusCode());
        $user->setParams(['audio_enabled' => true] + $user->getParams());
        $this->em->flush();
        self::assertNull($db->fetchOne('SELECT brain_avatar FROM account_preference'));
        self::assertSame(1, $db->fetchOne('SELECT audio_enabled FROM account_preference'));
        self::assertSame(201, $this->send('POST', self::INPUT)->getStatusCode());
        self::assertNotSame($id, $this->addons->active('brain')['custom']['id']);
        self::assertFalse(AddonRepository::selectActive($db, $id, static fn () => self::fail()));
    }
}
