<?php

declare(strict_types=1);

namespace App\Test\Unit\Brain\Tools;

use App\Brain\Tools\WebSearch;
use App\Brain\Tools\WebUrlReader;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use NeuronAI\Tools\ToolOutput;
use PHPUnit\Framework\TestCase;

final class WebToolsTest extends TestCase
{
    public function testInvalidAndBlockedUrlsReturnErrorsWithoutMakingRequests(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('request');
        $tool = new WebUrlReader(client: $client);

        foreach (['not-a-url', 'http://127.0.0.1/', 'http://10.0.0.1/', 'http://192.168.1.1/'] as $url) {
            $result = $tool($url);

            self::assertInstanceOf(ToolOutput::class, $result);
            self::assertTrue($result->isError());
            self::assertStringContainsString(
                $url === 'not-a-url' ? 'Invalid URL' : 'SSRF protection',
                $result->getText(),
            );
        }
    }

    public function testHttpAndConnectionFailuresAreRecoverableForBothTools(): void
    {
        foreach ([
            new Response(404, [], 'Not found'),
            new Response(503, [], 'Unavailable'),
            new ConnectException('Connection timed out', new Request('GET', 'https://8.8.8.8/')),
        ] as $failure) {
            foreach (['reader', 'search'] as $type) {
                $client = new Client(['handler' => HandlerStack::create(new MockHandler([$failure]))]);
                $tool = $type === 'reader'
                    ? new WebUrlReader(client: $client)
                    : new WebSearch('https://search.test/', $client);

                $result = $tool($type === 'reader' ? 'https://8.8.8.8/' : 'example');

                self::assertInstanceOf(ToolOutput::class, $result);
                self::assertTrue($result->isError());
                self::assertStringContainsString('Failed to ', $result->getText());
            }
        }
    }

    public function testReaderStillConvertsLinksAndTruncatesSuccessfulContent(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], '<p><a href="relative">Example</a></p>'),
            new Response(200, [], '<p><a href="relative">Example</a></p>'),
        ]))]);
        $result = new WebUrlReader(client: $client)('https://8.8.8.8/path/page');

        self::assertIsString($result);
        self::assertStringContainsString('[Example](https://8.8.8.8/path/relative)', $result);
        self::assertSame(substr($result, 0, 30), new WebUrlReader('30', $client)('https://8.8.8.8/path/page'));
    }

    public function testSearchStillPassesQueryParametersAndReturnsJson(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())->method('request')->with('GET', 'https://search.test/', [
            'query' => ['q' => 'example', 'format' => 'json', 'safesearch' => 0, 'pageno' => 2, 'time_range' => 'day'],
        ])->willReturn(new Response(200, [], '{"results":[]}'));

        self::assertSame('{"results":[]}', new WebSearch('https://search.test/', $client)('example', 2, 'day'));
    }

    public function testReaderDoesNotHideUnexpectedProgrammingExceptions(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('request')->willThrowException(new \LogicException('Programming bug'));
        $tool = new WebUrlReader(client: $client);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Programming bug');
        $tool('https://8.8.8.8/');
    }

    public function testSearchDoesNotHideUnexpectedProgrammingErrors(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('request')->willThrowException(new \TypeError('Programming bug'));
        $tool = new WebSearch('https://search.test/', $client);

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Programming bug');
        $tool('example');
    }
}
