<?php

declare(strict_types=1);

namespace App\Test\Unit\Rendering;

use App\Brain\ChatHistory\MessageFormatter;
use App\Entity\ChatHistory;
use App\Entity\File;
use App\Entity\User;
use App\Renderer\ChatDataRenderer;
use App\Services\Rendering\GeneratedFileProcessor;
use App\Services\Settings;
use App\Services\SseEventFormatter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;
use PHPUnit\Framework\TestCase;

final class ChatDataRendererTest extends TestCase
{
    public function testHistoryDistinguishesToolFailuresFromInterruptions(): void
    {
        $calls = [
            (new ToolCall('search', 'a'))->setResult(ToolOutput::error('Unavailable')),
            (new ToolCall('search', 'b'))->setResult(ToolOutput::error('CANCELLED: not executed')),
            (new ToolCall('search', 'c'))->setResult(ToolOutput::text('CANCELLED: quoted text')),
        ];
        $history = new MessageFormatter([new ToolCallMessage('', $calls), new ToolResultMessage($calls),
            new AssistantMessage('Answer')]);
        $renderer = new ChatDataRenderer(new GeneratedFileProcessor(
            new Settings([]), $this->createStub(EntityManagerInterface::class),
        ));
        $tools = $renderer->messages($history->format(), 'owner')[0]['toolsCall'];
        self::assertSame(['Unavailable', 'CANCELLED: not executed', 'CANCELLED: quoted text'],
            array_column($tools, 'result'));
        self::assertSame([false, false, false], array_column($tools, 'running'));
        self::assertSame(['a'], array_column(array_filter($tools, fn ($tool) => $tool['failed'] ?? false), 'id'));
        self::assertSame(['b'], array_column(array_filter($tools, fn ($tool) => $tool['interrupted'] ?? false), 'id'));
    }

