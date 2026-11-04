<?php

declare(strict_types=1);

namespace App\Brain\AgentTrait;

use NeuronAI\Agent\AgentResources;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;

/** Used by normal and RAG entry nodes, before Neuron closes incomplete turns. */
trait StoppedTurnInput
{
    /** @return list<Message> */
    protected function requestMessages(AgentStartEvent $event, AgentResources $resources): array
    {
        $messages = $resources->history->getMessages();
        $tail = $messages === [] ? null : $messages[array_key_last($messages)];
        if ($tail === null || $tail instanceof ToolCallMessage
            || $tail->getMetadata('generation_stopped') !== true) {
            return parent::requestMessages($event, $resources);
        }

        // An explicit stop is a complete boundary, not a failed turn to repair.
        // Retain Neuron's deduplication of inputs already committed to history.
        $held = array_map(static fn (Message $message): string => $message->getId(), $messages);

        return array_values(array_filter(
            $event->messages,
            static fn (Message $message): bool => ! in_array($message->getId(), $held, true),
        ));
    }
}
