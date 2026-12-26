<?php

declare(strict_types=1);

namespace App\Test\Unit\Controller;

use App\Brain\BrainRegistry;
use App\Brain\LongTermMemory;
use App\Controller\AudioController;
use App\Controller\BrainController;
use App\Controller\ConfigController;
use App\Controller\FileController;
use App\Controller\RagController;
use App\Entity\File;
use App\Entity\RagDocument;
use App\Entity\User;
use App\Repository\ChatHistoryRepository;
use App\Repository\FileRepository;
use App\Repository\RagDocumentRepository;
use App\Repository\UserRepository;
use App\Services\Audio\AudioServiceInterface;
use App\Services\Audio\SpeechResult;
use App\Services\Auth;
use App\Services\ChatStreamPublisher;
use App\Services\ChatStreamSubscriber;
use App\Services\ComfyUIWorkflowRegistry;
use App\Services\Queue\QueueDispatcherInterface;
use App\Services\RagServiceInterface;
use App\Services\RedisClient;
use App\Services\Session\HttpSession;
use App\Services\Settings;
use App\Services\UploadConverter;
use App\Services\UploadHandler;
use App\Test\Support\FixtureThemes;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Semhoun\SlimSession\Clock\SystemClock;
use Semhoun\SlimSession\Exception\StorageUnavailableException;
use Semhoun\SlimSession\Exception\WriteConflictException;
use Semhoun\SlimSession\Lease;
use Semhoun\SlimSession\Random\SecureRandom;
use Semhoun\SlimSession\SessionConfig;
use Semhoun\SlimSession\SessionContext;
use Semhoun\SlimSession\SessionRecord;
use Semhoun\SlimSession\SessionState;
use Semhoun\SlimSession\Storage\SessionStore;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use Slim\Psr7\UploadedFile;

require_once __DIR__ . '/../../Support/FixtureThemes.php';

final class LongHandlerSessionLeaseTest extends TestCase
{
    public static function audioActions(): iterable
    {
        foreach (['speech', 'transcriptions'] as $action) {
            foreach ([null, WriteConflictException::class, StorageUnavailableException::class] as $failure) {
                yield $action . '-' . ($failure ?? 'success') => [$action, $failure];
            }
        }
    }

    #[DataProvider('audioActions')]
    public function testAudioClosesBeforeProviderAndPropagatesSaveFailures(string $action, ?string $failure): void
    {
        $session = $this->session($failure);
        $service = $this->createMock(AudioServiceInterface::class);
        $service->method('isAvailable')->willReturn(true);
        $service->method('isAllowedVoice')->willReturn(true);
        $service->method('maxUploadBytes')->willReturn(100);
        $method = $action === 'speech' ? 'speech' : 'transcribe';
        $service->expects($failure === null ? self::once() : self::never())->method($method)
            ->willReturnCallback(static function () use ($session, $action): mixed {
                self::assertSame(SessionState::Closed, $session->context()->state());
                return $action === 'speech' ? new SpeechResult('audio', 'audio/mpeg', 'mp3') : ['text' => 'hello'];
            });
        $request = new ServerRequestFactory()->createServerRequest('POST', '/audio')
            ->withAttribute('session', $session)
            ->withParsedBody(['model' => 'model', 'input' => 'hello', 'voice' => 'voice'])
            ->withUploadedFiles(['file' => $this->upload('voice.webm', 'audio/webm')]);
        if ($failure !== null) {
            $this->expectException($failure);
        }
        $response = new AudioController($service, new NullLogger())->$action($request, new Response());
        self::assertSame(200, $response->getStatusCode());
    }

    public static function ragActions(): iterable
    {
        foreach (['upload', 'addText', 'addUrl', 'toggle', 'delete'] as $action) {
            foreach ([null, WriteConflictException::class, StorageUnavailableException::class] as $failure) {
                yield $action . '-' . ($failure ?? 'success') => [$action, $failure];
            }
        }
    }

