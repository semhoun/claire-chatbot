<?php

declare(strict_types=1);

namespace App\Test\Unit\Brain\Tools;

use App\Brain\Tools\GenerateImageTool;
use App\Repository\AddonRepository;
use App\Services\AddonUnavailable;
use App\Services\ComfyUIService;
use App\Services\ComfyUIWorkflowRegistry;
use App\Services\Session\InMemorySession;
use App\Services\Settings;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use NeuronAI\Tools\ToolOutput;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class GenerateImageToolTest extends TestCase
{
    public function testDisabled(): void
    {
        $tool = $this->tool(false, new NullLogger());
        $result = $tool('Private prompt');

        self::assertInstanceOf(ToolOutput::class, $result);
        self::assertTrue($result->isError());
        self::assertSame('Image generation is not enabled.', $result->getText());
    }

    public function testUnavailableWorkflowDoesNotExposePrompt(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('Image generation failed', [
            'exceptionClass' => AddonUnavailable::class,
            'threadId' => 'thread',
        ]);
        $tool = $this->tool(true, $logger);
        $result = $tool('Private prompt');

        self::assertInstanceOf(ToolOutput::class, $result);
        self::assertTrue($result->isError());
        self::assertSame('Image generation failed.', $result->getText());
    }

    private function tool(bool $enabled, LoggerInterface $logger): GenerateImageTool
    {
        $settings = new Settings(['tools' => ['comfyui' => [
            'enabled' => $enabled,
            'url' => 'http://localhost',
            'timeout' => 1,
        ]]]);
        $addons = $this->createStub(AddonRepository::class);
        $addons->method('active')->willReturn([]);
        $service = new ComfyUIService(
            $settings,
            $this->createStub(Filesystem::class),
            new ComfyUIWorkflowRegistry($settings, $addons),
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
        );

        return new GenerateImageTool($service, $settings, new InMemorySession([]), 'thread', $logger);
    }
}
