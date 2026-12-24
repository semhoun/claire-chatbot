<?php

declare(strict_types=1);

namespace App\Test\Unit\Controller;

use App\Repository\AddonRepository;
use App\Brain\BrainRegistry;
use App\Controller\EmbedController;
use App\Controller\HomeController;
use App\Job\Web\StartThreadJob;
use App\Renderer\VueShell;
use App\Repository\ChatHistoryRepository;
use App\Services\Audio\AudioServiceInterface;
use App\Services\Audio\MistralAudioService;
use App\Services\Auth;
use App\Services\ComfyUIWorkflowRegistry;
use App\Services\FrontendConfigFactory;
use App\Services\Queue\QueueDispatcherInterface;
use App\Services\Session\InMemorySession;
use App\Services\Settings;
use App\Services\ThemeRegistry;
use Doctrine\ORM\EntityManagerInterface;
use NeuronAI\HttpClient\HttpClientInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use stdClass;
use Symfony\Component\Yaml\Yaml;

final class WebBootstrapControllerTest extends TestCase
{
    private function addons(): AddonRepository
    {
        $addons = $this->createStub(AddonRepository::class);
        $addons->method('active')->willReturnMap([
            ['brain', ['test' => ['id' => 'brain-1', 'definition' => [
                'name' => '<script>Claire</script>', 'type' => 'rag', 'instruction' => 'Test',
                'avatar' => 'https://example.org/avatar.png',
            ]]]],
            ['workflow', []],
        ]);
        return $addons;
    }

