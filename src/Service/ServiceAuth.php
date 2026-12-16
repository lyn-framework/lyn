<?php

declare(strict_types=1);

namespace Lyn\Service;

use Closure;
use Lyn\Auth;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Runtime\RpcError;

/**
 * Hardened service-to-service authentication middleware and verifier.
 *
 * Service tokens are short-lived HMAC-SHA256 Bearer tokens signed with INTERNAL_SERVICE_KEY, never with the
 * user-token key APP_KEY: a node without INTERNAL_SERVICE_KEY (or an explicit secret) refuses every call. Each
 * token names the service it is for (`aud`) and carries a hash of the exact request body (`bh`), so it can't be
 * sent to another service or reused for another call, and works only once (see preventReplay()).
 *
 * Anyone who holds INTERNAL_SERVICE_KEY can sign any call and claim any user: give it only to your own nodes.
 *
 * Ed25519 instead: each caller signs with its own secret key (LYN_SERVICE_SIGNING_KEY) and each receiver lists
 * the public keys it accepts, by caller name (LYN_SERVICE_PUBLIC_KEYS=gateway:<base64>,billing:<base64>). A
 * receiver with public keys accepts only `ed25519.` tokens signed by the key listed under the token's `svc`, and
 * refuses HMAC tokens, so a node that holds only public keys can't sign calls to anyone. Make keys with
 * `lyn service:keygen <name>`.
 */
final class ServiceAuth
{
    /** How long a service token is valid, in seconds (plus Auth::CLOCK_LEEWAY for clock differences) */
    public const TTL = 60;

    /** The prefix of Ed25519 service tokens: `ed25519.<base64url(json)>.<base64url(signature)>` */
    public const ED25519_PREFIX = 'ed25519.';

    // Sizes of Ed25519 keys and signatures (sodium's constants, which only exist with the extension loaded)
    private const SECRET_KEY_BYTES = 64;
    private const PUBLIC_KEY_BYTES = 32;
    private const SIGNATURE_BYTES = 64;

    /**
     * @var (Closure(string $jti, int $until): bool)|null returns true the first time it sees a token id; null:
     *     the default file store, unless allowReplay() turned the check off
     */
    private static ?Closure $firstUse = null;

    private static bool $replayAllowed = false;

    /** The base64 secret key set with useKeys() (null: LYN_SERVICE_SIGNING_KEY) */
    private static ?string $signingKey = null;

    /** @var array<string, string|list<string>>|null set with useKeys() (null: LYN_SERVICE_PUBLIC_KEYS) */
    private static ?array $acceptedKeys = null;

    /**
     * @param list<string> $allowedServices empty = allow any service signed with the shared secret (or, with
     *     public keys, any service whose key is listed)
     * @param string|null $audience the name tokens must be meant for (default: Mesh::selfName())
     * @param array<string, string|list<string>>|null $publicKeys caller name => base64 Ed25519 public key(s)
     *     (default: useKeys() or LYN_SERVICE_PUBLIC_KEYS)
     */
    public function __construct(
        private readonly ?string $secret = null,
        private readonly array $allowedServices = [],
        private readonly ?string $audience = null,
        private readonly ?array $publicKeys = null,
    ) {
    }

    /**
     * Sets this process's Ed25519 keys in code, instead of from the environment. Without arguments, goes back
     * to the environment (LYN_SERVICE_SIGNING_KEY, LYN_SERVICE_PUBLIC_KEYS).
     *
     * @param string|null $signingKey base64 Ed25519 secret key this process signs its calls with
     * @param array<string, string|list<string>>|null $publicKeys caller name => base64 public key(s) accepted
     *     from it (several during a key change)
     */
    public static function useKeys(?string $signingKey = null, ?array $publicKeys = null): void
    {
        self::$signingKey = $signingKey;
        self::$acceptedKeys = $publicKeys;
    }

    /**
     * Makes a new Ed25519 keypair for `lyn service:keygen`.
     *
     * @return array{secret: string, public: string} both base64
     */
    public static function generateKeypair(): array
    {
        self::requireSodium();
        $pair = sodium_crypto_sign_keypair();
        return [
            'secret' => base64_encode(sodium_crypto_sign_secretkey($pair)),
            'public' => base64_encode(sodium_crypto_sign_publickey($pair)),
        ];
    }

    /** True when this process signs its calls with Ed25519 (useKeys() or LYN_SERVICE_SIGNING_KEY). */
    public static function hasSigningKey(): bool
    {
        return self::configuredSigningKey() !== null;
    }

    /** True when this process accepts only Ed25519 tokens (useKeys() or LYN_SERVICE_PUBLIC_KEYS). */
    public static function hasPublicKeys(): bool
    {
        return self::configuredPublicKeys() !== null;
    }

