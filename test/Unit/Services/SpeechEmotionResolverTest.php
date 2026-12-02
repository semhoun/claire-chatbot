<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Services\Audio\SpeechEmotion;
use App\Services\Audio\SpeechEmotionResolver;
use App\Services\Audio\SpeechTextSplitter;
use App\Services\Settings;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Psr7\Request;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\HttpClient\HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class SpeechEmotionResolverTest extends TestCase
{
    public function testSendsOnlyABoundedExcerptAndAClassificationInstruction(): void
    {
        $text = SpeechTextSplitter::normalize('**Bonjour** &#91;emotion=sad&#93; ' . str_repeat('é', 4096));
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::once())->method('request')->willReturnCallback(
            static function (HttpRequest $request) use ($text): HttpResponse {
                self::assertSame('https://llm.test/v1/chat/completions', $request->uri);
                self::assertSame('Bearer test', $request->headers['Authorization']);
                self::assertSame('claire-mini', $request->body['model']);
                self::assertSame(256, $request->body['max_tokens']);
                self::assertArrayNotHasKey('reasoning_effort', $request->body);
                self::assertFalse($request->body['stream']);
                self::assertArrayNotHasKey('tools', $request->body);
                self::assertSame(['system', 'user'], array_column($request->body['messages'], 'role'));
                $excerpt = $request->body['messages'][1]['content'];
                self::assertSame(mb_substr($text, 0, 4096, 'UTF-8'), $excerpt);
                self::assertStringStartsWith('Bonjour é', $excerpt);
                self::assertSame(4096, mb_strlen($excerpt, 'UTF-8'));

                return new HttpResponse(200, '{"choices":[{"finish_reason":"stop","message":{"content":"warm\n"}}]}');
            },
        );

        $resolver = new SpeechEmotionResolver(
            $this->settings(), new NullLogger(), $http,
        );
        self::assertTrue($resolver->isEnabledFor('voice_3137'));
        self::assertFalse($resolver->isEnabledFor('fr_marie_neutral'));
        self::assertFalse($resolver->isEnabledFor('unvalidated-voice'));
        self::assertSame(SpeechEmotion::Warm, $resolver->resolve($text));
    }

    public static function fallbackCases(): iterable
    {
        yield 'neutral' => ['neutral', 'neutral'];
        yield 'unrecognized' => ['angry', 'invalid_output'];
        yield 'prose' => ['happy because...', 'invalid_output'];
        yield 'uppercase' => ['HAPPY', 'invalid_output'];
        yield 'non-string' => [['happy'], 'invalid_output'];
        yield 'reasoning consumed all tokens' => [null, 'output_truncated', 'length'];
        yield 'truncated after an allowed word' => ['calm', 'output_truncated', 'length'];
        yield 'timeout' => [new ConnectTimeoutException('redacted', new Request('POST', '/')), 'timeout'];
        yield 'error' => [new \RuntimeException('redacted'), 'error'];
    }

    #[DataProvider('fallbackCases')]
    public function testFallbackDoesNotLogInputOrRawOutput(
        mixed $result,
        string $outcome,
        string $finishReason = 'stop',
    ): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::once())->method('request')->willReturnCallback(
            static function (HttpRequest $request) use ($result, $finishReason): HttpResponse {
                self::assertSame('claire-mini', $request->body['model']);
                if ($result instanceof \Throwable) {
                    throw $result;
                }

                return new HttpResponse(200, json_encode([
                    'choices' => [['finish_reason' => $finishReason, 'message' => ['content' => $result]]],
                ], JSON_THROW_ON_ERROR));
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('debug')->with('Speech emotion resolution', self::callback(
            static fn (array $context): bool => array_keys($context) === ['outcome', 'duration_ms']
                && $context['outcome'] === $outcome && $context['duration_ms'] >= 0,
        ));

        self::assertNull((new SpeechEmotionResolver($this->settings(), $logger, $http))->resolve('Private input'));
    }

    public function testDisabledAndUnsupportedModelDoNotRequireNetwork(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::never())->method('request');
        $disabled = new SpeechEmotionResolver($this->settings(enabled: false), new NullLogger(), $http);
        self::assertFalse($disabled->isEnabledFor('voice_592'));
        self::assertNull($disabled->resolve('Bonjour'));

        $override = new SpeechEmotionResolver(
            $this->settings(model: 'voxtral-mini-tts-latest'), new NullLogger(), $http,
        );
        self::assertFalse($override->isEnabledFor('voice_592'));
    }

    public function testMissingMiniModelSkipsTheRequest(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::never())->method('request');
        $resolver = new SpeechEmotionResolver($this->settings(['modelMini' => null]), new NullLogger(), $http);
        self::assertNull($resolver->resolve('Bonjour'));
    }

    private function settings(array $overrides = [], bool $enabled = true, string $model = 'voxtral-mini-tts-3-0'): Settings
    {
        return new Settings([
            'audio' => ['chatEmotionEnabled' => $enabled, 'speechModel' => $model],
            'llm' => ['openai' => $overrides + [
                'baseUri' => 'https://llm.test/v1/', 'key' => 'test', 'modelMini' => 'claire-mini',
            ]],
        ]);
    }
}
