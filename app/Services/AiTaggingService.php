<?php

namespace App\Services;

use App\Models\AiProvider;
use App\Models\MediaFile;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Tag suggestions for one image, asked for one at a time.
 *
 * The review (F08) was explicit about the shape: "Add an explicit AI tagging
 * button for supported images; process only on request, show editable
 * suggestions, let user accept/reject, preserve existing tags... Do not
 * automatically call AI on every upload."
 *
 * So nothing here is wired to the upload pipeline or to a queue job. It is
 * called from one endpoint, which a person reaches by pressing a button, and
 * it returns words for them to accept or reject. It never writes a tag.
 */
class AiTaggingService
{
    public const SETTING = 'tagging.ai';

    /** What the vision call will accept. Anything else is refused before any cost. */
    public const SUPPORTED = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /** A frame bigger than this is not sent; the thumbnail is used instead. */
    public const MAX_BYTES = 4 * 1024 * 1024;

    public const DEFAULTS = [
        'enabled' => false,
        'endpoint' => '',
        'model' => '',
        'api_key' => '',
        'provider_id' => null,
        'timeout_seconds' => 20,
        'max_tags' => 8,
        'instructions' => 'Suggest short search tags for this photograph from a Hindu satsang archive: what is happening, who or what is shown, the kind of occasion, and the setting. Reply with tags only, comma separated, lower case, no sentences.',
    ];

    public function settings(): array
    {
        return array_replace(self::DEFAULTS, SystemSetting::valueFor(self::SETTING, []) ?: []);
    }

    public function available(): bool
    {
        if (!($this->settings()['enabled'] ?? false)) return false;

        $provider = $this->provider();

        return $provider !== null && $provider->isUsable();
    }

    /**
     * The AI service this feature is pointed at.
     *
     * An administrator picks one of the configured providers. Where the older
     * per-feature endpoint and model are still filled in instead, they are
     * read as an unsaved provider so there is only ever one request path.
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
            'is_active' => true, 'timeout_seconds' => (int) ($settings['timeout_seconds'] ?: 20),
        ]);
        if ($key = trim((string) ($settings['api_key'] ?? ''))) $legacy->putCredentials(['api_key' => $key]);

        return $legacy;
    }

    public function supports(MediaFile $media): bool
    {
        if ($media->type !== 'image') return false;
        $ext = strtolower(pathinfo((string) $media->name, PATHINFO_EXTENSION));
        return in_array($ext, self::SUPPORTED, true);
    }

    /**
     * Ask for tags for one asset.
     *
     * @return array{tags: string[], used: bool, note: ?string}
     */
    public function suggest(MediaFile $media): array
    {
        if (!$this->available()) {
            return ['tags' => [], 'used' => false, 'note' => __('messages.tagging.unavailable')];
        }
        if (!$this->supports($media)) {
            return ['tags' => [], 'used' => false, 'note' => __('messages.tagging.unsupported')];
        }

        $image = $this->readableImage($media);
        if (!$image) {
            return ['tags' => [], 'used' => false, 'note' => __('messages.tagging.no_image')];
        }

        $settings = $this->settings();

        // One place knows how to talk to a provider, so a configured provider
        // row and the older inline endpoint reach the same code.
        $result = app(AiProviderClient::class)->ask(
            $this->provider(),
            (string) ($settings['instructions'] ?: self::DEFAULTS['instructions']),
            (string) $media->name,
            $image
        );

        try {
            if (!$result['ok']) {
                return ['tags' => [], 'used' => false, 'note' => $result['note']];
            }

            $tags = $this->tagsFrom($result['text'], (int) ($settings['max_tags'] ?: 8), $media->tags ?? []);
            if (!$tags) {
                return ['tags' => [], 'used' => false, 'note' => __('messages.tagging.nothing_new')];
            }

            return ['tags' => $tags, 'used' => true, 'note' => null];
        } catch (Throwable $e) {
            report($e);
            return ['tags' => [], 'used' => false, 'note' => __('messages.tagging.failed')];
        }
    }

    /** The thumbnail if there is one, else the original while it is small enough. */
    private function readableImage(MediaFile $media): ?string
    {
        $disk = Storage::disk('media');
        foreach (array_filter([$media->thumbnail_path, $media->file_path]) as $path) {
            if (str_starts_with((string) $path, 'http')) continue;
            if (!$disk->exists($path)) continue;
            if ($disk->size($path) > self::MAX_BYTES) continue;
            $mime = $disk->mimeType($path) ?: 'image/jpeg';
            return 'data:'.$mime.';base64,'.base64_encode($disk->get($path));
        }
        return null;
    }

    /**
     * Short, plain words only, and never one the asset already carries — the
     * point is what to add, not a list the person has to weed.
     */
    private function tagsFrom(mixed $payload, int $max, array $existing): array
    {
        // The reply as words. A provider that answers with a JSON array of
        // tags instead of a sentence is still read.
        $text = $payload;
        if (is_array($text)) $text = implode(',', array_filter($text, 'is_string'));
        if (!is_string($text)) return [];
        if (($decoded = json_decode($text, true)) && is_array($decoded)) {
            $decoded = $decoded['tags'] ?? $decoded;
            if (is_array($decoded)) $text = implode(',', array_filter($decoded, 'is_string'));
        }

        $seen = [];
        foreach ($existing as $tag) $seen[mb_strtolower(trim((string) $tag))] = true;

        $out = [];
        foreach (preg_split('/[,\n;]+/u', $text) ?: [] as $piece) {
            $tag = trim(preg_replace('/^[\s\-\*\d\.\)]+/u', '', (string) $piece) ?? '');
            if ($tag === '' || mb_strlen($tag) > 40) continue;
            $key = mb_strtolower($tag);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $out[] = $tag;
            if (count($out) >= max(1, $max)) break;
        }
        return $out;
    }
}
