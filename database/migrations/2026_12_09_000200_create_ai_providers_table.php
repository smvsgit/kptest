<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whichever AI service the organisation decides to use, configured here.
 *
 * AI tagging and optional AI search each shipped with their own endpoint,
 * model and api_key fields, which meant one service for each feature, the key
 * sitting in a settings row as plain JSON, and no way to change provider
 * without retyping everything. The 8 December review found both switched off
 * with nothing filled in (F09, F10).
 *
 * A provider is a row here. An administrator adds as many as they like -
 * OpenAI, Anthropic, Azure OpenAI, a Google model, an internal gateway, or
 * anything else that speaks one of the supported shapes - and points each
 * feature at one of them. Nothing is built in and no provider is preferred.
 *
 * Credentials never sit in the clear: api keys, client secrets and OAuth
 * tokens all live inside credentials_encrypted, the same way an integration
 * connection stores its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);

            // The request shape to speak, not a brand: a provider nobody has
            // heard of still works if it answers like one of these.
            $table->string('protocol', 32)->default('openai-chat');

            $table->string('base_url', 500);
            $table->string('model', 200)->nullable();

            // api_key | oauth2 | none. "none" is a gateway on the internal
            // network that authorises by address.
            $table->string('auth_type', 16)->default('api_key');

            // OAuth 2.0, when the provider offers it. Browser sign-in, the way
            // an editor signs you in, rather than pasting a long-lived key.
            $table->string('oauth_authorize_url', 500)->nullable();
            $table->string('oauth_token_url', 500)->nullable();
            $table->string('oauth_client_id', 300)->nullable();
            $table->string('oauth_scopes', 500)->nullable();
            $table->timestamp('oauth_expires_at')->nullable();
            $table->string('oauth_account', 300)->nullable(); // who is signed in, for the screen

            $table->text('credentials_encrypted')->nullable();

            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('timeout_seconds')->default(20);

            // Free-form, for a provider that needs one extra header or field.
            $table->json('options')->nullable();

            $table->timestamp('last_ok_at')->nullable();
            $table->string('last_error', 500)->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('name');
            $table->index(['is_active', 'protocol']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_providers');
    }
};
