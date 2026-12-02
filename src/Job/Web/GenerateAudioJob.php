<?php

declare(strict_types=1);

namespace App\Job\Web;

use App\Brain\ChatHistory\UserChatHistory;
use App\Services\Audio\SpeechEmotion;
use App\Services\Audio\SpeechTextSplitter;
use App\Services\Auth;
use App\Services\ChatAudioPublisher;
use App\Services\ChatStreamSubscriber;
use App\Services\Queue\NonRetryableJobException;
use App\Services\Queue\QueueDoer;
use App\Services\Session\InMemorySession;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;

final readonly class GenerateAudioJob implements QueueDoer
{
    public function __construct(private ChatAudioPublisher $chatAudioPublisher)
    {
    }

    public static function make(ContainerInterface $container): self
    {
        return $container->get(self::class);
    }

    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void
    {
        $audioRequestId = $payload['audioRequestId'] ?? null;
        if (! is_string($audioRequestId)
            || preg_match(UserChatHistory::AUDIO_REQUEST_ID_PATTERN, $audioRequestId) !== 1) {
            throw new NonRetryableJobException('Obsolete manual audio job: missing or invalid audioRequestId');
        }

        $sessionId = $this->requiredString($payload, 'sessionId');
        $threadId = $this->requiredString($payload, 'threadId');
        $messageId = $this->requiredString($payload, 'messageId');
        $text = $payload['text'] ?? null;
        if (! is_string($text)) {
            throw new InvalidArgumentException('Speech text is required');
        }
        $session = $payload['session'] ?? null;
        if (! is_array($session)) {
            throw new InvalidArgumentException('Session is required');
        }
        $scope = ChatStreamSubscriber::scope((string) ($session[Auth::USERID] ?? ''), $sessionId);

        // Persisted single-file jobs predate both metadata fields.
        $chunkIndex = array_key_exists('chunkIndex', $payload) ? $payload['chunkIndex'] : 0;
        $chunkCount = array_key_exists('chunkCount', $payload) ? $payload['chunkCount'] : 1;
        if (! is_int($chunkIndex) || ! is_int($chunkCount)
            || $chunkIndex < 0 || $chunkCount < 1 || $chunkCount > SpeechTextSplitter::MAX_CHUNKS
            || $chunkIndex >= $chunkCount
            || array_key_exists('chunkIndex', $payload) !== array_key_exists('chunkCount', $payload)) {
            $this->chatAudioPublisher->publishFailure(
                $scope,
                $threadId, $messageId, $audioRequestId, 'invalid_chunk',
            );
            return;
        }

        if (! array_key_exists('chunkIndex', $payload)) {
            try {
                // Existing queued jobs contain full Markdown, unlike new normalized chunks.
                $chunks = SpeechTextSplitter::split($text);
                if (count($chunks) !== 1) {
                    throw new \LengthException('Legacy audio job exceeds its single-part limit');
                }
                $text = $chunks[0];
            } catch (\InvalidArgumentException|\LengthException $exception) {
                $code = $exception instanceof \LengthException ? 'input_too_long'
                    : (mb_check_encoding($text, 'UTF-8') ? 'input_empty' : 'invalid_input');
                $this->chatAudioPublisher->publishFailure($scope, $threadId, $messageId, $audioRequestId, $code);
                return;
            }
        }

        $voice = $payload['voice'] ?? null;
        $voice = is_string($voice) && $voice !== '' ? $voice : null;
        $emotion = $payload['emotion'] ?? null;
        $emotion = $voice !== null && is_string($emotion) ? SpeechEmotion::tryFrom($emotion) : null;

        $this->chatAudioPublisher->publish(
            $scope,
            $threadId,
            $messageId,
            $text,
            new InMemorySession($session),
            $audioRequestId,
            $chunkIndex,
            $chunkCount,
            $voice,
            $emotion,
        );
    }

    /** @param array<string, mixed> $payload */
    private function requiredString(array $payload, string $key): string
    {
        $value = trim((string) ($payload[$key] ?? ''));
        if ($value === '') {
            throw new InvalidArgumentException(sprintf('%s is required', $key));
        }

        return $value;
    }
}
