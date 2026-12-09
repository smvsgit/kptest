<?php

namespace App\Services;

use App\Models\AiProvider;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Making one request to whichever provider an administrator configured.
 *
 * Everything that differs between services is here, and it is less than it
 * looks: a URL, a header, and where the text ends up in the reply. Features
 * ask for "a short answer to this, optionally about this picture" and never
 * learn which company answered.
 *
 * Nothing is attempted that the provider has not been configured for. If a
 * call fails the reason is recorded on the provider row so the Settings screen
 * can show it, and the caller is told plainly rather than silently given
 * nothing.
 */
class AiProviderClient
{
    public function __construct(private AiOAuthService $oauth)
    {
    }

    /**
     * @param string|null $imageDataUri A data: URI, for a provider and model
     *                                  that can look at a picture.
     * @return array{ok:bool,text:string,note:?string,status:?int}
     */
    public function ask(AiProvider $provider, string $instructions, string $prompt, ?string $imageDataUri = null): array
    {
        if (!$provider->isUsable()) {
            return $this->fail($provider, __('messages.ai.not_configured'), null, false);
        }

        if ($provider->tokenHasExpired() && !$this->oauth->refresh($provider)) {
            return $this->fail($provider, __('messages.ai.signed_out'), 401);
        }

        try {
            $response = $this->send($provider, $instructions, $prompt, $imageDataUri);
        } catch (Throwable $e) {
            Log::warning('AI provider unreachable', ['provider' => $provider->id, 'message' => $e->getMessage()]);
            return $this->fail($provider, __('messages.ai.unreachable'), null);
        }

        if ($response->status() === 401 && $provider->usesOauth() && $this->oauth->refresh($provider)) {
            // One retry, and only after a refresh actually succeeded.
            try {
                $response = $this->send($provider->fresh(), $instructions, $prompt, $imageDataUri);
            } catch (Throwable) {
                return $this->fail($provider, __('messages.ai.unreachable'), null);
            }
        }

        // A provider that holds both credentials falls back to the key when
        // the sign-in is refused and cannot be refreshed. The point of
        // keeping both is that one of them failing is not an outage.
        if ($response->status() === 401 && $provider->auth_type === 'both'
            && ($provider->credentials()['api_key'] ?? '') !== '') {
            try {
                $response = $this->send($provider->fresh(), $instructions, $prompt, $imageDataUri, 'api_key');
            } catch (Throwable) {
                return $this->fail($provider, __('messages.ai.unreachable'), null);
            }
        }

        if (!$response->successful()) {
            return $this->fail(
                $provider,
                __('messages.ai.refused', ['status' => $response->status()]),
                $response->status()
            );
        }

        $text = $this->textFrom($provider->protocol, $response->json());
        if ($text === '') {
            return $this->fail($provider, __('messages.ai.empty_reply'), $response->status());
        }

        // A provider assembled on the fly from the older per-feature settings
        // has no row to write to, and saving one would create a phantom entry
        // on the Settings screen.
        if ($provider->exists) $provider->forceFill(['last_ok_at' => now(), 'last_error' => null])->save();

        return ['ok' => true, 'text' => $text, 'note' => null, 'status' => $response->status()];
    }

    /** A call that only proves the configuration works, from the Settings screen. */
    public function test(AiProvider $provider): array
    {
        return $this->ask(
            $provider,
            'You are being checked by an administrator. Reply with the single word: ready.',
            'Reply with one word.'
        );
    }

    // ------------------------------------------------------------ sending

    private function send(AiProvider $provider, string $instructions, string $prompt, ?string $image, ?string $using = null)
    {
        $request = $this->authorised($provider, $using)
            ->acceptJson()
            ->timeout(max(5, min(120, (int) $provider->timeout_seconds)));

        return $provider->protocol === 'anthropic-messages'
            ? $request->post($this->url($provider, '/messages'), $this->anthropicBody($provider, $instructions, $prompt, $image))
            : $request->post($this->url($provider, '/chat/completions'), $this->openAiBody($provider, $instructions, $prompt, $image));
    }

