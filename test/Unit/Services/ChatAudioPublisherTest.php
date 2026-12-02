<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Services\Audio\AudioServiceInterface;
use App\Services\Audio\SpeechEmotion;
use App\Services\Audio\SpeechResult;
use App\Services\Audio\SpeechTextSplitter;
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
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testTracesAudioPartsWithoutRecordingTextOrAudio(bool $available): void
    {
        $exporter = new \OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter();
        $provider = new \OpenTelemetry\SDK\Trace\TracerProvider(
            new \OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor($exporter)
        );
        $span = $provider->getTracer('audio-test')->spanBuilder('audio-part')->startSpan();
        $scope = $span->activate();
        $audio = $this->createStub(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn($available);
        $audio->method('speech')->willReturn(new SpeechResult('private bytes', 'audio/mpeg', 'mp3'));
        $publisher = new ChatAudioPublisher($audio, $this->createStub(ChatStreamPublisher::class),
            $this->createStub(LoggerInterface::class));
        try {
            $publisher->publish('scope', 'thread', 'message', 'Private text',
                new InMemorySession([AudioServiceInterface::ENABLED_SESSION_KEY => true]), 'request', 1, 2);
        } finally {
            $scope->detach();
            $span->end();
        }
        $attributes = $exporter->getSpans()[0]->getAttributes()->toArray();
        self::assertSame('request', $attributes['claire.audio.request_id']);
        self::assertSame(1, $attributes['claire.audio.chunk.index']);
        self::assertSame(2, $attributes['claire.audio.chunk.count']);
        self::assertSame($available ? 'published' : 'failed', $attributes['claire.audio.status']);
        if ($available) {
            self::assertSame(12, $attributes['claire.audio.input.characters']);
            self::assertSame(13, $attributes['claire.audio.output.bytes']);
            self::assertSame('audio/mpeg', $attributes['claire.audio.mime_type']);
        } else {
            self::assertSame('audio_unavailable', $attributes['claire.audio.error_code']);
        }
        self::assertNotContains('Private text', $attributes);
        self::assertNotContains('private bytes', $attributes);
    }

    public static function rejectedSpeech(): iterable
    {
        yield 'unavailable worker' => [false, true, 'Bonjour', 'audio_unavailable'];
        yield 'disabled snapshot' => [true, false, 'Bonjour', 'audio_unavailable'];
        yield 'long automatic reply' => [true, true, str_repeat('a', 5000), 'input_too_long'];
        yield 'empty normalized reply' => [true, true, '', 'input_empty'];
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
            'chunkIndex' => 0,
            'chunkCount' => 1,
        ]);
        $publisher = new ChatAudioPublisher($audio, $stream, $this->createStub(LoggerInterface::class));

        $publisher->publish($scope, 'thread-1', 'message-1', $text,
            new InMemorySession([AudioServiceInterface::ENABLED_SESSION_KEY => $enabled]), 'accepted-request');
    }

    public function testAcceptsNormalizedUnicodePartWithoutNormalizingAgain(): void
    {
        $text = str_repeat('é', 2049) . ' a_b';
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(true);
        $audio->expects(self::once())->method('speech')->with($text, '', 'mp3')
            ->willReturn(new SpeechResult('mp3', 'audio/mpeg', 'mp3'));
        $stream = $this->createMock(ChatStreamPublisher::class);
        $stream->expects(self::once())->method('publish')->with('scope', 'chat.audio.ready', self::anything());
        $publisher = new ChatAudioPublisher($audio, $stream, $this->createStub(LoggerInterface::class));

        $publisher->publish('scope', 'thread', 'message', $text,
            new InMemorySession([AudioServiceInterface::ENABLED_SESSION_KEY => true]), 'request');
    }

    public function testPublishesGeneratedAudioOnTheChatStream(): void
    {
        $audioService = $this->createMock(AudioServiceInterface::class);
        $audioService->method('isAvailable')->willReturn(true);
        $audioService->expects(self::once())->method('resolveVoice')->with('fr_marie_neutral')->willReturn('voice_592');
        $audioService->expects(self::once())
            ->method('speech')
            ->with('Bonjour Claire', 'voice_592', 'mp3', null)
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
            'Bonjour Claire',
            $inMemorySession,
            'request-1',
        );
    }

    public function testProjectedVoiceAndEmotionRespectTheUnicodeInputBudget(): void
    {
        $emotion = SpeechEmotion::Apologetic;
        $text = str_repeat('é', SpeechTextSplitter::MAX_CHARS - SpeechEmotion::MAX_PREFIX_LENGTH);
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(true);
        $audio->expects(self::never())->method('resolveVoice');
        $audio->expects(self::once())->method('speech')->with($text, 'voice_3137', 'mp3', $emotion)
            ->willReturn(new SpeechResult('mp3', 'audio/mpeg', 'mp3'));
        $events = [];
        $stream = $this->createMock(ChatStreamPublisher::class);
        $stream->expects(self::exactly(2))->method('publish')->willReturnCallback(
            static function (string $scope, string $event, array $payload) use (&$events): void {
                $events[] = [$event, $payload];
            },
        );
        $publisher = new ChatAudioPublisher($audio, $stream, $this->createStub(LoggerInterface::class));
        $session = new InMemorySession([AudioServiceInterface::ENABLED_SESSION_KEY => true]);
        $publisher->publish('scope', 'thread', 'message', $text, $session, 'request',
            voice: 'voice_3137', emotion: $emotion);
        $publisher->publish('scope', 'thread', 'message', $text . 'é', $session, 'request',
            voice: 'voice_3137', emotion: $emotion);

        self::assertSame('chat.audio.ready', $events[0][0]);
        self::assertSame('chat.audio.error', $events[1][0]);
        self::assertSame('input_too_long', $events[1][1]['code']);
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
