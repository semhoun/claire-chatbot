<?php

declare(strict_types=1);

namespace App\Test\Unit\Job\Web;

use App\Job\Web\GenerateAudioJob;
use App\Job\Web\QueueAudioJob;
use App\Services\Audio\AudioServiceInterface;
use App\Services\Audio\SpeechEmotion;
use App\Services\Audio\SpeechEmotionResolver;
use App\Services\Audio\SpeechResult;
use App\Services\Audio\SpeechTextSplitter;
use App\Services\Auth;
use App\Services\ChatAudioPublisher;
use App\Services\ChatStreamPublisher;
use App\Services\ChatStreamSubscriber;
use App\Services\Queue\QueueDispatcherInterface;
use App\Services\Settings;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class QueueAudioJobTest extends TestCase
{
    public function testLongUnicodeQueuesIndependentNormalizedPartsWithStableRetryIdentities(): void
    {
        $text = str_repeat('é漢🙂 Bonjour. ', 1100);
        $payload = $this->payload('&#91;emotion=happy&#93; **' . $text . '**```' . str_repeat('code', 2000) . '```');
        $payload['session'][AudioServiceInterface::VOICE_SESSION_KEY] = 'voice_3137';
        $budget = SpeechTextSplitter::MAX_CHARS - SpeechEmotion::MAX_PREFIX_LENGTH;
        $parts = SpeechTextSplitter::split($payload['text'], $budget);
        self::assertGreaterThan(1, count($parts));
        $queued = $events = $spoken = [];
        $queue = $this->createMock(QueueDispatcherInterface::class);
        $queue->expects(self::exactly(count($parts) * 2))->method('dispatch')->willReturnCallback(
            static function (string $class, array $part, string $queue) use (&$queued): string {
                self::assertSame(GenerateAudioJob::class, $class);
                self::assertSame('speech', $queue);
                $queued[] = $part;
                return 'queued';
            },
        );
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn(true);
        $audio->expects(self::exactly(2))->method('resolveVoice')->with('voice_3137')->willReturn('voice_3137');
        $audio->expects(self::exactly(count($parts) * 2))->method('speech')->willReturnCallback(
            static function (
                string $text,
                string $voice,
                string $format,
                ?SpeechEmotion $emotion,
            ) use (&$spoken): SpeechResult {
                self::assertSame('voice_3137', $voice);
                self::assertSame('mp3', $format);
                self::assertSame(SpeechEmotion::Apologetic, $emotion);
                $spoken[] = $text;
                return new SpeechResult('audio', 'audio/mpeg', 'mp3');
            },
        );
        $publisher = $this->publisher($audio, $events);
        $resolver = $this->createMock(SpeechEmotionResolver::class);
        $resolver->expects(self::exactly(2))->method('isEnabledFor')->with('voice_3137')->willReturn(true);
        $resolver->expects(self::exactly(2))->method('resolve')->with(trim($text))
            ->willReturn(SpeechEmotion::Apologetic);
        $job = new QueueAudioJob($queue, new Settings(['queue' => ['defaultQueue' => 'speech']]),
            $publisher, $resolver);
        $job->handle($payload);
        self::assertSame([], $spoken, 'Coordinator must not call the speech provider');
        self::assertSame([], $events);
        self::assertSame($parts, array_column($queued, 'text'));
        self::assertSame(trim($text), implode('', array_column($queued, 'text')));
        $firstAttempt = $queued;
        $job->handle(json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($firstAttempt, array_slice($queued, count($parts)));
        $worker = new GenerateAudioJob($publisher);
        foreach ($queued as $part) {
            self::assertSame('same-request', $part['audioRequestId']);
            self::assertSame(count($parts), $part['chunkCount']);
            self::assertSame('voice_3137', $part['voice']);
            self::assertSame('apologetic', $part['emotion']);
            self::assertLessThanOrEqual($budget, mb_strlen($part['text'], 'UTF-8'));
            $worker->handle(json_decode(json_encode($part, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
        }
        self::assertSame(array_column($queued, 'text'), $spoken);
        foreach ($events as $index => $event) {
            self::assertSame('chat.audio.ready', $event['event']);
            self::assertSame($index % count($parts), $event['payload']['chunkIndex']);
            self::assertSame(count($parts), $event['payload']['chunkCount']);
            self::assertSame('same-request', $event['payload']['audioRequestId']);
            self::assertSame(ChatStreamSubscriber::scope('user-1', 'tab-1'), $event['scope']);
            self::assertArrayNotHasKey('emotion', $event['payload']);
            self::assertArrayNotHasKey('voice', $event['payload']);
        }
    }

    #[TestWith([false, true, true])]
    #[TestWith([true, false, true])]
    #[TestWith([true, true, false])]
    #[TestWith([true, true, true])]
    public function testFallbackProducesChunksWithoutEmotion(bool $available, bool $enabled, bool $eligible): void
    {
        $events = [];
        $audio = $this->createStub(AudioServiceInterface::class);
        $audio->method('isAvailable')->willReturn($available);
        $audio->method('resolveVoice')->willReturn('voice_592');
        $resolver = $this->createMock(SpeechEmotionResolver::class);
        $resolver->expects($available && $enabled ? self::once() : self::never())
            ->method('isEnabledFor')->with('voice_592')->willReturn($eligible);
        $classify = $available && $enabled && $eligible;
        $resolver->expects($classify ? self::once() : self::never())->method('resolve')->willReturn(null);
        $queue = $this->createMock(QueueDispatcherInterface::class);
        $queue->expects(self::exactly($classify ? 2 : 1))->method('dispatch')->with(
            GenerateAudioJob::class,
            self::callback(static function (array $part): bool {
                return $part['voice'] === 'voice_592'
                    && array_key_exists('emotion', $part) && $part['emotion'] === null;
            }),
        )->willReturn('queued');

        $payload = $this->payload(str_repeat('é', SpeechTextSplitter::MAX_CHARS));
        $payload['session'][AudioServiceInterface::ENABLED_SESSION_KEY] = $enabled;
        $job = new QueueAudioJob($queue, new Settings(['queue' => ['defaultQueue' => 'speech']]),
            $this->publisher($audio, $events), $resolver);
        $job->handle($payload);
        self::assertSame([], $events);
    }

    public function testPartialDispatchFailureTerminatesTheSameRequest(): void
    {
        $events = [];
        $queue = $this->createMock(QueueDispatcherInterface::class);
        $attempt = 0;
        $queue->expects(self::exactly(2))->method('dispatch')->willReturnCallback(
            static function () use (&$attempt): string {
                if (++$attempt === 2) {
                    throw new \RuntimeException('Queue unavailable');
                }
                return 'queued';
            },
        );
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->expects(self::never())->method('speech');
        $job = new QueueAudioJob($queue, new Settings(['queue' => ['defaultQueue' => 'speech']]),
            $this->publisher($audio, $events), $this->createStub(SpeechEmotionResolver::class));
        $job->handle($this->payload(str_repeat('é', 10000)));
        self::assertCount(1, $events);
        self::assertSame('chat.audio.error', $events[0]['event']);
        self::assertSame('queue_failed', $events[0]['payload']['code']);
        self::assertSame('same-request', $events[0]['payload']['audioRequestId']);
        self::assertSame(1, $events[0]['payload']['chunkIndex']);
        self::assertSame(3, $events[0]['payload']['chunkCount']);
        self::assertSame('thread-1', $events[0]['payload']['threadId']);
        self::assertSame('message-1', $events[0]['payload']['messageId']);
        self::assertSame(ChatStreamSubscriber::scope('user-1', 'tab-1'), $events[0]['scope']);
    }

    public function testEmptyAndOversizedTextFailExplicitlyWithoutQueueingPartialText(): void
    {
        $events = [];
        $queue = $this->createMock(QueueDispatcherInterface::class);
        $queue->expects(self::never())->method('dispatch');
        $audio = $this->createMock(AudioServiceInterface::class);
        $audio->expects(self::never())->method('speech');
        $resolver = $this->createMock(SpeechEmotionResolver::class);
        $resolver->expects(self::never())->method('resolve');
        $job = new QueueAudioJob($queue, new Settings([]), $this->publisher($audio, $events), $resolver);
        $job->handle($this->payload('```only code```'));
        $oversized = str_repeat('a', SpeechTextSplitter::MAX_CHARS * SpeechTextSplitter::MAX_CHUNKS + 1);
        $job->handle($this->payload($oversized));
        self::assertSame(['input_empty', 'input_too_long'], array_column(array_column($events, 'payload'), 'code'));
        foreach ($events as $event) {
            self::assertSame('same-request', $event['payload']['audioRequestId']);
            self::assertSame(0, $event['payload']['chunkIndex']);
            self::assertSame(1, $event['payload']['chunkCount']);
        }
    }

    private function payload(string $text): array
    {
        return ['sessionId' => 'tab-1', 'threadId' => 'thread-1', 'messageId' => 'message-1',
            'audioRequestId' => 'same-request', 'text' => $text,
            'session' => [Auth::USERID => 'user-1', AudioServiceInterface::ENABLED_SESSION_KEY => true]];
    }

    private function publisher(AudioServiceInterface $audio, array &$events): ChatAudioPublisher
    {
        $stream = $this->createStub(ChatStreamPublisher::class);
        $stream->method('publish')->willReturnCallback(
            static function (string $scope, string $event, array $payload) use (&$events): void {
                $events[] = compact('scope', 'event', 'payload');
            },
        );
        return new ChatAudioPublisher($audio, $stream, new NullLogger());
    }
}
