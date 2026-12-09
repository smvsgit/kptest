<?php

namespace App\Services;

use App\Models\AiProvider;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Optional AI assistance for search. Off unless an administrator turns it on,
 * and off again on every query unless the person searching asks for it.
 *
 * The review (F07) asked for AI search "as a separately enabled, explicit
 * optional mode without slowing or silently replacing native queries". So this
 * does not replace anything: it widens a query with extra terms, which are then
 * fed to the same Meilisearch pipeline as the words the user typed. Native
 * search runs first and its order is kept; the AI terms only add to the tail.
 *
 * Nothing here chooses a provider. The endpoint, model and key are the
 * administrator's, and any OpenAI-shaped chat-completions service will do.
 * With no endpoint configured the service reports itself unavailable rather
 * than guessing.
 */
class AiSearchService
{
    public const SETTING = 'search.ai';

    public const DEFAULTS = [
        'enabled' => false,
        'endpoint' => '',
        'model' => '',
        'api_key' => '',
        'provider_id' => null,
        'timeout_seconds' => 6,
        'max_terms' => 6,
        'instructions' => 'You expand search queries for an archive of Hindu satsang media: events, mandirs, people, dates and places. Reply with search terms only, comma separated, no sentences.',
    ];

    public function settings(): array
    {
        return array_replace(self::DEFAULTS, SystemSetting::valueFor(self::SETTING, []) ?: []);
    }

    /** Configured and switched on. The query still has to ask for it. */
    public function available(): bool
    {
        if (!($this->settings()['enabled'] ?? false)) return false;

        $provider = $this->provider();

        return $provider !== null && $provider->isUsable();
    }

    /**
     * The AI service this feature is pointed at. Either one of the configured
     * providers, or the older per-feature endpoint read as an unsaved one, so
     * there is a single request path either way.
     */
    public function provider(): ?AiProvider
    {
        $settings = $this->settings();

        if ($id = (int) ($settings['provider_id'] ?? 0)) {
            return AiProvider::find($id);
        }

        if (trim((string) ($settings['endpoint'] ?? '')) === '' || trim((string) ($settings['model'] ?? '')) === '') {
            return null;
        }

        $legacy = new AiProvider([
            'name' => 'inline', 'protocol' => 'openai-chat',
            'base_url' => (string) $settings['endpoint'], 'model' => (string) $settings['model'],
            'auth_type' => trim((string) ($settings['api_key'] ?? '')) !== '' ? 'api_key' : 'none',
            'is_active' => true, 'timeout_seconds' => max(1, (int) ($settings['timeout_seconds'] ?: 6)),
        ]);
        if ($key = trim((string) ($settings['api_key'] ?? ''))) $legacy->putCredentials(['api_key' => $key]);

        return $legacy;
    }

    /**
     * Extra terms for one query.
     *
     * Returns `used` false and a reason whenever the AI step did not happen —
     * switched off, not configured, refused, timed out, or nothing useful
     * came back. The caller shows that to the person searching, so an AI
     * search that quietly degraded into a normal one is never mistaken for an
     * AI result.
     *
     * @return array{terms: string[], used: bool, note: ?string}
     */
    public function expand(string $query): array
    {
        $query = trim($query);
        if ($query === '') return ['terms' => [], 'used' => false, 'note' => null];
        if (!$this->available()) {
            return ['terms' => [], 'used' => false, 'note' => __('messages.search.ai_unavailable')];
        }

        $settings = $this->settings();

        $result = app(AiProviderClient::class)->ask(
            $this->provider(),
            (string) ($settings['instructions'] ?: self::DEFAULTS['instructions']),
            $query
        );

        try {
            if (!$result['ok']) {
                return ['terms' => [], 'used' => false, 'note' => $result['note']];
            }

            $terms = $this->termsFrom($result['text'], (int) ($settings['max_terms'] ?: 6), $query);
            if (!$terms) {
                return ['terms' => [], 'used' => false, 'note' => __('messages.search.ai_no_terms')];
            }

            return ['terms' => $terms, 'used' => true, 'note' => null];
        } catch (Throwable $e) {
            report($e);
            return ['terms' => [], 'used' => false, 'note' => __('messages.search.ai_failed')];
        }
    }

    /**
     * Pull comma-separated terms out of whatever the provider answered with.
     * Anything that is not a short, plain term is dropped rather than passed
     * on to the search engine.
     */
    private function termsFrom(mixed $payload, int $max, string $query): array
    {
        $text = $payload;
        if (is_array($text)) $text = implode(',', array_filter($text, 'is_string'));
        if (!is_string($text)) return [];
        if (($decoded = json_decode($text, true)) && is_array($decoded)) {
            $decoded = $decoded['terms'] ?? $decoded;
            if (is_array($decoded)) $text = implode(',', array_filter($decoded, 'is_string'));
        }

        $seen = [mb_strtolower($query) => true];
        $out = [];
        foreach (preg_split('/[,\n;]+/u', $text) ?: [] as $piece) {
            $term = trim(preg_replace('/^[\s\-\*\d\.\)]+/u', '', (string) $piece) ?? '');
            if ($term === '' || mb_strlen($term) > 60) continue;
            $key = mb_strtolower($term);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $out[] = $term;
            if (count($out) >= max(1, $max)) break;
        }
        return $out;
    }
}
