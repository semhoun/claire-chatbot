<?php

declare(strict_types=1);

namespace App\Brain\AgentTrait;

use App\Brain\Tools\GenerateImageTool;
use App\Brain\Tools\PdfGeneratorTool;
use App\Brain\Tools\RagSearchTool;
use App\Brain\Tools\TextToSpeechTool;
use App\Brain\Tools\WebToolkit;
use App\Services\Audio\AudioServiceInterface;
use App\Services\AudioGeneratorService;
use App\Services\ComfyUIService;
use App\Services\PdfGeneratorService;
use App\Services\RagService;
use Doctrine\ORM\EntityManagerInterface;
use NeuronAI\Exceptions\InvalidToolInput;
use NeuronAI\Exceptions\ToolException;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\Toolkits\Calculator\CalculatorToolkit;
use NeuronAI\Tools\Toolkits\Calendar\CalendarToolkit;
use Psr\Container\ContainerExceptionInterface;

trait Tools
{
    #[\Override]
    /** @return array<int, object> */
    protected function tools(): array
    {
        $tools = [
            CalculatorToolkit::make(),
            CalendarToolkit::make(),
        ];

        $factories = [];
        if ($this->settings->get('tools.comfyui.enabled', false) === true
            && (! $this->session instanceof \App\Services\Session\InMemorySession || $this->session->workflow !== null)) {
            $factories[GenerateImageTool::class] = fn (): GenerateImageTool => GenerateImageTool::make(
                $this->container->get(ComfyUIService::class),
                $this->settings,
                $this->session,
                $this->requireWorkflowId(),
                $this->logger,
            );
        }

        if ($this->settings->get('tools.searXNG.enabled', false) === true) {
            $factories[WebToolkit::class] = function (): WebToolkit {
                $url = $this->settings->get('tools.searXNG.url');
                if (! is_string($url) || trim($url) === '') {
                    throw new \RuntimeException('Missing SearXNG URL');
                }

                return WebToolkit::make($url, $this->logger);
            };
        }

        if ($this->settings->get('tools.pdf.enabled', false) === true) {
            $factories[PdfGeneratorTool::class] = fn (): PdfGeneratorTool => PdfGeneratorTool::make(
                $this->container->get(PdfGeneratorService::class),
                $this->settings,
                $this->session,
                $this->requireWorkflowId(),
                $this->logger,
            );
        }

        $factories[TextToSpeechTool::class] = $this->speechTool(...);
        $factories[RagSearchTool::class] = $this->ragSearchTool(...);
        foreach ($factories as $name => $factory) {
            try {
                $tool = $factory();
                if ($tool !== null) {
                    $tools[] = $tool;
                }
            } catch (ContainerExceptionInterface | \RuntimeException | \Doctrine\DBAL\Exception $exception) {
                $this->logger->warning('Optional tool unavailable', ['tool' => $name, 'exception' => $exception]);
            }
        }

        return $tools;
    }

    #[\Override]
    protected function resolveToolErrorHandler(): callable
    {
        return function (\Throwable $exception, ToolCall $call): ?ToolOutput {
            // Neuron uses the base exception for unknown tools. Never absorb run limits or missing callables.
            if ($exception::class !== ToolException::class && ! $exception instanceof InvalidToolInput) {
                return null;
            }

            $this->logger->warning('Tool call rejected', ['tool' => $call->getName(), 'exception' => $exception]);
            return ToolOutput::error('Invalid tool call. Check the available tools and their parameters.');
        };
    }

    private function speechTool(): ?TextToSpeechTool
    {
        $audio = $this->container->get(AudioServiceInterface::class);
        if (! $audio->isAvailable()) {
            return null;
        }

        return TextToSpeechTool::make(
            $this->container->get(AudioGeneratorService::class),
            $audio,
            $this->session,
            $this->requireWorkflowId(),
            $this->logger,
        );
    }

    private function ragSearchTool(): ?RagSearchTool
    {
        $userId = (string) $this->session->get(\App\Services\Auth::USERID);
        if ($userId === '') {
            return null;
        }

        $manager = $this->container->get(EntityManagerInterface::class);
        $user = $manager->getRepository(\App\Entity\User::class)->find($userId);
        if ($user === null) {
            return null;
        }

        $ragService = $this->container->get(RagService::class);
        foreach ($ragService->listForUser($user) as $document) {
            if ($document->isActive()) {
                return new RagSearchTool($ragService, $manager, $this->session, $this->logger);
            }
        }

        return null;
    }
}
