<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Folder templates (F28) and the project context a folder carries (F29).
 *
 * The 8 December review asked for two things that turn out to be one thing.
 * A template is how a project tree gets built; the context is what that tree
 * then tells the assets inside it. Building the tree by hand and typing the
 * year on every upload are the same gap seen from two ends.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('folder_templates')) {
            Schema::create('folder_templates', function (Blueprint $table) {
                $table->id();
                // Null means the template is offered to every department.
                $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
                $table->string('name', 120);
                $table->string('description', 1000)->nullable();
                // The tree itself: nodes with a name, an optional folder role,
                // and an optional repeat group. See FolderTemplateService.
                $table->json('structure');
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['department_id', 'is_active']);
            });
        }

        Schema::table('media_folders', function (Blueprint $table) {
            // What this folder is within a project: project, stage, scene or
            // nothing in particular. Plain folders keep a null role.
            if (!Schema::hasColumn('media_folders', 'folder_role')) {
                $table->string('folder_role', 20)->nullable()->after('name');
            }
            // The context this folder contributes to everything beneath it:
            // year, project name, Azure ID, stage, scene.
            if (!Schema::hasColumn('media_folders', 'context')) {
                $table->json('context')->nullable()->after('folder_role');
            }
            if (!Schema::hasColumn('media_folders', 'template_id')) {
                $table->unsignedBigInteger('template_id')->nullable()->after('context');
            }
        });
    }

    public function down(): void
    {
        Schema::table('media_folders', function (Blueprint $table) {
            foreach (['template_id', 'context', 'folder_role'] as $column) {
                if (Schema::hasColumn('media_folders', $column)) $table->dropColumn($column);
            }
        });

        Schema::dropIfExists('folder_templates');
    }
};
