<?php

declare(strict_types=1);

namespace App\Brain;

use App\Entity\RagDocument;
use App\Entity\User;
use App\Services\Auth;
use App\Services\RagServiceInterface;
use App\Services\Session\SessionInterface;
use Doctrine\ORM\EntityManagerInterface;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\RAG\Retrieval\RetrievalInterface;
use NeuronAI\RAG\VectorStore\Filter\FilterExpression;
use NeuronAI\RAG\VectorStore\SearchRequest;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

final readonly class ActiveDocumentRetrieval implements RetrievalInterface
{
    public function __construct(
        private ContainerInterface $container,
        private SessionInterface $session,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function retrieve(Message $query, ?FilterExpression $filters = null): array
    {
        if (! $query instanceof UserMessage || $query instanceof ToolResultMessage
            || $query->getMetadata('message_type') === 'out_of_context') {
            return [];
        }

        $text = $query->getMetadata('semantic_query') ?? $query->getContent();
        $userId = (string) $this->session->get(Auth::USERID);
        if ($userId === '' || ! is_string($text) || trim($text) === '') {
            return [];
        }

        try {
            $user = $this->container->get(EntityManagerInterface::class)->getRepository(User::class)->find($userId);
            if (! $user instanceof User || $user->getId() !== $userId) {
                return [];
            }

            $service = $this->container->get(RagServiceInterface::class);
            if (! array_any($service->listForUser($user), static fn (RagDocument $doc): bool =>
                $doc->isActive() && $doc->getUser()->getId() === $userId)) {
                return [];
            }

            $request = new SearchRequest($service->embedQuery($text), $filters);
            return [...$service->getActiveVectorStoreForUser($user)->search($request)];
        } catch (\Throwable $error) {
            $this->logger->warning('RAG retrieval unavailable', ['class' => $error::class]);
            return [];
        }
    }
}
