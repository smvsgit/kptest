<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * One AI service the organisation has chosen to use.
 *
 * Nothing about any particular company is built in. A provider is a URL, a
 * model name, a way of authorising and a request shape; which company is
 * behind it is the administrator's business, not the portal's.
 *
 * `protocol` says how to talk, because that is the only thing the code has to
 * know. Two shapes cover nearly everything in use:
 *
 *   openai-chat     POST /chat/completions with messages[] - OpenAI, Azure
 *                   OpenAI, Groq, Together, Ollama, vLLM, OpenRouter, most
 *                   self-hosted gateways, and anything that copied them.
 *   anthropic-messages  POST /messages with x-api-key and anthropic-version.
 *
 * Credentials are never stored in the clear and never leave the server.
 */
class AiProvider extends Model
{
    use HasFactory;

    public const PROTOCOLS = ['openai-chat', 'anthropic-messages'];

    public const AUTH_TYPES = ['api_key', 'oauth2', 'none'];

    protected $fillable = [
        'name', 'protocol', 'base_url', 'model', 'auth_type',
        'oauth_authorize_url', 'oauth_token_url', 'oauth_client_id', 'oauth_scopes',
        'oauth_expires_at', 'oauth_account', 'credentials_encrypted',
        'is_active', 'timeout_seconds', 'options', 'last_ok_at', 'last_error', 'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'options' => 'array',
        'oauth_expires_at' => 'datetime',
        'last_ok_at' => 'datetime',
    ];

    /** Never serialised to a screen, an export or an API response. */
    protected $hidden = ['credentials_encrypted'];

    // ------------------------------------------------------- credentials

    /** @return array<string,string> */
    public function credentials(): array
    {
        if (!$this->credentials_encrypted) return [];

        try {
            return json_decode(Crypt::decryptString($this->credentials_encrypted), true) ?: [];
        } catch (Throwable) {
            // A key rotation leaves old ciphertext unreadable. Say nothing is
            // configured rather than take the whole screen down.
            return [];
        }
    }

    /**
     * Merge in what was supplied and keep what was not, so saving the form
     * without retyping a key does not wipe the key.
     *
     * @param array<string,string|null> $incoming
     */
    public function putCredentials(array $incoming): void
    {
        $merged = array_replace($this->credentials(), array_filter(
            $incoming,
            fn ($value) => $value !== null && $value !== ''
        ));

        foreach ($incoming as $key => $value) {
            if ($value === null) unset($merged[$key]); // an explicit clear
        }

        $this->credentials_encrypted = $merged ? Crypt::encryptString(json_encode($merged)) : null;
    }

    // ------------------------------------------------------------- state

    /** Enough to make a call: a URL, a model, and whatever authorising needs. */
    public function isUsable(): bool
    {
        if (!$this->is_active || trim((string) $this->base_url) === '' || trim((string) $this->model) === '') {
            return false;
        }

        return match ($this->auth_type) {
            'api_key' => ($this->credentials()['api_key'] ?? '') !== '',
            'oauth2' => ($this->credentials()['access_token'] ?? '') !== '',
            default => true,
        };
    }

    /** True once a signed-in token is past its expiry and needs refreshing. */
    public function tokenHasExpired(): bool
    {
        return $this->auth_type === 'oauth2'
            && $this->oauth_expires_at !== null
            && $this->oauth_expires_at->isPast();
    }

    /** What a screen may safely be told about how this provider authorises. */
    public function credentialSummary(): array
    {
        $credentials = $this->credentials();

        return [
            'has_api_key' => ($credentials['api_key'] ?? '') !== '',
            'has_client_secret' => ($credentials['client_secret'] ?? '') !== '',
            'signed_in' => ($credentials['access_token'] ?? '') !== '',
            'can_refresh' => ($credentials['refresh_token'] ?? '') !== '',
            'account' => $this->oauth_account,
            'expires_at' => $this->oauth_expires_at?->toIso8601String(),
            'expired' => $this->tokenHasExpired(),
        ];
    }

    public function forScreen(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'protocol' => $this->protocol,
            'base_url' => $this->base_url,
            'model' => $this->model,
            'auth_type' => $this->auth_type,
            'oauth_authorize_url' => $this->oauth_authorize_url,
            'oauth_token_url' => $this->oauth_token_url,
            'oauth_client_id' => $this->oauth_client_id,
            'oauth_scopes' => $this->oauth_scopes,
            'is_active' => (bool) $this->is_active,
            'timeout_seconds' => (int) $this->timeout_seconds,
            'usable' => $this->isUsable(),
            'last_ok_at' => $this->last_ok_at?->toIso8601String(),
            'last_error' => $this->last_error,
            'credentials' => $this->credentialSummary(),
        ];
    }
}
