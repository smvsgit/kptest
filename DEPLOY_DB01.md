# Karyalay Portal — SMVS DB01 deployment report

Prepared against **SMVS New Project Deployment Standard v4** (DB-aware repo deployment, 2026-09-21),
§7.8.6 and §12, which require this report *before* any deployment.

App version: **v19.27** · Report date: **2026-12-05**

---

## 1. Database decision

### `MATCH-DB01` — PostgreSQL 18 on `192.168.40.10:5433`

Recommended, and **verified by running the application against it**, not inferred.

It is a MATCH rather than an EXTEND because the portal does not actually *require* MariaDB. It
required it only because the repository shipped a MariaDB container and two pieces of code were
written in MySQL dialect. Both are now portable, and the entire test suite passes on the two
engines DB01 really offers.

| Engine | Version run | Migrations | Test suite |
|---|---|---|---|
| PostgreSQL 18 (DB01 port 5433) | **18.6** — the DB01 baseline exactly | all pass | **459 / 459 pass** |
| PostgreSQL 16 (DB01 port 5432) | 16.16 | all pass | not run; schema inspected directly |
| MariaDB 11.8 (today's engine) | 11.8.9 | all pass | **459 / 459 pass** |
| SQLite (development) | 3.54 | all pass | 459 / 459 pass |

> **One condition decides this.** The standard says existing application databases are **not**
> migrated automatically. If this deployment starts from an empty database, PostgreSQL 18 is clean
> and there is nothing to carry over. **If the data in the current MariaDB portal must come with
> it, that is a separate, planned migration and this report does not cover it** — say so and the
> alternative below applies instead.

### Alternative: `EXTEND-DB01` — if you would rather stay on MariaDB

DB01 has no MariaDB listener today (§7.4: "TCP 3306 may exist in the FortiGate policy for future
use, but there is currently no DB01 listener on 3306"). Choosing this means running the standard's
engine-extension workflow (§7.7) first: verify package support, version-aware data path under
`/srv/dbdata/mariadb/<version>/`, unique port and socket, internal-only binding, exact FortiGate
rule, local health test, then a connectivity test from PROD-1. Only then may the deployment package
point at it.

Nothing in this change prevents that. `docker-compose.db01.yml` takes `DB_CONNECTION` as a
variable, so the same image and the same compose serve either answer.

---

## 2. What the repository declared, and the evidence

| Evidence | Says |
|---|---|
| `docker-compose.yml` → `db` service | `image: mariadb:11.8` |
| `docker-compose.yml` → app/worker/scheduler env | `DB_CONNECTION: mysql`, `DB_HOST: db`, `DB_PORT: 3306` |
| `Dockerfile` | `docker-php-ext-install … pdo_mysql …` — **no PostgreSQL driver at all** |
| `config/database.php` | ships Laravel's `pgsql` connection, unused |
| `database/migrations/…_000800_…php` | audit triggers guarded by `DB::getDriverName() === 'mysql'` |
| `app/Http/Controllers/DashboardController.php` | `FIELD(media_files.id, …)` — MySQL/MariaDB only |

No single file settled it, which is what §7.8.1 warns about: the compose said MariaDB, the config
offered PostgreSQL, and the image could only ever speak to MySQL.

---

## 2b. The rest of the pre-deployment inspection (§12)

§12 asks for a fixed list before any deployment. §1, §4, §5 and §6 above cover the database,
the files, the persistent paths and the variables. These are the remaining items.

| §12 item | This application |
|---|---|
| Build type | Docker Compose, building from the repository `Dockerfile` (multi-stage: Node 22 assets → Composer vendor → `php:8.4-apache`) |
| Runtime | PHP 8.4 + Apache, Laravel 13. Entrypoint `docker/entrypoint.sh`, then `apache2-foreground`. The entrypoint waits for the database, runs `migrate --force`, caches config/routes/views and links storage — so a deployment migrates itself and needs no manual step |
| Startup command | `apache2-foreground` (app), `artisan queue:work` (worker), `artisan schedule:work` (scheduler) |
| Service dependencies | Meilisearch (in-stack, `meilisearch:7700`, internal only). **No Redis.** Queue is `database`, cache and sessions are `file` on the app volume — so nothing else has to exist for the portal to start |
| Ports | None published to the host. The app uses `expose: 80` and is reached through the Coolify proxy only |
| Healthchecks | App: `GET /up` every 30s (also a `HEALTHCHECK` in the image, so Coolify reads it in either deployment style). Worker and scheduler have their own |
| Privileges | No `privileged`, no `network_mode`, no `cap_add`, no `devices`, no GPU, and the Docker socket is **not** mounted anywhere |
| Domain | `APP_URL`, set in Coolify; `TRUSTED_PROXIES` is left dynamic because there is no host port to bypass the proxy with |
| Timezone | Container OS `TZ=Asia/Kolkata`. The application itself stays on UTC (`config/app.php`), so timestamps are stored in UTC and rendered locally — this is deliberate and should not be "corrected" on the host |

## 3. Two defects found while verifying, which would have reached production

Both were invisible on MariaDB and on the SQLite test database. They appeared the moment the portal
was pointed at a PostgreSQL cluster matching DB01.

**a) Department Admin and Department Operator could not exist.**
`users.role` was an ENUM of the four v01.00 roles. Migration `2026_09_06_000100` replaced it with a
plain string, saying so in its own comment — "role validation moves to the application layer". On
MariaDB that drops the enumeration. On PostgreSQL an ENUM is a column *plus* a CHECK constraint,
and `->change()` left `users_role_check` behind, still naming only `super-admin / admin / uploader /
viewer`. Assigning either of the two roles that same migration creates fails with a check
violation. Three tests caught it; in production it would have been the first Department Admin.

**b) A verified backup could not be restored.**
`audit_logs` is append-only at the database level. The restore clears every table before writing the
archive back — including that one — and the trigger refuses it. It passed until now only because
restores had never been exercised against an engine that has the trigger. The two operations
allowed to remove audit rows (retention pruning, and a Super Admin restoring a verified backup) now
both go through one place that knows how each engine carries that permission.

