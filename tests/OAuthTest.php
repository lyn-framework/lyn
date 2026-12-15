<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth\OAuth;
use Lyn\Http\Request;

final class OAuthTest
{
    public function run(): void
    {
        try {
            $this->testGitHubPkceAndPrivateEmailFallback();
            $this->testGoogleDiscordCustomAndCsrfProtection();
        } finally {
            OAuth::reset();
        }
    }

    private function testGitHubPkceAndPrivateEmailFallback(): void
    {
        OAuth::setStateSecret('oauth-test-secret');
        OAuth::configure('github', 'gh_client', 'gh_secret', 'https://app.test/auth/github/callback');

        $redir = OAuth::redirect('github');
        Assert::same(302, $redir->status);
        $loc = $redir->headers['Location'] ?? '';
        Assert::contains('https://github.com/login/oauth/authorize?', $loc);
        Assert::contains('code_challenge_method=S256', $loc);
        Assert::contains('scope=read%3Auser%20user%3Aemail', $loc);

        parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
        Assert::true(!empty($q['state']) && !empty($q['code_challenge']));

        // Extract signed state cookie from Set-Cookie header
        preg_match('/_lyn_oauth_state=([^;]+)/', $redir->headers['Set-Cookie'] ?? '', $cm);
        $cookieVal = $cm[1] ?? '';
        Assert::true($cookieVal !== '', 'signed OAuth state cookie issued');

        $sentTokenBody = '';
        OAuth::useHttpSender(static function (string $method, string $url, array $headers, string $body) use (&$sentTokenBody): array {
            if ($url === 'https://github.com/login/oauth/access_token') {
                $sentTokenBody = $body;
                return ['status' => 200, 'body' => json_encode(['access_token' => 'gho_tok123', 'expires_in' => 28800])];
            }
            if ($url === 'https://api.github.com/user') {
                Assert::same('Bearer gho_tok123', $headers['Authorization'] ?? '');
                return ['status' => 200, 'body' => json_encode(['id' => 42, 'login' => 'octo', 'name' => 'Octo Cat', 'email' => null, 'avatar_url' => 'https://img/octo.png'])];
            }
            if ($url === 'https://api.github.com/user/emails') {
                return ['status' => 200, 'body' => json_encode([
                    ['email' => 'alt@gh.test', 'primary' => false, 'verified' => true],
                    ['email' => 'octo@gh.test', 'primary' => true, 'verified' => true],
                ])];
            }
            return ['status' => 404, 'body' => ''];
        });

        $cbReq = new Request(
            'GET',
            '/auth/github/callback',
            query: ['code' => 'auth_code_99', 'state' => $q['state']],
            cookies: [OAuth::STATE_COOKIE => $cookieVal],
        );
        $user = OAuth::handleCallback('github', $cbReq);
        Assert::same('github', $user->provider);
        Assert::same('42', $user->id);
        Assert::same('octo@gh.test', $user->email, 'private GitHub email resolved via /user/emails');
        Assert::same('Octo Cat', $user->name);
        Assert::same('https://img/octo.png', $user->avatar);
        Assert::same('gho_tok123', $user->accessToken);

        parse_str($sentTokenBody, $tokFields);
        Assert::same('auth_code_99', $tokFields['code'] ?? null);
        Assert::true(!empty($tokFields['code_verifier']), 'PKCE code_verifier sent to token endpoint');
        $recomputedChallenge = rtrim(strtr(base64_encode(hash('sha256', (string) $tokFields['code_verifier'], true)), '+/', '-_'), '=');
        Assert::same($q['code_challenge'], $recomputedChallenge, 'PKCE S256 challenge matches verifier');
    }

    private function testGoogleDiscordCustomAndCsrfProtection(): void
    {
        OAuth::configure('discord', 'dc_id', 'dc_sec', 'https://app.test/auth/discord/cb');
        $auth = OAuth::authorization('discord');

        OAuth::useHttpSender(static function (string $method, string $url): array {
            if (str_contains($url, 'oauth2/token')) {
                return ['status' => 200, 'body' => json_encode(['access_token' => 'dc_tok', 'refresh_token' => 'dc_ref'])];
            }
            return ['status' => 200, 'body' => json_encode(['id' => '9988', 'global_name' => 'Gamer', 'email' => 'g@dc.test', 'avatar' => 'abc123'])];
        });

        $req = new Request('GET', '/auth/discord/cb', query: ['code' => 'c1', 'state' => $auth['state']]);
        $user = OAuth::handleCallback('discord', $req, expectedState: $auth['state'], codeVerifier: $auth['codeVerifier']);
        Assert::same('https://cdn.discordapp.com/avatars/9988/abc123.png', $user->avatar);
        Assert::same('dc_ref', $user->refreshToken);
        Assert::same('Gamer', $user->toArray()['name']);

        // CSRF state mismatch rejected
        $badReq = new Request('GET', '/auth/discord/cb', query: ['code' => 'c1', 'state' => 'forged-state']);
        Assert::throws(
            static fn () => OAuth::handleCallback('discord', $badReq, expectedState: $auth['state']),
            'state mismatch',
        );

        // Tampered cookie rejected
        $tampered = new Request('GET', '/auth/discord/cb', query: ['code' => 'c1', 'state' => $auth['state']], cookies: [OAuth::STATE_COOKIE => 'bad.sig']);
        Assert::throws(
            static fn () => OAuth::handleCallback('discord', $tampered),
            'Invalid or expired OAuth state cookie',
        );

        // Provider error reported cleanly
        $errReq = new Request('GET', '/auth/discord/cb', query: ['error' => 'access_denied', 'error_description' => 'User cancelled']);
        Assert::throws(
            static fn () => OAuth::handleCallback('discord', $errReq),
            'User cancelled',
        );

        // Custom OIDC provider
        OAuth::registerProvider('okta', [
            'authorizeUrl' => 'https://org.okta.com/oauth2/v1/authorize',
            'tokenUrl' => 'https://org.okta.com/oauth2/v1/token',
            'userUrl' => 'https://org.okta.com/oauth2/v1/userinfo',
            'defaultScopes' => ['openid', 'email'],
        ]);
        OAuth::configure('okta', 'ok_id', 'ok_sec', 'https://app.test/cb');
        $oktaAuth = OAuth::authorization('okta');
        Assert::contains('https://org.okta.com/oauth2/v1/authorize?', $oktaAuth['url']);
    }
}
