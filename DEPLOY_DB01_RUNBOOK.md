# Karyalay Portal — DB01 deployment runbook

Everything to do on the hosts, in order, before and after the deployment. Nothing here is code;
all of it is on **DB01** (`192.168.40.10`), **PROD-1** (`192.168.20.10`) or in **Coolify**.

Read [DEPLOY_DB01.md](DEPLOY_DB01.md) first — it carries the database decision, the evidence and
what changed in the repository. This file is the hands-on sequence.

Written against **SMVS New Project Deployment Standard v4** (2026-09-21). The § numbers below are
that document's.

**Fixed values for this project**

| | |
|---|---|
| Project slug | `karyalayportal` |
| Database engine | PostgreSQL **18** → DB01 `192.168.40.10:5433` |
| Media root | `/srv/media/projects/karyalayportal/` |
| Container media paths | `/var/www/html/storage/app/media/uploads`, `/var/www/html/storage/app/media/thumbnails` |
| Runtime identity | `www-data` — **UID 33 / GID 33** (read out of the built image) |

> Placeholders are written `<like_this>`. Replace them. **Never type a real password into a file,
> a ticket or a chat message** (§7.5.5).

---

## Stage 0 — PROD-1: prove the NAS mount before anything else

§11: PROD-1's Docker has a systemd dependency on `/srv/media`. If the QNAP NFS cannot mount,
Docker deliberately stays down rather than writing into an empty local directory. So this check
comes first, not last.

```
findmnt -T /srv/media -o TARGET,SOURCE,FSTYPE,OPTIONS
```

Must show:

```
TARGET      SOURCE                                           FSTYPE
/srv/media  192.168.10.10:/smvs_hosting_server_live_media    nfs4
```

**STOP if it does not** (§10). Do not create directories, do not deploy.

Also confirm Docker's own data root is on local storage, not the NAS:

```
docker info --format '{{.DockerRootDir}}'
```

Expected `/srv/appdata/docker` (§2).

---

## Stage 1 — DB01: create the database and the application role

SSH to DB01 (`192.168.40.10`) from an approved Corporate Admin source (§7.4).

### 1.1 Confirm you are on the right cluster

```
pg_lsclusters
```

Expect PostgreSQL **18** online on port **5433**, data directory `/srv/dbdata/postgresql/18/main`
(§7.2). If 18 is not online, stop — §7.6 governs cluster work, not this runbook.

### 1.2 Open a psql session on the 18 cluster

```
sudo -u postgres /usr/lib/postgresql/18/bin/psql -p 5433 -d postgres
```

### 1.3 Create the role and the database (§7.5 template)

Run these inside that psql session. `\password` prompts interactively — that is the point; the
password never reaches a file, a log or your shell history.

```
CREATE ROLE karyalay_app LOGIN
  NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION;
```

```
\password karyalay_app
```

```
CREATE DATABASE karyalay_portal OWNER karyalay_app;
```

```
REVOKE ALL ON DATABASE karyalay_portal FROM PUBLIC;
```

```
GRANT CONNECT, TEMPORARY ON DATABASE karyalay_portal TO karyalay_app;
```

Generate the password with something you do not then have to remember:

```
openssl rand -base64 48 | tr -d '/+=' | head -c 40
```

### 1.4 Verify, still in psql

```
\du karyalay_app
```

```
\l+ karyalay_portal
```

`karyalay_app` must show **no** Superuser, Create DB, Create role or Replication attributes, and
must be the **Owner** of `karyalay_portal`. Then `\q`.

### 1.5 Two things this application does *not* need

- **No extensions.** Nothing in the portal's migrations calls `CREATE EXTENSION`, so the
  application role never needs elevated rights for one.
- **No separate schema grant.** The portal uses `search_path = public`. On PostgreSQL 15 and later
  `PUBLIC` lost `CREATE` on the `public` schema, which breaks many applications — but because §7.5
  makes the application role the database **owner**, it has that right already. This is why the
  `OWNER` clause in 1.3 matters and must not be dropped.

**Never use `postgres` or `smvs_pgadmin` as the application login** (§7.2, §10).

---

## Stage 2 — DB01: confirm the network path, do not widen it

Both of these should already be true from the DB01 baseline. Verify; do not change.

### 2.1 Host-based authentication

```
sudo grep -nE '^host' /etc/postgresql/18/main/pg_hba.conf
```

The PROD-1 source `192.168.20.10/32` with `scram-sha-256` must be present. §7.2: *do not broaden
this without an approved need.* If a per-database line is used rather than `all`, add
`karyalay_portal` for `karyalay_app` from `192.168.20.10/32` only — then:

```
sudo systemctl reload postgresql@18-main
```

### 2.2 Listener

