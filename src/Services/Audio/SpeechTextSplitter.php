<?php

declare(strict_types=1);

namespace App\Services\Audio;

use App\Entity\File;
use InvalidArgumentException;
use LengthException;

final class SpeechTextSplitter
{
    public const int MAX_CHARS = 4096;
    public const int MAX_CHUNKS = 256;
    public const int MAX_INPUT_BYTES = self::MAX_CHARS * self::MAX_CHUNKS * 4;

    /** @return list<string> */
    public static function split(string $text, int $maxChars = self::MAX_CHARS): array
    {
        return self::splitNormalized(self::normalize($text), $maxChars);
    }

    public static function normalize(string $text): string
    {
        if (strlen($text) > self::MAX_INPUT_BYTES) {
            throw new LengthException('Speech input exceeds the maximum raw byte size');
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Speech input must be valid UTF-8');
        }
        $text = (string) preg_replace(File::GENERATED_FILE_PATTERN, '', $text);
        $text = (string) preg_replace('/```(?:[^`]++|`(?!``))*```/s', ' ', $text);
        $text = (string) preg_replace('/\[([^]]+)]\([^)]+\)/', '$1', $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(['`', '*', '_', '#', '>', '~'], '', $text);
        $text = self::stripEmotionTags($text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            throw new InvalidArgumentException('Speech input is empty after normalization');
        }

        return $text;
    }

    public static function stripEmotionTags(string $decodedText): string
    {
        return (string) preg_replace('/\[\s*emotion\s*=[^\]]*\]/iu', ' ', $decodedText);
    }

    /** @return list<string> */
    public static function splitNormalized(string $text, int $maxChars = self::MAX_CHARS): array
    {
        if ($maxChars < 1 || $maxChars > self::MAX_CHARS) {
            throw new InvalidArgumentException('Invalid speech chunk character budget');
        }
        if (mb_strlen($text, 'UTF-8') > $maxChars * self::MAX_CHUNKS) {
            throw new LengthException('Speech input exceeds the maximum normalized length');
        }

        $chunks = [];
        while (mb_strlen($text, 'UTF-8') > $maxChars) {
            $prefix = mb_substr($text, 0, $maxChars, 'UTF-8');
            $cut = $maxChars;
            if (preg_match_all('/[.!?] /u', $prefix, $matches, PREG_OFFSET_CAPTURE) > 0) {
                $last = $matches[0][count($matches[0]) - 1];
                $boundary = mb_strlen(substr($prefix, 0, $last[1] + strlen($last[0])), 'UTF-8');
                if ($boundary >= intdiv($maxChars, 2)) {
                    $cut = $boundary;
                }
            }
            if ($cut === $maxChars) {
                $space = mb_strrpos($prefix, ' ', 0, 'UTF-8');
                if ($space !== false && $space >= intdiv($maxChars, 2)) {
                    $cut = $space + 1;
                }
            }
            $chunks[] = mb_substr($text, 0, $cut, 'UTF-8');
            $text = mb_substr($text, $cut, null, 'UTF-8');
            if (count($chunks) >= self::MAX_CHUNKS) {
                throw new LengthException('Speech input exceeds the maximum number of chunks');
            }
        }
        $chunks[] = $text;

        return $chunks;
    }
}
