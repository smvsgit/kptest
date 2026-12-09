<?php

namespace App\Services;

use App\Models\AiProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Signing in to an AI provider through the browser, instead of pasting a key.
 *
 * This is the flow an editor uses when it says "Sign in": the administrator is
 * sent to the provider's own consent page, approves there, and the provider
 * sends back a code which the portal exchanges for a token. No password and no
 * long-lived key ever passes through the portal, and the token is refreshed
 * without anyone being asked again.
 *
 * Standard OAuth 2.0 authorization code with PKCE, so it works with any
 * provider that offers OAuth - Microsoft Entra in front of Azure OpenAI,
 * Google for Vertex AI, an internal gateway, or a provider that adds it later.
 * The URLs and the client id are configuration, because every provider's are
 * different and none of them belong hard-coded in a portal.
 *
 * Worth being plain about: several well-known AI services do not currently
 * offer OAuth for API access at all and issue API keys instead. For those,
 * api_key is the supported path and this flow simply is not used. The portal
 * supports both so the choice stays with whoever is configuring it.
 */
class AiOAuthService
{
    /** The verifier and the provider being connected, held between the two steps. */
    public const SESSION_KEY = 'ai-oauth.pending';

    /**
     * Step one: where to send the administrator, and what to remember.
     *
     * @return array{url:string,state:array}
     */
    public function authorizationUrl(AiProvider $provider, string $redirectUri): array
    {
        if ($provider->auth_type !== 'oauth2') {
            throw new RuntimeException(__('messages.ai.not_oauth'));
        }
        foreach (['oauth_authorize_url', 'oauth_token_url', 'oauth_client_id'] as $field) {
            if (trim((string) $provider->{$field}) === '') {
                throw new RuntimeException(__('messages.ai.oauth_incomplete'));
            }
        }

        $verifier = Str::random(96);
        $state = Str::random(40);

        $query = [
            'response_type' => 'code',
            'client_id' => $provider->oauth_client_id,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        if ($scopes = trim((string) $provider->oauth_scopes)) $query['scope'] = $scopes;

        return [
            'url' => $provider->oauth_authorize_url.(str_contains($provider->oauth_authorize_url, '?') ? '&' : '?').http_build_query($query),
            'state' => ['provider_id' => (int) $provider->id, 'verifier' => $verifier, 'state' => $state, 'redirect_uri' => $redirectUri],
        ];
    }

    /**
     * Step two: the provider sent a code back. Trade it for a token.
     *
     * The state value is compared before anything is exchanged, so a callback
     * the portal did not start is refused.
     */
    public function exchange(AiProvider $provider, array $pending, string $code, string $state): bool
    {
        if (!hash_equals((string) ($pending['state'] ?? ''), $state)) {
            throw new RuntimeException(__('messages.ai.oauth_state'));
        }

        $response = Http::asForm()->acceptJson()->timeout(20)->post($provider->oauth_token_url, array_filter([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $pending['redirect_uri'] ?? null,
            'client_id' => $provider->oauth_client_id,
            'client_secret' => $provider->credentials()['client_secret'] ?? null,
            'code_verifier' => $pending['verifier'] ?? null,
        ]));

        return $this->store($provider, $response->json(), $response->successful());
    }

    /**
     * Keep a signed-in provider signed in.
     *
     * Returns false rather than throwing: a feature that cannot refresh should
     * report "signed out" and carry on, not fail the request it was serving.
     */
    public function refresh(AiProvider $provider): bool
    {
        $refreshToken = $provider->credentials()['refresh_token'] ?? '';
        if ($provider->auth_type !== 'oauth2' || $refreshToken === '') return false;

        try {
            $response = Http::asForm()->acceptJson()->timeout(20)->post($provider->oauth_token_url, array_filter([
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id' => $provider->oauth_client_id,
                'client_secret' => $provider->credentials()['client_secret'] ?? null,
            ]));

            return $this->store($provider, $response->json(), $response->successful());
        } catch (Throwable) {
            return false;
        }
    }

    public function signOut(AiProvider $provider): void
    {
        $provider->putCredentials(['access_token' => null, 'refresh_token' => null]);
        $provider->forceFill(['oauth_expires_at' => null, 'oauth_account' => null])->save();
    }

    private function store(AiProvider $provider, ?array $payload, bool $successful): bool
    {
        $accessToken = (string) ($payload['access_token'] ?? '');
        if (!$successful || $accessToken === '') {
            $provider->forceFill(['last_error' => mb_substr(
                (string) ($payload['error_description'] ?? $payload['error'] ?? __('messages.ai.oauth_failed')), 0, 500
            )])->save();
            return false;
        }

        $credentials = ['access_token' => $accessToken];
        // Not every provider returns a new refresh token; keep the old one.
        if (!empty($payload['refresh_token'])) $credentials['refresh_token'] = (string) $payload['refresh_token'];
        $provider->putCredentials($credentials);

        $provider->forceFill([
            'oauth_expires_at' => isset($payload['expires_in'])
                ? now()->addSeconds(max(60, (int) $payload['expires_in']))
                : null,
            'oauth_account' => $this->accountFrom($payload) ?: $provider->oauth_account,
            'last_error' => null,
        ])->save();

        return true;
    }

    /** Whoever signed in, for the screen. Read from the id token when there is one. */
    private function accountFrom(array $payload): ?string
    {
        $idToken = (string) ($payload['id_token'] ?? '');
        if (substr_count($idToken, '.') !== 2) return null;

        $claims = json_decode((string) base64_decode(strtr(explode('.', $idToken)[1], '-_', '+/')), true);

        return is_array($claims)
            ? (($claims['email'] ?? $claims['preferred_username'] ?? $claims['sub'] ?? null) ?: null)
            : null;
    }
}
