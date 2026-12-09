<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Approved connector scopes and their index (F27).
 *
 * The review was explicit about what would not do: "Do not substitute a whole
 * account crawl or individual reference records for recursive scoped
 * indexing." So a scope is a named folder that somebody approved, indexing
 * walks it and only it, and removing the scope removes what it indexed.
 *
 * The index is a catalogue, not a copy. It holds names, paths, ids and sizes
 * so the portal can search and link; the bytes stay where they are. That is
 * the whole point of a reference-only connector, and it is also why removing
 * a scope is enough to withdraw access - there is nothing else to delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('integration_scopes')) {
            Schema::create('integration_scopes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('integration_connection_id')->constrained('integration_connections')->cascadeOnDelete();
                // The folder this scope is rooted at: a Drive folder id, or a
                // path relative to a NAS connection's root.
                $table->string('remote_id', 255);
                $table->string('name', 255);
                $table->string('path', 1000)->nullable();
                // Default on, as the extension asks.
                $table->boolean('include_in_search')->default(true);
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('item_count')->default(0);
                $table->timestamp('last_indexed_at')->nullable();
                $table->string('last_error', 1000)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['integration_connection_id', 'remote_id']);
            });
        }

        if (!Schema::hasTable('integration_scope_items')) {
            Schema::create('integration_scope_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('integration_scope_id')->constrained('integration_scopes')->cascadeOnDelete();
                $table->string('remote_id', 255);
                $table->string('parent_remote_id', 255)->nullable();
                $table->string('name', 500);
                $table->string('path', 1000)->nullable();
                $table->string('mime_type', 150)->nullable();
                $table->boolean('is_folder')->default(false);
                $table->unsignedBigInteger('size')->nullable();
                $table->string('web_url', 1000)->nullable();
                $table->timestamp('modified_at')->nullable();
                $table->timestamp('indexed_at')->nullable();
                $table->timestamps();
                $table->unique(['integration_scope_id', 'remote_id']);
                $table->index(['integration_scope_id', 'is_folder']);
                $table->index('name');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_scope_items');
        Schema::dropIfExists('integration_scopes');
    }
};