---

## 4. Files changed, and why

| File | Change | Why |
|---|---|---|
| `Dockerfile` | add `pdo_pgsql`, `libpq-dev`, `postgresql-client` | without the driver the image cannot reach DB01 at all, whatever the variables say |
| `app/Http/Controllers/DashboardController.php` | `FIELD(…)` → portable `CASE` ladder | the only MySQL-only SQL left in the application |
| `database/migrations/2026_12_05_000100_…` | PostgreSQL append-only triggers on `audit_logs` | AUD-03's database-level half was skipped on any engine but MySQL |
| `database/migrations/2026_12_05_000200_…` | drop the stale `users_role_check` | defect (a) above |
| `app/Support/AuditAppendOnly.php` | new — one bypass, three engines | defect (b) above |
| `app/Services/AuditRetentionService.php` | use it | was MySQL-only session variable |
| `app/Services/BackupService.php` | clear `audit_logs` through it | defect (b) above |
| `docker-compose.yml` | thumbnails bound to `/srv/media/…/thumbnails` | they were user media inside a named volume — blocked by §10 |
| `config/filesystems.php` | thumbnail host/container paths | so the portal can report the bind |
| `app/Services/ReadinessService.php` | probe both media binds | §9 asks for the mount source of every one |
| `app/Services/IntegrationHealthService.php` | report both binds | same |
| `docker/entrypoint.sh` | comment only | it said MariaDB; the loop is engine-agnostic |
| **`docker-compose.db01.yml`** | **new** — the production deployment copy | §7.8.5 |

`docker-compose.yml` is deliberately **kept** as the local/development shape, with its MariaDB
service intact. §7.8.5 asks for a deployment-ready copy with the original preserved.

---

## 5. Storage placement

| Data | Where it goes now | Standard |
|---|---|---|
| Uploaded originals | `/srv/media/projects/karyalayportal/uploads` bind | §2 MANDATORY NAS-backed |
| **Thumbnails** | `/srv/media/projects/karyalayportal/thumbnails` bind — **moved** | §2; they were in a named volume |
| Framework state, cache, sessions, chunk uploads | `app-storage` named volume | §2 "do not force to media" |
| Fonts and branding logo | `app-storage` named volume | §2 "small persistent config… review per app" — kept local on purpose: they are served on every page and NFS latency is not worth it |
| Live database files | DB01 `/srv/dbdata/postgresql/18/main` | §2 never `/srv/media` |
| Backups | protected local storage | §2 backups are a dedicated target — **separate work, not covered here** |

Container media paths were read from the code, not guessed: the `media` disk root is
`storage_path('app/media')` (`config/filesystems.php`), uploads land under `uploads/` and thumbnails
under `thumbnails/` (`app/Jobs/ProcessMediaFile.php`).

**Runtime identity** is `www-data` from `php:8.4-apache` — numeric **UID 33 / GID 33**, read out
of the built image, not assumed. Re-confirm on the host before creating the directories, as §3.4
requires:

```
docker run --rm <built-image> id -u www-data
docker run --rm <built-image> id -g www-data
```

---

## 6. What you must enter in Coolify

No secret value appears in any file in this repository. These are variables, not values:

| Variable | Value | Secret |
|---|---|---|
| `DB_CONNECTION` | `pgsql` | no |
| `DB_HOST` | `192.168.40.10` | no |
| `DB_PORT` | `5433` (PostgreSQL 18) or `5432` (16) | no |
| `DB_DATABASE` | the database created on DB01 | no |
| `DB_USERNAME` | the dedicated application role | no |
| `DB_PASSWORD` | set on DB01, entered here | **yes** |
| `SUPER_ADMIN_EMAIL` | first administrator | no |
| `SERVICE_PASSWORD_64_SUPERADMIN` | Coolify generates | **yes** |
| `MEILISEARCH_KEY` / `SERVICE_PASSWORD_64_MEILI` | Coolify generates | **yes** |
| `APP_URL` | the portal's address | no |
| `TZ` | `Asia/Kolkata` | no |

