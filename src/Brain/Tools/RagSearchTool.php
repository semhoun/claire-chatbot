<?php

declare(strict_types=1);

namespace App\Brain\Tools;

use App\Entity\User;
use App\Services\Auth;
use App\Services\RagServiceInterface;
use App\Services\Session\SessionInterface;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use NeuronAI\Exceptions\HttpException;
use NeuronAI\Exceptions\ProviderException;
use NeuronAI\Exceptions\VectorStoreException;
use NeuronAI\RAG\Document;
use NeuronAI\RAG\VectorStore\SearchRequest;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;
use Psr\Log\LoggerInterface;

class RagSearchTool extends Tool
{
    #[\Override]
    protected string $name = 'rag_search';

    #[\Override]
    protected ?string $description = <<<'EOT'
Search through the user's active RAG documents to find relevant information.
Use this tool when the user asks a question that may be answered by the documents they have indexed (uploaded files, pasted text, or URLs).
The tool returns the most relevant excerpts from the active documents.
EOT;

    public function __construct(
        private readonly RagServiceInterface $ragService,
        private readonly EntityManagerInterface $entityManager,
        private readonly SessionInterface $session,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(string $query): string|ToolOutput
    {
        try {
            $user = $this->currentUser();
            if (! $user instanceof \App\Entity\User) {
                return ToolOutput::error('No authenticated user.');
            }

            $documents = $this->ragService->listForUser($user);
            $activeDocuments = array_filter($documents, static fn (\App\Entity\RagDocument $ragDocument): bool => $ragDocument->isActive());
            if ($activeDocuments === []) {
                return json_encode([
                    'status' => 'info',
                    'message' => 'No active RAG documents.',
                    'results' => [],
                ], JSON_THROW_ON_ERROR);
            }

            $store = $this->ragService->getActiveVectorStoreForUser($user);
            $embedding = $this->ragService->embedQuery($query);
            $results = $store->search(new SearchRequest($embedding));

            $excerpts = [];
            foreach ($results as $result) {
                if (! $result instanceof Document) {
                    continue;
                }

                $excerpts[] = [
                    'source' => $result->getSourceName(),
                    'content' => $result->getContent(),
                    'score' => $result->getScore(),
                ];
            }

            return json_encode([
                'status' => 'success',
                'results' => $excerpts,
            ], JSON_THROW_ON_ERROR);
        } catch (\RuntimeException|HttpException|ProviderException|VectorStoreException|JsonException $exception) {
            $this->logger->error('RAG search failed', [
                'exceptionClass' => $exception::class,
            ]);

            return ToolOutput::error('RAG search failed.');
        }
    }

    /** @return list<ToolProperty> */
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'query',
                type: \NeuronAI\Tools\PropertyType::STRING,
                description: 'The search query to find relevant document excerpts.',
                required: true,
            ),
        ];
    }

    private function currentUser(): ?User
    {
        $userId = (string) $this->session->get(Auth::USERID);
        if ($userId === '') {
            return null;
        }

        return $this->entityManager->getRepository(User::class)->find($userId);
    }
}
