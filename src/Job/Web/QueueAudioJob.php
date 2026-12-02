<?php

declare(strict_types=1);

namespace App\Job\Web;

use App\Brain\ChatHistory\UserChatHistory;
use App\Services\Audio\SpeechEmotion;
use App\Services\Audio\SpeechEmotionResolver;
use App\Services\Audio\SpeechTextSplitter;
use App\Services\Auth;
use App\Services\ChatAudioPublisher;
use App\Services\ChatStreamSubscriber;
use App\Services\Queue\NonRetryableJobException;
use App\Services\Queue\QueueDispatcherInterface;
use App\Services\Queue\QueueDoer;
use App\Services\Session\InMemorySession;
use App\Services\Settings;
use Psr\Container\ContainerInterface;

final readonly class QueueAudioJob implements QueueDoer
{
    public function __construct(
        private QueueDispatcherInterface $queueDispatcher,
        private Settings $settings,
        private ChatAudioPublisher $chatAudioPublisher,
        private SpeechEmotionResolver $speechEmotionResolver,
    ) {
    }

    public static function make(ContainerInterface $container): self
    {
        return $container->get(self::class);
    }

    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void
    {
        foreach (['sessionId', 'threadId', 'messageId', 'audioRequestId'] as $key) {
            if (! is_string($payload[$key] ?? null) || trim($payload[$key]) === '') {
                throw new NonRetryableJobException('Invalid audio coordinator identity');
            }
        }
        if (preg_match(UserChatHistory::AUDIO_REQUEST_ID_PATTERN, $payload['audioRequestId']) !== 1
            || ! is_array($payload['session'] ?? null) || ! is_string($payload['text'] ?? null)) {
            throw new NonRetryableJobException('Invalid audio coordinator payload');
        }

        $scope = ChatStreamSubscriber::scope(
            (string) ($payload['session'][Auth::USERID] ?? ''), $payload['sessionId'],
        );
        $chunkIndex = 0;
        $chunkCount = 1;
        $errorCode = 'generation_failed';
        try {
            try {
                $normalizedText = SpeechTextSplitter::normalize($payload['text']);
            } catch (\InvalidArgumentException $exception) {
                $errorCode = mb_check_encoding($payload['text'], 'UTF-8') ? 'input_empty' : 'invalid_input';
                throw $exception;
            } catch (\LengthException $exception) {
                $errorCode = 'input_too_long';
                throw $exception;
            }

            $session = new InMemorySession($payload['session']);
            $voice = $this->chatAudioPublisher->resolveVoice($session);
            $classify = $this->chatAudioPublisher->isAvailable($session)
                && $this->speechEmotionResolver->isEnabledFor($voice);
            $budget = SpeechTextSplitter::MAX_CHARS - ($classify ? SpeechEmotion::MAX_PREFIX_LENGTH : 0);
            try {
                $chunks = SpeechTextSplitter::splitNormalized($normalizedText, $budget);
            } catch (\LengthException $exception) {
                $errorCode = 'input_too_long';
                throw $exception;
            }
            $chunkCount = count($chunks);
            $emotion = $classify ? $this->speechEmotionResolver->resolve($normalizedText) : null;
            $errorCode = 'queue_failed';
            foreach ($chunks as $chunkIndex => $text) {
                $this->queueDispatcher->dispatch(GenerateAudioJob::class, [
                    'sessionId' => $payload['sessionId'],
                    'threadId' => $payload['threadId'],
                    'messageId' => $payload['messageId'],
                    'audioRequestId' => $payload['audioRequestId'],
                    'session' => $payload['session'],
                    'text' => $text,
                    'voice' => $voice,
                    'emotion' => $emotion?->value,
                    'chunkIndex' => $chunkIndex,
                    'chunkCount' => $chunkCount,
                ], (string) $this->settings->get('queue.defaultQueue'));
            }
        } catch (\Throwable) {
            // Partial enqueue is terminal. Replayed deliveries retain the same part identities.
            $this->chatAudioPublisher->publishFailure($scope, $payload['threadId'], $payload['messageId'],
                $payload['audioRequestId'], $errorCode, $chunkIndex, $chunkCount);
        }
    }
}