`docker-compose.db01.yml` fails to start rather than guess: `DB_CONNECTION`, `DB_HOST`, `DB_PORT`
and `DB_PASSWORD` are all `${VAR:?...}`.

Per §7.5, the DB01 role must be a dedicated least-privilege LOGIN —
`NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION` — and never `postgres` or `smvs_pgadmin`.

---

## 7. How this was verified

Not inferred from the files. The portal was run against database servers matching DB01, and then
the **production image itself** was built and booted against one.

**a) The image builds and carries both drivers.**

```
PDO drivers      sqlite, mysql, pgsql
runtime identity www-data uid=33 gid=33
clients          psql 17.12, mariadb 11.8 client
```

**b) The image boots on PostgreSQL 18.6 and serves the portal.** `docker-compose.db01.yml`'s
image, its real `entrypoint.sh`, `APP_ENV=production`, pointed at a PostgreSQL 18.6 server:

```
container        status=running  health=healthy
GET /up          HTTP 200
GET /login       HTTP 200
driver           pgsql
server           PostgreSQL 18.6
migrations       every one DONE, including the two new ones
seed             super admin created, 4 built-in portal roles
audit triggers   audit_logs_prevent_update, audit_logs_prevent_delete
users CHECKs     (none) - the stale constraint is gone
timezone         PHP UTC, container clock IST
```

**c) Both defects in §3 proved fixed inside that same running image**, not in a test harness:

```
stored role: department-admin
stored role: department-operator
append-only refused delete: SQLSTATE[P0001] ... Audit logs are append-only
bypass removed rows: 1
```

**d) The test suite, on every engine in play.**

| Engine | Result |
|---|---|
| PostgreSQL 18.6 — the DB01 target | **459 / 459** |
| MariaDB 11.8.9 — today's engine | **459 / 459** |
| SQLite — development | **459 / 459** |

The MariaDB run matters as much as the PostgreSQL one: it is the proof that nothing here breaks
the deployment that is running now, so the rollback in §9 is real. This suite had only ever been
run on SQLite; running it against real database servers is what exposed both defects in §3.
Migrations also run clean on **PostgreSQL 16.16**, the other DB01 cluster, with the schema then
inspected directly.

**e) The deployment file itself.** `docker-compose.db01.yml` parsed and checked: services
`app, meilisearch, worker, scheduler`; volumes `app-storage, meili-data`; no `db`; no `db-data`;
nothing depending on `db`; no host ports; no privileged mode and no Docker socket.

One thing the verification changed in the code: the readiness check writes a probe file on every
dashboard load, so the thumbnail bind is *reported* there rather than probed a second time. The
deploy-time read/write test in §8 covers it, which is what the standard asks for anyway.

## 8. Still to do on the host — not code, and not done here

Every host step, in order, with the exact commands, is in **[DEPLOY_DB01_RUNBOOK.md](DEPLOY_DB01_RUNBOOK.md)**.
In outline:

| Stage | What |
|---|---|
| 0 | PROD-1: prove `/srv/media` is the QNAP NFS mount **first** — §11 keeps Docker down if it is not |
| 1 | DB01: create `karyalay_portal` and the least-privilege `karyalay_app` role (§7.5 template) |
| 2 | DB01: confirm HBA, listener and FortiGate — verify, do not widen |
| 3 | PROD-1: TCP reachability **and** a real authenticated connection to `192.168.40.10:5433` |
| 4 | PROD-1: create the two media directories owned by UID/GID 33 |
| 5 | Coolify: enter the variables from §6 above |
| 6 | Deploy with `docker-compose.db01.yml` — the entrypoint migrates and seeds itself |
| 7 | Post-deploy acceptance (§9): container, mounts, in-container RW, engine and role, no local DB container, no DB files under `/srv/media`, upload/download, survives a redeploy, queue worker |

## 9. Rollback

The current MariaDB deployment is untouched. `docker-compose.yml` still describes it exactly as it
was, and nothing in this change writes to or alters any existing database. Rolling back is
redeploying the previous resource from `docker-compose.yml`.

Within the new deployment, the two PostgreSQL-only migrations are additive and reversible
(`down()` drops the triggers and function); the dropped `users_role_check` is deliberately not
restored, because restoring it would reject the roles the portal has used since v02.00.

## 10. STOP conditions

- The existing MariaDB data must be carried over → stop; that migration is separate work.
- `/srv/media` is not the expected QNAP NFS mount → stop (§10).
- The runtime UID/GID is not known → stop; do not guess the directory ownership.
- MariaDB is chosen instead → stop the application deployment and run the §7.7 extension on DB01
  first.
- A real password would end up in a file in this repository → stop. None does today.
