<?php

declare(strict_types=1);

namespace App\Test\Unit\Brain\Tools;

use App\Brain\Tools\TextToSpeechTool;
use App\Services\Audio\AudioServiceInterface;
use App\Services\AudioGeneratorService;
use App\Services\Session\SessionInterface;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use NeuronAI\Tools\ToolOutput;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class TextToSpeechToolTest extends TestCase
{
    public function testExposesTtsParametersAndReturnsProviderErrors(): void
    {
        $audioService = $this->createStub(AudioServiceInterface::class);
        $audioService->method('isAvailable')->willReturn(false);
        $audioService->method('voices')->willReturn([
            ['id' => 'voice-1', 'label' => 'Voix française'],
        ]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('Speech generation failed', [
            'exceptionClass' => \RuntimeException::class,
            'threadId' => 'thread-1',
        ]);
        $textToSpeechTool = $this->tool($audioService, $logger);
        $result = $textToSpeechTool('Bonjour');

        self::assertInstanceOf(ToolOutput::class, $result);
        self::assertTrue($result->isError());
        self::assertSame('Speech generation failed.', $result->getText());
        self::assertSame(['text', 'voice', 'filename'], array_keys($textToSpeechTool->getInputSchema()['properties']));
    }

    public function testProgrammingErrorsPropagate(): void
    {
        $audioService = $this->createStub(AudioServiceInterface::class);
        $audioService->method('isAvailable')->willThrowException(new \TypeError());
        $tool = $this->tool($audioService, new NullLogger());

        $this->expectException(\TypeError::class);
        $tool('Bonjour');
    }

    private function tool(AudioServiceInterface $audioService, LoggerInterface $logger): TextToSpeechTool
    {
        return new TextToSpeechTool(
            new AudioGeneratorService(
                $audioService,
                $this->createStub(Filesystem::class),
                $this->createStub(EntityManagerInterface::class),
            ),
            $audioService,
            $this->createStub(SessionInterface::class),
            'thread-1',
            $logger,
        );
    }
}
