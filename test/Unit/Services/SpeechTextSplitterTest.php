<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Services\Audio\SpeechEmotion;
use App\Services\Audio\SpeechTextSplitter;
use PHPUnit\Framework\TestCase;

final class SpeechTextSplitterTest extends TestCase
{
    public function testShortInputIsNormalizedBeforeSplitting(): void
    {
        self::assertSame(['Hello world. Read this.'], SpeechTextSplitter::split(
            "# Hello **world**.\n\n[Read this](https://example.test).\n```php\nsecret code\n```"
        ));
    }

    public function testUnicodeAndWordsArePreservedAcrossChunkBoundaries(): void
    {
        $text = trim(str_repeat('Éléphant très heureux. ', 600));

        $chunks = SpeechTextSplitter::split($text);

        self::assertGreaterThan(1, count($chunks));
        self::assertSame($text, implode('', $chunks));
        foreach ($chunks as $chunk) {
            self::assertTrue(mb_check_encoding($chunk, 'UTF-8'));
            self::assertLessThanOrEqual(4096, mb_strlen($chunk, 'UTF-8'));
            self::assertNotSame('', trim($chunk));
        }
    }

    public function testLongCodeBlockIsRemovedBeforeComputingChunks(): void
    {
        $text = "Introduction.\n```\n" . str_repeat('code ', 3000) . "\n```\nConclusion.";

        self::assertSame(['Introduction. Conclusion.'], SpeechTextSplitter::split($text));
    }

    public function testSentenceBoundaryIsPreferredOverACloserWordBoundary(): void
    {
        $sentence = str_repeat('a', 2998) . '. ';
        $text = $sentence . str_repeat('word ', 1200);

        $chunks = SpeechTextSplitter::split($text);

        self::assertSame($sentence, $chunks[0]);
        self::assertSame(trim($text), implode('', $chunks));
    }

    public function testUnbrokenWordsAndExactLimitDoNotLoseCharacters(): void
    {
        foreach ([4096, 4097, 8192, 8193] as $length) {
            $text = str_repeat('é', $length);
            $chunks = SpeechTextSplitter::split($text);
            self::assertSame((int) ceil($length / 4096), count($chunks));
            self::assertSame($text, implode('', $chunks));
        }
    }

    public function testEmptyNormalizedTextIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SpeechTextSplitter::split("```\nonly code\n```");
    }

    public function testEncodedControlsAreRemovedAndTheFullUtf8TextFitsWithAPrefix(): void
    {
        $budget = SpeechTextSplitter::MAX_CHARS - SpeechEmotion::MAX_PREFIX_LENGTH;
        $text = str_repeat('é', 4096);
        $chunks = SpeechTextSplitter::split('&#91;emotion&#61;sad&#93; [EMOTION = warm] ' . $text, $budget);
        self::assertSame($text, implode('', $chunks));
        self::assertCount(2, $chunks);
        self::assertSame(4096, mb_strlen(SpeechEmotion::Apologetic->prefix() . $chunks[0], 'UTF-8'));
        foreach (SpeechEmotion::cases() as $emotion) {
            self::assertLessThanOrEqual(SpeechEmotion::MAX_PREFIX_LENGTH, strlen($emotion->prefix()));
        }
    }

    public function testInvalidUtf8IsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SpeechTextSplitter::split("invalid\xFF");
    }

    public function testRawSizeGuardRunsBeforeUtf8ValidationOrNormalization(): void
    {
        $this->expectException(\LengthException::class);
        $this->expectExceptionMessage('maximum raw byte size');
        SpeechTextSplitter::split(str_repeat("\xFF", SpeechTextSplitter::MAX_INPUT_BYTES + 1));
    }

    public function testJobFanOutIsBounded(): void
    {
        $this->expectException(\LengthException::class);
        SpeechTextSplitter::split(str_repeat('a', SpeechTextSplitter::MAX_CHARS * SpeechTextSplitter::MAX_CHUNKS + 1));
    }
}
