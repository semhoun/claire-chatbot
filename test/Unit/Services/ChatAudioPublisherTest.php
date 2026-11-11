<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Services\Audio\AudioServiceInterface;
use App\Services\Audio\SpeechResult;
use App\Services\ChatAudioPublisher;
use App\Services\ChatStreamPublisher;
use App\Services\ChatStreamSubscriber;
use App\Services\RedisClient;
use App\Services\Session\InMemorySession;
use App\Services\Settings;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ChatAudioPublisherTest extends TestCase
{
    public static function rejectedSpeech(): iterable
    {
        yield 'unavailable worker' => [false, true, 'Bonjour', 'audio_unavailable'];
        yield 'disabled snapshot' => [true, false, 'Bonjour', 'audio_unavailable'];
        yield 'long automatic reply' => [true, true, str_repeat('a', 5000), 'input_too_long'];
        yield 'empty normalized reply' => [true, true, '```code```', 'input_empty'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedSpeech')]
    public function testRejectedSpeechPublishesScopedTerminalError(
        bool $available,
        bool $enabled,
        string $text,
        string $code,
    ): void {
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn($available);
        $audio->expects(self::never())->method('speech');
        $stream = $this->createMock(ChatStreamPublisher::class);
        $scope = ChatStreamSubscriber::scope('user-1', 'session-1');
        $stream->expects(self::once())->method('publish')->with($scope, 'chat.audio.error', [
            'code' => $code,
            'audioRequestId' => 'accepted-request',
            'threadId' => 'thread-1',
            'sessionId' => $scope,
            'messageId' => 'message-1',
        ]);
        $publisher = new ChatAudioPublisher($audio, $stream, $this->createStub(LoggerInterface::class));

        $publisher->publish($scope, 'thread-1', 'message-1', $text,
            new InMemorySession([AudioServiceInterface::ENABLED_SESSION_KEY => $enabled]), 'accepted-request');
    }

    public function testNormalizesBeforeCheckingUnicodeCharacterLimit(): void
    {
        $text = str_repeat('é', 2049);
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(true);
        $audio->expects(self::once())->method('speech')->with($text, '', 'mp3')
            ->willReturn(new SpeechResult('mp3', 'audio/mpeg', 'mp3'));
        $stream = $this->createMock(ChatStreamPublisher::class);
        $stream->expects(self::once())->method('publish')->with('scope', 'chat.audio.ready', self::anything());
        $publisher = new ChatAudioPublisher($audio, $stream, $this->createStub(LoggerInterface::class));

        $publisher->publish('scope', 'thread', 'message', '**' . $text . '**```' . str_repeat('x', 5000) . '```',
            new InMemorySession([AudioServiceInterface::ENABLED_SESSION_KEY => true]), 'request');
    }

    public function testPublishesGeneratedAudioOnTheChatStream(): void
    {
        $audioService = $this->createMock(AudioServiceInterface::class);
        $audioService->method('isAvailable')->willReturn(true);
        $audioService->expects(self::once())->method('isAllowedVoice')->with('fr_marie_neutral')->willReturn(true);
        $audioService->expects(self::once())
            ->method('speech')
            ->with('Bonjour Claire', 'fr_marie_neutral', 'mp3')
            ->willReturn(new SpeechResult('mp3 bytes', 'audio/mpeg', 'mp3'));

        $settings = new Settings([
            'redis' => ['prefix' => 'claire:'],
        ]);
        $redis = $this->createMock(RedisClient::class);
        $redis->expects(self::once())->method('publish')->with(
            'claire:sse:chat:' . ChatStreamSubscriber::scope('user-1', 'session-1'),
            self::callback(static function (string $message): bool {
                $event = json_decode($message, true, flags: JSON_THROW_ON_ERROR);

                return $event['event'] === 'chat.audio.ready'
                    && $event['payload']['messageId'] === 'message-1'
                    && $event['payload']['audioRequestId'] === 'request-1'
                    && $event['payload']['audioData'] === base64_encode('mp3 bytes');
            }),
        )->willReturn(1);
        $redis->method('expire')->willReturn(true);
        $chatStreamPublisher = new ChatStreamPublisher(
            $redis,
            new ChatStreamSubscriber($settings),
            $settings,
        );
        $chatAudioPublisher = new ChatAudioPublisher(
            $audioService,
            $chatStreamPublisher,
            $this->createStub(LoggerInterface::class),
        );
        $inMemorySession = new InMemorySession([
            AudioServiceInterface::ENABLED_SESSION_KEY => true,
            AudioServiceInterface::VOICE_SESSION_KEY => 'fr_marie_neutral',
        ]);

        $chatAudioPublisher->publish(
            ChatStreamSubscriber::scope('user-1', 'session-1'),
            'thread-1',
            'message-1',
            '**Bonjour** Claire',
            $inMemorySession,
            'request-1',
        );
    }

    public function testErrorPreservesTheRequestIdForEachAttempt(): void
    {
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(true);
        $audio->expects(self::exactly(2))->method('speech')->willThrowException(new \RuntimeException('TTS failed'));
        $settings = new Settings(['redis' => ['prefix' => 'test:']]);
        $events = [];
        $redis = $this->createMock(RedisClient::class);
        $redis->expects(self::exactly(2))->method('publish')->willReturnCallback(
            static function (string $key, string $message) use (&$events): int {
                $events[] = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
                return 1;
            },
        );
        $redis->method('expire')->willReturn(true);
        $publisher = new ChatAudioPublisher($audio,
            new ChatStreamPublisher($redis, new ChatStreamSubscriber($settings), $settings),
            $this->createStub(LoggerInterface::class));
        $session = new InMemorySession([AudioServiceInterface::ENABLED_SESSION_KEY => true]);
        foreach (['request-old', 'request-new'] as $id) {
            $publisher->publish(ChatStreamSubscriber::scope('user-1', 'session-1'),
                'thread-1', 'message-1', 'Bonjour', $session, $id);
        }
        self::assertSame(['chat.audio.error', 'chat.audio.error'], array_column($events, 'event'));
        self::assertSame(['request-old', 'request-new'], array_column(array_column($events, 'payload'), 'audioRequestId'));
    }
}
