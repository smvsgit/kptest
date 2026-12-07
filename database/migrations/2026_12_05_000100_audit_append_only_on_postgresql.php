<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The append-only guard on audit_logs, for PostgreSQL.
 *
 * AUD-03 asks that a normal administrator cannot modify or delete the audit
 * trail. The model refuses it in PHP, and on MariaDB a pair of triggers
 * refuses it in the database as well, so the protection survives anything that
 * reaches the table by another route.
 *
 * Those triggers were written `if (DB::getDriverName() === 'mysql')`. On
 * PostgreSQL - the SMVS DB01 baseline - that branch is simply skipped, and the
 * database-level half of AUD-03 disappears without a word. This restores it.
 *
 * Retention must still be able to prune. MariaDB's triggers let a delete
 * through when the session variable `@karyalay_audit_retention` is 1;
 * PostgreSQL has no such variable, so the same intent is expressed with a
 * custom setting, `karyalay.audit_retention`, set with SET LOCAL inside the
 * pruning transaction and therefore gone again the moment it commits.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql' || !Schema::hasTable('audit_logs')) return;

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION karyalay_audit_logs_append_only() RETURNS trigger AS $$
            BEGIN
                IF COALESCE(current_setting('karyalay.audit_retention', true), '0') <> '1' THEN
                    RAISE EXCEPTION 'Audit logs are append-only';
                END IF;
                RETURN COALESCE(NEW, OLD);
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        foreach (['update' => 'UPDATE', 'delete' => 'DELETE'] as $name => $event) {
            DB::unprepared("DROP TRIGGER IF EXISTS audit_logs_prevent_{$name} ON audit_logs");
            DB::unprepared(
                "CREATE TRIGGER audit_logs_prevent_{$name} BEFORE {$event} ON audit_logs "
                .'FOR EACH ROW EXECUTE FUNCTION karyalay_audit_logs_append_only()'
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql' || !Schema::hasTable('audit_logs')) return;

        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_prevent_update ON audit_logs');
        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_prevent_delete ON audit_logs');
        DB::unprepared('DROP FUNCTION IF EXISTS karyalay_audit_logs_append_only()');
    }
};
