<?php

declare(strict_types=1);

use App\Exception;
use App\Job\Web\NewMessageJob;
use App\Services\Audio\AudioServiceInterface;
use App\Services\Audio\MistralAudioService;
use App\Services\Audio\SpeechEmotionResolver;
use App\Services\ComfyUIService;
use App\Services\ComfyUIWorkflowRegistry;
use App\Services\FrontendConfigFactory;
use App\Services\PdfGeneratorService;
use App\Services\Queue\QueueBackendInterface;
use App\Services\Queue\QueueDispatcherInterface;
use App\Services\Queue\RedisQueueBackend;
use App\Services\RagService;
use App\Services\RagServiceInterface;
use App\Services\RedisClient;
use App\Services\SemanticMemoryRegistry;
use App\Services\SemanticMemoryService;
use App\Services\Session\SessionInterface;
use App\Services\Settings;
use App\Services\TelegramService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use League\Flysystem\Filesystem;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;
use NeuronAI\RAG\Embeddings\OpenAILikeEmbeddings;
use NeuronAI\RAG\VectorStore\FileVectorStore;
use NeuronAI\RAG\VectorStore\VectorStoreInterface;
use Phptg\BotApi\TelegramBotApi;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface as Logger;
use Slim\Views\Twig;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;

return [
    \Psr\Clock\ClockInterface::class => DI\get(\Semhoun\SlimSession\Clock\SystemClock::class),
    // Keep a regular closure: the compiler misreads namespace: in arrow functions.
    \Semhoun\SlimSession\SessionConfig::class => static function (Settings $settings): \Semhoun\SlimSession\SessionConfig {
        return new \Semhoun\SlimSession\SessionConfig(
            namespace: $settings->get('session.namespace'),
            idleLifetime: $settings->get('session.idle_lifetime'),
            absoluteLifetime: $settings->get('session.absolute_lifetime'),
        );
    },
    \Semhoun\SlimSession\Http\HttpConfig::class => static fn (Settings $settings): \Semhoun\SlimSession\Http\HttpConfig
        => new \Semhoun\SlimSession\Http\HttpConfig(
            transport: 'header', canonicalOrigin: $settings->get('session.canonical_origin'),
            credentialHeader: 'X-Claire-Auth', responseTokenHeader: 'X-Claire-Token',
        ),
    \Semhoun\SlimSession\Jwt\JwtService::class => static fn (
        Settings $settings, \Psr\Clock\ClockInterface $clock,
    ): \Semhoun\SlimSession\Jwt\JwtService => new \Semhoun\SlimSession\Jwt\JwtService(
        $clock, $settings->get('session.issuer'), $settings->get('session.audience'),
        ['claire-v2' => $settings->get('session.jwt.secret')], 'claire-v2',
        $settings->get('session.lifetime'), $settings->get('session.refresh_before_expire'),
    ),
    \Semhoun\SlimSession\Storage\SessionStore::class => static function (Settings $settings): \Semhoun\SlimSession\Storage\SessionStore {
        $redis = new \Redis();
        $redis->connect($settings->get('redis.host'), $settings->get('redis.port'), $settings->get('redis.timeout'));
        $redis->setOption(\Redis::OPT_READ_TIMEOUT, $settings->get('redis.readTimeout'));
        $password = $settings->get('redis.password');
        if (is_string($password) && $password !== '') {
            $redis->auth($password);
        }
        $redis->select($settings->get('redis.database'));
        $redis->setOption(\Redis::OPT_PREFIX, '');
        $redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_NONE);
        return new \Semhoun\SlimSession\Storage\RedisSessionStore($redis, 'claire-session-v2');
    },
    \Semhoun\SlimSession\Http\SessionMiddleware::class => static fn (
        \Semhoun\SlimSession\SessionManager $manager, \Semhoun\SlimSession\Jwt\JwtService $jwt,
        \Semhoun\SlimSession\Http\HttpConfig $config, \Psr\Clock\ClockInterface $clock,
    ): \Semhoun\SlimSession\Http\SessionMiddleware => new \Semhoun\SlimSession\Http\SessionMiddleware(
        $manager, $jwt, $config, $clock, new \Slim\Psr7\Factory\ResponseFactory(),
        static fn (\Psr\Http\Message\ServerRequestInterface $request): bool
            => preg_match('~/auth/(?:status|refresh)$~D', $request->getUri()->getPath()) !== 1,
    ),
    // Doctrine Dbal connection
    Connection::class => static function (Settings $settings, Doctrine\ORM\Configuration $configuration): Doctrine\DBAL\Connection {
        $connectionParams = [
            'driver' => 'pdo_' . $settings->get('database.driver'),
        ];

        if ($settings->get('database.driver') !== 'sqlite') {
            $connectionParams['host'] = $settings->get('database.host');
            $connectionParams['port'] = $settings->get('database.port');
            $connectionParams['dbname'] = $settings->get('database.dbname');
            $connectionParams['user'] = $settings->get('database.user');
            $connectionParams['password'] = $settings->get('database.password');
        }

        if ($settings->get('database.driver') === 'sqlite') {
            $connectionParams['path'] = $settings->get('database.path');
        }

        $configuration->setMiddlewares([...$configuration->getMiddlewares(),
            new \App\Services\Observability\SqlMiddleware(
                \App\Services\Observability\SqlInstrumentation::fromSettings($settings)
            ),
        ]);

        return DriverManager::getConnection($connectionParams, $configuration);
    },
    // Doctrine Config used by entity manager and Tracy
    Configuration::class => static function (Settings $settings): Doctrine\ORM\Configuration {
        $isDevMode = $settings->get('debug');
        $entityPaths = $settings->get('database.doctrine.entity_path');
        $cacheDir = $settings->get('cache_dir');

        $queryCache = $isDevMode ? new ArrayAdapter() : new PhpFilesAdapter('queries', 0, $cacheDir);
        $metadataCache = $isDevMode ? new ArrayAdapter() : new PhpFilesAdapter('metadata', 0, $cacheDir);

        // Configuration manuelle avec cache explicite
        $configuration = ORMSetup::createAttributeMetadataConfig(
            $entityPaths,
            $isDevMode,
            $cacheDir . '/proxy',
            $metadataCache
        );

        $configuration->setQueryCache($queryCache);
        $configuration->setProxyDir($cacheDir . '/proxy');
        $configuration->setProxyNamespace('App\\Proxies');

        $configuration->setAutoGenerateProxyClasses($isDevMode);
        $configuration->enableNativeLazyObjects(true);

        return $configuration;
    },
    // Doctrine EntityManager.
    EntityManager::class => static function (Configuration $configuration, Connection $connection): EntityManager {
        $em = new EntityManager($connection, $configuration);
        $em->getEventManager()->addEventListener(
            [Doctrine\ORM\Events::preUpdate], new App\Services\AddonPreferenceGuard(),
        );
        return $em;
    },
    EntityManagerInterface::class => DI\get(EntityManager::class),
    App\Repository\AddonRepository::class => static fn (EntityManagerInterface $em) =>
        $em->getRepository(App\Entity\Addon::class),
    App\Repository\ThemeRepository::class => static fn (EntityManagerInterface $em) =>
        $em->getRepository(App\Entity\Theme::class),
    // Settings.
    Settings::class => DI\factory([Settings::class, 'load']),
    FrontendConfigFactory::class => DI\autowire()
        ->constructorParameter('semanticMemoryRegistry', DI\get(SemanticMemoryRegistry::class)),
    NewMessageJob::class => DI\autowire()
        ->constructorParameter('semanticMemoryRegistry', DI\get(SemanticMemoryRegistry::class))
        ->constructorParameter('queueDispatcher', DI\get(QueueDispatcherInterface::class)),
    TelegramService::class => DI\autowire()
        ->constructorParameter('semanticMemoryRegistry', DI\get(SemanticMemoryRegistry::class))
        ->constructorParameter('queueDispatcher', DI\get(QueueDispatcherInterface::class)),
    SemanticMemoryRegistry::class => DI\factory(
        static fn (Settings $settings, Connection $connection): SemanticMemoryRegistry
            => new SemanticMemoryRegistry(
                $connection,
                $settings->get('llm.semanticMemory.enabled', false) === true,
                (int) $settings->get('llm.semanticMemory.maxCharacters', 4000),
            ),
    ),
    SemanticMemoryService::class => DI\factory(
        static fn (Settings $settings, Connection $connection, Logger $logger,
            ContainerInterface $container): SemanticMemoryService
            => new SemanticMemoryService(
                $connection,
                new SemanticMemoryRegistry(
                    $connection,
                    $settings->get('llm.semanticMemory.enabled', false) === true,
                    (int) $settings->get('llm.semanticMemory.maxCharacters', 4000),
                ),
                $settings->get('llm.semanticMemory.enabled', false) === true
                    ? $container->get(EmbeddingsProviderInterface::class) : null,
                $logger,
                $settings->get('llm.semanticMemory.path', Settings::getDataPath() . '/semantic-memory'),
                hash('sha256', rtrim((string) $settings->get('llm.openai.baseUri', ''), '/'))
                    . ':' . $settings->get('llm.openai.modelEmbed', ''),
                (int) $settings->get('llm.semanticMemory.dimensions', 0),
                $settings->get('llm.semanticMemory.enabled', false) === true,
                (int) $settings->get('llm.semanticMemory.topK', 4),
            ),
    ),
    Logger::class => static function (Settings $settings): Logger {
        $logger = new \Monolog\Logger($settings->get('logger.name'));
        $handlerOLTP = new \OpenTelemetry\Contrib\Logs\Monolog\Handler(
            \OpenTelemetry\API\Globals::loggerProvider(),
            $settings->get('logger.level'),
        );
        $logger->pushHandler($handlerOLTP);

        return $logger;
    },
    Twig::class => static fn(Settings $settings): Twig => Twig::create(
        $settings->get('twig.template_path'),
        $settings->get('twig.config')
    ),
    Filesystem::class => static function (Settings $settings): FileSystem {
        if ($settings->get('files.fileSystem.type') === 'local') {
            $adapter = new League\Flysystem\Local\LocalFilesystemAdapter(
                $settings->get('files.fileSystem.path'),
            );
            return new League\Flysystem\Filesystem($adapter);
        }

        throw new Exception('Unknown filesystem type ' . $settings->get('files.fileSystem.type'));
    },
    TelegramBotApi::class => static fn (Settings $settings): TelegramBotApi => new TelegramBotApi($settings->get('telegram.bot_token')),
    ComfyUIWorkflowRegistry::class => static fn (
        Settings $settings,
        \App\Repository\AddonRepository $addons,
    ): ComfyUIWorkflowRegistry => new ComfyUIWorkflowRegistry($settings, $addons),
    ComfyUIService::class => static fn (Settings $settings, Filesystem $filesystem, ComfyUIWorkflowRegistry $comfyUIWorkflowRegistry, EntityManagerInterface $entityManager, \Psr\Log\LoggerInterface $logger): ComfyUIService => new ComfyUIService($settings, $filesystem, $comfyUIWorkflowRegistry, $entityManager, $logger),
    MistralAudioService::class => static fn (Settings $settings): MistralAudioService => new MistralAudioService($settings),
    AudioServiceInterface::class => DI\get(MistralAudioService::class),
    SpeechEmotionResolver::class => static fn (Settings $settings, Logger $logger): SpeechEmotionResolver
        => new SpeechEmotionResolver($settings, $logger),
    PdfGeneratorService::class => static fn (Settings $settings, Filesystem $filesystem, EntityManagerInterface $entityManager, \App\Services\Markdown $markdown): PdfGeneratorService => new PdfGeneratorService($settings, $filesystem, $entityManager, $markdown),
    RedisClient::class => static function (Settings $settings): RedisClient {
        $client = new RedisClient();
        $client->connect(
            (string) $settings->get('redis.host'),
            (int) $settings->get('redis.port'),
            (float) $settings->get('redis.timeout'),
        );

        $client->setReadTimeout((float) $settings->get('redis.readTimeout'));

        $password = $settings->get('redis.password');
        if (is_string($password) && $password !== '') {
            $client->auth($password);
        }

        $client->select((int) $settings->get('redis.database'));

        return $client;
    },
    QueueBackendInterface::class => DI\get(RedisQueueBackend::class),
    QueueDispatcherInterface::class => DI\get(\App\Services\Queue\ChatQueueDispatcher::class),
    RagServiceInterface::class => DI\get(RagService::class),
    EmbeddingsProviderInterface::class => static fn (Settings $settings): EmbeddingsProviderInterface => new OpenAILikeEmbeddings(
        baseUri: $settings->get('llm.openai.baseUri'),
        key: $settings->get('llm.openai.key'),
        model: $settings->get('llm.openai.modelEmbed'),
    ),
    VectorStoreInterface::class => static fn (Settings $settings): VectorStoreInterface => new FileVectorStore(
        directory: $settings->get('llm.rag.path'),
        name: 'neuron-rag',
    ),
];
