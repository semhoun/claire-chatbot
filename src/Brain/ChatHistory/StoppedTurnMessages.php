<?php

declare(strict_types=1);

namespace App\Brain\ChatHistory;

use App\Services\GenerationStopHistoryTrimmer;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Tools\ToolCall;

final class StoppedTurnMessages
{
    /**
     * @param non-empty-list<Message> $messages
     * @param array<string, array{message: Message, archived: bool}> $stored
     *
     * @return array{non-empty-list<Message>, array<string, array{message: Message, archived: bool}>}
     */
    public static function prepare(array $messages, array $stored): array
    {
        $messages = array_map(static fn (Message $message): Message => clone $message, $messages);
        $ids = array_map(static fn (Message $message): string => $message->getId(), $messages);
        if (count(array_unique($ids)) !== count($ids)) {
            throw new \InvalidArgumentException('Duplicate stopped message identity');
        }

        self::validateTools($messages);
        foreach ($messages as $message) {
            $meta = $message->jsonSerialize()['__meta'];
            if (! array_key_exists('timestamp', $meta)) {
                $meta['timestamp'] = ($stored[$message->getId()]['message'] ?? null)
                    ?->getMetadata('timestamp') ?? gmdate(DATE_ATOM);
            }

            unset($meta[UserChatHistory::AUDIO_REQUEST_ID_METADATA], $meta[UserChatHistory::MESSAGE_ID_METADATA]);
            $message->setMetadata($meta);
        }

        array_last($messages)->addMetadata('generation_stopped', true);
        $cutoff = array_search($ids[0], array_keys($stored), true);
        $prefix = $cutoff === false ? $stored : array_slice($stored, 0, $cutoff, true);
        foreach ($ids as $id) {
            if (isset($prefix[$id])) {
                throw new \RuntimeException('Stopped message belongs to an earlier turn');
            }
        }

        return [$messages, $prefix];
    }

    /** @param non-empty-list<Message> $messages */
    private static function validateTools(array $messages): void
    {
        if (array_last($messages) instanceof ToolCallMessage) {
            throw new \InvalidArgumentException('Stopped history contains unanswered tool calls');
        }

        new GenerationStopHistoryTrimmer()->trim($messages, PHP_INT_MAX);
        $callId = static fn (ToolCall $call): ?string => $call->getCallId();
        foreach ($messages as $index => $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }

            $calls = $messages[$index - 1]->getToolCalls();
            $results = $message->getToolCalls();
            if (array_map($callId, $calls) !== array_map($callId, $results)
                || array_any($results, static fn (ToolCall $call): bool => ! $call->hasResult())) {
                throw new \InvalidArgumentException('Stopped history contains incomplete tool results');
            }
        }
    }
}
