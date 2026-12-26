<?php

declare(strict_types=1);

namespace Tests\Unit\Brain\ChatHistory;

use App\Brain\ChatHistory\StoredMessageProjection;
use NeuronAI\Chat\Messages\UserMessage;
use PHPUnit\Framework\TestCase;

final class StoredMessageProjectionTest extends TestCase
{
    public function testOnlyInitialReconstructionInsertsInternalMessagesBeforeKnownNeighbours(): void
    {
        $first = new UserMessage('repeat');
        $internal = new UserMessage('internal');
        $last = new UserMessage('repeat');
        $visible = (clone $last)->addMetadata('display', true);

        $stored = StoredMessageProjection::synchronize([], [$first, $internal, $last], [$first, $visible]);
        self::assertSame([$first->getId(), $internal->getId(), $last->getId()], array_keys($stored));
        self::assertNotSame($visible, $stored[$last->getId()]['message']);

        $new = new UserMessage('internal');
        $stored = StoredMessageProjection::synchronize($stored, [$new, $last], [$last]);
        self::assertSame([$first->getId(), $internal->getId(), $last->getId(), $new->getId()], array_keys($stored));
        self::assertSame([true, true, false, false], array_column($stored, 'archived'));
        self::assertTrue($stored[$last->getId()]['message']->getMetadata('display'));
    }
}