    /**
     * Signs a call to the service named $audience whose request body is $body.
     *
     * Signed with Ed25519 when $signingKey is given, or when no $secret is given and this process has a signing
     * key (useKeys() or LYN_SERVICE_SIGNING_KEY); otherwise with HMAC and $secret or INTERNAL_SERVICE_KEY.
     *
     * @param array<string, mixed>|null $user the signed-in user to pass on
     * @param string|null $clientIp the visitor's address, for the node's rate limits (see Request::meshClient())
     * @param string|null $signingKey base64 Ed25519 secret key
     * @throws RpcError 500 when no service secret is configured, or the signing key is malformed
     */
    public static function issue(
        string $audience,
        string $body,
        ?array $user = null,
        ?string $secret = null,
        ?string $caller = null,
        int $ttlSeconds = self::TTL,
        ?string $clientIp = null,
        ?string $signingKey = null,
    ): string {
        if ($signingKey === null && ($secret === null || $secret === '')) {
            $signingKey = self::configuredSigningKey();
        }
        $key = $signingKey === null ? self::resolveSecret($secret) : '';
        if ($signingKey === null && $key === '') {
            throw new RpcError('Service signing secret is not configured (set INTERNAL_SERVICE_KEY or LYN_SERVICE_SIGNING_KEY)', 500);
        }
        $claims = [
            'svc' => $caller ?? Mesh::selfName(),
            'bh' => hash('sha256', $body),
            'jti' => bin2hex(random_bytes(16)),
        ];
        if ($clientIp !== null && filter_var($clientIp, FILTER_VALIDATE_IP) !== false) {
            $claims['ip'] = $clientIp;
        }
        if ($user !== null) {
            $claims['user'] = $user;
            if (isset($user['id'])) {
                $claims['sub'] = $user['id'];
            }
        }
        if ($signingKey !== null) {
            return self::signEd25519($claims, $ttlSeconds, $audience, self::decodeKey($signingKey, self::SECRET_KEY_BYTES, 'LYN_SERVICE_SIGNING_KEY'));
        }
        return Auth::issueToken($claims, $ttlSeconds, $key, type: Auth::TOKEN_SERVICE, audience: $audience);
    }

    /**
     * Checks a service token for the request body $body and returns its claims.
     *
     * With public keys ($publicKeys, else useKeys() or LYN_SERVICE_PUBLIC_KEYS) only Ed25519 tokens signed by a
     * key listed under the token's `svc` are accepted, and $secret is not used. Without, HMAC tokens signed with
     * $secret or INTERNAL_SERVICE_KEY.
     *
     * @param list<string> $allowedServices
     * @param array<string, string|list<string>>|null $publicKeys caller name => base64 Ed25519 public key(s)
     * @return array<string, mixed>
     * @throws RpcError 401 (missing, invalid, expired, for another service or call, reused, signed by a key
     *     not listed for its caller), 403 (caller not allowed), 500 (no secret or keys configured, malformed keys)
     */
    public static function check(
        ?string $token,
        string $body,
        ?string $secret = null,
        array $allowedServices = [],
        ?string $audience = null,
        ?array $publicKeys = null,
    ): array {
        $audience ??= Mesh::selfName();
        $publicKeys ??= self::configuredPublicKeys();
        if ($publicKeys !== null && $publicKeys !== []) {
            // Decoded before the token is looked at, so a malformed list refuses every call, visibly
            $keys = self::decodePublicKeys($publicKeys);
            if ($token === null || $token === '') {
                throw new RpcError('Missing service Bearer token', 401);
            }
            $claims = self::verifyEd25519($token, $keys, $audience);
        } else {
            // The missing key first: it refuses every call, and the operator should see why
            $key = self::resolveSecret($secret);
            if ($key === '') {
                throw new RpcError('Service signing secret is not configured (set INTERNAL_SERVICE_KEY or LYN_SERVICE_PUBLIC_KEYS)', 500);
            }
            if ($token === null || $token === '') {
                throw new RpcError('Missing service Bearer token', 401);
            }
            $claims = Auth::verifyToken($token, $key, type: Auth::TOKEN_SERVICE, audience: $audience);
        }
        if ($claims === null || !isset($claims['svc']) || !is_string($claims['svc']) || $claims['svc'] === '') {
            throw new RpcError('Invalid or expired service token', 401);
        }
        if (!isset($claims['bh']) || !is_string($claims['bh']) || !hash_equals($claims['bh'], hash('sha256', $body))) {
            throw new RpcError('Service token was signed for another request', 401);
        }
        if ($allowedServices !== [] && !in_array($claims['svc'], $allowedServices, true)) {
            throw new RpcError("Service '{$claims['svc']}' is not authorized", 403);
        }
        // Checked last, so only a token that is otherwise valid is remembered as used
        if (!self::$replayAllowed) {
            self::$firstUse ??= self::fileStore();
            $jti = $claims['jti'] ?? null;
            $until = (int) $claims['exp'] + Auth::CLOCK_LEEWAY;
            if (!is_string($jti) || $jti === '' || (self::$firstUse)($jti, $until) !== true) {
                throw new RpcError('Service token was already used', 401);
            }
        }
        return $claims;
    }

