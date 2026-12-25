<?php

declare(strict_types=1);

namespace App\Test\Unit\Brain\Tools;

use App\Brain\Tools\WebSearch;
use App\Brain\Tools\WebUrlReader;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use NeuronAI\Tools\ToolOutput;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class WebToolsTest extends TestCase
{
    public function testInvalidAndBlockedUrlsReturnErrorsWithoutMakingRequests(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('request');
        $tool = new WebUrlReader(client: $client);

        foreach ([
            'not-a-url', 'http://127.0.0.1/', 'http://10.0.0.1/', 'http://192.168.1.1/',
            'http://localhost/', 'http://[::1]/', 'file:///etc/hosts',
        ] as $url) {
            $result = $tool($url);

            self::assertInstanceOf(ToolOutput::class, $result);
            self::assertTrue($result->isError());
            self::assertSame('Invalid or unavailable URL.', $result->getText());
        }
    }

    public function testHttpAndConnectionFailuresAreRecoverableForBothTools(): void
    {
        foreach ([
            ClientException::class => new Response(404, [], 'Internal path: /srv/private'),
            ServerException::class => new Response(503, [], 'token=secret'),
            ConnectException::class => new ConnectException('Timeout at 10.0.0.1', new Request('GET', 'https://8.8.8.8/')),
        ] as $exception => $failure) {
            foreach (['reader', 'search'] as $type) {
                $logger = $this->createMock(LoggerInterface::class);
                $logger->expects(self::once())->method('warning')->with('Web request failed.', [
                    'tool' => $type === 'reader' ? 'url_reader' : 'web_search',
                    'type' => $exception,
                ]);
                $client = new Client(['handler' => HandlerStack::create(new MockHandler([$failure]))]);
                $tool = $type === 'reader'
                    ? new WebUrlReader(client: $client, logger: $logger)
                    : new WebSearch('https://search.test/', $client, $logger);

                $result = $tool($type === 'reader' ? 'https://8.8.8.8/' : 'example');

                self::assertInstanceOf(ToolOutput::class, $result);
                self::assertTrue($result->isError());
                self::assertSame(
                    $type === 'reader' ? 'Failed to read URL.' : 'Failed to search the web.',
                    $result->getText(),
                );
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
        $client->method('request')->willThrowException(new InvalidArgumentException('Programming bug'));
        $tool = new WebUrlReader(client: $client);

        $this->expectException(InvalidArgumentException::class);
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