```
sudo ss -lntp | grep -E '543[23]'
```

Must be bound to `127.0.0.1` and `192.168.40.10` only (§7.2).

### 2.3 FortiGate

§7.4 already allows `PROD-1 192.168.20.10 → DB01 192.168.40.10` on `5432, 5433`. Nothing new is
needed for this project. Confirm no WAN→DB01 rule exists — **a public database rule is prohibited**
(§7.4, §10).

---

## Stage 3 — PROD-1: prove the database is actually reachable

§7.5.7 asks for both: TCP reachability *and* a real authenticated connection. Run both from
PROD-1, not from your laptop.

### 3.1 TCP

```
nc -vz 192.168.40.10 5433
```

### 3.2 A real authenticated connection

Use the project's own image, so you are testing the same client the portal will use. Nothing is
installed on the host and no password lands in your shell history:

```
docker run --rm -it --entrypoint psql <built-image> "host=192.168.40.10 port=5433 dbname=karyalay_portal user=karyalay_app" -c "select version();"
```

It prompts for the password. Expect `PostgreSQL 18.6`.

**STOP if either fails.** Do not deploy an application that cannot reach its database (§10).

---

## Stage 4 — PROD-1: create the media directories

Only now, with the mount proven (Stage 0) and the runtime identity known (§3.4, §8).

### 4.1 Re-confirm the numeric identity from the image you are about to deploy

Do not take 33/33 on trust across a rebuild — §5 of the standard: *if the image changes runtime
user between releases, re-check numeric UID/GID before redeploying.*

```
docker run --rm --entrypoint sh <built-image> -c 'echo "uid=$(id -u www-data) gid=$(id -g www-data)"'
```

Expected `uid=33 gid=33`.

### 4.2 Create and own them

```
sudo install -d -o 33 -g 33 -m 2775 /srv/media/projects/karyalayportal/uploads
```

```
sudo install -d -o 33 -g 33 -m 2775 /srv/media/projects/karyalayportal/thumbnails
```

Numeric UID/GID on purpose: NFS `sec=sys` resolves identity by number, not by name (§8).

### 4.3 Confirm

```
ls -ldn /srv/media/projects/karyalayportal/*
```

Both lines must show `33 33`.

> Real read/write is verified **from inside the container** after deployment (Stage 7.3), not from
> the host — §8 warns that host parent-directory traversal gives misleading results on NFS.

---

## Stage 5 — Coolify: the variables

Create the resource from the new repository, Docker Compose build, compose file
**`docker-compose.db01.yml`**.

**`.env.db01.example`** in the repository is the annotated companion to this table — it says the
same thing in the file format Coolify accepts, and it carries no values. (`.env.coolify.example`
is the *other* deployment, the one with a local MariaDB container. Do not use it here.)

| Variable | Value | Secret |
|---|---|---|
| `DB_CONNECTION` | `pgsql` | no |
| `DB_HOST` | `192.168.40.10` | no |
| `DB_PORT` | `5433` | no |
| `DB_DATABASE` | `karyalay_portal` | no |
| `DB_USERNAME` | `karyalay_app` | no |
| `DB_PASSWORD` | the password set in 1.3 | **yes** |
| `APP_URL` | the portal's address | no |
| `SUPER_ADMIN_EMAIL` | the first administrator's address | no |
| `SERVICE_PASSWORD_64_SUPERADMIN` | Coolify generates | **yes** |
| `SERVICE_PASSWORD_64_MEILI` | Coolify generates | **yes** |
| `TZ` | `Asia/Kolkata` | no |

`APP_KEY` is generated by Coolify on first deploy and kept.

Notes:

- `SERVICE_PASSWORD_64_SUPERADMIN` is what the compose passes in as `SUPER_ADMIN_PASSWORD`. If it
  is missing or under 12 characters the first deploy **stops in the seeder** rather than creating a
  weak administrator. That is the application's own guard working as intended — it was hit during
  verification.
- `DB_CONNECTION`, `DB_HOST`, `DB_PORT` and `DB_PASSWORD` are declared `${VAR:?...}`. The stack
  refuses to start rather than guess (§7.8).
- Secrets go in Coolify's protected variables only — never into the repository (§6, §7.8.3, §10).

---

## Stage 6 — Deploy

Deploy the resource. The entrypoint does the rest by itself:

1. waits for the database (engine-agnostic),
2. runs `php artisan migrate --force`,
3. seeds the super admin and the built-in portal roles,
4. caches config, routes and views, links storage.

There is **no manual migration step**, and §7.8.3's requirement to preserve init/migration/seed
behaviour is met by that — nothing was discarded when the local database service was removed.

Expect roughly 60–90 seconds before the healthcheck reports healthy on a first deploy.

---

## Stage 7 — Post-deploy acceptance (§9)