    /**
     * Verifies a Bearer service token from $request and returns its claims, or null if invalid.
     *
     * @param list<string> $allowedServices
     * @return array<string, mixed>|null
     */
    public static function verify(Request $request, ?string $secret = null, array $allowedServices = [], ?string $audience = null, ?array $publicKeys = null): ?array
    {
        try {
            return self::check($request->bearerToken(), $request->body, $secret, $allowedServices, $audience, $publicKeys);
        } catch (RpcError) {
            return null;
        }
    }

    /**
     * Enforces service-to-service authentication and returns verified claims, or throws RpcError (401/403/500).
     *
     * @param list<string> $allowedServices
     * @return array<string, mixed>
     * @throws RpcError
     */
    public static function requireService(Request $request, ?string $secret = null, array $allowedServices = [], ?string $audience = null, ?array $publicKeys = null): array
    {
        return self::check($request->bearerToken(), $request->body, $secret, $allowedServices, $audience, $publicKeys);
    }

    /**
     * Every service token works only once, by default. Without $firstUse, used token ids are kept as files in the
     * system temp directory, which every PHP worker on this host shares; replicas of a service on several hosts
     * need a shared store, e.g. Redis `SET jti 1 NX EXAT until`:
     *
     *     ServiceAuth::preventReplay(fn (string $jti, int $until): bool => $redis->set("jti:$jti", 1, ['nx', 'exat' => $until]));
     *
     * @param (callable(string $jti, int $until): bool)|null $firstUse returns true the first time it sees $jti,
     *     and remembers it until the Unix time $until
     */
    public static function preventReplay(?callable $firstUse = null): void
    {
        self::$firstUse = $firstUse !== null ? Closure::fromCallable($firstUse) : self::fileStore();
        self::$replayAllowed = false;
    }

    /**
     * Lets a token be used again until it expires (60 seconds): only for a node that can't write to the temp
     * directory and has no shared store, since a captured call can then be sent again.
     */
    public static function allowReplay(): void
    {
        self::$firstUse = null;
        self::$replayAllowed = true;
    }

    public function __invoke(Request $request, Closure $next): Response
    {
        try {
            $claims = self::requireService($request, $this->secret, $this->allowedServices, $this->audience, $this->publicKeys);
        } catch (RpcError $e) {
            return Response::json(['error' => $e->getMessage()], $e->status);
        }

        // Propagate authenticated user context from the trusted calling service if present
        $propagatedUser = isset($claims['user']) && is_array($claims['user']) ? $claims['user'] : null;
        if ($propagatedUser !== null) {
            Auth::setPropagatedUser($propagatedUser);
        }

        try {
            return $next($request->withAttribute('service', $claims['svc'])->withAttribute('service_claims', $claims));
        } finally {
            if ($propagatedUser !== null) {
                Auth::clearPropagatedUser();
            }
        }
    }

