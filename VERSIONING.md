# Versioning Policy

Current application version: **20.00**  
Previous application version: **19.27**

- Major module/change release: increment the major digits, e.g. `19.27 -> 20.00`.
- Verified staging/deployment defects and incremental work within a major: increment the last two digits, e.g. `19.00 -> 19.01 -> 19.02`.
- Every delivery updates `VERSION`, `config/version.php` and `CHANGELOG.md`. Validation report, ZIP/checksum and master BRD/development tracker were part of the v13–v18 delivery format; they are produced on request rather than every release.

The source-of-truth application version is `config/version.php` and is mirrored in root `VERSION`. Readiness validates that both values agree.

## Current release

- Current: `20.00`
- Previous: `19.27`
- Type: major
- Release name: The Move to DB01
- Release date: 2026-12-07
- Development boundary: v20.00 takes the portal off its bundled MariaDB container and onto SMVS DB01 PostgreSQL 18, measured against the SMVS New Project Deployment Standard v4. No screen changes. It exposed and fixed two defects that were invisible on MariaDB and on the SQLite test database — a stale `users_role_check` that made the Department Admin and Department Operator roles unstorable, and the append-only `audit_logs` trigger that made a verified backup unrestorable. The automated suite stands at 459 tests, passing on PostgreSQL 18.6, MariaDB 11.8.9 and SQLite. Still open: the F06 demonstration in front of testers, `karyalay:benchmark` on the real host, a native Gujarati copy review, three Management policy values, and queue-worker confirmation on the deployed host.

## Release lifecycle after v17.00

*Historical — the v17 staging/UAT cycle. Kept for the record; v20.00 deployment follows `DEPLOY_DB01_RUNBOOK.md`.*

1. Deploy the exact v17.00 full merge-ready artifact to staging.
2. Configure approved office/VPN CIDRs before enabling Internal/VPN-only network enforcement.
3. Execute the complete release-bound UAT matrix, including Users & Roles, page rights, User Groups, password-reset email, user lifecycle, Profile theme/password and Internal/VPN/External Internet cases.
4. Resolve Management policy values or formally record approved risk decisions.
5. If a **verified defect** is found, create a minor `17.01+` stabilization release and re-run affected/current-release UAT.
6. Do not mark Go-Live complete merely because feature coding/static validation is complete.

Production go-live requires the exact current artifact, verified backup/restore evidence, blocking readiness checks green and all P0 UAT signed off.


## Branching

Every version bump is developed on its own branch named after the version (`19.26`, `19.27`), pushed, and merged into `main`.

Two repositories hold this project:

- `github.com/smvsgit/kptest` — development history through v19.27, where the version branches were raised and merged.
- `github.com/smvs-charities/smvs-karyalay-portal` — the deployment repository, from v20.00 onward. This is what the SMVS production Coolify resource builds from.

## v20.00 The Move to DB01

The portal runs on SMVS DB01 PostgreSQL 18 (`192.168.40.10:5433`) rather than a database container of its own. `docker-compose.db01.yml` is the production deployment copy; `docker-compose.yml` is deliberately kept as the local/development shape and is the rollback path. See `DEPLOY_DB01.md` for the decision and the evidence, and `DEPLOY_DB01_RUNBOOK.md` for the host sequence.

## v17.00 UAT Remediation

Closes 20 UAT findings including the JSON-redirect defect that let failed actions report success, BR-02 protected-content enforcement, per-department storage quotas, per-type master data forms and the category/sub-category workflow. See `CHANGELOG.md` for the full list and `TEST_REPORT_v17.00.html` for executed evidence.

## v16.00 Theme Gallery

Profile provides 16 saved Light/Dark account theme combinations across 8 color families. The saved preset follows the user account; the header Sun/Moon button remains a temporary viewing-mode override.