Get the container name first:

```
docker ps --format '{{.Names}}\t{{.Image}}'
```

Call the application container `<app>` and the queue container `<worker>` below.

### 7.1 Container

```
docker inspect <app> --format 'status={{.State.Status}} health={{.State.Health.Status}}'
```

Must be `running` / `healthy`.

### 7.2 Mounts — source and destination

```
docker inspect <app> --format '{{range .Mounts}}{{.Source}}|{{.Destination}}|{{.RW}}{{println}}{{end}}'
```

Both media lines must begin `/srv/media/projects/karyalayportal/` and be `true`:

```
/srv/media/projects/karyalayportal/uploads|/var/www/html/storage/app/media/uploads|true
/srv/media/projects/karyalayportal/thumbnails|/var/www/html/storage/app/media/thumbnails|true
```

### 7.3 Read/write through the real runtime identity (§8)

Test inside the container, as the runtime identity, with a hidden temporary file that is always
removed:

```
docker exec -u 33:33 <app> sh -c 'd=/var/www/html/storage/app/media/uploads; set -e; echo probe > $d/.rwtest; cat $d/.rwtest; mv $d/.rwtest $d/.rwtest2; rm $d/.rwtest2; echo "uploads RW OK"'
```

```
docker exec -u 33:33 <app> sh -c 'd=/var/www/html/storage/app/media/thumbnails; set -e; echo probe > $d/.rwtest; cat $d/.rwtest; mv $d/.rwtest $d/.rwtest2; rm $d/.rwtest2; echo "thumbnails RW OK"'
```

Create, read, rename and delete must all succeed.

### 7.4 Database — the right engine, the right role

```
docker exec <app> php artisan tinker --execute='echo DB::getDriverName()." ".DB::selectOne("select version() v")->v." as ".DB::selectOne("select current_user u")->u.PHP_EOL;'
```

Must say `pgsql`, `PostgreSQL 18.6`, and `karyalay_app` — **not** `postgres`, **not**
`smvs_pgadmin` (§9, §10).

### 7.5 No local database container is running (§7.8.7)

```
docker ps --format '{{.Names}}\t{{.Image}}' | grep -Ei 'postgres|mariadb|mysql'
```

Must print nothing.

### 7.6 No live database data under /srv/media (§9, §10)

```
sudo find /srv/media/projects/karyalayportal -maxdepth 3 \( -name 'base' -o -name 'pg_wal' -o -name '*.ibd' -o -name 'ibdata*' \) -print
```

Must print nothing.

### 7.7 The application actually works

- Sign in as the super admin.
- Upload a file; confirm it appears and its thumbnail renders.
- Confirm the file landed on the NAS, not in the container:

```
sudo ls -l /srv/media/projects/karyalayportal/uploads/images | tail -3
```

### 7.8 Media survives a redeploy (§9)

Redeploy the resource in Coolify, then open the same file again. It must still be there, and the
directory listing above must be unchanged. This is the check that proves the bind is real and that
an image rebuild cannot take user media with it.

### 7.9 The queue worker

Still unconfirmed from earlier work — this is the moment to settle it:

```
docker logs <worker> --tail 20
```

```
docker exec <app> php artisan queue:monitor database:default
```

Uploads are processed by `ProcessMediaFile` on the queue. If the worker is not consuming, files
upload but never get thumbnails.

---

## Stage 8 — Rollback

Defined before cutover, as §3.8 requires.

**The current MariaDB deployment is untouched.** Nothing in this change writes to, alters or
migrates any existing database, and `docker-compose.yml` still describes the old stack exactly as
it was. Rolling back is redeploying the previous Coolify resource from `docker-compose.yml`.

Within the new deployment:

- The two new migrations are additive. `down()` drops the triggers and the function.
- The dropped `users_role_check` is **deliberately not restored** — putting it back would reject
  the Department Admin and Department Operator roles the portal has used since v02.00.
- Media directories under `/srv/media/projects/karyalayportal/` are safe to leave in place; a
  rollback does not touch them.

Keep the old resource stopped rather than deleted until Stage 7 has fully passed.

---

## Stage 9 — STOP conditions

Stop and raise it rather than working around any of these (§10):

- `/srv/media` is not the expected QNAP NFS mount.
- The runtime UID/GID is not what Stage 4.1 reports — do not guess directory ownership.
- The application would connect as `postgres` or `smvs_pgadmin`.
- Any database port would be reachable from WAN.
- A real password would end up in a repository file, a ticket or a chat message.
- A local database container would still start in production.
- **The data in the current MariaDB portal must come with it.** §7.5.8 and §7.8: existing
  application databases are *not* migrated automatically. That is separate, planned work, and
  neither this runbook nor the report covers it.
