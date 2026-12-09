<?php

namespace App\Http\Controllers;

use App\Models\AiProvider;
use App\Services\AiOAuthService;
use App\Services\AiProviderClient;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Administering the AI services the organisation has chosen to use.
 *
 * The portal takes no view on which service that is. An administrator adds a
 * provider, authorises it with a key or by signing in through the browser,
 * tests it, and points AI tagging or optional AI search at it. Both features
 * stay off until one is pointed at them.
 *
 * A credential never comes back out of here. The screen is told whether one is
 * set, never what it is.
 */
class AiProviderController extends Controller
{
    public function index(Request $request)
    {
        $this->authoriseAdministrator($request);

        return response()->json([
            'providers' => AiProvider::orderBy('name')->get()->map->forScreen()->all(),
            'protocols' => AiProvider::PROTOCOLS,
            'auth_types' => AiProvider::AUTH_TYPES,
            'callback_url' => route('settings.ai.providers.callback'),
        ]);
    }

    public function store(Request $request, AuditService $audit)
    {
        $this->authoriseAdministrator($request);
        $data = $this->validated($request);

        $provider = new AiProvider($data + ['created_by' => $request->user()->id]);
        $provider->save();
        $provider->putCredentials($this->credentials($request));
        $provider->save();

        $audit->log($request, 'ai.provider.created', $provider, 'AI provider added.', ['name' => $provider->name]);

        return response()->json(['provider' => $provider->forScreen(), 'message' => __('messages.ai.provider_saved')]);
    }

    public function update(Request $request, AiProvider $aiProvider, AuditService $audit)
    {
        $this->authoriseAdministrator($request);
        $data = $this->validated($request, $aiProvider->id);

        $before = $aiProvider->only(array_keys($data));
        $aiProvider->fill($data);
        $aiProvider->putCredentials($this->credentials($request));
        $aiProvider->save();

        $audit->log($request, 'ai.provider.updated', $aiProvider, 'AI provider changed.',
            ['before' => $before, 'after' => $data]);

        return response()->json(['provider' => $aiProvider->forScreen(), 'message' => __('messages.ai.provider_saved')]);
    }

    public function destroy(Request $request, AiProvider $aiProvider, AuditService $audit)
    {
        $this->authoriseAdministrator($request);

        $audit->log($request, 'ai.provider.deleted', $aiProvider, 'AI provider removed.', ['name' => $aiProvider->name]);
        $aiProvider->delete();

        return response()->json(['deleted' => true, 'message' => __('messages.ai.provider_deleted')]);
    }

    /** Prove the configuration works before anything depends on it. */
    public function test(Request $request, AiProvider $aiProvider, AiProviderClient $client, AuditService $audit)
    {
        $this->authoriseAdministrator($request);

        $result = $client->test($aiProvider);
        $audit->log($request, 'ai.provider.tested', $aiProvider, 'AI provider tested.',
            ['ok' => $result['ok'], 'status' => $result['status']]);

        return response()->json([
            'ok' => $result['ok'],
            'message' => $result['ok'] ? __('messages.ai.provider_ok') : $result['note'],
            'reply' => $result['ok'] ? mb_substr($result['text'], 0, 200) : null,
        ]);
    }

    // ------------------------------------------- signing in via the browser

    public function connect(Request $request, AiProvider $aiProvider, AiOAuthService $oauth)
    {
        $this->authoriseAdministrator($request);

        try {
            $start = $oauth->authorizationUrl($aiProvider, route('settings.ai.providers.callback'));
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $request->session()->put(AiOAuthService::SESSION_KEY, $start['state']);

        // The browser is sent to the provider's own page; the portal never
        // sees the password, only the code that comes back.
        return response()->json(['redirect' => $start['url']]);
    }

    public function callback(Request $request, AiOAuthService $oauth, AuditService $audit)
    {
        $this->authoriseAdministrator($request);

        $pending = (array) $request->session()->pull(AiOAuthService::SESSION_KEY, []);
        $provider = AiProvider::find($pending['provider_id'] ?? 0);

        if (!$provider) return redirect('/settings?tab=ai&ai_signin=expired');
        if ($error = $request->query('error')) {
            $provider->forceFill(['last_error' => mb_substr((string) $error, 0, 500)])->save();
            return redirect('/settings?tab=ai&ai_signin=refused');
        }

        try {
            $ok = $oauth->exchange($provider, $pending, (string) $request->query('code'), (string) $request->query('state'));
        } catch (Throwable $e) {
            $provider->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
            $ok = false;
        }

        $audit->log($request, 'ai.provider.signin', $provider,
            $ok ? 'Signed in to AI provider.' : 'AI provider sign-in failed.', ['ok' => $ok]);

        return redirect('/settings?tab=ai&ai_signin='.($ok ? 'ok' : 'failed'));
    }

    public function disconnect(Request $request, AiProvider $aiProvider, AiOAuthService $oauth, AuditService $audit)
    {
        $this->authoriseAdministrator($request);

        $oauth->signOut($aiProvider);
        $audit->log($request, 'ai.provider.signout', $aiProvider, 'Signed out of AI provider.', []);

        return response()->json(['provider' => $aiProvider->fresh()->forScreen(), 'message' => __('messages.ai.signed_out_ok')]);
    }

    // ------------------------------------------------------------ plumbing

    private function authoriseAdministrator(Request $request): void
    {
        abort_unless(in_array($request->user()?->role, ['super-admin', 'department-admin'], true), 403);
    }

    private function validated(Request $request, ?int $ignore = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('ai_providers', 'name')->ignore($ignore)],
            'protocol' => ['required', Rule::in(AiProvider::PROTOCOLS)],
            'base_url' => ['required', 'url', 'max:500'],
            'model' => ['nullable', 'string', 'max:200'],
            'auth_type' => ['required', Rule::in(AiProvider::AUTH_TYPES)],
            'oauth_authorize_url' => ['nullable', 'url', 'max:500', 'required_if:auth_type,oauth2,both'],
            'oauth_token_url' => ['nullable', 'url', 'max:500', 'required_if:auth_type,oauth2,both'],
            'oauth_client_id' => ['nullable', 'string', 'max:300', 'required_if:auth_type,oauth2,both'],
            'oauth_scopes' => ['nullable', 'string', 'max:500'],
            'is_active' => ['required', 'boolean'],
            'timeout_seconds' => ['required', 'integer', 'min:5', 'max:120'],
            'options' => ['nullable', 'array'],
        ]);
    }

    /**
     * Only what was actually typed. A blank box means "leave what is stored",
     * so saving the form again does not wipe a key nobody retyped; the screen
     * sends null explicitly to clear one.
     *
     * @return array<string,string|null>
     */
    private function credentials(Request $request): array
    {
        $out = [];
        foreach (['api_key', 'client_secret'] as $field) {
            if (!$request->exists($field)) continue;
            $value = $request->input($field);
            $out[$field] = ($value === null || $value === '') ? null : (string) $value;
            if ($out[$field] === null && !$request->boolean('clear_'.$field)) unset($out[$field]);
        }
        return $out;
    }
}
