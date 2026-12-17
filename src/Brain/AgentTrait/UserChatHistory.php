<?php

declare(strict_types=1);

namespace App\Brain\AgentTrait;

use App\Brain\ChatHistory\UserChatHistory as History;
use App\Brain\ChatHistory\WorkingChatHistory;
use App\Brain\Middleware\SemanticRecall;
use App\Services\Auth;
use App\Services\SemanticMemoryService;
use NeuronAI\Agent\AgentResources;
use NeuronAI\Agent\Nodes\AgentStartNode;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\RAG\Nodes\PreProcessNode;
use NeuronAI\Workflow\Node;

trait UserChatHistory
{
    protected ?History $userChatHistory = null;

    #[\Override]
    public function for(string $workflowId): static
    {
        $copy = parent::for($workflowId);
        if ($workflowId !== $this->getThreadId()) {
            if ($this->userChatHistory !== null && $copy->messageStore === $this->userChatHistory->messageStore()) {
                $copy->messageStore = null;
            }

            $copy->userChatHistory = null;
        }

        return $copy;
    }

    public function getUserChatHistory(): History
    {
        return $this->userChatHistory ??= new History(
            session: $this->session,
            pdo: $this->connection->getNativeConnection(),
            contextWindow: $this->contextWindow ?? $this->contextWindow(),
            threadId: $this->requireWorkflowId(),
        );
    }

    /** @return list<Node> */
    #[\Override]
    protected function entryNodes(): array
    {
        $nodes = parent::entryNodes();
        foreach ($nodes as $index => $node) {
            if ($node instanceof AgentStartNode) {
                $nodes[$index] = new class() extends AgentStartNode {
                    use StoppedTurnInput;
                };
            } elseif ($node instanceof PreProcessNode) {
                $nodes[$index] = new class($this->preProcessors ?? $this->preProcessors()) extends PreProcessNode {
                    use StoppedTurnInput;
                };
            }
        }

        return $nodes;
    }

    #[\Override]
    protected function messageStore(): MessageStoreInterface
    {
        return $this->getUserChatHistory()->messageStore();
    }

    #[\Override]
    protected function contextWindow(): int
    {
        return $this->settings->get('llm.openai.contextWindow');
    }

    #[\Override]
    protected function resources(): AgentResources
    {
        $resources = parent::resources();
        $provider = $resources->provider;
        $userId = (string) $this->session->get(Auth::USERID);
        $memory = $this->recallLongTermMemory();
        $recall = $this->settings->get('llm.semanticMemory.enabled', false) === true && $userId !== ''
            ? fn (string $query): string => $this->container->get(SemanticMemoryService::class)->recall(
                $userId,
                $this->requireWorkflowId(),
                $query,
                $this->settings->get('llm.semanticMemory.contextBudget', 6000),
            )
            : null;
        if ($recall !== null || $memory !== '') {
            $provider = new SemanticRecall($provider, $recall, $this->logger, $memory);
        }

        $history = $resources->history;
        if ($this->userChatHistory !== null
            && $this->resolveMessageStore() === $this->userChatHistory->messageStore()) {
            $history = new WorkingChatHistory(
                $this->userChatHistory,
                $this->requireWorkflowId(),
                $this->contextWindow ?? $this->contextWindow(),
                $this->historyTrimRatio ?? $this->historyTrimRatio(),
            );
        }

        return new AgentResources(
            $provider,
            $history,
            $resources->instructions,
            $resources->tools,
            $resources->context,
        );
    }

    protected function recallLongTermMemory(): string
    {
        return '';
    }
}
