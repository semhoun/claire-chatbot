<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Session\SessionInterface;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use JsonException;
use OpenTelemetry\API\Trace\Span;
use Lcobucci\Clock\SystemClock;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Ecdsa\Sha256 as EcdsaSha256;
use Lcobucci\JWT\Signer\Ecdsa\Sha384 as EcdsaSha384;
use Lcobucci\JWT\Signer\Ecdsa\Sha512 as EcdsaSha512;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256 as RsaSha256;
use Lcobucci\JWT\Signer\Rsa\Sha384 as RsaSha384;
use Lcobucci\JWT\Signer\Rsa\Sha512 as RsaSha512;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use League\OAuth2\Client\OptionProvider\HttpBasicAuthOptionProvider;
use League\OAuth2\Client\OptionProvider\PostAuthOptionProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\GenericProvider;
use Psr\Log\LoggerInterface as Logger;
use Throwable;

final class OidcClient
{
    /** @var array<string, mixed> */
    private array $discovery;

    /** @var array<string, mixed> */
    private array $jwks;

    private readonly GenericProvider $genericProvider;

    private readonly string $redirectUri;

    private readonly string $tokenAuthMethod;

    /** @var array<int, string> */
    private readonly array $scopes;

    public function __construct(
        private readonly Logger $logger,
        private readonly Settings $settings,
        private readonly ClientInterface $httpClient = new Client(['timeout' => 5.0, 'allow_redirects' => false]),
    ) {
        $wellKnownUrl = $this->settings->get('oidc.well_known_url');
        $clientId = $this->settings->get('oidc.client_id');

        $this->scopes = $this->settings->get('oidc.scopes');
        $this->redirectUri = $this->settings->get('base_url') . '/auth/callback';

        $this->discovery = $this->fetchDiscovery($wellKnownUrl);
        $this->jwks = $this->fetchJwks($this->discovery['jwks_uri'] ?? '');
        $this->tokenAuthMethod = $this->detectAuthMethod();
        $this->genericProvider = $this->createGenericProvider($clientId);
    }

    public function adminConfigured(): bool
    {
        return trim((string) $this->settings->get('oidc.admin_group', '')) !== '';
    }

    public function getAuthorizationUrl(SessionInterface $session, bool $reauth = false, bool $silent = false): string
    {
        if (parse_url($this->redirectUri, PHP_URL_SCHEME) !== 'https') {
            throw new \RuntimeException('Browser OIDC requires an HTTPS callback, including in development.');
        }

        $options = [];
        $options['scope'] = $this->scopes;
        if ($silent) {
            $options['prompt'] = 'none';
        } elseif ($reauth) {
            $options['prompt'] = 'login';
        }
        $authUrl = $this->genericProvider->getAuthorizationUrl($options);
        $state = $this->genericProvider->getState();
        $session->set('oidc_state', $state);
        $session->set('oidc_state_expires', time() + OidcTransaction::TTL);
        return $authUrl;
    }

    /**
     * @return array{logged:bool,id?:string,data?:array<string,mixed>,token_type?:string,reason?:string}
     */
    public function resolveUserFromSsoToken(
        string $ssoToken,
        ?string $tokenType = null
    ): array {
        $normalizedType = $tokenType === null
            ? null
            : strtolower(trim($tokenType));

        if ($normalizedType === 'access_token') {
            return $this->resolveFromAccessToken($ssoToken);
        }

        if ($normalizedType === 'id_token') {
            return $this->resolveFromIdToken($ssoToken);
        }

        if ($normalizedType !== null) {
            return ['logged' => false, 'token_type' => 'unknown', 'reason' => 'invalid_sso_token_type'];
        }

        if ($this->looksLikeJwt($ssoToken)) {
            return $this->resolveFromIdToken($ssoToken);
        }

        return ['logged' => false, 'token_type' => 'unknown', 'reason' => 'explicit_access_token_type_required'];
    }

