<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Services\Session\HttpSession;
use PHPUnit\Framework\TestCase;
use Semhoun\SlimSession\Clock\SystemClock;
use Semhoun\SlimSession\SessionConfig;
use Semhoun\SlimSession\SessionManager;
use Semhoun\SlimSession\Storage\InMemorySessionStore;

final class HttpSessionTest extends TestCase
{
    public function testExpiredAbsoluteBoundIsRejected(): void
    {
        $clock = new SystemClock();
        $store = new InMemorySessionStore($clock);
        $context = new SessionManager($store, new SessionConfig('expired-bound'), $clock)->absent();
        $session = new HttpSession($context);

        $this->expectException(\Semhoun\SlimSession\Exception\InvalidSessionStateException::class);
        $this->expectExceptionMessage('The requested absolute deadline has expired.');
        $session->create(time() - 1);
    }

    public function testFreshCreationKeepsContextRevokesOriginalAndBoundsDeadlineAfterWaiting(): void
    {
        $clock = new SystemClock();
        $real = new InMemorySessionStore($clock);
        $store = $this->createStub(\Semhoun\SlimSession\Storage\SessionStore::class);
        $acquisitions = 0;
        $store->method('acquire')->willReturnCallback(
            static function (...$arguments) use ($real, &$acquisitions) {
                if (++$acquisitions === 2) {
                    sleep(1);
                }
                return $real->acquire(...$arguments);
            }
        );
        $store->method('create')->willReturnCallback($real->create(...));
        $store->method('save')->willReturnCallback($real->save(...));
        $store->method('revoke')->willReturnCallback($real->revoke(...));
        $store->method('release')->willReturnCallback($real->release(...));
        $context = new SessionManager($store, new SessionConfig('fresh'), $clock)->create();
        $session = new HttpSession($context);
        $original = $session->getId();
        $session->set('old', 'value');
        $session->getFlash()->add('notice', 'old flash');
        $before = time();
        $deadline = $before + 30;

        $session->create($deadline);

        self::assertSame($context, $session->context());
        self::assertNotSame($original, $session->getId());
        self::assertNull($real->read('fresh', $original));
        self::assertSame([], $session->all());
        self::assertFalse($session->getFlash()->has('notice'));
        self::assertGreaterThanOrEqual($before + 1, $context->record()->createdAt);
        self::assertSame($deadline, $context->record()->absoluteExpiresAt);
        $session->set('fresh', true);
        $session->saveAndClose();
        $record = $real->read('fresh', $session->getId());
        self::assertSame(['claire' => ['fresh' => true]], $record->data);
        self::assertSame($deadline, $record->absoluteExpiresAt);
    }

    public function testBoundedCreationDoesNotExtendDeadlineWhileAcquiringLease(): void
    {
        $clock = new class implements \Psr\Clock\ClockInterface {
            public int $timestamp = 1800000000;
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable()->setTimestamp($this->timestamp++);
            }
        };
        $deadline = $clock->timestamp + 60;
        $store = new InMemorySessionStore($clock);
        $config = new SessionConfig('bounded');
        $session = new HttpSession(new SessionManager($store, $config, $clock)->absent());
        $session->create($deadline);
        self::assertSame($deadline, $session->context()->record()->absoluteExpiresAt);
        $session->context()->discard();
    }

    public function testHeldFlashReferenceCannotMutateAfterClose(): void
    {
        $clock = new SystemClock();
        $store = new InMemorySessionStore($clock);
        $config = new SessionConfig('closed-flash');
        $session = new HttpSession(new SessionManager($store, $config, $clock)->create());
        $flash = $session->getFlash();
        $session->saveAndClose();
        $this->expectException(\LogicException::class);
        $flash->add('notice', 'too late');
    }

    public function testLiteralKeysNullMergingFlashesAndSecretFreeSnapshots(): void
    {
        $clock = new SystemClock();
        $store = new InMemorySessionStore($clock);
        $config = new SessionConfig('adapter-test');
        $manager = new SessionManager($store, $config, $clock);
        $session = new HttpSession($manager->absent());
        self::assertSame('', $session->getId());
        $session->create();
        $session->set('literal.key', null);
        $session->setValues(['other' => 2]);
        self::assertTrue($session->has('literal.key'));
        self::assertNull($session->get('literal.key', 'default'));
        self::assertSame('default', $session->get('literal', 'default'));
        $session->getFlash()->add('notice', 'hello');
        $session->saveAndClose();
        self::assertSame(['literal.key' => null, 'other' => 2], $session->all());
        $loaded = new HttpSession($manager->load($session->getId()));
        self::assertSame(['hello'], $loaded->getFlash()->get('notice'));
        self::assertSame([], $loaded->getFlash()->get('notice'));
        $loaded->delete('literal.key');
        $loaded->saveAndClose();
        $again = new HttpSession($manager->load($session->getId()));
        self::assertFalse($again->has('literal.key'));
        self::assertFalse($again->getFlash()->has('notice'));
        $again->saveAndClose();
        $this->expectException(\LogicException::class);
        $again->set('closed', true);
    }
}
