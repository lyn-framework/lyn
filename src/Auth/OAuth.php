<?php

declare(strict_types=1);

namespace Lyn\Auth;

use Closure;
use InvalidArgumentException;
use Lyn\Http\Request;
use Lyn\Http\Response;
use RuntimeException;

/**
 * Zero-dependency OAuth 2.0 Authorization Code + PKCE (S256) social authentication helper.
 *
 * Includes built-in presets for GitHub, Google, Discord, and Microsoft, plus custom OAuth2/OIDC
 * provider registration via `OAuth::registerProvider()`. Uses stateless HMAC-signed `state` +
 * PKCE verifier cookies so callbacks verify securely across horizontally scaled servers.
 */
final class OAuth
{
    public const STATE_COOKIE = '_lyn_oauth_state';

    /** @var array<string, array{authorizeUrl: string, tokenUrl: string, userUrl: string, defaultScopes: list<string>, extraAuthorizeParams?: array<string, string>, emailsUrl?: string}> */
    private const BUILTIN_PROVIDERS = [
        'github' => [
            'authorizeUrl' => 'https://github.com/login/oauth/authorize',
            'tokenUrl' => 'https://github.com/login/oauth/access_token',
            'userUrl' => 'https://api.github.com/user',
            'emailsUrl' => 'https://api.github.com/user/emails',
            'defaultScopes' => ['read:user', 'user:email'],
        ],
        'google' => [
            'authorizeUrl' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'tokenUrl' => 'https://oauth2.googleapis.com/token',
            'userUrl' => 'https://openidconnect.googleapis.com/v1/userinfo',
            'defaultScopes' => ['openid', 'email', 'profile'],
            'extraAuthorizeParams' => ['access_type' => 'offline', 'prompt' => 'select_account'],
        ],
        'discord' => [
            'authorizeUrl' => 'https://discord.com/api/oauth2/authorize',
            'tokenUrl' => 'https://discord.com/api/oauth2/token',
            'userUrl' => 'https://discord.com/api/users/@me',
            'defaultScopes' => ['identify', 'email'],
        ],
        'microsoft' => [
            'authorizeUrl' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
            'tokenUrl' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
            'userUrl' => 'https://graph.microsoft.com/v1.0/me',
            'defaultScopes' => ['openid', 'profile', 'email', 'User.Read'],
        ],
    ];

    /** @var array<string, array<string, mixed>> */
    private static array $customProviders = [];

    /** @var array<string, array{clientId: string, clientSecret: string, redirectUri: string, scopes: list<string>, pkce: bool}> */
    private static array $configs = [];

    private static ?string $stateSecret = null;

    /** @var ?Closure(string, string, array<string, string>, string): array{status: int, body: string} */
    private static ?Closure $httpSender = null;

    /**
     * Registers a custom OAuth 2.0 / OIDC provider definition.
     *
     * @param array{authorizeUrl: string, tokenUrl: string, userUrl: string, defaultScopes?: list<string>, extraAuthorizeParams?: array<string, string>} $definition
     */
    public static function registerProvider(string $name, array $definition): void
    {
        $key = strtolower(trim($name));
        if ($key === '' || empty($definition['authorizeUrl']) || empty($definition['tokenUrl']) || empty($definition['userUrl'])) {
            throw new InvalidArgumentException('OAuth provider requires name, authorizeUrl, tokenUrl, and userUrl');
        }
        $definition['defaultScopes'] ??= [];
        self::$customProviders[$key] = $definition;
    }

    /**
     * Configures client credentials for an OAuth provider (`github`, `google`, `discord`, `microsoft`, or custom).
     *
     * @param list<string>|null $scopes
     */
    public static function configure(
        string $provider,
        string $clientId,
        string $clientSecret,
        string $redirectUri,
        ?array $scopes = null,
        bool $pkce = true,
    ): void {
        $key = strtolower(trim($provider));
        $def = self::providerDefinition($key);
        if ($clientId === '' || $redirectUri === '') {
            throw new InvalidArgumentException("OAuth::configure('{$key}') requires clientId and redirectUri");
        }
        self::$configs[$key] = [
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
            'redirectUri' => $redirectUri,
            'scopes' => $scopes ?? $def['defaultScopes'],
            'pkce' => $pkce,
        ];
    }