    /**
     * @param array<string, mixed> $queryParams
     *
     * @return array{logged:bool,id?:string,data?:array<string,mixed>,adminExpiresAt?:?int,error?:string,error_description?:string}
     */
    public function handleCallback(SessionInterface $session, array $queryParams): array
    {
        try {
            $validationResult = $this->validateCallback($session, $queryParams);
            if ($validationResult !== null) {
                Span::getCurrent()->setAttribute('claire.auth.callback.reason',
                    isset($validationResult['error']) ? 'provider_error' : 'invalid_callback');
                return $validationResult;
            }

            $accessToken = $this->fetchAccessToken($queryParams['code']);
            if ($accessToken === null) {
                Span::getCurrent()->setAttribute('claire.auth.callback.reason', 'exchange_failed');
                return ['logged' => false];
            }

            if ($accessToken->hasExpired()) {
                Span::getCurrent()->setAttribute('claire.auth.callback.reason', 'access_token_expired');
                return ['logged' => false];
            }

            $idToken = $accessToken->getValues()['id_token'] ?? null;
            if ($idToken === null) {
                Span::getCurrent()->setAttribute('claire.auth.callback.reason', 'id_token_missing');
                return ['logged' => false];
            }

            $parser = new Parser(new JoseEncoder());
            $token = $parser->parse($idToken);

            if (! $token instanceof UnencryptedToken || ! $this->validateToken($token)) {
                Span::getCurrent()->setAttribute('claire.auth.callback.reason', 'id_token_invalid');
                return ['logged' => false];
            }

            $tokenInfo = $token->claims()->all();
            if (! is_string($tokenInfo['sub'] ?? null) || $tokenInfo['sub'] === '') {
                Span::getCurrent()->setAttribute('claire.auth.callback.reason', 'subject_invalid');
                return ['logged' => false];
            }

            $session->delete('oidc_state');

            return [
                'logged' => true,
                'id' => $tokenInfo['sub'],
                'data' => $this->normalizeUserData($tokenInfo),
                'adminExpiresAt' => $this->adminDeadline($token),
            ];
        } catch (\Exception $exception) {
            Span::getCurrent()->setAttribute('claire.auth.callback.reason', 'callback_exception');
            $this->logger->info('Error processing OIDC callback', ['type' => $exception::class]);
            return ['logged' => false];
        }
    }