    public function testSingleClosingAtUuidIsCanonicalizedBeforeOwnerLookup(): void
    {
        $malformed = '@@GENERATED@@5829b4de-0ffe-45be-9883-c80d5f8d0a69@';
        $id = $malformed . '@';
        $file = $this->createStub(File::class);
        $file->method('getFileId')->willReturn($id);
        $file->method('getFilename')->willReturn('couloir.pdf');
        $file->method('fileType')->willReturn('pdf');
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::exactly(3))->method('findOneBy')
            ->with(['fileId' => $id, 'user' => 'owner'])->willReturn($file);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $renderer = new ChatDataRenderer(new GeneratedFileProcessor(
            new Settings(['base_url' => 'https://claire.test']), $manager,
        ));
        $text = 'Le Couloir des Ombres (' . $malformed . ')';
        $expected = [[
            'id' => $id, 'name' => 'couloir.pdf', 'type' => 'pdf',
            'url' => 'https://claire.test/files/serve/' . rawurlencode($id),
        ]];
        foreach ([false, true] as $pending) {
            $data = $renderer->content($text, 'owner', $pending);
            self::assertSame($text, $data['message']);
            self::assertSame($expected, $data['files']);
        }
        self::assertSame($expected, $renderer->content($text . ' ' . $id, 'owner')['files']);
    }

    public function testSingleClosingAtDoesNotBypassOwnershipOrAcceptPartialUuids(): void
    {
        $malformed = '@@GENERATED@@5829b4de-0ffe-45be-9883-c80d5f8d0a69@';
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::exactly(2))->method('findOneBy')
            ->with(['fileId' => $malformed . '@', 'user' => 'other'])->willReturn(null);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $processor = new GeneratedFileProcessor(new Settings([]), $manager);
        self::assertSame([], $processor->resolve($malformed, 'other'));
        self::assertSame([[
            'id' => $malformed . '@', 'name' => 'Fichier en cours de génération',
            'type' => 'pending', 'url' => null,
        ]], $processor->resolve($malformed, 'other', true));
        self::assertSame([], $processor->resolve($malformed, ''));
        foreach (['@@GENERATED@@5829b4de-0ffe-45be-9883-c80d5f8d0a6@',
            '@@GENERATED@@file@', $malformed . 'suffix'] as $invalid) {
            self::assertSame([], $processor->resolve($invalid, 'owner', true));
        }
    }

    public function testHistoricalUnmatchedToolsAreInterruptedWhileOnlyCurrentTailCanRun(): void
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $renderer = new ChatDataRenderer(new GeneratedFileProcessor(new Settings([]), $manager));
        $tool = new \NeuronAI\Tools\ToolCall('generate_pdf', 'old-tool', description: 'Test');
        $current = new \NeuronAI\Tools\ToolCall('generate_pdf', 'current-tool', description: 'Test');
        $messages = new MessageFormatter([
            new \NeuronAI\Chat\Messages\ToolCallMessage(null, [$tool]),
            new \NeuronAI\Chat\Messages\UserMessage('Next turn'),
            new \NeuronAI\Chat\Messages\ToolCallMessage(null, [$current]),
        ])->format();
        self::assertCount(3, $messages);
        self::assertSame('Next turn', $messages[1]['message']);
        self::assertSame([], $messages[1]['toolsCall']);
        foreach ([false, true] as $running) {
            $rendered = $renderer->messages($messages, 'owner', $running);
            self::assertFalse($rendered[0]['toolsCall'][0]['running']);
            self::assertTrue($rendered[0]['toolsCall'][0]['interrupted']);
            self::assertSame($running, $rendered[2]['toolsCall'][0]['running']);
            self::assertSame(! $running, $rendered[2]['toolsCall'][0]['interrupted'] ?? false);
        }
        $tool->setResult('Success');
        $complete = new MessageFormatter([
            new \NeuronAI\Chat\Messages\ToolCallMessage(null, [$tool]),
            new \NeuronAI\Chat\Messages\ToolResultMessage([$tool]),
            new AssistantMessage('Finished'),
        ])->format();
        $result = $renderer->messages($complete, 'owner')[0]['toolsCall'][0];
        self::assertFalse($result['running']);
        self::assertArrayNotHasKey('interrupted', $result);
        self::assertSame('Success', $result['result']);
    }

    public function testRealGeneratedImageSurvivesHistoryAndStreamingSerialization(): void
    {
        $user = new User();
        $user->setId('owner');
        $history = new ChatHistory();
        $history->setUser($user);
        $file = new File();
        $file->setGeneratedFileData($history, 'Generated image', 'png');
        $id = $file->getFileId();
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::exactly(6))->method('findOneBy')
            ->with(['fileId' => $id, 'user' => 'owner'])->willReturn($file);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $renderer = new ChatDataRenderer(new GeneratedFileProcessor(
            new Settings(['base_url' => 'https://claire.test']), $manager,
        ));
        foreach ([$id, '![Image](' . $id . ')', '<img src="' . $id . '">'] as $text) {
            $messages = new MessageFormatter([new AssistantMessage($text)])->format();
            $snapshot = $renderer->messages($messages, 'owner')[0];
            $stream = $renderer->content($text, 'owner', true);
            self::assertSame($snapshot['files'], $stream['files']);
            self::assertSame($text, $snapshot['message']);
            self::assertSame([
                'id' => $id, 'name' => 'Generated image.png', 'type' => 'image',
                'url' => 'https://claire.test/files/serve/' . rawurlencode($id),
            ], $stream['files'][0]);
            $event = new SseEventFormatter()->formatJsonEvent($stream, eventName: 'chat.assistant.update');
            $data = json_decode(explode("data: ", $event, 2)[1], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($stream, $data);
        }
    }

    public function testEveryEntryPointResolvesOnlyOwnedFilesWithoutRenderingHtml(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $file = $this->createStub(File::class);
        $file->method('getFileId')->willReturn('@@GENERATED@@file@@');
        $file->method('getFilename')->willReturn('<img onerror=alert(1)>.png');
        $file->method('fileType')->willReturn('image');
        $repository->expects(self::exactly(4))->method('findOneBy')
            ->with(['fileId' => '@@GENERATED@@file@@', 'user' => 'owner'])->willReturn($file);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $renderer = new ChatDataRenderer(new GeneratedFileProcessor(new Settings(['base_url' => 'https://claire.test']), $manager));
        $text = '**Hello** @@GENERATED@@file@@';
        foreach ([$renderer->content($text, 'owner'), $renderer->content($text, 'owner', true),
            $renderer->message(['message' => $text], 'owner'), $renderer->messages([['message' => $text]], 'owner')[0]] as $data) {
            self::assertSame($text, $data['message']);
            self::assertSame('image', $data['files'][0]['type']);
            self::assertSame('https://claire.test/files/serve/%40%40GENERATED%40%40file%40%40', $data['files'][0]['url']);
            self::assertArrayNotHasKey('html', $data);
        }
        self::assertSame([], $renderer->messages([], 'owner'));
    }

    public function testMissingOrForeignFilesRevealNoMetadataAndPendingFilesHaveNoUrl(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::exactly(2))->method('findOneBy')
            ->with(['fileId' => '@@GENERATED@@file@@', 'user' => 'other'])->willReturn(null);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $processor = new GeneratedFileProcessor(new Settings([]), $manager);
        self::assertSame([], $processor->resolve('@@GENERATED@@file@@', 'other'));
        $pending = $processor->resolve('@@GENERATED@@file@@', 'other', true);
        self::assertSame(null, $pending[0]['url']);
        self::assertSame('pending', $pending[0]['type']);
        self::assertSame([], $processor->resolve('@@GENERATED@@file@@', ''));
        self::assertSame([], $processor->resolve('No files', 'other'));
    }
}
