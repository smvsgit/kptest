<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The two operations allowed to remove audit rows, and how each engine is told.
 *
 * audit_logs is append-only in the database as well as in the model: triggers
 * refuse UPDATE and DELETE outright, so the protection holds even when
 * something reaches the table without going through the model. Exactly two
 * things are permitted to get past that, and both are deliberate acts by a
 * Super Admin:
 *
 *   - retention pruning, once Management has approved a retention period;
 *   - restoring a verified backup into a fresh database, which clears every
 *     table before writing the archived rows back.
 *
 * Each engine carries the permission differently, and nothing else in the
 * portal should have to know that:
 *
 *   MariaDB / MySQL   @karyalay_audit_retention = 1   (session variable)
 *   PostgreSQL        karyalay.audit_retention = '1'  (SET LOCAL, so it ends
 *                                                      with the transaction)
 *   SQLite and others no database trigger exists; the model guard is the whole
 *                     protection and the work runs as it is.
 */
final class AuditAppendOnly
{
    /**
     * Run $work with the append-only guard lifted for its duration, and not a
     * moment longer.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    public static function withBypass(callable $work): mixed
    {
        return match (DB::getDriverName()) {
            'pgsql' => self::inPostgresTransaction($work),
            'mysql', 'mariadb' => self::withMysqlSessionFlag($work),
            default => $work(),
        };
    }

    private static function inPostgresTransaction(callable $work): mixed
    {
        // SET LOCAL is scoped to the transaction, so the bypass cannot outlive
        // it however the work ends, and never reaches another session.
        //
        // Called with no transaction open - retention pruning - that is this
        // transaction, and the setting dies on commit. Called inside one - the
        // restore opens its own before clearing the tables - Laravel makes
        // this a savepoint and the setting lasts until that outer transaction
        // ends. That is wider than the single delete, and it is the right
        // bound: the whole of a restore is the privileged operation, not one
        // statement inside it.
        return DB::transaction(function () use ($work) {
            DB::statement("SET LOCAL karyalay.audit_retention = '1'");
            return $work();
        });
    }

    private static function withMysqlSessionFlag(callable $work): mixed
    {
        DB::statement('SET @karyalay_audit_retention = 1');
        try {
            return $work();
        } finally {
            try {
                DB::statement('SET @karyalay_audit_retention = NULL');
            } catch (Throwable) {
                // Best effort: the session ends soon enough regardless.
            }
        }
    }
}
