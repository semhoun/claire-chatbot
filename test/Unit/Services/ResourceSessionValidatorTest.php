<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

require_once __DIR__ . '/ResourceSessionFixture.php';

use App\Services\Auth;
use App\Services\JwtTokenService;
use App\Services\RedisClient;
use App\Services\RememberSession;
use App\Services\ResourceSessionValidator;
use App\Services\Settings;
use PHPUnit\Framework\TestCase;
use Semhoun\SlimSession\SessionConfig;
use Semhoun\SlimSession\SessionRecord;
use Semhoun\SlimSession\Storage\SessionStore;

final class ResourceSessionValidatorTest extends TestCase
{
    use ResourceSessionFixture;

    public function testSignedHeaderRequiresMatchingServerSecretAndStrictBearer(): void
    {
        $session = $this->httpSession();
        $record = $session->context()->record();
        $store = $this->createMock(SessionStore::class);
        $store->expects(self::never())->method('acquire');
        $store->expects(self::exactly(5))->method('read')->with('test', $record->id)->willReturn($record);
        $validator = $this->validator($store);
        $jwt = $this->sessionJwt();
        $valid = $jwt->issue($record->id, time() + 60, $record->verificationSecret);
        self::assertNull($validator->header($valid));
        self::assertNull($validator->header('Bearer ' . $jwt->issue($record->id, time() + 60, str_repeat('e', 64))));
        self::assertSame($record->id, $validator->header('Bearer ' . $valid)['authSessionId']);
        self::assertSame('user-1', $validator->header('Bearer ' . $valid)['userId']);
    }

    public function testCapabilityAndLegacyCredentialsCannotBecomeGeneralSessions(): void
    {
        $store = $this->createMock(SessionStore::class);
        $store->expects(self::never())->method('read');
        $validator = $this->validator($store);
        $tokens = new JwtTokenService($this->settings());
        $capability = $tokens->generateFileToken($this->httpSession(), 'file-1', time() + 60);
        self::assertNull($validator->header('Bearer ' . $capability));
        self::assertFalse(method_exists($tokens, 'generateSessionToken'));
        self::assertFalse(method_exists($tokens, 'parseSessionToken'));
        self::assertFalse(method_exists($tokens, 'generateMiniToken'));
    }

    public function testLiveReadRejectsMissingExpiredAnonymousAndForeignSessionsWithoutLeases(): void
    {
        $session = $this->httpSession();
        $record = $session->context()->record();
        $current = $record;
        // A mutable callback lets a previously accepted capability observe revocation.
        $store = $this->createMock(SessionStore::class);
        $store->expects(self::never())->method('acquire');
        $store->method('read')->willReturnCallback(static function () use (&$current) { return $current; });
        $validator = $this->validator($store);
        $identity = ['authSessionId' => $record->id, 'userId' => 'user-1'];
        self::assertTrue($validator->validate($identity));
        self::assertFalse($validator->validate(['authSessionId' => $record->id, 'userId' => 'other']));
        $current = null;
        self::assertFalse($validator->validate($identity));
        foreach ([['claire' => [Auth::USERID => 'user-1', Auth::AUTHENTICATED => false]], $record->data] as $data) {
            $current = new SessionRecord($record->id, 1, $data, [], time() - 100, time() - 100,
                $data === $record->data ? time() - 1 : time() + 60,
                time() + 60, $record->csrfToken, $record->verificationSecret);
            self::assertFalse($validator->validate($identity));
        }
    }

    public function testMintExpiryIsBoundedByAdmissionServerAndRemember(): void
    {
        $tokens = new JwtTokenService($this->settings());
        foreach ([20, 600] as $admission) {
            $session = $this->httpSession(lifetime: 500);
            $token = $tokens->generateFileToken($session, 'file-1', time() + $admission);
            self::assertLessThanOrEqual(time() + min(300, $admission), $tokens->parseFileToken($token)['expiresAt']);
        }
        $session = $this->httpSession(lifetime: 10);
        $token = $tokens->generateFileToken($session, 'file-1', time() + 1000);
        self::assertLessThanOrEqual(time() + 10, $tokens->parseFileToken($token)['expiresAt']);
        $session = $this->httpSession(values: [RememberSession::ID => str_repeat('a', 64),
            RememberSession::EXPIRES => time() + 5]);
        $token = $tokens->generateStreamToken($session, 'thread-1', 'tab-1', time() + 1000);
        self::assertLessThanOrEqual(time() + 5, $tokens->parseStreamToken($token)['expiresAt']);
    }

    public function testStoreFailurePropagatesRatherThanFallingBackToSignature(): void
    {
        $record = $this->httpSession()->context()->record();
        $store = $this->createMock(SessionStore::class);
        $store->expects(self::once())->method('read')->willThrowException(new \RuntimeException('Store unavailable'));
        $this->expectException(\RuntimeException::class);
        $this->validator($store)->header('Bearer ' . $this->sessionJwt()->issue($record->id,
            time() + 60, $record->verificationSecret));
    }

    private function settings(): Settings
    {
        return new Settings(['session' => ['jwt' => ['secret' => str_repeat('s', 32)]]]);
    }

    private function validator(SessionStore $store): ResourceSessionValidator
    {
        return new ResourceSessionValidator($store, new SessionConfig('test'), $this->sessionJwt(),
            new RememberSession($this->createStub(RedisClient::class), $this->settings()), $this->clock());
    }
}