    /** Sets the HMAC key used to sign the stateless OAuth state/PKCE cookie (defaults to `APP_KEY` or clientSecret). */
    public static function setStateSecret(string $secret): void
    {
        self::$stateSecret = $secret;
    }

    /**
     * Injects a custom HTTP sender for unit tests.
     *
     * @param ?callable(string, string, array<string, string>, string): array{status: int, body: string} $sender
     */
    public static function useHttpSender(?callable $sender): void
    {
        self::$httpSender = $sender !== null ? Closure::fromCallable($sender) : null;
    }

    /**
     * Builds the authorization URL, cryptographic `state`, PKCE `codeVerifier`, and signed state cookie token.
     *
     * @param list<string>|null $scopes
     * @param array<string, string> $extraParams
     * @return array{url: string, state: string, codeVerifier: string, cookieToken: string}
     */
    public static function authorization(string $provider, ?array $scopes = null, array $extraParams = []): array
    {
        $key = strtolower(trim($provider));
        $cfg = self::configFor($key);
        $def = self::providerDefinition($key);

        $state = self::b64url(random_bytes(24));
        $verifier = self::b64url(random_bytes(32));
        $challenge = self::b64url(hash('sha256', $verifier, true));

        $params = array_merge($def['extraAuthorizeParams'] ?? [], [
            'client_id' => $cfg['clientId'],
            'redirect_uri' => $cfg['redirectUri'],
            'response_type' => 'code',
            'state' => $state,
        ], $extraParams);

        $useScopes = $scopes ?? $cfg['scopes'];
        if ($useScopes !== []) {
            $params['scope'] = implode(' ', $useScopes);
        }
        if ($cfg['pkce']) {
            $params['code_challenge'] = $challenge;
            $params['code_challenge_method'] = 'S256';
        }

        $sep = str_contains($def['authorizeUrl'], '?') ? '&' : '?';
        $url = $def['authorizeUrl'] . $sep . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $cookieToken = self::signStatePayload([
            'p' => $key,
            's' => $state,
            'v' => $verifier,
            'exp' => time() + 600,
        ], self::secretFor($key));

        return [
            'url' => $url,
            'state' => $state,
            'codeVerifier' => $verifier,
            'cookieToken' => $cookieToken,
        ];
    }

    /**
     * Returns an HTTP 302 redirect `Response` to the provider's login page with a signed `HttpOnly; SameSite=Lax` state cookie.
     *
     * @param list<string>|null $scopes
     * @param array<string, string> $extraParams
     */
    public static function redirect(string $provider, ?array $scopes = null, array $extraParams = [], bool $secureCookie = false): Response
    {
        $auth = self::authorization($provider, $scopes, $extraParams);
        $cookie = self::STATE_COOKIE . '=' . rawurlencode($auth['cookieToken'])
            . '; Path=/; HttpOnly; SameSite=Lax; Max-Age=600'
            . ($secureCookie ? '; Secure' : '');
        return new Response(302, [
            'Location' => $auth['url'],
            'Set-Cookie' => $cookie,
            'Cache-Control' => 'no-store',
        ], '');
    }

