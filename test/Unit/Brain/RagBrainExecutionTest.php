<?php

declare(strict_types=1);

namespace App\Test\Unit\Brain;

use App\Brain\BrainRegistry;
use App\Brain\RagBrain;
use App\Entity\RagDocument;
use App\Entity\User;
use App\Repository\AddonRepository;
use App\Services\Auth;
use App\Services\ComfyUIWorkflowRegistry;
use App\Services\QueuedAddons;
use App\Services\RagServiceInterface;
use App\Services\Session\InMemorySession;
use App\Services\Settings;
use App\Test\Support\FixtureThemes;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\RAG\VectorStore\FileVectorStore;
use NeuronAI\Testing\FakeAIProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../Support/FixtureThemes.php';

final class RagBrainExecutionTest extends TestCase
{
    public function testQueuedRagStreamsWithAutomaticContextButStoresOnlyTheQuestion(): void
    {
        $user = new User();
        $user->setId('101');
        $active = new RagDocument();
        $active->setUser($user);
        $service = $this->createMock(RagServiceInterface::class);
        $service->expects(self::once())->method('listForUser')->with(self::identicalTo($user))->willReturn([$active]);
        $service->expects(self::once())->method('embedQuery')->with('Report?')->willReturn([1, 0, 0]);
        $service->expects(self::once())->method('getActiveVectorStoreForUser')->with(self::identicalTo($user))
            ->willReturn(new FileVectorStore(dirname(__DIR__, 2) . '/Fixtures/neuron-v3', name: 'documents'));
        $provider = new FakeAIProvider(new AssistantMessage('Welcome'), new AssistantMessage('Answer'));
        $brain = $this->load($user, $service, $provider);

        self::assertSame('Welcome', $brain->getOpeningText());
        iterator_to_array($brain->stream(new UserMessage('Report?')));

        $request = $provider->getRecorded()[1];
        self::assertStringContainsString('Assist Ada', $request->systemPrompt->getContent());
        self::assertStringContainsString('@@GENERATED@@', $request->systemPrompt->getContent());
        self::assertStringContainsString('Synthetic report source.', array_last($request->messages)->getContent());
        self::assertStringNotContainsString('Synthetic report source.', $request->systemPrompt->getContent());
        $messages = $brain->getChatHistory()->getMessages();
        self::assertSame('Report?', $messages[count($messages) - 2]->getContent());
    }

    public function testInactiveOrForeignDocumentsNeverTriggerSearch(): void
    {
        $user = new User();
        $user->setId('101');
        $other = new User();
        $other->setId('202');
        $inactive = new RagDocument();
        $inactive->setUser($user);
        $inactive->setIsActive(false);
        $foreign = new RagDocument();
        $foreign->setUser($other);
        $service = $this->createMock(RagServiceInterface::class);
        $service->expects(self::once())->method('listForUser')->willReturn([$inactive, $foreign]);
        $service->expects(self::never())->method('embedQuery');
        $service->expects(self::never())->method('getActiveVectorStoreForUser');
        $provider = new FakeAIProvider(new AssistantMessage('No documents'));
        $brain = $this->load($user, $service, $provider);

        self::assertSame('No documents', $brain->chat(new UserMessage('Report?'))->getMessage()->getContent());
        self::assertSame('Report?', $provider->getRecorded()[0]->messages[0]->getContent());
    }

    private function load(User $user, RagServiceInterface $service, FakeAIProvider $provider): RagBrain
    {
        $settings = new Settings([
            'llm' => [
                'openai' => ['baseUri' => 'https://unused.test', 'key' => 'test', 'modelMini' => 'mini',
                    'contextWindow' => 50000],
                'rawMimeTypes' => ['text/plain'],
                'httpClient' => ['timeout' => 1.0, 'connectTimeout' => 1.0],
                'shortMemory' => ['maxTokens' => 0, 'messageToKeep' => 5],
            ],
            'tools' => ['comfyui' => ['enabled' => false]],
        ]);
        $users = $this->createStub(EntityRepository::class);
        $users->method('find')->willReturnCallback(static fn ($id) => $id === $user->getId() ? $user : null);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturnMap([[User::class, $users]]);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnMap([
            [Settings::class, $settings],
            [LoggerInterface::class, new NullLogger()],
            [Connection::class, $this->createStub(Connection::class)],
            [EntityManagerInterface::class, $manager],
            [RagServiceInterface::class, $service],
        ]);
        $addons = $this->createStub(AddonRepository::class);
        $addons->method('active')->willReturn(['reports' => [
            'id' => 'reports-id',
            'definition' => ['type' => 'rag', 'name' => 'Reports', 'instruction' => 'Assist {{USER}}'],
        ]]);
        $queue = new QueuedAddons(
            new BrainRegistry($settings, $container, FixtureThemes::registry(), $addons),
            new ComfyUIWorkflowRegistry($settings, $addons),
            $settings,
        );
        $session = new InMemorySession([Auth::USERID => '101', 'user_info' => ['displayName' => 'Ada']]);
        $brain = $queue->load($queue->capture(['brain_avatar' => 'reports']), $session, 'reports-thread');
        self::assertInstanceOf(RagBrain::class, $brain);
        return $brain->setAiProvider($provider)->setMessageStore(new InMemoryMessageStore())->setTools([]);
    }
}
