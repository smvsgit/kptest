<?php

namespace App\Http\Middleware;

use App\Models\FontFamily;
use App\Models\SystemSetting;
use App\Services\LocaleResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** lang/<locale>/ui.php as {"nav.browse": "Browse Files", ...}. */
    private function uiCatalogue(string $locale): array
    {
        $flatten = static function (array $items, string $prefix = '') use (&$flatten): array {
            $out = [];
            foreach ($items as $key => $value) {
                $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
                if (is_array($value)) {
                    $out += $flatten($value, $path);
                    continue;
                }
                $out[$path] = (string) $value;
            }
            return $out;
        };

        $lines = trans('ui', [], $locale);
        // trans() hands back the key itself when the file is missing, so an
        // absent catalogue degrades to English rather than to a blank screen.
        if (! is_array($lines)) $lines = is_array(trans('ui', [], 'en')) ? trans('ui', [], 'en') : [];

        return $flatten($lines);
    }

    public function share(Request $request): array
    {
        $assignments = [
            'global' => 'hind-vadodara',
            'gujarati' => 'hind-vadodara',
            'hindi' => 'noto-sans-devanagari',
            'english' => 'inter',
        ];
        $selected = [];
        $hasSettings = Schema::hasTable('system_settings');

        if ($hasSettings && Schema::hasTable('font_families')) {
            $assignments = SystemSetting::valueFor('appearance.fonts', $assignments);
            $slugs = array_values(array_unique(array_filter($assignments)));
            $selected = FontFamily::with('files')->whereIn('slug', $slugs)->get();
        }

        // Branding and the locale are decided by LocaleResolver, which the
        // SetLocale middleware has already applied by the time we get here.
        // Reading it back keeps one answer to "what language is this request",
        // which plain JSON endpoints and middleware rely on just as much.
        $locales = app(LocaleResolver::class);
        $branding = $locales->branding();

        $portalName = trim((string) ($branding['portal_name'] ?? '')) ?: config('branding.portal_name');
        $loginText = trim((string) ($branding['login_text'] ?? '')) ?: 'Secure office media and document portal';
        $defaultLanguage = $locales->defaultLanguage();
        $locale = app()->getLocale();

        $logoPath = is_string($branding['logo_path'] ?? null) ? trim($branding['logo_path']) : '';
        $branding = [
            ...$branding,
            'portal_name' => $portalName,
            'login_text' => $loginText,
            'default_language' => $defaultLanguage,
            'logo_path' => $logoPath ?: null,
            'logo_url' => $logoPath ? '/storage/'.ltrim($logoPath, '/') : '/logo.svg',
        ];

        return [
            ...parent::share($request),
            'auth' => ['user' => $request->user()],
            'flash' => [
                'success' => fn () => session('success'),
                'warning' => fn () => session('warning'),
            ],
            'appearance' => [
                'assignments' => $assignments,
                'families' => $selected,
            ],
            'branding' => $branding,
            'locale' => $locale,
            // How far this user reaches into each section of the Settings
            // console: 'none', 'view' or 'edit'. The screen draws its tabs from
            // this, and the same answer guards the routes. (Review F05.)
            'settingsAccess' => $request->user()?->settingsAccessMap() ?? [],
            // The whole interface catalogue, flattened to dot keys. It is a few
            // kilobytes and every screen draws on it, so sending it with the
            // page beats a round trip the moment a label renders.
            'translations' => $this->uiCatalogue($locale),
        ];
    }
}
