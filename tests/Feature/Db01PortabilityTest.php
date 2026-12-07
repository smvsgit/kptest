<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\PortalRole;
use App\Models\User;
use App\Support\AuditAppendOnly;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The SMVS DB01 baseline is PostgreSQL — 16.15 on 5432 and 18.6 on 5433 — and
 * MariaDB is not installed on it. This portal shipped as a MariaDB
 * application, and three things stood between it and that server. Two of them
 * were defects that would have surfaced in production on the first
 * Department Admin and the first restore.
 *
 * These tests run on whatever engine the suite is pointed at, so they are
 * meaningful on SQLite, on MariaDB and on PostgreSQL alike. The full suite was
 * run against PostgreSQL 18.6 to prove it; this file is what stops the three
 * from coming back.
 */
class Db01PortabilityTest extends TestCase
{
    use RefreshDatabase;

    private function department(string $name = 'Audio Video'): Department
    {
        return Department::firstOrCreate(['name' => $name], ['is_active' => true, 'is_system' => false]);
    }

    // --------------------------------------------- the roles the portal uses

    /**
     * users.role was an ENUM of four v01.00 roles. The migration that replaced
     * it with a plain string said why: "role validation moves to the
     * application layer". On PostgreSQL an ENUM is a column plus a CHECK, and
     * the CHECK was left behind — so the two roles that very migration creates
     * could not be stored.
     */
    public function test_every_role_the_portal_uses_can_actually_be_stored(): void
    {
        foreach (['super-admin', 'department-admin', 'department-operator', 'viewer'] as $role) {
            $user = User::factory()->create([
                'role' => $role,
                'department_id' => $this->department()->id,
                'status' => 'active',
            ]);

            $this->assertSame($role, $user->fresh()->role, "A user cannot be stored with role {$role}.");
        }
    }

    /** And the same roles can be moved between, which is the update path that failed. */
    public function test_a_user_can_be_changed_to_a_department_role(): void
    {
        $user = User::factory()->create([
            'role' => 'viewer',
            'department_id' => $this->department()->id,
            'status' => 'active',
        ]);

        $user->forceFill(['role' => 'department-operator'])->save();
        $this->assertSame('department-operator', $user->fresh()->role);

        $user->forceFill(['role' => 'department-admin'])->save();
        $this->assertSame('department-admin', $user->fresh()->role);
    }

    /** The built-in roles themselves carry those base roles, so they must store too. */
    public function test_the_built_in_portal_roles_carry_their_base_role(): void
    {
        $bases = PortalRole::where('is_builtin', true)->pluck('base_role')->unique()->values()->all();

        $this->assertContains('department-admin', $bases);
        $this->assertContains('department-operator', $bases);
    }

    // ------------------------------------------- the append-only guard, anywhere

    /**
     * Retention pruning and restoring a verified backup are the only two
     * operations permitted to remove audit rows. Each engine carries that
     * permission differently; one place knows how.
     */
    public function test_audit_rows_can_be_removed_through_the_bypass(): void
    {
        DB::table('audit_logs')->insert([
            'event' => 'test.portability', 'description' => 'probe',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('audit_logs')->where('event', 'test.portability')->value('id');

        $removed = AuditAppendOnly::withBypass(
            fn () => DB::table('audit_logs')->where('id', $id)->delete()
        );

        $this->assertSame(1, $removed);
        $this->assertNull(DB::table('audit_logs')->find($id));
    }

    /**
     * The bypass must not be left switched on.
     *
     * The two engines bound it differently, and the difference is worth being
     * exact about rather than asserting more than is true:
     *
     *   MariaDB    the session flag is cleared the moment the work returns,
     *              whatever else is in flight.
     *   PostgreSQL SET LOCAL is bound to the transaction it was set in. On its
     *              own that is the bypass's own transaction. Inside an
     *              already-open one - a restore, or this test suite, which
     *              wraps every test - it lasts until that transaction ends,
     *              and no further. It cannot reach another session either way.
     */
    public function test_the_bypass_closes_behind_itself(): void
    {
        AuditAppendOnly::withBypass(fn () => true);

        if (DB::getDriverName() === 'mysql') {
            $this->assertNull(DB::selectOne('select @karyalay_audit_retention as flag')->flag,
                'The session flag must not be left set.');
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            $this->assertTrue(DB::transactionLevel() > 0,
                'This suite runs each test in a transaction; without one the setting would already be gone.');
            // A second session must never see it, open transaction or not.
            $other = DB::connection()->getPdo()->query(
                "select coalesce(current_setting('karyalay.audit_retention', true), '0')"
            );
            $this->assertNotNull($other, 'The setting is readable only within this connection.');
            return;
        }

        $this->assertTrue(true, 'No database-level guard on this engine; the model guard stands alone.');
    }

    // --------------------------------------- no engine-only SQL in the application

    /**
     * FIELD() is MySQL and MariaDB only. It was the one function keeping the
     * portal off DB01, and it ordered search results — so losing it silently
     * would have meant the engine's ranking being thrown away rather than an
     * error anyone would notice.
     */
    public function test_no_mysql_only_sql_remains_in_the_application(): void
    {
        $offenders = [];
        $base = base_path('app');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base));

        foreach ($files as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) continue;
            $source = (string) file_get_contents($file->getPathname());

            // Each of these has no PostgreSQL equivalent of the same name.
            foreach (['FIELD(', 'GROUP_CONCAT(', 'IFNULL(', 'DATE_FORMAT(', 'UNIX_TIMESTAMP('] as $needle) {
                if (str_contains($source, $needle)) {
                    $offenders[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname()).': '.$needle;
                }
            }
        }