    private function adminDeadline(UnencryptedToken $verified): ?int
    {
        $span = Span::getCurrent();
        $group = $this->settings->get('oidc.admin_group', '');
        $claim = $this->settings->get('oidc.groups_claim', 'groups');
        if (! is_string($group) || trim($group) === '' || ! is_string($claim) || trim($claim) === '') {
            $span->setAttribute('claire.auth.admin.reason', 'group_not_configured');
            return null;
        }

        // Preserve JSON objects: associative decoding turns {"0":"admin"} into a list.
        $payload = (new JoseEncoder())->base64UrlDecode($verified->claims()->toString());
        $claims = json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
        $groups = $claims->{$claim} ?? null;
        $present = property_exists($claims, $claim);
        $valid = is_array($groups) && array_all($groups, static fn ($value): bool => is_string($value));
        $span->setAttributes([
            'claire.auth.admin.claim_present' => $present,
            'claire.auth.admin.claim_valid' => $valid,
        ]);
        $reason = match (true) {
            ! $present => 'claim_missing',
            ! $valid => 'claim_invalid',
            ! in_array($group, $groups, true) => 'group_not_matched',
            ! is_int($claims->iat ?? null) || ! is_int($claims->exp ?? null) => 'proof_invalid',
            default => null,
        };
        if ($reason !== null) {
            $span->setAttribute('claire.auth.admin.reason', $reason);
            return null;
        }

        $deadline = min($claims->iat + 900, $claims->exp);
        if ($deadline <= time()) {
            $span->setAttribute('claire.auth.admin.reason', 'proof_expired');
            return null;
        }

        return $deadline;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchDiscovery(string $wellKnownUrl): array
    {
        $client = new Client(['timeout' => 5.0]);
        $response = $client->get($wellKnownUrl);

        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchJwks(string $jwksUri): array
    {
        if ($jwksUri === '') {
            return [];
        }

        $client = new Client(['timeout' => 5.0]);
        $response = $client->get($jwksUri);

        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function validateToken(UnencryptedToken $unencryptedToken): bool
    {
        $kid = $unencryptedToken->headers()->get('kid');
        $alg = $unencryptedToken->headers()->get('alg');

        if (! is_string($alg) || $alg === '') {
            $this->logger->error('Missing ID token algorithm');
            return false;
        }

        $signer = $this->resolveSigner($alg);
        if (! $signer instanceof \Lcobucci\JWT\Signer) {
            $this->logger->error('Unsupported ID token algorithm', ['alg' => $alg]);
            return false;
        }

        $keyData = null;
        foreach ($this->jwks['keys'] ?? [] as $key) {
            if ($key['kid'] === $kid) {
                $keyData = $key;
                break;
            }
        }

        if ($keyData === null) {
            $this->logger->error('JWK not found for kid', ['kid' => $kid]);
            return false;
        }

        $publicKey = $this->extractPublicKey($keyData, $alg);
        if ($publicKey === null) {
            $this->logger->error('Invalid JWK format for algorithm', [
                'alg' => $alg,
            ]);
            return false;
        }

        $key = InMemory::plainText($publicKey);

        $validator = new Validator();
        if (! $validator->validate($unencryptedToken, new SignedWith($signer, $key))) {
            $this->logger->info('Invalid ID token signature');
            return false;
        }

        if (! $validator->validate($unencryptedToken, new LooseValidAt(SystemClock::fromUTC()))) {
            $this->logger->info('ID token is not valid at current time');
            return false;
        }

        $expectedAudience = (string) $this->settings->get('oidc.client_id');
        if (! $this->hasExpectedAudience($unencryptedToken, $expectedAudience)) {
            $this->logger->info('Unexpected ID token audience', [
                'expected_audience' => $expectedAudience,
            ]);
            return false;
        }

        $expectedIssuer = (string) ($this->discovery['issuer'] ?? '');
        if (
            $expectedIssuer !== ''
            && $unencryptedToken->claims()->get('iss', '') !== $expectedIssuer
        ) {
            $this->logger->info('Unexpected ID token issuer', [
                'expected_issuer' => $expectedIssuer,
            ]);
            return false;
        }

        return true;
    }

    private function resolveSigner(string $alg): ?Signer
    {
        return match ($alg) {
            'RS256' => new RsaSha256(),
            'RS384' => new RsaSha384(),
            'RS512' => new RsaSha512(),
            'ES256' => new EcdsaSha256(),
            'ES384' => new EcdsaSha384(),
            'ES512' => new EcdsaSha512(),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $keyData
     */
    private function extractPublicKey(array $keyData, string $alg): ?string
    {
        if (str_starts_with($alg, 'RS')) {
            if (! isset($keyData['n'], $keyData['e'])) {
                return null;
            }

            return $this->convertJwkToPem((string) $keyData['n'], (string) $keyData['e']);
        }

        if (str_starts_with($alg, 'ES')) {
            if (! isset($keyData['x5c']) || ! is_array($keyData['x5c'])) {
                return null;
            }

            $certificate = $keyData['x5c'][0] ?? null;
            if (! is_string($certificate) || $certificate === '') {
                return null;
            }

            return "-----BEGIN CERTIFICATE-----\n"
                . wordwrap($certificate, 64, "\n", true)
                . "\n-----END CERTIFICATE-----";
        }

        return null;
    }

    private function convertJwkToPem(string $n, string $e): string
    {
        $n = base64_decode(strtr($n, '-_', '+/'), true);
        $e = base64_decode(strtr($e, '-_', '+/'), true);

        if ($n === false || $e === false) {
            throw new \RuntimeException('Failed to decode JWK');
        }

        $buildDer = static function ($type, string $value): string {
            $len = strlen($value);
            if ($len < 128) {
                $lenField = chr($len);
            } else {
                $lenField = dechex($len);
                if (strlen($lenField) % 2 !== 0) {
                    $lenField = '0' . $lenField;
                }

                $lenField = pack('H*', $lenField);
                $lenField = chr(0x80 | strlen($lenField)) . $lenField;
            }

            return chr($type) . $lenField . $value;
        };

        $n = ltrim($n, "\x00");
        if ((ord($n[0]) & 0x80) !== 0) {
            $n = "\x00" . $n;
        }

        $e = ltrim($e, "\x00");
        if ((ord($e[0]) & 0x80) !== 0) {
            $e = "\x00" . $e;
        }

        $rsaPublicKey = $buildDer(0x30, $buildDer(0x02, $n) . $buildDer(0x02, $e));

        $algorithmIdentifier = pack('H*', '300d06092a864886f70d0101010500');
        $publicKeyInfo = $buildDer(0x30, $algorithmIdentifier . $buildDer(0x03, "\x00" . $rsaPublicKey));

        return "-----BEGIN PUBLIC KEY-----\n" .
            wordwrap(base64_encode($publicKeyInfo), 64, "\n", true) .
            "\n-----END PUBLIC KEY-----";
    }

    private function detectAuthMethod(): string
    {
        $supported = array_map(strval(...), (array) ($this->discovery['token_endpoint_auth_methods_supported'] ?? []));

        if (in_array('client_secret_basic', $supported, true)) {
            return 'client_secret_basic';
        }

        if (in_array('client_secret_post', $supported, true)) {
            return 'client_secret_post';
        }

        return 'client_secret_basic';
    }

    private function createGenericProvider(string $clientId): GenericProvider
    {
        $optionProvider = $this->tokenAuthMethod === 'client_secret_post'
            ? new PostAuthOptionProvider()
            : new HttpBasicAuthOptionProvider();

        return new GenericProvider([
            'clientId' => $clientId,
            'clientSecret' => $this->settings->get('oidc.client_secret'),
            'redirectUri' => $this->redirectUri,
            'urlAuthorize' => $this->discovery['authorization_endpoint'] ?? '',
            'urlAccessToken' => $this->discovery['token_endpoint'] ?? '',
            'urlResourceOwnerDetails' => $this->discovery['userinfo_endpoint'] ?? '',
            'scopeSeparator' => ' ',
            'scopes' => $this->scopes,
            'optionProvider' => $optionProvider,
        ]);
    }

    /**
     * @param array<string, mixed> $queryParams
     *
     * @return array{logged:bool,error?:string,error_description?:string}|null
     */
    private function validateCallback(SessionInterface $session, array $queryParams): ?array
    {
        $expectedState = $session->get('oidc_state');
        $expires = $session->get('oidc_state_expires');
        $session->delete('oidc_state');
        $session->delete('oidc_state_expires');
        if (! is_string($expectedState) || $expectedState === ''
            || ! is_int($expires) || $expires <= time()
            || ! is_string($queryParams['state'] ?? null)
            || ! hash_equals($expectedState, $queryParams['state'])) {
            return ['logged' => false];
        }

        if (isset($queryParams['error'])) {
            return [
                'logged' => false,
                'error' => $queryParams['error'],
                'error_description' => $queryParams['error_description'] ?? null,
            ];
        }

        if (! is_string($queryParams['code'] ?? null) || $queryParams['code'] === '') {
            return ['logged' => false];
        }

        return null;
    }

    private function fetchAccessToken(string $code): ?object
    {
        try {
            return $this->genericProvider->getAccessToken('authorization_code', [
                'code' => $code,
                'redirect_uri' => $this->redirectUri,
            ]);
        } catch (IdentityProviderException|\Throwable) {
            return null;
        }
    }

    /**
     * @return array{logged:bool,id?:string,data?:array<string,mixed>,token_type:string,reason?:string}
     */
    private function resolveFromAccessToken(string $token): array
    {
        $endpoint = $this->discovery['introspection_endpoint'] ?? '';
        if (! is_string($endpoint) || parse_url($endpoint, PHP_URL_SCHEME) !== 'https') {
            return [
                'logged' => false,
                'token_type' => 'access_token',
                'reason' => 'access_token_introspection_unavailable',
            ];
        }

        try {
            $clientId = (string) $this->settings->get('oidc.client_id');
            $secret = (string) $this->settings->get('oidc.client_secret');
            if ($clientId === '' || $secret === '') {
                throw new \RuntimeException('Introspection requires client credentials');
            }

            $methods = $this->discovery['introspection_endpoint_auth_methods_supported'] ?? ['client_secret_basic'];
            $options = [
                'headers' => ['Accept' => 'application/json'],
                'form_params' => ['token' => $token, 'token_type_hint' => 'access_token'],
                'allow_redirects' => false,
            ];
            if (in_array('client_secret_basic', $methods, true)) {
                $options['auth'] = [urlencode($clientId), urlencode($secret)];
            } elseif (in_array('client_secret_post', $methods, true)) {
                $options['form_params']['client_id'] = $clientId;
                $options['form_params']['client_secret'] = $secret;
            } else {
                throw new \RuntimeException('Unsupported introspection client authentication');
            }

            $response = $this->httpClient->request('POST', $endpoint, $options);
            if ($response->getStatusCode() !== 200) {
                throw new \RuntimeException('Introspection returned an unexpected HTTP status');
            }

            $claims = json_decode(
                (string) $response->getBody(),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $allowedClients = $this->settings->get('oidc.access_token_client_ids');
            if (! is_array($claims) || ($claims['active'] ?? null) !== true
                || ! in_array($clientId, (array) ($claims['aud'] ?? []), true)
                || ! is_array($allowedClients)
                || ! is_string($claims['client_id'] ?? null)
                || ! in_array($claims['client_id'], $allowedClients, true)
                || (isset($claims['exp']) && (! is_int($claims['exp']) || $claims['exp'] <= time()))
                || (isset($claims['nbf']) && (! is_int($claims['nbf']) || $claims['nbf'] > time()))
                || (isset($claims['iss']) && $claims['iss'] !== ($this->discovery['issuer'] ?? null))) {
                return [
                    'logged' => false,
                    'token_type' => 'access_token',
                    'reason' => 'invalid_introspection_claims',
                ];
            }

            $subject = $claims['sub'] ?? null;
            if (! is_string($subject) || $subject === '') {
                return [
                    'logged' => false,
                    'token_type' => 'access_token',
                    'reason' => 'missing_sub',
                ];
            }

            $userinfoEndpoint = $this->discovery['userinfo_endpoint'] ?? null;
            if ($userinfoEndpoint !== null) {
                if (! is_string($userinfoEndpoint) || parse_url($userinfoEndpoint, PHP_URL_SCHEME) !== 'https') {
                    throw new \RuntimeException('UserInfo requires HTTPS');
                }

                $userinfo = $this->httpClient->request('GET', $userinfoEndpoint, [
                    'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
                    'allow_redirects' => false,
                ]);
                if ($userinfo->getStatusCode() !== 200) {
                    throw new \RuntimeException('UserInfo returned an unexpected HTTP status');
                }

                $profile = json_decode((string) $userinfo->getBody(), true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($profile) || ($profile['sub'] ?? null) !== $subject) {
                    throw new \RuntimeException('UserInfo subject differs from introspection');
                }

                $claims = $profile;
            }

            return [
                'logged' => true,
                'id' => $subject,
                'data' => $this->normalizeUserData($claims),
                'token_type' => 'access_token',
            ];
        } catch (JsonException|Throwable $exception) {
            $this->logger->info('Access token introspection validation failed', [
                'reason' => $exception::class,
            ]);

            return [
                'logged' => false,
                'token_type' => 'access_token',
                'reason' => 'introspection_validation_failed',
            ];
        }
    }

    /**
     * @return array{logged:bool,id?:string,data?:array<string,mixed>,token_type:string,reason?:string}
     */
    private function resolveFromIdToken(string $idToken): array
    {
        try {
            $parser = new Parser(new JoseEncoder());
            $token = $parser->parse($idToken);

            if (! $token instanceof UnencryptedToken) {
                return [
                    'logged' => false,
                    'token_type' => 'id_token',
                    'reason' => 'id_token_parse_failed',
                ];
            }

            if (! $this->validateToken($token)) {
                return [
                    'logged' => false,
                    'token_type' => 'id_token',
                    'reason' => 'id_token_validation_failed',
                ];
            }

            $claims = $token->claims()->all();
            $subject = (string) ($claims['sub'] ?? '');
            if ($subject === '') {
                return [
                    'logged' => false,
                    'token_type' => 'id_token',
                    'reason' => 'missing_sub',
                ];
            }

            return [
                'logged' => true,
                'id' => $subject,
                'data' => $this->normalizeUserData($claims),
                'token_type' => 'id_token',
            ];
        } catch (Throwable) {
            return [
                'logged' => false,
                'token_type' => 'id_token',
                'reason' => 'id_token_parse_failed',
            ];
        }
    }

    private function looksLikeJwt(string $token): bool
    {
        return substr_count($token, '.') === 2;
    }

    private function hasExpectedAudience(
        UnencryptedToken $unencryptedToken,
        string $expectedAudience
    ): bool {
        if (! $unencryptedToken->claims()->has('aud')) {
            return false;
        }

        $audience = $unencryptedToken->claims()->get('aud');
        if (is_string($audience)) {
            return $audience === $expectedAudience;
        }

        if (! is_iterable($audience)) {
            return false;
        }

        foreach ($audience as $value) {
            if (is_string($value) && $value === $expectedAudience) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $tokenInfo
     *
     * @return array<string, mixed>
     */
    private function normalizeUserData(array $tokenInfo): array
    {
        $data = [
            'firstName' => $tokenInfo['given_name'] ?? null,
            'lastName' => $tokenInfo['family_name'] ?? null,
            'username' => $tokenInfo['preferred_username'] ?? null,
            'email' => $tokenInfo['email'] ?? null,
        ];

        if (empty($data['lastName']) && empty($data['firstName']) && ! empty($tokenInfo['name'])) {
            $data['firstName'] = $tokenInfo['name'];
        }

        return $data;
    }
}