    /**
     * Verifies OAuth callback `state`, exchanges `code` + PKCE `code_verifier` for tokens,
     * and fetches the normalized `OAuthUser` profile.
     */
    public static function handleCallback(
        string $provider,
        Request $request,
        ?string $expectedState = null,
        ?string $codeVerifier = null,
    ): OAuthUser {
        $key = strtolower(trim($provider));
        $cfg = self::configFor($key);
        $def = self::providerDefinition($key);

        if (isset($request->query['error']) && (string) $request->query['error'] !== '') {
            $desc = (string) ($request->query['error_description'] ?? $request->query['error']);
            throw new RuntimeException("OAuth provider error: {$desc}");
        }

        $code = trim((string) ($request->query['code'] ?? ''));
        $state = trim((string) ($request->query['state'] ?? ''));
        if ($code === '' || $state === '') {
            throw new RuntimeException('OAuth callback missing code or state parameter');
        }

        // Verify CSRF state + recover PKCE verifier from explicit args or signed state cookie
        if ($expectedState === null) {
            $rawCookie = $request->cookies[self::STATE_COOKIE] ?? '';
            $cookieData = $rawCookie !== '' ? self::verifyStatePayload(rawurldecode($rawCookie), self::secretFor($key)) : null;
            if ($cookieData === null || ($cookieData['p'] ?? '') !== $key) {
                throw new RuntimeException('Invalid or expired OAuth state cookie');
            }
            $expectedState = (string) ($cookieData['s'] ?? '');
            $codeVerifier ??= (string) ($cookieData['v'] ?? '');
        }
        if ($expectedState === '' || !hash_equals($expectedState, $state)) {
            throw new RuntimeException('OAuth state mismatch (possible CSRF attempt)');
        }

        // Exchange authorization code for access token
        $tokenForm = [
            'grant_type' => 'authorization_code',
            'client_id' => $cfg['clientId'],
            'client_secret' => $cfg['clientSecret'],
            'code' => $code,
            'redirect_uri' => $cfg['redirectUri'],
        ];
        if ($cfg['pkce'] && $codeVerifier !== null && $codeVerifier !== '') {
            $tokenForm['code_verifier'] = $codeVerifier;
        }

        $tokenRes = self::httpRequest(
            'POST',
            $def['tokenUrl'],
            [
                'Accept' => 'application/json',
                'Content-Type' => 'application/x-www-form-urlencoded',
                'User-Agent' => 'Lyn-OAuth/1.0',
            ],
            http_build_query($tokenForm, '', '&', PHP_QUERY_RFC3986),
        );
        if ($tokenRes['status'] < 200 || $tokenRes['status'] >= 300) {
            throw new RuntimeException("OAuth token exchange failed (HTTP {$tokenRes['status']})");
        }
        $tokenData = json_decode($tokenRes['body'], true);
        if (!is_array($tokenData) || empty($tokenData['access_token'])) {
            throw new RuntimeException('OAuth token response did not include access_token');
        }

        $accessToken = (string) $tokenData['access_token'];
        $refreshToken = isset($tokenData['refresh_token']) ? (string) $tokenData['refresh_token'] : null;
        $expiresIn = isset($tokenData['expires_in']) && is_numeric($tokenData['expires_in']) ? (int) $tokenData['expires_in'] : null;

        // Fetch normalized user profile
        $userHeaders = [
            'Authorization' => 'Bearer ' . $accessToken,
            'Accept' => 'application/json',
            'User-Agent' => 'Lyn-OAuth/1.0',
        ];
        $userRes = self::httpRequest('GET', $def['userUrl'], $userHeaders, '');
        if ($userRes['status'] < 200 || $userRes['status'] >= 300) {
            throw new RuntimeException("OAuth user profile request failed (HTTP {$userRes['status']})");
        }
        $raw = json_decode($userRes['body'], true);
        if (!is_array($raw)) {
            throw new RuntimeException('OAuth user profile response was not valid JSON');
        }

        // GitHub fallback: fetch primary verified email if profile email is private
        $email = self::extractEmail($key, $raw);
        if ($email === null && $key === 'github' && isset($def['emailsUrl'])) {
            $emRes = self::httpRequest('GET', $def['emailsUrl'], $userHeaders, '');
            if ($emRes['status'] >= 200 && $emRes['status'] < 300) {
                $emails = json_decode($emRes['body'], true);
                if (is_array($emails)) {
                    foreach ($emails as $e) {
                        if (is_array($e) && !empty($e['primary']) && !empty($e['verified']) && !empty($e['email'])) {
                            $email = (string) $e['email'];
                            break;
                        }
                    }
                    if ($email === null && isset($emails[0]['email'])) {
                        $email = (string) $emails[0]['email'];
                    }
                }
            }
        }

        return new OAuthUser(
            provider: $key,
            id: self::extractId($key, $raw),
            email: $email,
            name: self::extractName($key, $raw),
            avatar: self::extractAvatar($key, $raw),
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresIn: $expiresIn,
            raw: $raw,
        );
    }

    public static function reset(): void
    {
        self::$customProviders = [];
        self::$configs = [];
        self::$stateSecret = null;
        self::$httpSender = null;
    }

