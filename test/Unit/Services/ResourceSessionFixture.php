<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Services\Auth;
use App\Services\Session\HttpSession;
use Psr\Clock\ClockInterface;
use Semhoun\SlimSession\Jwt\JwtService;
use Semhoun\SlimSession\Lease;
use Semhoun\SlimSession\Random\SecureRandom;
use Semhoun\SlimSession\SessionConfig;
use Semhoun\SlimSession\SessionContext;
use Semhoun\SlimSession\SessionRecord;
use Semhoun\SlimSession\Storage\SessionStore;

trait ResourceSessionFixture
{
    private function clock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable { return new \DateTimeImmutable(); }
        };
    }

    private function sessionJwt(): JwtService
    {
        return new JwtService($this->clock(), 'test', 'http-v2', ['test' => str_repeat('s', 32)], 'test');
    }

    private function httpSession(?SessionStore $store = null, array $values = [], int $lifetime = 3600): HttpSession
    {
        $store ??= $this->createStub(SessionStore::class);
        $record = new SessionRecord('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 1,
            ['claire' => $values + [Auth::USERID => 'user-1', Auth::AUTHENTICATED => true]], [],
            time(), time(), time() + $lifetime, time() + $lifetime, str_repeat('c', 64), str_repeat('d', 64));
        return new HttpSession(new SessionContext($store, new SessionConfig('test'), $this->clock(),
            new SecureRandom(), $record, new Lease('test', $record->id, 'owner', microtime(true) + 30)));
    }
}