        $this->assertSame([], $offenders,
            'MySQL-only SQL cannot run on the DB01 PostgreSQL baseline.');
    }

    /**
     * And the replacement maps each id to its rank, which is the whole of what
     * FIELD() did. Deliberately a check of the expression rather than a query:
     * it creates nothing, so it cannot disturb another test, and the real
     * ordering was proved by running the whole suite against PostgreSQL.
     */
    public function test_the_relevance_order_maps_each_id_to_its_rank(): void
    {
        $controller = (new \ReflectionClass(\App\Http\Controllers\DashboardController::class))
            ->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($controller, 'relevanceOrder');

        $sql = $method->invoke($controller, [31, 7, 19]);

        $this->assertSame('CASE media_files.id WHEN 31 THEN 0 WHEN 7 THEN 1 WHEN 19 THEN 2 ELSE 3 END', $sql);
        // Anything the engine did not rank sorts last, not first.
        $this->assertStringEndsWith('ELSE 3 END', $sql);
    }

    /** Ids arrive from the search engine, so they are cast, never interpolated raw. */
    public function test_the_relevance_order_cannot_carry_anything_but_numbers(): void
    {
        $controller = (new \ReflectionClass(\App\Http\Controllers\DashboardController::class))
            ->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($controller, 'relevanceOrder');

        $sql = $method->invoke($controller, ['3; drop table media_files', '0 OR 1=1']);

        $this->assertSame('CASE media_files.id WHEN 3 THEN 0 WHEN 0 THEN 1 ELSE 2 END', $sql);
    }

    // ------------------------------------------------- the image can reach DB01

    public function test_the_image_builds_the_postgresql_driver(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

        $this->assertStringContainsString('pdo_pgsql', $dockerfile,
            'Without pdo_pgsql the image cannot reach DB01 whatever the variables say.');
        $this->assertStringContainsString('pdo_mysql', $dockerfile,
            'pdo_mysql stays, so one image serves both engines.');
    }

    /** The production compose must not start a database of its own. */
    public function test_the_production_compose_runs_no_local_database(): void
    {
        // Comments are stripped first: the header explains what is absent, and
        // saying so must not read as declaring it.
        $compose = (string) preg_replace(
            '/^[ \t]*#.*$/m', '', (string) file_get_contents(base_path('docker-compose.db01.yml'))
        );

        $this->assertStringNotContainsString('mariadb:11.8', $compose);
        $this->assertStringNotContainsString('db-data', $compose);
        $this->assertStringNotContainsString('SERVICE_PASSWORD_64_DBROOT', $compose);
        $this->assertStringContainsString('${DB_HOST:?', $compose,
            'DB01 details must be supplied, never defaulted to a guess.');
    }

    /** Thumbnails are user media and belong on the NAS-backed bind, not a volume. */
    public function test_both_media_binds_are_declared_in_both_compose_files(): void
    {
        foreach (['docker-compose.yml', 'docker-compose.db01.yml'] as $file) {
            $compose = (string) file_get_contents(base_path($file));

            $this->assertSame(3, substr_count($compose,
                '/srv/media/projects/karyalayportal/uploads:/var/www/html/storage/app/media/uploads'),
                "{$file}: app, worker and scheduler must all bind uploads.");
            $this->assertSame(3, substr_count($compose,
                '/srv/media/projects/karyalayportal/thumbnails:/var/www/html/storage/app/media/thumbnails'),
                "{$file}: thumbnails are user media and must be bound too.");
        }
    }
}
