<?php

declare(strict_types=1);

namespace App\Test\Unit\Brain;

use App\Brain\AgentTrait\Constructor;
use App\Brain\AgentTrait\Tools;
use App\Brain\Tools\GenerateImageTool;
use App\Brain\Tools\TextToSpeechTool;
use App\Services\Audio\AudioServiceInterface;
use App\Services\ComfyUIService;
use App\Services\Session\SessionInterface;
use App\Services\Settings;
use Doctrine\DBAL\Connection;
use NeuronAI\Agent\Agent;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\ToolRunsExceededException;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class ToolRecoveryTest extends TestCase
{
    public function testMissingServicesAndUnknownToolDoNotBlockOtherCallsOrFinalReply(): void
    {
        $provider = new FakeAIProvider(
            new ToolCallMessage(null, [
                ToolCall::make('missing_tool', 'missing'),
                ToolCall::make('evaluate', 'calc', ['expression' => '2+2']),
            ]),
            new AssistantMessage('Completed'),
        );
        $warnings = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$warnings): void {
            $warnings[$context['tool']] = $message;
        });
        $agent = $this->agent($logger)->setAiProvider($provider);
        $state = $agent->chat(new UserMessage('Calculate'));

        self::assertSame('Completed', $state->getMessage()->getContent());
        self::assertSame('Optional tool unavailable', $warnings[GenerateImageTool::class]);
        self::assertSame('Optional tool unavailable', $warnings[TextToSpeechTool::class]);
        self::assertSame('Tool call rejected', $warnings['missing_tool']);
        $messages = $provider->getRecorded()[1]->messages;
        $result = array_last($messages);
        self::assertInstanceOf(ToolResultMessage::class, $result);
        [$missing, $calculation] = $result->getToolCalls();
        $error = $missing->getResult();
        self::assertInstanceOf(ToolOutput::class, $error);
        self::assertTrue($error->isError());
        self::assertStringNotContainsString('missing_tool', $error->getText());
        self::assertSame('4', $calculation->getResult());
    }

    public function testHandlerDeclinesBugsAndRunLimits(): void
    {
        $agent = $this->agent();
        $handler = new \ReflectionMethod($agent, 'resolveToolErrorHandler')->invoke($agent);
        $call = ToolCall::make('evaluate', 'calc');
        self::assertNull($handler(new \TypeError(), $call));
        self::assertNull($handler(new \LogicException(), $call));
        self::assertNull($handler(new ToolRunsExceededException('limit'), $call));
    }

    private function agent(LoggerInterface $logger = new NullLogger()): Agent
    {
        $container = $this->createStub(ContainerInterface::class);
        $connection = $this->createStub(Connection::class);
        $container->method('get')->willReturnCallback(static fn (string $id): object => match ($id) {
            Settings::class => new Settings(['tools' => ['comfyui' => ['enabled' => true]]]),
            Connection::class => $connection,
            LoggerInterface::class => $logger,
            AudioServiceInterface::class, ComfyUIService::class => throw new \RuntimeException('service offline'),
        });

        return new class ($container, $this->createStub(SessionInterface::class), 'test') extends Agent {
            use Constructor;
            use Tools;
        };
    }
}