    /** The default store of preventReplay(): one empty file per used token, dated with when it can be forgotten. */
    private static function fileStore(): Closure
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lyn-service-jti';
        return static function (string $jti, int $until) use ($dir): bool {
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            // Now and then, forget tokens that have expired: they are refused anyway
            if (random_int(1, 200) === 1) {
                foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $old) {
                    if (@filemtime($old) < time()) {
                        @unlink($old);
                    }
                }
            }
            $path = $dir . DIRECTORY_SEPARATOR . hash('sha256', $jti);
            // Mode 'x' creates the file only if it doesn't exist, in one step, so two workers can't both accept it
            $fp = @fopen($path, 'x');
            if ($fp === false) {
                if (file_exists($path)) {
                    return false;
                }
                throw new \RuntimeException("ServiceAuth::preventReplay(): can't write to {$dir}");
            }
            fclose($fp);
            @touch($path, $until);
            return true;
        };
    }

    /**
     * Signs $claims as an Ed25519 service token. The signature covers the prefix too, so the token can't be
     * taken for another kind.
     *
     * @param array<string, mixed> $claims
     */
    private static function signEd25519(array $claims, int $ttlSeconds, string $audience, string $secretKey): string
    {
        // As Auth::issueToken(): the arguments win over the claims' own typ/aud
        $data = $claims + ['iat' => time(), 'exp' => time() + max(1, $ttlSeconds)];
        $data['typ'] = Auth::TOKEN_SERVICE;
        $data['aud'] = $audience;
        $signed = self::ED25519_PREFIX . self::b64url((string) json_encode($data, JSON_THROW_ON_ERROR));
        return $signed . '.' . self::b64url(sodium_crypto_sign_detached($signed, $secretKey));
    }

    /**
     * The claims of an Ed25519 token signed by one of the keys listed under its `svc`, or null.
     *
     * @param array<string, list<string>> $keys caller name => raw public keys
     * @return array<string, mixed>|null
     * @throws RpcError 401 for an HMAC token, so the caller's operator sees why
     */
    private static function verifyEd25519(string $token, array $keys, string $audience): ?array
    {
        if (!str_starts_with($token, self::ED25519_PREFIX)) {
            throw new RpcError('This service accepts only Ed25519-signed service tokens', 401);
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        $payload = self::unb64url($parts[1]);
        $sig = self::unb64url($parts[2]);
        if ($payload === null || $sig === null || strlen($sig) !== self::SIGNATURE_BYTES) {
            return null;
        }
        $data = json_decode($payload, true);
        // The caller's name picks the keys: a key listed for another caller can't sign as this one
        if (!is_array($data) || !is_string($data['svc'] ?? null) || !isset($keys[$data['svc']])) {
            return null;
        }
        $signed = self::ED25519_PREFIX . $parts[1];
        foreach ($keys[$data['svc']] as $publicKey) {
            if (sodium_crypto_sign_verify_detached($sig, $signed, $publicKey)) {
                return Auth::claimsValid($data, Auth::TOKEN_SERVICE, $audience) ? $data : null;
            }
        }
        return null;
    }

    /** The base64 signing key of useKeys(), else LYN_SERVICE_SIGNING_KEY, or null. */
    private static function configuredSigningKey(): ?string
    {
        $key = self::$signingKey ?? self::env('LYN_SERVICE_SIGNING_KEY');
        return $key !== null && trim($key) !== '' ? trim($key) : null;
    }

    /**
     * The public keys of useKeys(), else LYN_SERVICE_PUBLIC_KEYS (`name:base64,name:base64`), or null. A name
     * may appear more than once, to accept an old and a new key while changing them. Entries that can't be read
     * are kept as they are, so decodePublicKeys() refuses them: a typo must not turn Ed25519 off.
     *
     * @return array<string, string|list<string>>|null
     */
    private static function configuredPublicKeys(): ?array
    {
        if (self::$acceptedKeys !== null) {
            return self::$acceptedKeys;
        }
        $raw = self::env('LYN_SERVICE_PUBLIC_KEYS');
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $out = [];
        foreach (explode(',', $raw) as $i => $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $pos = strpos($entry, ':');
            if ($pos === false || $pos === 0) {
                $out["#{$i}"][] = $entry; // no name: refused by decodePublicKeys()
                continue;
            }
            $out[trim(substr($entry, 0, $pos))][] = trim(substr($entry, $pos + 1));
        }
        return $out === [] ? ['' => ['']] : $out;
    }

    /**
     * @param array<string, string|list<string>> $publicKeys
     * @return array<string, list<string>> raw keys
     * @throws RpcError 500 when a key is not a base64 Ed25519 public key
     */
    private static function decodePublicKeys(array $publicKeys): array
    {
        $out = [];
        foreach ($publicKeys as $name => $list) {
            $name = (string) $name;
            if ($name === '' || str_starts_with($name, '#')) {
                throw new RpcError('LYN_SERVICE_PUBLIC_KEYS is malformed: write name:base64key,name:base64key', 500);
            }
            foreach ((array) $list as $b64) {
                $out[$name][] = self::decodeKey((string) $b64, self::PUBLIC_KEY_BYTES, "the public key of '{$name}'");
            }
        }
        return $out;
    }

    /** @throws RpcError 500 when $b64 is not $length bytes of base64 */
    private static function decodeKey(string $b64, int $length, string $what): string
    {
        self::requireSodium();
        $raw = base64_decode(trim($b64), true);
        if ($raw === false || strlen($raw) !== $length) {
            throw new RpcError("{$what} is not a base64 Ed25519 key of {$length} bytes (make one with lyn service:keygen)", 500);
        }
        return $raw;
    }

    private static function requireSodium(): void
    {
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new RpcError('Ed25519 service keys need the sodium PHP extension', 500);
        }
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        if (!is_string($value) || trim($value) === '') {
            $value = \Lyn\Config\Env::get($name);
        }
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function unb64url(string $data): ?string
    {
        if ($data === '' || preg_match('/^[A-Za-z0-9_-]+$/', $data) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }

    private static function resolveSecret(?string $secret): string
    {
        // Never APP_KEY: user tokens are signed with it, and a user token must not pass as a service call
        $key = $secret !== null && $secret !== '' ? $secret : (Mesh::serviceSecret() ?? '');
        return $key === '' ? '' : \Lyn\Config\Env::checkSecret($key, 'The service signing secret (INTERNAL_SERVICE_KEY)');
    }
}