    #[DataProvider('ragActions')]
    public function testRagClosesBeforeIndexMutationAndPropagatesSaveFailures(string $action, ?string $failure): void
    {
        $session = $this->session($failure);
        $user = new User();
        $document = new RagDocument();
        $repository = $this->createStub(RagDocumentRepository::class);
        $repository->method('findOneByDocumentIdAndUser')->willReturn($document);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getReference')->willReturn($user);
        $em->method('getRepository')->willReturn($repository);
        $service = $this->createMock(RagServiceInterface::class);
        $method = match ($action) {
            'upload', 'addText' => 'createFromText',
            'addUrl' => 'createFromUrl',
            'toggle' => 'setActive',
            'delete' => 'delete',
        };
        $service->expects($failure === null ? self::once() : self::never())->method($method)
            ->willReturnCallback(static function () use ($session, $document, $method): mixed {
                self::assertSame(SessionState::Closed, $session->context()->state());
                return str_starts_with($method, 'create') ? $document : null;
            });
        $service->method('listForUser')->willReturn([]);
        $request = new ServerRequestFactory()->createServerRequest('POST', '/rag')
            ->withAttribute('session', $session)->withAttribute('id', 'document')
            ->withParsedBody(['name' => 'Note', 'content' => 'Content', 'url' => 'https://example.org'])
            ->withUploadedFiles(['file' => $this->upload()]);
        if ($failure !== null) {
            $this->expectException($failure);
        }
        $settings = new Settings(['files' => ['upload' => ['acceptedExt' => '.txt',
            'forbidden_extensions' => [], 'allowed_mime_types' => ['text/plain']]]]);
        $response = new RagController($em, $service, $settings, new UploadHandler($settings, new UploadConverter($settings)))
            ->$action($request, new Response());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['documents']);
    }

    public static function fileActions(): iterable
    {
        foreach (['upload', 'uploadRag', 'serve'] as $action) {
            foreach ([null, WriteConflictException::class, StorageUnavailableException::class] as $failure) {
                yield $action . '-' . ($failure ?? 'success') => [$action, $failure];
            }
        }
    }

    #[DataProvider('fileActions')]
    public function testFilesCloseBeforeUploadReadOrFilesystemEffects(string $action, ?string $failure): void
    {
        $session = $this->session($failure);
        $user = new User();
        $user->setId('user-1');
        $file = new File();
        $file->setFilename('note.txt');
        $file->setFilePath('note.txt');
        $file->setMimeType('text/plain');
        $files = $this->createStub(FileRepository::class);
        $files->method('findOneBy')->willReturn($file);
        $files->method('listByUser')->willReturn([]);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getReference')->willReturn($user);
        $em->method('getRepository')->willReturnMap([[User::class, $users], [File::class, $files]]);
        $em->expects($failure === null && $action !== 'serve' ? self::once() : self::never())->method('persist');
        $em->expects($failure === null && $action !== 'serve' ? self::once() : self::never())->method('flush');
        $fs = $this->createMock(Filesystem::class);
        $fs->expects($failure === null && $action !== 'serve' ? self::once() : self::never())->method('write')
            ->willReturnCallback(static function () use ($session): void {
                self::assertSame(SessionState::Closed, $session->context()->state());
            });
        $fs->method('fileExists')->willReturn(true);
        $fs->method('mimeType')->willReturn('text/plain');
        $fs->expects($failure === null && $action === 'serve' ? self::once() : self::never())->method('read')
            ->willReturnCallback(static function () use ($session): string {
                self::assertSame(SessionState::Closed, $session->context()->state());
                return 'content';
            });
        $rag = $this->createMock(RagServiceInterface::class);
        $rag->expects($failure === null && $action === 'uploadRag' ? self::once() : self::never())
            ->method('createFromFile')->willReturn(new RagDocument());
        $upload = $this->createMock(\Psr\Http\Message\UploadedFileInterface::class);
        $upload->method('getError')->willReturn(UPLOAD_ERR_OK);
        $upload->method('getClientFilename')->willReturn('note.txt');
        $upload->method('getClientMediaType')->willReturn('text/plain');
        $upload->method('getSize')->willReturn(7);
        $upload->expects($failure === null && $action !== 'serve' ? self::once() : self::never())
            ->method('getStream')->willReturnCallback(static function () use ($session) {
                self::assertSame(SessionState::Closed, $session->context()->state());
                return new StreamFactory()->createStream('content');
            });
        $request = new ServerRequestFactory()->createServerRequest('POST', '/files')
            ->withAttribute('session', $session)->withAttribute('id', 'file')
            ->withUploadedFiles(['file' => $upload]);
        $settings = new Settings(['files' => ['upload' => ['path' => 'uploads', 'acceptedExt' => '.txt',
            'forbidden_extensions' => [], 'allowed_mime_types' => ['text/plain']]]]);
        if ($failure !== null) {
            $this->expectException($failure);
        }
        $uploads = new UploadHandler($settings, new UploadConverter($settings));
        $response = new FileController($em, $fs, $settings, $rag, $uploads)->$action($request, new Response());
        self::assertSame($action === 'uploadRag' ? 201 : 200, $response->getStatusCode());
    }

    public static function saveResults(): iterable
    {
        yield 'success' => [null];
        yield 'conflict' => [WriteConflictException::class];
        yield 'unavailable' => [StorageUnavailableException::class];
    }

    #[DataProvider('saveResults')]
    public function testRebuilderClosesBeforeConstructionAndUsesUserSnapshot(?string $failure): void
    {
        $session = $this->session($failure, [Auth::USERID => 'user-1', LongTermMemory::SESSION_KEY => true]);
        $connection = $this->createMock(Connection::class);
        $stop = new \RuntimeException('Stop before provider');
        $connection->expects($failure === null ? self::once() : self::never())->method('fetchOne')
            ->willReturnCallback(static function () use ($session): false {
                self::assertSame(SessionState::Closed, $session->context()->state());
                return false;
            });
        $connection->expects($failure === null ? self::once() : self::never())->method('fetchFirstColumn')
            ->with(self::isString(), ['user_id' => 'user-1'])
            ->willReturnCallback(static function () use ($session, $stop): never {
                self::assertSame(SessionState::Closed, $session->context()->state());
                throw $stop;
            });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $settings = new Settings(['llm' => ['longTermMemory' => ['maxCharacters' => 4000]],
            'tools' => ['comfyui' => ['enabled' => false]]]);
        $addons = $this->createStub(\App\Repository\AddonRepository::class);
        $controller = new ConfigController($em,
            new BrainRegistry($settings, $this->createStub(ContainerInterface::class), FixtureThemes::registry(), $addons),
            new ComfyUIWorkflowRegistry($settings, $addons), $settings, $this->createStub(AudioServiceInterface::class));
        $request = new ServerRequestFactory()->createServerRequest('POST', '/config/memory')
            ->withAttribute('session', $session);
        if ($failure !== null) {
            $this->expectException($failure);
        } else {
            $this->expectExceptionObject($stop);
        }
        $controller->rebuildLongTermMemory($request, new Response());
    }

    #[DataProvider('saveResults')]
    public function testBrainClosesBeforeWholeUploadReadAndQueuesBusinessSnapshot(?string $failure): void
    {
        $values = [Auth::USERID => 'user-1', 'brain_avatar' => 'claire'];
        $session = $this->session($failure, $values);
        $user = new User();
        $user->setId('user-1');
        $users = $this->createStub(UserRepository::class);
        $users->method('getCurrentUser')->willReturn($user);
        $histories = $this->createStub(ChatHistoryRepository::class);
        $histories->method('findOneBy')->willReturn(null);
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getRepository')->willReturnMap([
            [User::class, $users], [\App\Entity\ChatHistory::class, $histories],
        ]);
        $redis = $this->createStub(RedisClient::class);
        $redis->method('hgetall')->willReturn([]);
        $settings = new Settings(['redis' => ['prefix' => 'test:'], 'queue' => ['defaultQueue' => 'default']]);
        $publisher = new ChatStreamPublisher($redis, new ChatStreamSubscriber($settings), $settings);
        $queue = $this->createMock(QueueDispatcherInterface::class);
        $queue->expects($failure === null ? self::once() : self::never())->method('dispatch')
            ->with(\App\Job\Web\NewMessageJob::class,
            self::callback(static function (array $payload) use ($values): bool {
                self::assertSame($values, $payload['session']);
                self::assertSame(base64_encode('content'), $payload['attachments']['uploadedFiles'][0]['content']);
                return true;
            }), 'default');
        $upload = $this->createMock(\Psr\Http\Message\UploadedFileInterface::class);
        $upload->method('getError')->willReturn(UPLOAD_ERR_OK);
        $upload->expects($failure === null ? self::once() : self::never())->method('getStream')
            ->willReturnCallback(static function () use ($session) {
                self::assertSame(SessionState::Closed, $session->context()->state());
                return new StreamFactory()->createStream('content');
            });
        $request = new ServerRequestFactory()->createServerRequest('POST', '/brain/messages')
            ->withAttribute('session', $session)
            ->withParsedBody(['submissionId' => 'submission-1', 'threadId' => 'thread',
                'sessionId' => 'tab', 'message' => 'Hi'])
            ->withUploadedFiles(['upload_files' => [$upload]]);
        $controller = new BrainController(new NullLogger(), $em, $this->createStub(Filesystem::class),
            $settings, $this->createStub(AudioServiceInterface::class), $queue, $publisher);
        if ($failure !== null) {
            $this->expectException($failure);
        }
        self::assertSame(202, $controller->submitMessage($request, new Response())->getStatusCode());
    }

    #[DataProvider('saveResults')]
    public function testAudioCoordinatorIsNotDispatchedBeforeSessionSave(?string $failure): void
    {
        $values = [Auth::USERID => 'user-1', AudioServiceInterface::ENABLED_SESSION_KEY => true];
        $session = $this->session($failure, $values);
        $user = new User();
        $user->setId('user-1');
        $users = $this->createStub(UserRepository::class);
        $users->method('getCurrentUser')->willReturn($user);
        $histories = $this->createStub(ChatHistoryRepository::class);
        $histories->method('findOneBy')->willReturn(null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnMap([
            [User::class, $users], [\App\Entity\ChatHistory::class, $histories],
        ]);
        $queue = $this->createMock(QueueDispatcherInterface::class);
        $queue->expects($failure === null ? self::once() : self::never())->method('dispatch')
            ->with(\App\Job\Web\QueueAudioJob::class, self::callback(
                static function (array $payload) use ($session, $values): bool {
                    self::assertSame(SessionState::Closed, $session->context()->state());
                    self::assertSame($values, $payload['session']);
                    return true;
                },
            ), 'default');
        $audio = $this->createStub(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(true);
        $controller = new BrainController(new NullLogger(), $em, $this->createStub(Filesystem::class),
            new Settings(['queue' => ['defaultQueue' => 'default']]), $audio, $queue,
            $this->createStub(ChatStreamPublisher::class));
        $request = new ServerRequestFactory()->createServerRequest('POST', '/brain/audio')
            ->withAttribute('session', $session)
            ->withParsedBody(['audioRequestId' => 'request-1', 'sessionId' => 'tab',
                'threadId' => 'thread', 'messageId' => 'message-1', 'text' => 'Bonjour']);
        if ($failure !== null) {
            $this->expectException($failure);
        }
        self::assertSame(202, $controller->generateAudio($request, new Response())->getStatusCode());
    }

    private function session(?string $failure = null, array $values = [Auth::USERID => 'user-1']): HttpSession
    {
        $store = $this->createMock(SessionStore::class);
        $save = $store->expects(self::once())->method('save');
        if ($failure !== null) {
            $save->willThrowException(new $failure('Session save failed'));
        }
        $store->expects(self::once())->method('release');
        $now = time();
        $context = new SessionContext(
            $store, new SessionConfig('long-handler-test'), new SystemClock(), new SecureRandom(),
            new SessionRecord('session', 1, ['claire' => $values], [], $now, $now, $now + 86400, $now + 604800,
                'csrf-secret', 'verification-secret'),
            new Lease('long-handler-test', 'session', 'owner', microtime(true) + 30),
        );
        return new HttpSession($context);
    }

    private function upload(string $name = 'note.txt', string $mime = 'text/plain'): UploadedFile
    {
        return new UploadedFile(new StreamFactory()->createStream('content'), $name, $mime, 7);
    }
}
