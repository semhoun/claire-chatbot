<?php

declare(strict_types=1);

namespace App\Services;

use App\Entity\File;
use App\Enums\TelegramAction;
use App\Services\Audio\AudioServiceInterface;
use App\Services\Audio\SpeechEmotion;
use App\Services\Audio\SpeechEmotionResolver;
use App\Services\Audio\SpeechTextSplitter;
use Generator;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\TelegramBotApi;
use Phptg\BotApi\Type\Audio;
use Phptg\BotApi\Type\InputFile;
use Phptg\BotApi\Type\Voice;
use Psr\Log\LoggerInterface as Logger;
use RuntimeException;
use Throwable;

final readonly class TelegramAudioService
{
    private const int MAX_WORDS = 300;

    public function __construct(
        private TelegramBotApi $telegramBotApi,
        private AudioServiceInterface $audioService,
        private Logger $logger,
        private SpeechEmotionResolver $speechEmotionResolver,
    ) {
    }

    public function transcribe(Voice|Audio $audio): string
    {
        $this->assertAllowedSize($audio->fileSize);

        $file = $this->telegramBotApi->getFile(fileId: $audio->fileId);
        if ($file instanceof FailResult) {
            throw new RuntimeException('Telegram could not resolve the audio file');
        }

        $this->assertAllowedSize($file->fileSize);

        $content = $this->telegramBotApi->downloadFile($file)->getBody();
        $this->assertAllowedSize(strlen($content));
        $transcription = $this->audioService->transcribe(
            $content,
            $this->filename($audio),
            $audio->mimeType ?? 'audio/ogg',
        );
        $text = trim((string) ($transcription['text'] ?? ''));
        if ($text === '') {
            throw new RuntimeException('The voice transcription is empty');
        }

        return $text;
    }

    /**
     * @param (callable(string, callable(): void): void)|null $checkpoint
     * @param (callable(callable(bool): array{voice: string, emotion: ?string, maxChars: ?int}): array)|null $voicePlan
     */
    public function sendResponse(
        int $telegramChatId,
        string $responseText,
        ?string $preferredVoice,
        ?callable $checkpoint = null,
        ?callable $voicePlan = null,
    ): void {
        $text = $this->normalizeSpeechText($responseText);
        if ($text === '') {
            return;
        }

        $checkpoint ??= static function (string $step, callable $send): void {
            $send();
        };
        $prepare = function (bool $historical) use ($preferredVoice, $text): array {
            $voice = $this->audioService->resolveVoice($preferredVoice);
            $classify = ! $historical && $this->audioService->isAvailable()
                && $this->speechEmotionResolver->isEnabledFor($voice);

            return [
                'voice' => $voice,
                'emotion' => $classify ? $this->speechEmotionResolver->resolve($text)?->value : null,
                'maxChars' => $historical ? null : SpeechTextSplitter::MAX_CHARS
                    - ($classify ? SpeechEmotion::MAX_PREFIX_LENGTH : 0),
            ];
        };

        try {
            $plan = $voicePlan === null ? $prepare(false) : $voicePlan($prepare);
            $emotion = $plan['emotion'] === null ? null : SpeechEmotion::tryFrom($plan['emotion']);
            $send = function (string $chunk) use ($telegramChatId, $plan, $emotion): void {
                $this->telegramBotApi->sendChatAction($telegramChatId, TelegramAction::VOICE->value);
                $speech = $this->audioService->speech($chunk, $plan['voice'], 'opus', $emotion);
                $this->sendVoice($telegramChatId, $speech->content);
            };

            if ($plan['maxChars'] === null) {
                $this->resumeHistorical($this->normalizeSpeechText($responseText, historical: true), $checkpoint, $send);
                return;
            }

            $index = 0;
            foreach ($this->splitByWords($text) as $group) {
                foreach ($this->splitByCharacters($group, $plan['maxChars']) as $chunk) {
                    $checkpoint('voice:' . $index, static fn () => $send($chunk));
                    ++$index;
                }
            }
        } catch (Throwable $throwable) {
            $this->logger->error('Voice response error: ' . $throwable->getMessage(), [
                'exception' => $throwable,
            ]);
            throw $throwable;
        }
    }

    private function assertAllowedSize(?int $size): void
    {
        if ($size !== null && $size > $this->audioService->maxUploadBytes()) {
            throw new RuntimeException('The Telegram audio file is too large');
        }
    }

    private function filename(Voice|Audio $audio): string
    {
        if ($audio instanceof Audio && trim((string) $audio->fileName) !== '') {
            return (string) $audio->fileName;
        }

        return match ($audio->mimeType) {
            'audio/mpeg' => 'audio.mp3',
            'audio/mp4', 'audio/x-m4a' => 'audio.m4a',
            'audio/wav', 'audio/x-wav' => 'audio.wav',
            'audio/webm' => 'audio.webm',
            default => 'audio.ogg',
        };
    }

    private function sendVoice(int $telegramChatId, string $audio): void
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to create Telegram voice stream');
        }

        try {
            fwrite($stream, $audio);
            rewind($stream);

            $result = $this->telegramBotApi->sendVoice(
                voice: new InputFile($stream, 'claire.ogg'),
                chatId: $telegramChatId,
            );
            if ($result instanceof FailResult) {
                throw new RuntimeException('Telegram rejected the generated voice');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function normalizeSpeechText(string $text, bool $historical = false): string
    {
        $text = (string) preg_replace(File::GENERATED_FILE_PATTERN, '', $text);
        $text = (string) preg_replace('/```(?:[^`]++|`(?!``))*```/s', ' ', $text);
        $text = (string) preg_replace('/\[([^]]+)]\([^)]+\)/', '$1', $text);
        $markdown = ['`', '*', '_', '#', '>', '~'];
        if ($historical) {
            // Legacy voice:N boundaries were computed after removing Markdown before decoding entities.
            $text = str_replace($markdown, '', $text);
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return trim((string) preg_replace('/\s+/u', ' ', $text));
        }

        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $this->stripEmotionTags(str_replace($markdown, '', $text));
    }

    private function stripEmotionTags(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', SpeechTextSplitter::stripEmotionTags($text)));
    }

    /**
     * @param callable(string, callable(): void): void $checkpoint
     * @param callable(string): void $send
     */
    private function resumeHistorical(string $text, callable $checkpoint, callable $send): void
    {
        foreach ($this->splitByWords($text) as $index => $group) {
            $step = 'voice:' . $index;
            $checkpoint($step, function () use ($group, $step, $checkpoint, $send): void {
                $group = $this->stripEmotionTags($group);
                if ($group === '') {
                    return;
                }
                if (mb_strlen($group, 'UTF-8') <= SpeechTextSplitter::MAX_CHARS) {
                    $send($group);
                    return;
                }

                // A legacy ID still covers the entire group; overflow pieces need their own retry checkpoints.
                foreach ($this->splitByCharacters($group, SpeechTextSplitter::MAX_CHARS) as $index => $chunk) {
                    $checkpoint($step . ':' . $index, static fn () => $send($chunk));
                }
            });
        }
    }

    /** @return list<string> */
    private function splitByWords(string $text): array
    {
        $words = preg_split('/\s+/u', $text, flags: PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            return [$text];
        }

        return array_map(
            static fn (array $chunk): string => implode(' ', $chunk),
            array_chunk($words, self::MAX_WORDS),
        );
    }

    /** @return Generator<int, string> */
    private function splitByCharacters(string $text, int $maxChars): Generator
    {
        while (mb_strlen($text, 'UTF-8') > $maxChars) {
            $prefix = mb_substr($text, 0, $maxChars, 'UTF-8');
            $space = mb_strrpos($prefix, ' ', 0, 'UTF-8');
            $cut = $space === false ? $maxChars : $space + 1;
            yield mb_substr($text, 0, $cut, 'UTF-8');
            $text = mb_substr($text, $cut, null, 'UTF-8');
        }

        yield $text;
    }
}
