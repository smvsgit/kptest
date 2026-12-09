<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\Department;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\AiOAuthService;
use App\Services\AiProviderClient;
use App\Services\AiSearchService;
use App\Services\AiTaggingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Whichever AI service the organisation decides to use (review F09, F10).
 *
 * The portal takes no view on which one. An administrator adds a provider,
 * authorises it with a key or by signing in through the browser, and points a
 * feature at it. Until then nothing is sent anywhere, which is the part worth
 * testing hardest.
 */
class AiProviderTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => 'super-admin', 'department_id' => null, 'status' => 'active']);
    }

    private function operator(): User
    {
        $department = Department::firstOrCreate(['name' => 'Multimedia'], ['is_active' => true, 'is_system' => false]);

        return User::factory()->create([
            'role' => 'department-operator', 'department_id' => $department->id, 'status' => 'active',
        ]);
    }

    private function provider(array $overrides = [], array $credentials = ['api_key' => 'secret-key']): AiProvider
    {
        $provider = AiProvider::create(array_replace([
            'name' => 'House model', 'protocol' => 'openai-chat',
            'base_url' => 'https://ai.example.test/v1', 'model' => 'house-1',
            'auth_type' => 'api_key', 'is_active' => true, 'timeout_seconds' => 20,
        ], $overrides));

        if ($credentials) { $provider->putCredentials($credentials); $provider->save(); }

        return $provider->fresh();
    }

    // ----------------------------------------- nothing until it is configured

    public function test_no_provider_means_both_features_stay_off(): void
    {
        Http::fake();

        SystemSetting::put(AiTaggingService::SETTING, ['enabled' => true]);
        SystemSetting::put(AiSearchService::SETTING, ['enabled' => true]);

        $this->assertFalse(app(AiTaggingService::class)->available());
        $this->assertFalse(app(AiSearchService::class)->available());

        Http::assertNothingSent();
    }

    /** Switched on, pointed at a provider, but the provider has no key yet. */
    public function test_a_provider_without_its_credential_is_not_usable(): void
    {
        $provider = $this->provider([], []);

        $this->assertFalse($provider->isUsable());

        SystemSetting::put(AiTaggingService::SETTING, ['enabled' => true, 'provider_id' => $provider->id]);
        $this->assertFalse(app(AiTaggingService::class)->available());
    }

    public function test_a_configured_provider_switches_the_feature_on(): void
    {
        $provider = $this->provider();

        SystemSetting::put(AiSearchService::SETTING, ['enabled' => true, 'provider_id' => $provider->id]);

        $this->assertTrue($provider->isUsable());
        $this->assertTrue(app(AiSearchService::class)->available());
    }

    // --------------------------------------------- the credential never leaks

    public function test_a_credential_is_stored_encrypted_and_never_returned(): void
    {
        $provider = $this->provider([], ['api_key' => 'sk-very-secret']);

        $stored = (string) $provider->getRawOriginal('credentials_encrypted');
        $this->assertStringNotContainsString('sk-very-secret', $stored, 'The key must not sit in the clear.');
        $this->assertSame('sk-very-secret', Crypt::decryptString($stored) ? json_decode(Crypt::decryptString($stored), true)['api_key'] : null);

        $screen = $provider->forScreen();
        $this->assertArrayNotHasKey('credentials_encrypted', $screen);
        $this->assertTrue($screen['credentials']['has_api_key']);
        $this->assertStringNotContainsString('sk-very-secret', json_encode($screen));
    }

    /** Saving the form again without retyping the key keeps the key. */
    public function test_saving_without_retyping_the_key_keeps_it(): void
    {
        $provider = $this->provider([], ['api_key' => 'sk-keep-me']);

        $this->actingAs($this->superAdmin())
            ->patchJson('/settings/ai/providers/'.$provider->id, [
                'name' => 'House model', 'protocol' => 'openai-chat',
                'base_url' => 'https://ai.example.test/v1', 'model' => 'house-2',
                'auth_type' => 'api_key', 'is_active' => true, 'timeout_seconds' => 30,
            ])->assertSuccessful();

        $fresh = $provider->fresh();
        $this->assertSame('house-2', $fresh->model);
        $this->assertSame('sk-keep-me', $fresh->credentials()['api_key']);
    }

    // ---------------------------------------------------- speaking to either

    public function test_an_openai_shaped_provider_is_called_the_openai_way(): void
    {
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'ready']]]], 200)]);

        $result = app(AiProviderClient::class)->ask($this->provider(), 'be brief', 'hello');

        $this->assertTrue($result['ok']);
        $this->assertSame('ready', $result['text']);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://ai.example.test/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer secret-key')
                && $request['messages'][0]['role'] === 'system';
        });
    }

    public function test_an_anthropic_shaped_provider_is_called_the_anthropic_way(): void
    {
        Http::fake(['*' => Http::response(['content' => [['type' => 'text', 'text' => 'ready']]], 200)]);

        $provider = $this->provider([
            'protocol' => 'anthropic-messages', 'base_url' => 'https://claude.example.test/v1',
        ], ['api_key' => 'sk-ant']);

        $result = app(AiProviderClient::class)->ask($provider, 'be brief', 'hello');

        $this->assertTrue($result['ok']);
        $this->assertSame('ready', $result['text']);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://claude.example.test/v1/messages'
                && $request->hasHeader('x-api-key', 'sk-ant')
                && $request->hasHeader('anthropic-version')
                && !$request->hasHeader('Authorization');
        });
    }

    /** A base URL that is already a full endpoint is used exactly as given. */
    public function test_a_full_endpoint_is_not_rewritten(): void
    {
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'ready']]]], 200)]);

        app(AiProviderClient::class)->ask(
            $this->provider(['base_url' => 'https://azure.example.test/deployments/x/chat/completions']),
            'be brief', 'hello'
        );

        Http::assertSent(fn ($request) => $request->url() === 'https://azure.example.test/deployments/x/chat/completions');
    }

    public function test_a_refusal_is_reported_and_recorded(): void
    {
        Http::fake(['*' => Http::response(['error' => 'nope'], 429)]);
        $provider = $this->provider();

        $result = app(AiProviderClient::class)->ask($provider, 'be brief', 'hello');

        $this->assertFalse($result['ok']);
        $this->assertSame(429, $result['status']);
        $this->assertNotNull($provider->fresh()->last_error, 'The screen has to be able to say what went wrong.');
    }

    // ------------------------------------------- signing in via the browser

    public function test_signing_in_sends_the_administrator_to_the_provider(): void
    {
        $provider = $this->provider([
            'auth_type' => 'oauth2',
            'oauth_authorize_url' => 'https://login.example.test/authorize',
            'oauth_token_url' => 'https://login.example.test/token',
            'oauth_client_id' => 'portal-client',
            'oauth_scopes' => 'models.read',
        ], []);

        $redirect = $this->actingAs($this->superAdmin())
            ->postJson('/settings/ai/providers/'.$provider->id.'/connect')
            ->assertSuccessful()->json('redirect');

        $this->assertStringStartsWith('https://login.example.test/authorize?', $redirect);
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);

        $this->assertSame('code', $query['response_type']);
        $this->assertSame('portal-client', $query['client_id']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertNotEmpty($query['state']);
        // PKCE: the verifier stays here and only its hash goes out.
        $this->assertNotEmpty($query['code_challenge']);
        $this->assertStringNotContainsString(session(AiOAuthService::SESSION_KEY)['verifier'], $redirect);
    }

    public function test_the_code_is_exchanged_for_a_token_and_the_token_is_stored_encrypted(): void
    {
        Http::fake(['https://login.example.test/token' => Http::response([
            'access_token' => 'tok-abc', 'refresh_token' => 'ref-abc', 'expires_in' => 3600,
        ], 200)]);

        $provider = $this->provider([
            'auth_type' => 'oauth2',
            'oauth_authorize_url' => 'https://login.example.test/authorize',
            'oauth_token_url' => 'https://login.example.test/token',
            'oauth_client_id' => 'portal-client',
        ], []);

        $this->actingAs($this->superAdmin())
            ->postJson('/settings/ai/providers/'.$provider->id.'/connect')->assertSuccessful();
        $pending = session(AiOAuthService::SESSION_KEY);

        $this->get('/settings/ai/callback?code=the-code&state='.$pending['state'])
            ->assertRedirect('/settings?tab=ai&ai_signin=ok');

        $fresh = $provider->fresh();
        $this->assertSame('tok-abc', $fresh->credentials()['access_token']);
        $this->assertTrue($fresh->isUsable(), 'Signed in is as good as a key.');
        $this->assertStringNotContainsString('tok-abc', (string) $fresh->getRawOriginal('credentials_encrypted'));
    }

    /** A callback this portal did not start is refused before anything is exchanged. */
    public function test_a_callback_with_the_wrong_state_is_refused(): void
    {
        Http::fake();

        $provider = $this->provider([
            'auth_type' => 'oauth2',
            'oauth_authorize_url' => 'https://login.example.test/authorize',
            'oauth_token_url' => 'https://login.example.test/token',
            'oauth_client_id' => 'portal-client',
        ], []);

        $this->actingAs($this->superAdmin())
            ->postJson('/settings/ai/providers/'.$provider->id.'/connect')->assertSuccessful();

        $this->get('/settings/ai/callback?code=the-code&state=not-the-one')
            ->assertRedirect('/settings?tab=ai&ai_signin=failed');

        Http::assertNothingSent();
        $this->assertSame([], $provider->fresh()->credentials());
    }

    public function test_an_expired_token_is_refreshed_without_asking_anyone(): void
    {
        Http::fake([
            'https://login.example.test/token' => Http::response(['access_token' => 'tok-new', 'expires_in' => 3600], 200),
            '*' => Http::response(['choices' => [['message' => ['content' => 'ready']]]], 200),
        ]);

        $provider = $this->provider([
            'auth_type' => 'oauth2',
            'oauth_token_url' => 'https://login.example.test/token',
            'oauth_client_id' => 'portal-client',
            'oauth_expires_at' => now()->subMinute(),
        ], ['access_token' => 'tok-old', 'refresh_token' => 'ref-abc']);

        $result = app(AiProviderClient::class)->ask($provider, 'be brief', 'hello');

        $this->assertTrue($result['ok']);
        $this->assertSame('tok-new', $provider->fresh()->credentials()['access_token']);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer tok-new'));
    }

    public function test_signing_out_leaves_nothing_behind(): void
    {
        $provider = $this->provider(['auth_type' => 'oauth2', 'oauth_account' => 'admin@example.org'],
            ['access_token' => 'tok', 'refresh_token' => 'ref']);

        $this->actingAs($this->superAdmin())
            ->deleteJson('/settings/ai/providers/'.$provider->id.'/connect')->assertSuccessful();

        $fresh = $provider->fresh();
        $this->assertSame([], $fresh->credentials());
        $this->assertNull($fresh->oauth_account);
        $this->assertFalse($fresh->isUsable());
    }

    // --------------------------------------------------------- who may do it

    // ------------------------------------------- a key and a sign-in at once

    /**
     * A provider may hold both credentials.
     *
     * Several services offer either, and an organisation that has signed in
     * through the browser still wants the key as a standing fallback. The
     * sign-in is preferred because it is the one an administrator
     * consciously granted and it can be revoked at the provider.
     */
    public function test_a_provider_with_both_credentials_prefers_the_sign_in(): void
    {
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'ready']]]], 200)]);

        $provider = $this->provider(
            ['auth_type' => 'both', 'oauth_expires_at' => now()->addHour()],
            ['api_key' => 'secret-key', 'access_token' => 'live-token'],
        );

        $this->assertSame('oauth2', $provider->activeAuth());
        app(AiProviderClient::class)->ask($provider, 'be brief', 'hello');

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer live-token'));
    }

    public function test_a_provider_with_both_falls_back_to_the_key_when_the_sign_in_is_gone(): void
    {
        $provider = $this->provider(['auth_type' => 'both'], ['api_key' => 'secret-key']);

        $this->assertSame('api_key', $provider->activeAuth());
        $this->assertTrue($provider->isUsable());
    }

    /**
     * The point of holding both: a refusal that cannot be refreshed is not
     * an outage. One retry with the key, and only then an error.
     */
    public function test_a_refused_sign_in_retries_once_with_the_key(): void
    {
        $attempts = 0;
        Http::fake(function ($request) use (&$attempts) {
            $attempts++;

            return $request->hasHeader('Authorization', 'Bearer dead-token')
                ? Http::response(['error' => 'invalid_token'], 401)
                : Http::response(['choices' => [['message' => ['content' => 'ready']]]], 200);
        });

        $provider = $this->provider(
            // No refresh token, so the refresh cannot rescue it.
            ['auth_type' => 'both', 'oauth_expires_at' => now()->addHour()],
            ['api_key' => 'secret-key', 'access_token' => 'dead-token'],
        );

        $result = app(AiProviderClient::class)->ask($provider, 'be brief', 'hello');

        $this->assertTrue($result['ok']);
        $this->assertSame('ready', $result['text']);
        $this->assertSame(2, $attempts);
    }

    public function test_both_needs_its_oauth_urls_like_oauth_does(): void
    {
        $this->actingAs($this->superAdmin())
            ->postJson('/settings/ai/providers', [
                'name' => 'Half configured', 'protocol' => 'openai-chat',
                'base_url' => 'https://ai.example.test/v1', 'model' => 'house-1',
                'auth_type' => 'both', 'is_active' => true, 'timeout_seconds' => 20,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['oauth_authorize_url', 'oauth_token_url', 'oauth_client_id']);
    }

    public function test_an_operator_cannot_administer_providers(): void
    {
        $provider = $this->provider();
        $operator = $this->operator();

        $this->actingAs($operator)->getJson('/settings/ai/providers')->assertForbidden();
        $this->actingAs($operator)->postJson('/settings/ai/providers', [])->assertForbidden();
        $this->actingAs($operator)->deleteJson('/settings/ai/providers/'.$provider->id)->assertForbidden();
        $this->actingAs($operator)->postJson('/settings/ai/providers/'.$provider->id.'/connect')->assertForbidden();
    }

    /** OAuth without its URLs is refused at the form, not at sign-in time. */
    public function test_oauth_requires_its_urls_before_it_can_be_saved(): void
    {
        $this->actingAs($this->superAdmin())
            ->postJson('/settings/ai/providers', [
                'name' => 'Half configured', 'protocol' => 'openai-chat',
                'base_url' => 'https://ai.example.test/v1', 'model' => 'x',
                'auth_type' => 'oauth2', 'is_active' => true, 'timeout_seconds' => 20,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['oauth_authorize_url', 'oauth_token_url', 'oauth_client_id']);
    }
}
