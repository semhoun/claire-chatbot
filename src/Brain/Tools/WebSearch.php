<?php

declare(strict_types=1);

namespace App\Brain\Tools;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class WebSearch extends Tool
{
    #[\Override]
    protected string $name = 'web_search';

    #[\Override]
    protected ?string $description = <<<'EOT'
Performs a web search using the SearXNG API, ideal for general queries, news, articles, and online content.
Use this for broad information gathering, recent events, or when you need diverse web sources.
Results are returned in json format.
EOT;

    public function __construct(
        private readonly string $searxngUrl,
        private readonly ?ClientInterface $client = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(
        string $query,
        ?int $pageno = null,
        ?string $time_range = null
    ): string|ToolOutput {
        $queryParams = [
            'q' => $query,
            'format' => 'json',
            'safesearch' => 0,
        ];
        if ($pageno !== null) {
            $queryParams['pageno'] = $pageno;
        }

        if ($time_range !== null) {
            $queryParams['time_range'] = $time_range;
        }

        try {
            $client = $this->client ?? new Client(['timeout' => 15]);
            $response = $client->request('GET', $this->searxngUrl, [
                'query' => $queryParams,
            ]);
        } catch (TransferException $exception) {
            $this->logger->warning('Web request failed.', ['tool' => $this->name, 'type' => $exception::class]);

            return ToolOutput::error('Failed to search the web.');
        }

        return $response->getBody()->getContents();
    }

    #[\Override]
    /** @return array<int, ToolProperty> */
    protected function properties(): array
    {
        return [
            new ToolProperty(
                'query',
                PropertyType::STRING,
                'The search query. This is the main input for the web search',
                true
            ),
            new ToolProperty(
                'pageno',
                PropertyType::INTEGER,
                'Search page number (starts at 1)',
                false
            ),
            new ToolProperty(
                'time_range',
                PropertyType::STRING,
                'Time range of search (day, month, year)',
                false,
                ['day', 'month', 'year']
            ),
        ];
    }
}
