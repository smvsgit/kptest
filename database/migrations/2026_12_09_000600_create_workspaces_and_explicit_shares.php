<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Workspaces (F25) and explicit sharing (F26).
 *
 * The December review asked for two workspaces with independent schemas,
 * dictionaries, AI settings, retention, connectors and memberships, and for
 * Member / External Member semantics with direct and inherited shares.
 *
 * A workspace owns departments; an asset belongs to a workspace through the
 * department that owns it. That keeps one answer to "which workspace is this
 * in" instead of a second parallel hierarchy that could disagree with the
 * first one.
 *
 * A share is deliberately not a policy change. Public/Protected/Private still
 * say what the library as a whole may see; a share names one person or one
 * group and one thing. Nothing about an asset changes when it is shared.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('workspaces')) {
            Schema::create('workspaces', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120);
                $table->string('slug', 120)->unique();
                $table->string('description', 1000)->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_default')->default(false);
                $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
                // Everything a workspace may decide for itself: required
                // metadata fields, search vocabulary, AI provider, retention,
                // which connectors it may use, its default access policy.
                $table->json('settings')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('workspace_members')) {
            Schema::create('workspace_members', function (Blueprint $table) {
                $table->id();
                $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                // owner, admin, member, external. External is default-deny.
                $table->string('membership', 20)->default('member');
                $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['workspace_id', 'user_id']);
            });
        }

        if (!Schema::hasColumn('departments', 'workspace_id')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->unsignedBigInteger('workspace_id')->nullable()->after('id');
                $table->index('workspace_id');
            });
        }

        if (!Schema::hasTable('media_shares')) {
            Schema::create('media_shares', function (Blueprint $table) {
                $table->id();
                // 'file' or 'folder'. A folder share is inherited by what is
                // inside it; a file share on the same asset overrides it.
                $table->string('shareable_type', 10);
                $table->unsignedBigInteger('shareable_id');
                $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
                $table->foreignId('user_group_id')->nullable()->constrained('user_groups')->cascadeOnDelete();
                // 'view', 'download', or 'none' - an explicit denial, which is
                // how a child overrides a share inherited from a folder.
                $table->string('permission', 10)->default('view');
                $table->timestamp('expires_at')->nullable();
                $table->string('note', 500)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['shareable_type', 'shareable_id']);
                $table->index(['user_id', 'expires_at']);
            });
        }

        // One workspace to begin with, holding whatever departments exist, so
        // an upgrade changes nothing a user can see. A second workspace is an
        // administrator's decision, not a migration's.
        if (DB::table('workspaces')->count() === 0) {
            $id = DB::table('workspaces')->insertGetId([
                'name' => config('branding.portal_name', 'SMVS Asset Library'),
                'slug' => 'default',
                'description' => 'Every department that existed before workspaces were introduced.',
                'is_active' => true,
                'is_default' => true,
                'settings' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('departments')->whereNull('workspace_id')->update(['workspace_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('media_shares');
        Schema::dropIfExists('workspace_members');
        if (Schema::hasColumn('departments', 'workspace_id')) {
            Schema::table('departments', fn (Blueprint $table) => $table->dropColumn('workspace_id'));
        }
        Schema::dropIfExists('workspaces');
    }
};