    #[TestWith([['--claire-accent' => '#005c9f'], []])]
    #[TestWith([[], ['controls' => 'solid']])]
    #[TestWith([[], [], false])]
    public function testThemeMapsSerializeAsJsonObjects(
        array $tokens,
        array $variants,
        bool $catalogExists = true,
    ): void {
        $path = sys_get_temp_dir() . '/claire-bootstrap-themes-' . bin2hex(random_bytes(8));
        mkdir($path);
        try {
            if ($catalogExists) {
                file_put_contents($path . '/contract.json', json_encode([
                    'tokens' => ['--claire-accent'],
                    'variants' => ['controls' => ['solid']],
                ], JSON_THROW_ON_ERROR));
                file_put_contents($path . '/cyberpunk.yaml', Yaml::dump([
                    'tokens' => $tokens, 'variants' => $variants,
                ]));
            }
            $settings = new Settings([
                'themes' => ['path' => $catalogExists ? $path : $path . '/missing'],
                'tools' => ['comfyui' => ['enabled' => false]],
                'files' => ['upload' => ['acceptedExt' => '.txt']],
                'session' => [
                    'defaultParams' => ['brain_avatar' => 'test'],
                    'refresh_before_expire' => 120,
                    'refresh_min_interval' => 30,
                ],
            ]);
            $addons = $this->addons();
            $registry = new BrainRegistry(
                $settings, $this->createStub(ContainerInterface::class), new ThemeRegistry($settings), $addons,
            );
            $factory = new FrontendConfigFactory(
                $registry, new ComfyUIWorkflowRegistry($settings, $addons),
                $settings, $this->createStub(AudioServiceInterface::class),
            );
            $payload = $factory->create(new InMemorySession(['brain_avatar' => 'test']), 'normal', 'thread', 'tab');
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            $data = json_decode($json, flags: JSON_THROW_ON_ERROR);
            foreach ([$data->brainInfo->theme, $data->brains[0]->theme] as $theme) {
                self::assertSame('cyberpunk', $theme->preset);
                self::assertInstanceOf(stdClass::class, $theme->tokens);
                self::assertInstanceOf(stdClass::class, $theme->variants);
                self::assertSame($tokens, (array) $theme->tokens);
                self::assertSame($variants, (array) $theme->variants);
            }
            self::assertSame($tokens, $registry->getMeta('test')['theme']['tokens']);
            self::assertSame($variants, $registry->getMeta('test')['theme']['variants']);
        } finally {
            foreach (glob($path . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($path);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testFactoryOnlyDefaultsAbsentSelections(bool $enabled): void
    {
        $settings = new Settings([
            'tools' => ['comfyui' => ['enabled' => $enabled, 'default_workflow' => '']],
            'files' => ['upload' => ['acceptedExt' => '.txt']],
            'session' => [
                'defaultParams' => ['brain_avatar' => 'test'],
                'refresh_before_expire' => 120,
                'refresh_min_interval' => 30,
            ],
        ]);
        $addons = $this->addons();
        $factory = new FrontendConfigFactory(
            new BrainRegistry($settings, $this->createStub(ContainerInterface::class), new ThemeRegistry($settings), $addons),
            new ComfyUIWorkflowRegistry($settings, $addons), $settings, $this->createStub(AudioServiceInterface::class),
        );
        $session = new InMemorySession(['brain_avatar' => 'claire-gf', 'comfyui_workflow' => 'legacy']);

        $payload = $factory->create($session, 'normal', 'thread', 'tab');

        self::assertTrue($payload['brainUnavailable']);
        self::assertSame('claire-gf', $payload['currentBrain']);
        self::assertSame('claire-gf', $session->get('brain_avatar'));
        self::assertSame(['test'], array_column($payload['brains'], 'slug'));
        self::assertSame($enabled, $payload['workflowUnavailable']);
        self::assertSame($enabled ? 'legacy' : '', $payload['currentWorkflow']);
        self::assertSame('legacy', $session->get('comfyui_workflow'));

        $session = new InMemorySession([]);
        $payload = $factory->create($session, 'normal', 'thread', 'tab');
        self::assertFalse($payload['brainUnavailable']);
        self::assertFalse($payload['workflowUnavailable']);
        self::assertSame('test', $payload['currentBrain']);
        self::assertSame('test', $session->get('brain_avatar'));
    }

    #[TestWith(['normal'])]
    #[TestWith(['embed'])]
    public function testVoiceCatalogAndStoredPreferencesAreResolvedWithoutRewritingTheSession(string $mode): void
    {
        $voices = [
            ['id' => 'voice_592', 'label' => 'Marie'],
            ['id' => 'voice_3137', 'label' => 'Manon'],
            ['id' => 'voice_589', 'label' => 'Lea'],
            ['id' => 'voice_3141', 'label' => 'Camille'],
        ];
        $settings = new Settings([
            'audio' => [
                'enabled' => true, 'key' => 'test-key', 'voices' => $voices, 'defaultVoice' => 'voice_592',
                'speechModel' => 'voxtral-mini-tts-3-0', 'transcriptionModel' => 'voxtral-mini-latest',
                'maxRecordingSeconds' => 60,
            ],
            'tools' => ['comfyui' => ['enabled' => false]],
            'files' => ['upload' => ['acceptedExt' => '.txt']],
            'session' => ['refresh_before_expire' => 120, 'refresh_min_interval' => 30],
        ]);
        $addons = $this->addons();
        $factory = new FrontendConfigFactory(
            new BrainRegistry($settings, $this->createStub(ContainerInterface::class), new ThemeRegistry($settings), $addons),
            new ComfyUIWorkflowRegistry($settings, $addons),
            $settings,
            new MistralAudioService($settings, $this->createStub(HttpClientInterface::class)),
        );

        foreach ([null, 'fr_marie_neutral', 'fr_marie_happy', 'fr_marie_excited', 'fr_marie_curious',
            'fr_marie_sad', 'fr_marie_angry', 'retired-voice', 'voice_3137'] as $voice) {
            $session = new InMemorySession([
                'brain_avatar' => 'test', AudioServiceInterface::VOICE_SESSION_KEY => $voice,
            ]);
            $payload = $factory->create($session, $mode, 'thread', 'tab');

            self::assertTrue($payload['audioAvailable']);
            self::assertSame($voices, $payload['audioVoices']);
            self::assertSame($voice === 'voice_3137' ? $voice : 'voice_592', $payload['audioVoice']);
            self::assertSame($voice, $session->get(AudioServiceInterface::VOICE_SESSION_KEY));
        }
    }

    #[TestWith(['normal'])]
    #[TestWith(['embed'])]
    #[TestWith(['normal', true])]
    #[TestWith(['embed', true])]
    #[TestWith(['normal', true, true])]
    public function testBootstrapQueuesOnlyForNewAvailableChat(
        string $mode,
        bool $stale = false,
        bool $hasHistory = false,
    ): void
    {
        $settings = new Settings([
            'name' => 'My <Chat> & "AI"',
            'tools' => ['comfyui' => ['enabled' => false]],
            'files' => ['upload' => ['acceptedExt' => '.txt']],
            'session' => [
                'defaultParams' => ['brain_avatar' => 'test'],
                'refresh_before_expire' => 120,
                'refresh_min_interval' => 30,
            ],
            'queue' => ['defaultQueue' => 'default'],
        ]);
        $addons = $this->addons();
        $factory = new FrontendConfigFactory(
            new BrainRegistry($settings, $this->createStub(ContainerInterface::class), new ThemeRegistry($settings), $addons),
            new ComfyUIWorkflowRegistry($settings, $addons), $settings, $this->createStub(AudioServiceInterface::class),
        );
        $repository = $this->createMock(ChatHistoryRepository::class);
        if ($hasHistory) {
            $history = new \App\Entity\ChatHistory();
            $history->setThreadId('existing');
            $repository->method('getLatestHistory')->willReturn($history);
        }
        $repository->expects(self::once())->method('deleteEmptyConversations')->with('owner');
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $queue = $this->createMock(QueueDispatcherInterface::class);
        $queued = [];
        $queue->expects($stale ? self::never() : self::once())->method('dispatch')->willReturnCallback(
            static function (string $job, array $payload) use (&$queued): string {
                self::assertSame(StartThreadJob::class, $job);
                self::assertSame('owner', $payload['session'][Auth::USERID]);
                self::assertSame('test', $payload['session']['brain_avatar']);
                $queued = $payload;
                return 'job';
            },
        );
        $controller = $mode === 'normal'
            ? new HomeController(new VueShell(), $manager, $factory, $settings, $queue)
            : new EmbedController($manager, $factory, $settings, $queue);
        $request = new ServerRequestFactory()->createServerRequest('GET', $mode === 'normal' ? '/' : '/embed')
            ->withAttribute('base_url', 'https://claire.test')
            ->withAttribute('session', new InMemorySession([
                Auth::USERID => 'owner', Auth::AUTHENTICATED => true, 'brain_avatar' => $stale ? 'legacy' : 'test',
            ]));
        if ($mode === 'normal') {
            $shell = $controller->index($request->withHeader('Accept', 'text/html'), new Response());
            self::assertSame('no-store', $shell->getHeaderLine('Cache-Control'));
            self::assertStringContainsString('id="claire-vue-app"', (string) $shell->getBody());
            self::assertStringContainsString(
                '<title>My &lt;Chat&gt; &amp; &quot;AI&quot;</title>',
                (string) $shell->getBody()
            );
            self::assertStringNotContainsString('<article', (string) $shell->getBody());
            self::assertSame([], $queued);
        }
        $request = $request->withHeader('Accept', 'application/json');
        $refresh = $controller->index($request->withQueryParams(['choices' => '1']), new Response());
        self::assertSame([], $queued);
        self::assertFalse($request->getAttribute('session')->has('threadId'));
        $choices = json_decode((string) $refresh->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($stale, $choices['brainUnavailable']);
        $response = $controller->index($request, new Response());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($mode, $data['mode']);
        self::assertSame($stale, $data['brainUnavailable']);
        if ($stale) {
            self::assertSame('legacy', $data['currentBrain']);
            if ($hasHistory) {
                self::assertSame('existing', $data['threadId']);
            }
            return;
        }

        self::assertSame($queued['threadId'], $data['threadId']);
        self::assertSame($queued['sessionId'], $data['sessionId']);
        self::assertSame('<script>Claire</script>', $data['brainInfo']['name']);
        self::assertSame('https://example.org/avatar.png', $data['brainInfo']['avatar']);
        self::assertSame('rag', $data['brainInfo']['type']);
        self::assertSame('rag', $data['brains'][0]['type']);
        self::assertSame('cyberpunk', $data['brainInfo']['theme']['preset']);
        self::assertSame($data['brainInfo']['theme'], $data['brains'][0]['theme']);
        self::assertArrayHasKey('tokens', $data['brainInfo']['theme']);
        self::assertArrayHasKey('variants', $data['brainInfo']['theme']);
        foreach (['css', 'css_inline', 'cssInline'] as $legacyKey) {
            self::assertArrayNotHasKey($legacyKey, $data['brainInfo']);
            self::assertArrayNotHasKey($legacyKey, $data['brains'][0]);
        }
        self::assertArrayNotHasKey('html', $data);
        self::assertArrayNotHasKey('sessionToken', $data);
    }
}
