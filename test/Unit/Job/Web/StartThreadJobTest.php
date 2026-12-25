<?php

declare(strict_types=1);

namespace Test\Unit\Job\Web;

use App\Brain\Agent;
use App\Test\Support\FixtureBrainRegistry;
use App\Brain\ChatHistory\UserChatHistory;
use App\Job\Web\StartThreadJob;
use App\Renderer\ChatDataRenderer;
use App\Services\Auth;
use App\Services\ChatStreamPublisher;
use App\Services\ChatStreamSubscriber;
use App\Services\ChatTurnJournal;
use App\Services\Queue\NonRetryableJobException;
use App\Services\RedisClient;
use App\Services\Rendering\GeneratedFileProcessor;
use App\Services\Session\InMemorySession;
use App\Services\Settings;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\UserMessage;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class GeneratedOpeningTestAgent extends Agent
{
    private readonly \Closure $opening;

    public function __construct(
        ContainerInterface $container,
    ) {
        $this->userChatHistory = $container->get(UserChatHistory::class);
        $this->opening = $container->get('test.opening');
    }

    #[\Override]
    public function getOpeningText(): string
    {
        return ($this->opening)($this->userChatHistory);
    }

    #[\Override]
    public function getUserChatHistory(): UserChatHistory
    {
        return $this->userChatHistory;
    }
}

final class OpeningCommitTestConnection extends Connection
{
    public bool $loseAcknowledgement = false;

    public function transactional(\Closure $func): mixed
    {
        $result = parent::transactional($func);
        if ($this->loseAcknowledgement) {
            $this->loseAcknowledgement = false;
            throw new \RuntimeException('Commit acknowledgement lost');
        }
        return $result;
    }
}

#[AllowMockObjectsWithoutExpectations]
final class StartThreadJobTest extends TestCase
{
    private OpeningCommitTestConnection $connection;
    private StartThreadJob $job;
    private ChatTurnJournal $journal;
    private array $state = [];
    private array $events = [];
    private int $calls = 0;
    private ?UserChatHistory $history = null;
    private \Closure $opening;
    private bool $failPublication = false;