    /** @return array{authorizeUrl: string, tokenUrl: string, userUrl: string, defaultScopes: list<string>, extraAuthorizeParams?: array<string, string>, emailsUrl?: string} */
    private static function providerDefinition(string $key): array
    {
        if (isset(self::$customProviders[$key])) {
            return self::$customProviders[$key];
        }
        if (isset(self::BUILTIN_PROVIDERS[$key])) {
            return self::BUILTIN_PROVIDERS[$key];
        }
        throw new InvalidArgumentException("Unknown OAuth provider '{$key}'");
    }

    /** @return array{clientId: string, clientSecret: string, redirectUri: string, scopes: list<string>, pkce: bool} */
    private static function configFor(string $key): array
    {
        if (!isset(self::$configs[$key])) {
            throw new InvalidArgumentException("OAuth provider '{$key}' is not configured. Call OAuth::configure('{$key}', ...) first.");
        }
        return self::$configs[$key];
    }

    private static function secretFor(string $key): string
    {
        if (self::$stateSecret !== null && self::$stateSecret !== '') {
            return self::$stateSecret;
        }
        $envKey = getenv('APP_KEY');
        if (is_string($envKey) && $envKey !== '') {
            return $envKey;
        }
        $secret = self::$configs[$key]['clientSecret'] ?? '';
        if ($secret !== '') {
            return hash('sha256', 'lyn-oauth:' . $secret);
        }
        throw new RuntimeException('Set APP_KEY or OAuth::setStateSecret() to sign OAuth state cookies');
    }

    /** @param array<string, mixed> $payload */
    private static function signStatePayload(array $payload, string $secret): string
    {
        $b64 = self::b64url(json_encode($payload, JSON_THROW_ON_ERROR));
        $sig = self::b64url(hash_hmac('sha256', $b64, $secret, true));
        return "{$b64}.{$sig}";
    }

    /** @return array<string, mixed>|null */
    private static function verifyStatePayload(string $token, string $secret): ?array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }
        $expected = self::b64url(hash_hmac('sha256', $parts[0], $secret, true));
        if (!hash_equals($expected, $parts[1])) {
            return null;
        }
        $raw = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if (!is_string($raw)) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || ((int) ($data['exp'] ?? 0)) < time()) {
            return null;
        }
        return $data;
    }

    /** @param array<string, mixed> $raw */
    private static function extractId(string $provider, array $raw): string
    {
        $id = $raw['sub'] ?? $raw['id'] ?? '';
        return (string) $id;
    }

    /** @param array<string, mixed> $raw */
    private static function extractEmail(string $provider, array $raw): ?string
    {
        foreach (['email', 'mail', 'userPrincipalName'] as $k) {
            if (isset($raw[$k]) && is_string($raw[$k]) && trim($raw[$k]) !== '') {
                return trim($raw[$k]);
            }
        }
        return null;
    }

    /** @param array<string, mixed> $raw */
    private static function extractName(string $provider, array $raw): ?string
    {
        foreach (['name', 'displayName', 'global_name', 'username', 'login'] as $k) {
            if (isset($raw[$k]) && is_string($raw[$k]) && trim($raw[$k]) !== '') {
                return trim($raw[$k]);
            }
        }
        return null;
    }

    /** @param array<string, mixed> $raw */
    private static function extractAvatar(string $provider, array $raw): ?string
    {
        if ($provider === 'discord' && !empty($raw['avatar']) && !empty($raw['id'])) {
            return "https://cdn.discordapp.com/avatars/{$raw['id']}/{$raw['avatar']}.png";
        }
        foreach (['avatar_url', 'picture', 'avatar'] as $k) {
            if (isset($raw[$k]) && is_string($raw[$k]) && $raw[$k] !== '') {
                return $raw[$k];
            }
        }
        return null;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private static function httpRequest(string $method, string $url, array $headers, string $body): array
    {
        if (self::$httpSender !== null) {
            return (self::$httpSender)($method, $url, $headers, $body);
        }
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "{$k}: {$v}";
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $lines) . "\r\n",
                'content' => $body,
                'timeout' => 10.0,
                'ignore_errors' => true,
            ],
        ]);
        $fp = @fopen($url, 'rb', false, $ctx);
        if (!is_resource($fp)) {
            throw new RuntimeException("OAuth HTTP request failed to connect to {$url}");
        }
        $meta = stream_get_meta_data($fp);
        $resBody = (string) stream_get_contents($fp);
        fclose($fp);
        $status = 0;
        foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        return ['status' => $status, 'body' => $resBody];
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
