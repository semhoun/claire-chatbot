<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Audio\AudioServiceInterface;
use App\Services\Audio\SpeechEmotion;
use App\Services\Audio\SpeechTextSplitter;
use App\Services\Session\SessionInterface;
use OpenTelemetry\API\Trace\Span;
use Psr\Log\LoggerInterface as Logger;
use Throwable;

final readonly class ChatAudioPublisher
{
    public function __construct(
        private AudioServiceInterface $audioService,
        private ChatStreamPublisher $chatStreamPublisher,
        private Logger $logger,
    ) {
    }

    public function isAvailable(SessionInterface $session): bool
    {
        return $this->audioService->isAvailable()
            && $session->get(AudioServiceInterface::ENABLED_SESSION_KEY, false) === true;
    }

    public function publish(
        string $sessionId,
        string $threadId,
        string $messageId,
        string $responseText,
        SessionInterface $session,
        string $audioRequestId,
        int $chunkIndex = 0,
        int $chunkCount = 1,
        ?string $voice = null,
        ?SpeechEmotion $emotion = null,
    ): void {
        $span = Span::getCurrent();
        $span->setAttributes([
            'claire.audio.request_id' => $audioRequestId,
            'claire.audio.chunk.index' => $chunkIndex,
            'claire.audio.chunk.count' => $chunkCount,
        ]);
        if ($chunkCount < 1 || $chunkCount > SpeechTextSplitter::MAX_CHUNKS
            || $chunkIndex < 0 || $chunkIndex >= $chunkCount) {
            $this->publishFailure($sessionId, $threadId, $messageId, $audioRequestId, 'invalid_chunk');
            return;
        }
        $errorCode = 'generation_failed';
        try {
            $text = $responseText;
            if (! mb_check_encoding($text, 'UTF-8')) {
                $errorCode = 'invalid_input';
                throw new \InvalidArgumentException('Speech input must be valid UTF-8');
            }
            // Older multipart jobs were normalized before chat emotion controls were filtered.
            $text = SpeechTextSplitter::stripEmotionTags($text);
            $characters = mb_strlen($text, 'UTF-8');
            $empty = trim($text) === '';
            if ($empty || $characters + strlen($emotion?->prefix() ?? '') > SpeechTextSplitter::MAX_CHARS) {
                $errorCode = $empty ? 'input_empty' : 'input_too_long';
                throw new \InvalidArgumentException('Speech input must contain 1 to 4096 characters');
            }
            $span->setAttribute('claire.audio.input.characters', $characters);
            if (! $this->isAvailable($session)) {
                $errorCode = 'audio_unavailable';
                throw new \RuntimeException('Audio is unavailable or disabled');
            }

            $speech = $this->audioService->speech(
                $text,
                $voice ?? $this->resolveVoice($session),
                'mp3',
                $emotion,
            );
            $span->setAttributes([
                'claire.audio.output.bytes' => strlen($speech->content),
                'claire.audio.mime_type' => $speech->mimeType,
            ]);
            $this->chatStreamPublisher->publish($sessionId, 'chat.audio.ready', [
                'threadId' => $threadId,
                'sessionId' => $sessionId,
                'messageId' => $messageId,
                'mimeType' => $speech->mimeType,
                'audioRequestId' => $audioRequestId,
                'chunkIndex' => $chunkIndex,
                'chunkCount' => $chunkCount,
                'audioData' => base64_encode($speech->content),
            ]);
            $span->setAttribute('claire.audio.status', 'published');
        } catch (Throwable $throwable) {
            $this->logger->error('Chat audio generation failed', [
                'audioRequestId' => $audioRequestId,
                'exception' => $throwable,
                'threadId' => $threadId,
                'messageId' => $messageId,
            ]);
            $this->publishFailure($sessionId, $threadId, $messageId, $audioRequestId,
                $errorCode, $chunkIndex, $chunkCount);
        }
    }

    public function publishFailure(
        string $sessionId,
        string $threadId,
        string $messageId,
        string $audioRequestId,
        string $code,
        int $chunkIndex = 0,
        int $chunkCount = 1,
    ): void {
        Span::getCurrent()->setAttributes([
            'claire.audio.request_id' => $audioRequestId,
            'claire.audio.chunk.index' => $chunkIndex,
            'claire.audio.chunk.count' => $chunkCount,
            'claire.audio.status' => 'failed',
            'claire.audio.error_code' => $code,
        ]);
        $this->chatStreamPublisher->publish($sessionId, 'chat.audio.error', [
            'code' => $code,
            'audioRequestId' => $audioRequestId,
            'threadId' => $threadId,
            'sessionId' => $sessionId,
            'messageId' => $messageId,
            'chunkIndex' => $chunkIndex,
            'chunkCount' => $chunkCount,
        ]);
    }

    public function resolveVoice(SessionInterface $session): string
    {
        $voice = $session->get(AudioServiceInterface::VOICE_SESSION_KEY);

        return $this->audioService->resolveVoice(is_string($voice) ? $voice : null);
    }
}
