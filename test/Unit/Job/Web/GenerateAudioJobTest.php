<?php

declare(strict_types=1);

namespace App\Test\Unit\Job\Web;

use App\Job\Web\GenerateAudioJob;
use App\Services\Audio\AudioServiceInterface;
use App\Services\Audio\SpeechResult;
use App\Services\ChatAudioPublisher;
use App\Services\ChatStreamPublisher;
use App\Services\ChatStreamSubscriber;
use App\Services\RedisClient;
use App\Services\Settings;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class GenerateAudioJobTest extends TestCase
{
    public function testUnavailableWorkerPublishesTerminalErrorForAcceptedRequest(): void
    {
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(false);
        $audio->expects(self::never())->method('speech');
        $settings = new Settings(['redis' => ['prefix' => 'test:']]);
        $redis = $this->createMock(RedisClient::class);
        $redis->expects(self::once())->method('publish')
            ->with('test:sse:chat:' . ChatStreamSubscriber::scope('user-1', 'tab-1'),
                self::callback(static function (string $message): bool {
                    $event = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame('chat.audio.error', $event['event']);
                    self::assertSame([
                        'code' => 'audio_unavailable', 'audioRequestId' => 'accepted-request',
                        'threadId' => 'thread-1', 'sessionId' => 'tab-1', 'messageId' => 'message-1',
                        'chunkIndex' => 0, 'chunkCount' => 1,
                    ], $event['payload']);
                    return true;
                }))->willReturn(1);
        $job = new GenerateAudioJob(new ChatAudioPublisher($audio,
            new ChatStreamPublisher($redis, new ChatStreamSubscriber($settings), $settings),
            $this->createStub(LoggerInterface::class)));

        $job->handle([
            'audioRequestId' => 'accepted-request', 'sessionId' => 'tab-1',
            'threadId' => 'thread-1', 'messageId' => 'message-1', 'text' => 'Bonjour',
            'session' => [\App\Services\Auth::USERID => 'user-1',
                AudioServiceInterface::ENABLED_SESSION_KEY => true],
        ]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPublishesRequestedAudioThroughSse(bool $fails): void
    {
        $audioService = $this->createMock(AudioServiceInterface::class);
        $audioService->method('isAvailable')->willReturn(true);
        $audioService->expects(self::exactly(2))->method('resolveVoice')->with('voice-1')->willReturn('voice-1');
        $speech = $audioService->expects(self::exactly(2))
            ->method('speech')
            ->with('Bonjour', 'voice-1', 'mp3', null);
        if ($fails) {
            $speech->willThrowException(new \RuntimeException('TTS failed'));
        } else {
            $speech->willReturn(new SpeechResult('audio', 'audio/mpeg', 'mp3'));
        }

        $settings = new Settings([
            'redis' => ['prefix' => 'claire:'],
        ]);
        $redis = $this->createMock(RedisClient::class);
        $redis->expects(self::exactly(2))->method('publish')
            ->with('claire:sse:chat:' . ChatStreamSubscriber::scope('user-1', 'session-1'),
                self::callback(static function (string $message) use ($fails): bool {
                    $event = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
                    return $event['payload']['sessionId'] === 'session-1'
                        && $event['payload']['audioRequestId'] === 'request-stable'
                        && $event['payload']['chunkIndex'] === 1
                        && $event['payload']['chunkCount'] === 3
                        && $event['event'] === ($fails ? 'chat.audio.error' : 'chat.audio.ready');
                }))
            ->willReturn(1);
        $redis->method('expire')->willReturn(true);
        $chatAudioPublisher = new ChatAudioPublisher(
            $audioService,
            new ChatStreamPublisher(
                $redis,
                new ChatStreamSubscriber($settings),
                $settings,
            ),
            $this->createStub(LoggerInterface::class),
        );

        $payload = [
            'audioRequestId' => 'request-stable',
            'chunkIndex' => 1,
            'chunkCount' => 3,
            'sessionId' => 'session-1',
            'threadId' => 'thread-1',
            'messageId' => 'message-1',
            'text' => 'Bonjour',
            'session' => [
                \App\Services\Auth::USERID => 'user-1',
                AudioServiceInterface::ENABLED_SESSION_KEY => true,
                AudioServiceInterface::VOICE_SESSION_KEY => 'voice-1',
            ],
        ];
        $job = new GenerateAudioJob($chatAudioPublisher);
        $job->handle($payload);
        $job->handle(json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testOnlyPersistedJobsWithoutChunkMetadataAreNormalized(bool $legacy): void
    {
        $text = $legacy ? "# &#91;emotion=happy&#93;Bonjour\n```\n" . str_repeat('code ', 1000) . "\n```"
            : 'Bonjour[emotion=happy]&lt;b&gt; literal';
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(true);
        $audio->expects(self::once())->method('resolveVoice')->with(null)->willReturn('voice');
        $audio->expects(self::once())->method('speech')->with(
            $legacy ? 'Bonjour' : 'Bonjour &lt;b&gt; literal',
            'voice',
            'mp3',
            null,
        )
            ->willReturn(new SpeechResult('audio', 'audio/mpeg', 'mp3'));
        $stream = $this->createMock(ChatStreamPublisher::class);
        $stream->expects(self::once())->method('publish')->with(
            ChatStreamSubscriber::scope('user-1', 'tab'), 'chat.audio.ready',
            self::callback(static fn (array $event): bool => $event['chunkIndex'] === 0 && $event['chunkCount'] === 1),
        );
        $job = new GenerateAudioJob(new ChatAudioPublisher($audio, $stream, new \Psr\Log\NullLogger()));
        $payload = ['audioRequestId' => 'request-1', 'sessionId' => 'tab',
            'threadId' => 'thread', 'messageId' => 'message', 'text' => $text,
            'session' => [\App\Services\Auth::USERID => 'user-1', AudioServiceInterface::ENABLED_SESSION_KEY => true]];
        if (! $legacy) {
            $payload += ['chunkIndex' => 0, 'chunkCount' => 1];
        }

        $job->handle($payload);
    }

    public function testLegacyAndInvalidJobsFailWithoutGeneratingOrPublishingAudio(): void
    {
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->expects(self::never())->method('speech');
        $redis = $this->createMock(RedisClient::class);
        $redis->expects(self::never())->method('publish');
        $settings = new Settings([]);
        $job = new GenerateAudioJob(new ChatAudioPublisher($audio,
            new ChatStreamPublisher($redis, new ChatStreamSubscriber($settings), $settings),
            $this->createStub(LoggerInterface::class)));
        foreach ([[], ['audioRequestId' => ''], ['audioRequestId' => []], ['audioRequestId' => "id\n"]] as $payload) {
            try {
                $job->handle($payload);
                self::fail('Obsolete job was accepted');
            } catch (\App\Services\Queue\NonRetryableJobException $exception) {
                self::assertSame('Obsolete manual audio job: missing or invalid audioRequestId', $exception->getMessage());
            }
        }
    }

    #[TestWith([-1, 2])]
    #[TestWith([2, 2])]
    #[TestWith([0, 0])]
    #[TestWith(['0', 2])]
    #[TestWith([null, null])]
    public function testInvalidMetadataEmitsTerminalErrorWithoutProviderCall(mixed $index, mixed $count): void
    {
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->expects(self::never())->method('speech');
        $stream = $this->createMock(ChatStreamPublisher::class);
        $stream->expects(self::once())->method('publish')->with(
            ChatStreamSubscriber::scope('user-1', 'tab-1'), 'chat.audio.error',
            self::callback(static fn (array $event): bool => $event['code'] === 'invalid_chunk'
                && $event['audioRequestId'] === 'request-stable'
                && $event['chunkIndex'] === 0 && $event['chunkCount'] === 1),
        );
        $job = new GenerateAudioJob(new ChatAudioPublisher($audio, $stream, new \Psr\Log\NullLogger()));
        $job->handle(['audioRequestId' => 'request-stable', 'sessionId' => 'tab-1',
            'threadId' => 'thread-1', 'messageId' => 'message-1', 'text' => 'Bonjour',
            'session' => [\App\Services\Auth::USERID => 'user-1'], 'chunkIndex' => $index, 'chunkCount' => $count]);
    }
}