    protected function setUp(): void
    {
        require_once Settings::getAppRoot() . '/test/Support/ChatTurnSqlSchema.php';
        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => OpeningCommitTestConnection::class,
        ]);
        \App\Test\Support\ChatTurnSqlSchema::create($this->connection);
        $this->journal = new ChatTurnJournal($this->connection);
        $this->opening = function (UserChatHistory $history): string {
            self::assertSame('running', $this->journal->get('opening-web-thread-1')['status']);
            $history->replaceMessages([
                new UserMessage('Generate a welcome message'),
                new AssistantMessage('Bienvenue générée'),
            ]);
            return 'Bienvenue générée';
        };
        $settings = new Settings([
            'tools' => ['comfyui' => ['enabled' => false]],
            'redis' => ['prefix' => 'claire:'],
        ]);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnCallback(function (string $id): mixed {
            if ($id === UserChatHistory::class) {
                return $this->history = new UserChatHistory(
                    new InMemorySession($this->payload()['session']),
                    $this->connection->getNativeConnection(), threadId: 'web-thread-1',
                );
            }
            self::assertSame('test.opening', $id);
            return function (UserChatHistory $history): string {
                ++$this->calls;
                return ($this->opening)($history);
            };
        });
        require_once Settings::getAppRoot() . '/test/Support/FixtureBrainRegistry.php';
        $addons = $this->createStub(\App\Repository\AddonRepository::class);
        $addons->method('active')->willReturnMap([['brain', [
            'claire' => ['id' => 'brain-42', 'definition' => ['name' => 'Claire', 'instruction' => 'Test']],
        ]]]);
        $brainRegistry = new FixtureBrainRegistry($settings, $container, $addons, GeneratedOpeningTestAgent::class);
        $redis = $this->createStub(RedisClient::class);
        $redis->method('hgetall')->willReturnCallback(fn (): array => $this->state);
        $redis->method('hset')->willReturnCallback(function (string $key, array $values): int {
            $this->state = array_replace($this->state, array_map(strval(...), $values));
            return 1;
        });
        $redis->method('publish')->willReturnCallback(function (string $key, string $message): int {
            if ($this->failPublication) {
                throw new \RuntimeException('Publication failed');
            }
            $event = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
            if ($event['event'] === 'chat.snapshot') {
                $lock = new \App\Services\ChatThreadLock(
                    $this->connection->getNativeConnection(), 'user-1', 'web-thread-1',
                );
                $lock->release();
            }
            if ($event['event'] === 'chat.error' && ($event['payload']['rollbackConfirmed'] ?? false)) {
                self::assertSame('rolled_back', $this->journal->get('opening-web-thread-1')['status']);
                self::assertSame('[]', \App\Test\Support\ChatTurnSqlSchema::snapshot($this->connection)['messages']);
            }
            $this->events[] = $event;
            return 1;
        });
        $redis->method('expire')->willReturn(true);
        $chatStreamPublisher = new ChatStreamPublisher(
            $redis,
            new ChatStreamSubscriber($settings),
            $settings,
        );

        $entityManager = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $chatDataRenderer = new ChatDataRenderer(
            new GeneratedFileProcessor($settings, $entityManager)
        );
        $workflows = new \App\Services\ComfyUIWorkflowRegistry($settings, $this->createStub(\App\Repository\AddonRepository::class));
        $this->job = new StartThreadJob($chatDataRenderer,
            new \App\Services\QueuedAddons($brainRegistry, $workflows, $settings), $chatStreamPublisher, $this->connection);
    }

    public function testOpeningRejectsUnavailableAgentOnce(): void
    {
        $payload = $this->payload();
        $payload['addons'] = ['brain' => 'removed', 'brainId' => 'former-instance'];
        try {
            $this->job->handle($payload);
            self::fail('Opening invoked replacement agent');
        } catch (\App\Services\Queue\NonRetryableJobException $error) {
            self::assertInstanceOf(\App\Services\AddonUnavailable::class, $error->getPrevious());
        }
        $this->job->handle($payload);
        self::assertSame(0, $this->calls);
        self::assertSame('error', $this->state['status']);
        self::assertCount(1, $this->events);
        self::assertSame('addon_unavailable', $this->events[0]['payload']['error']);
    }

    public function testWebSubmissionPinsWorkflowAndRunningAgentRetainsLoadedGraph(): void
    {
        $settings = new Settings([
            'tools' => ['comfyui' => ['enabled' => true, 'default_workflow' => 'test',
                'url' => 'https://example.invalid/', 'timeout' => 1]],
        ]);
        $rows = ['test' => ['id' => 'original', 'definition' => ['label' => 'Test', 'workflow' => '{}']]];
        $repository = $this->createStub(\App\Repository\AddonRepository::class);
        $repository->method('active')->willReturnCallback(static function () use (&$rows): array {
            return $rows;
        });
        $workflows = new \App\Services\ComfyUIWorkflowRegistry($settings, $repository);
        $registry = new \ReflectionProperty($this->job, 'queuedAddons')->getValue($this->job);
        $brains = new \ReflectionProperty($registry, 'brains')->getValue($registry);
        $addons = new \App\Services\QueuedAddons($brains, $workflows, $settings);
        $backend = $this->createMock(\App\Services\Queue\QueueBackendInterface::class);
        $backend->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (string $job, array $payload) use (&$selection): string {
                $selection = $payload['addons'];
                return 'job';
            }
        );
        new \App\Services\Queue\ChatQueueDispatcher($backend, $addons)
            ->dispatch(StartThreadJob::class, $this->payload(), 'default');
        self::assertSame('original', $selection['workflowId']);
        $rows['test']['definition']['workflow'] = '{"prompt":"{{PROMPT}}","seed":{{SEED}}}';
        $session = new InMemorySession($this->payload()['session']);
        $addons->load($selection, $session, 'web-thread-1');
        $rows = [];
        self::assertNull($addons->capture($this->payload()['session'])['workflow']);
        $comfy = new \App\Services\ComfyUIService($settings, $this->createStub(\League\Flysystem\Filesystem::class),
            $workflows, $this->createStub(\Doctrine\ORM\EntityManagerInterface::class), new \Psr\Log\NullLogger());
        $prompt = "\"quoted\"\n\\ {{SEED}}";
        $graph = new \ReflectionMethod($comfy, 'getWorkflow')->invoke($comfy, $session, $prompt, 'test');
        self::assertSame($prompt, $graph['prompt']);
        self::assertIsInt($graph['seed']);
        self::assertArrayNotHasKey('workflow', $session->all());
        $this->expectException(\App\Services\AddonUnavailable::class);
        $addons->load($selection, new InMemorySession([]), 'new-thread');
    }

    public function testSupersededOpeningAcknowledgesWithoutAgentOrEvents(): void
    {
        $this->state = ['messageId' => 'newer-message', 'status' => 'queued'];
        $this->job->handle($this->payload());
        self::assertSame(0, $this->calls);
        self::assertSame([], $this->events);
        self::assertSame(['messageId' => 'newer-message', 'status' => 'queued'], $this->state);
    }

    public function testGeneratedOpeningMessageReplacesTechnicalLlmHistory(): void
    {
        $this->job->handle($this->payload());
        $userChatHistory = $this->history;
        self::assertCount(2, $userChatHistory->getMessages());
        self::assertInstanceOf(UserMessage::class, $userChatHistory->getMessages()[0]);
        self::assertSame(
            'out_of_context',
            $userChatHistory->getMessages()[0]->getMetadata('message_type'),
        );
        self::assertSame(
            'Bienvenue générée',
            $userChatHistory->getMessages()[1]->getContent(),
        );
        self::assertStringNotContainsString(
            'Generate a welcome message',
            (string) $userChatHistory->getMessages()[0]->getContent(),
        );
        self::assertStringNotContainsString('[OC]', (string) $userChatHistory->getMessages()[0]->getContent());
        self::assertCount(1, $userChatHistory->getDisplayMessages());
        self::assertSame(
            'Bienvenue générée',
            $userChatHistory->getDisplayMessages()[0]->getContent(),
        );
        $reloaded = new UserChatHistory(
            new InMemorySession($this->payload()['session']),
            $this->connection->getNativeConnection(),
            threadId: 'web-thread-1',
        );
        self::assertCount(2, $reloaded->getMessages());
        self::assertCount(1, $reloaded->getDisplayMessages());
        self::assertSame('Bienvenue générée', $reloaded->getDisplayMessages()[0]->getContent());
        self::assertSame('succeeded', $this->journal->get('opening-web-thread-1')['status']);
        self::assertCount(1, $this->events);
        $event = $this->events[0];
        self::assertSame('chat.snapshot', $event['event']);
        self::assertArrayNotHasKey('html', $event['payload']);
        self::assertSame('Bienvenue générée', $event['payload']['messages'][0]['message']);
        self::assertFalse($event['payload']['responding']);
        self::assertNull($event['payload']['activeMessageId']);
    }

    public function testRedisLossCannotReplayOpeningAfterLaterConversation(): void
    {
        $this->job->handle($this->payload());
        $this->journal->begin('later', 'user-1', 'web-thread-1', 'web', 'later');
        $history = new UserChatHistory(new InMemorySession($this->payload()['session']),
            $this->connection->getNativeConnection(), threadId: 'web-thread-1');
        $history->addMessage(new UserMessage('Question'));
        $history->addMessage(new AssistantMessage('Answer'));
        $this->journal->succeed('later', 'user-1');
        $before = $this->connection->fetchAssociative('SELECT * FROM chat_history');
        $this->state = $this->events = [];
        $this->job->handle($this->payload());
        self::assertSame(1, $this->calls);
        self::assertSame($before, $this->connection->fetchAssociative('SELECT * FROM chat_history'));
        self::assertSame([], $this->events);
        self::assertSame([], $this->state);
    }

    public function testExistingUsedHistoryWithoutOpeningJournalIsNotReinitialized(): void
    {
        $history = new UserChatHistory(new InMemorySession($this->payload()['session']),
            $this->connection->getNativeConnection(), threadId: 'web-thread-1');
        $history->addMessage(new UserMessage('Existing question'));
        $history->addMessage(new AssistantMessage('Existing answer'));
        $before = $this->connection->fetchAssociative('SELECT * FROM chat_history');
        $this->job->handle($this->payload());
        self::assertSame(0, $this->calls);
        self::assertSame($before, $this->connection->fetchAssociative('SELECT * FROM chat_history'));
        self::assertNull($this->journal->get('opening-web-thread-1'));
    }

    public function testDeletedTombstoneWithoutOpeningJournalCannotResurrectHistory(): void
    {
        $this->journal->begin('later', 'user-1', 'web-thread-1', 'web', 'later');
        $this->connection->transactional(function (): void {
            $this->journal->neutralize('user-1', 'web-thread-1');
            $this->connection->executeStatement('DELETE FROM chat_history');
        });
        $this->job->handle($this->payload());
        self::assertSame(0, $this->calls);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM chat_history'));
        self::assertNull($this->journal->get('opening-web-thread-1'));
        self::assertSame([], $this->events);
    }

    public function testFailureRollsBackBeforeNotificationAndNeverReplaysAfterRedisLoss(): void
    {
        $this->opening = static function (UserChatHistory $history): never {
            $history->addMessage(new UserMessage('Partial opening'));
            throw new \RuntimeException('Agent failed after tool');
        };
        try {
            $this->job->handle($this->payload());
            self::fail('Expected terminal failure');
        } catch (NonRetryableJobException) {
        }
        self::assertSame('rolled_back', $this->journal->get('opening-web-thread-1')['status']);
        self::assertSame('[]', \App\Test\Support\ChatTurnSqlSchema::snapshot($this->connection)['messages']);
        self::assertSame('[]', \App\Test\Support\ChatTurnSqlSchema::snapshot($this->connection)['display_messages']);
        self::assertTrue($this->events[0]['payload']['rollbackConfirmed']);
        self::assertArrayNotHasKey('submissionId', $this->events[0]['payload']);
        self::assertArrayNotHasKey('draft', $this->events[0]['payload']);
        $this->state = [];
        $this->job->handle($this->payload());
        self::assertSame(1, $this->calls);
    }

    public function testLostBeginAcknowledgementCannotEnterAgentOnRetry(): void
    {
        $this->connection->loseAcknowledgement = true;
        try {
            $this->job->handle($this->payload());
            self::fail('Expected ambiguous entry to be terminal');
        } catch (NonRetryableJobException) {
        }
        self::assertSame('rolled_back', $this->journal->get('opening-web-thread-1')['status']);
        $this->state = [];
        $this->job->handle($this->payload());
        self::assertSame(0, $this->calls);
    }

    public function testDeletedOpeningTombstoneCannotResurrectHistory(): void
    {
        $this->job->handle($this->payload());
        $this->connection->transactional(function (): void {
            $this->journal->neutralize('user-1', 'web-thread-1');
            $this->connection->executeStatement('DELETE FROM chat_history');
        });
        $this->state = $this->events = [];
        $this->job->handle($this->payload());
        self::assertSame(1, $this->calls);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM chat_history'));
        self::assertSame([], $this->state);
        self::assertSame([], $this->events);
    }

    public function testAbandonedFenceRollsBackWithoutCallingAgent(): void
    {
        $this->journal->begin('opening-web-thread-1', 'user-1', 'web-thread-1', 'web', 'opening-web-thread-1');
        \App\Test\Support\ChatTurnSqlSchema::append($this->connection, 'partial');
        try {
            $this->job->handle($this->payload());
            self::fail('Expected abandoned opening failure');
        } catch (NonRetryableJobException) {
        }
        self::assertSame(0, $this->calls);
        self::assertSame('rolled_back', $this->journal->get('opening-web-thread-1')['status']);
        self::assertSame('[]', \App\Test\Support\ChatTurnSqlSchema::snapshot($this->connection)['messages']);
        $this->state = [];
        $this->job->handle($this->payload());
        self::assertSame(0, $this->calls);
    }

    public function testLostSuccessCommitAcknowledgementDoesNotUndoOpening(): void
    {
        $opening = $this->opening;
        $this->opening = function (UserChatHistory $history) use ($opening): string {
            $message = $opening($history);
            $this->connection->loseAcknowledgement = true;
            return $message;
        };
        $this->job->handle($this->payload());
        self::assertSame('succeeded', $this->journal->get('opening-web-thread-1')['status']);
        $this->state = [];
        $this->job->handle($this->payload());
        self::assertSame(1, $this->calls);
        self::assertSame([], $this->events);
    }

    public function testSnapshotFailureAfterCommitCannotReplayOpening(): void
    {
        $this->failPublication = true;
        try {
            $this->job->handle($this->payload());
            self::fail('Expected publication failure');
        } catch (\RuntimeException $exception) {
            self::assertSame('Publication failed', $exception->getMessage());
        }
        self::assertSame('succeeded', $this->journal->get('opening-web-thread-1')['status']);
        $this->state = [];
        $this->job->handle($this->payload());
        self::assertSame(1, $this->calls);
    }

    private function payload(): array
    {
        return [
            'threadId' => 'web-thread-1', 'sessionId' => 'session-1',
            'addons' => ['brain' => 'claire', 'brainId' => 'brain-42'],
            'session' => [Auth::USERID => 'user-1', 'brain_avatar' => 'claire'],
        ];
    }
}
