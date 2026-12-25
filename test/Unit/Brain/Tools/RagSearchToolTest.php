<?php

declare(strict_types=1);

namespace App\Test\Unit\Brain\Tools;

use App\Brain\Tools\RagSearchTool;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Services\Auth;
use App\Services\RagServiceInterface;
use App\Services\Session\InMemorySession;
use Doctrine\ORM\EntityManagerInterface;
use NeuronAI\Tools\ToolOutput;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class RagSearchToolTest extends TestCase
{
    public function testAnonymousSearchIsAnError(): void
    {
        $tool = new RagSearchTool(
            $this->createStub(RagServiceInterface::class),
            $this->createStub(EntityManagerInterface::class),
            new InMemorySession([]),
            new NullLogger(),
        );
        $result = $tool('Private query');

        self::assertInstanceOf(ToolOutput::class, $result);
        self::assertTrue($result->isError());
        self::assertSame('No authenticated user.', $result->getText());
    }

    public function testFailureDoesNotExposeQueryOrDetails(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('RAG search failed', [
            'exceptionClass' => \RuntimeException::class,
        ]);
        $service = $this->createStub(RagServiceInterface::class);
        $service->method('listForUser')->willThrowException(new \RuntimeException('/private/path'));
        $tool = $this->tool($service, $logger);
        $result = $tool('Private query');

        self::assertInstanceOf(ToolOutput::class, $result);
        self::assertTrue($result->isError());
        self::assertSame('RAG search failed.', $result->getText());
    }

    public function testLogicErrorsPropagate(): void
    {
        $service = $this->createStub(RagServiceInterface::class);
        $service->method('listForUser')->willThrowException(new \LogicException());
        $tool = $this->tool($service, new NullLogger());

        $this->expectException(\LogicException::class);
        $tool('Private query');
    }

    public function testNoActiveDocumentsRemainsInformational(): void
    {
        $service = $this->createStub(RagServiceInterface::class);
        $service->method('listForUser')->willReturn([]);
        $tool = $this->tool($service, new NullLogger());

        self::assertSame([
            'status' => 'info',
            'message' => 'No active RAG documents.',
            'results' => [],
        ], json_decode($tool('query'), true, flags: JSON_THROW_ON_ERROR));
    }

    private function tool(RagServiceInterface $service, LoggerInterface $logger): RagSearchTool
    {
        $repository = $this->createStub(UserRepository::class);
        $repository->method('find')->willReturn(new User());
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $session = new InMemorySession([]);
        $session->set(Auth::USERID, '101');

        return new RagSearchTool($service, $manager, $session, $logger);
    }
}