    private function authorised(AiProvider $provider, ?string $using = null): PendingRequest
    {
        $request = Http::asJson();
        $credentials = $provider->credentials();

        foreach ((array) ($provider->options['headers'] ?? []) as $header => $value) {
            $request = $request->withHeaders([(string) $header => (string) $value]);
        }

        if ($provider->protocol === 'anthropic-messages') {
            $request = $request->withHeaders(['anthropic-version' => (string) ($provider->options['anthropic_version'] ?? '2023-06-01')]);
        }

        return match ($using ?? $provider->activeAuth()) {
            // Anthropic reads x-api-key; everything else reads a bearer token.
            'api_key' => $provider->protocol === 'anthropic-messages'
                ? $request->withHeaders(['x-api-key' => (string) ($credentials['api_key'] ?? '')])
                : $request->withToken((string) ($credentials['api_key'] ?? '')),
            'oauth2' => $request->withToken((string) ($credentials['access_token'] ?? '')),
            default => $request,
        };
    }

    /**
     * The base URL is taken as given. An administrator who has pasted a full
     * endpoint gets that endpoint, which is what an Azure deployment URL or a
     * gateway with its own path needs.
     */
    private function url(AiProvider $provider, string $suffix): string
    {
        $base = rtrim(trim((string) $provider->base_url), '/');

        foreach (['/chat/completions', '/messages', '/completions', '/responses'] as $known) {
            if (str_ends_with($base, $known)) return $base;
        }

        return $base.$suffix;
    }

    private function openAiBody(AiProvider $provider, string $instructions, string $prompt, ?string $image): array
    {
        $content = $image
            ? [['type' => 'text', 'text' => $prompt], ['type' => 'image_url', 'image_url' => ['url' => $image]]]
            : $prompt;

        return array_replace([
            'model' => $provider->model,
            'messages' => [
                ['role' => 'system', 'content' => $instructions],
                ['role' => 'user', 'content' => $content],
            ],
        ], (array) ($provider->options['body'] ?? []));
    }

    private function anthropicBody(AiProvider $provider, string $instructions, string $prompt, ?string $image): array
    {
        $content = [['type' => 'text', 'text' => $prompt]];

        if ($image && preg_match('/^data:([^;]+);base64,(.*)$/s', $image, $m)) {
            array_unshift($content, [
                'type' => 'image',
                'source' => ['type' => 'base64', 'media_type' => $m[1], 'data' => $m[2]],
            ]);
        }

        return array_replace([
            'model' => $provider->model,
            'max_tokens' => (int) ($provider->options['max_tokens'] ?? 512),
            'system' => $instructions,
            'messages' => [['role' => 'user', 'content' => $content]],
        ], (array) ($provider->options['body'] ?? []));
    }

    /** Where each shape puts the words. */
    private function textFrom(string $protocol, ?array $json): string
    {
        if (!$json) return '';

        if ($protocol === 'anthropic-messages') {
            $parts = array_map(fn ($block) => (string) ($block['text'] ?? ''), (array) ($json['content'] ?? []));
            return trim(implode(' ', array_filter($parts)));
        }

        $message = $json['choices'][0]['message']['content'] ?? null;

        // Some gateways answer with the content split into parts.
        if (is_array($message)) {
            $message = implode(' ', array_map(fn ($part) => (string) ($part['text'] ?? ''), $message));
        }

        return trim((string) ($message ?? $json['choices'][0]['text'] ?? ''));
    }

    private function fail(AiProvider $provider, string $note, ?int $status, bool $record = true): array
    {
        if ($record && $provider->exists) $provider->forceFill(['last_error' => mb_substr($note, 0, 500)])->save();

        return ['ok' => false, 'text' => '', 'note' => $note, 'status' => $status];
    }
}
