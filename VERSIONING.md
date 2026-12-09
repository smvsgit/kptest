# Versioning Policy

Current application version: **20.02**  
Previous application version: **20.01**

- Major module/change release: increment the major digits, e.g. `19.27 -> 20.00`.
- Verified staging/deployment defects and incremental work within a major: increment the last two digits, e.g. `19.00 -> 19.01 -> 19.02`.
- Every delivery updates `VERSION`, `config/version.php` and `CHANGELOG.md`. Validation report, ZIP/checksum and master BRD/development tracker were part of the v13–v18 delivery format; they are produced on request rather than every release.

The source-of-truth application version is `config/version.php` and is mirrored in root `VERSION`. Readiness validates that both values agree.

## Current release

- Current: `20.02`
- Previous: `20.01`
- Type: minor
- Release name: Three Dimensions, and Two Lists
- Release date: 2026-12-09
- Development boundary: v20.01 answers the ten findings of the 8 December external retest that were defects in this codebase. The product is now **Asset Library** (organisation branding **SMVS Asset Library**), a decision taken on 9 December that renames nothing anyone depends on. The Recycle Bin has an approved thirty-day retention period. AI providers are configurable in Settings - any service, API key or browser sign-in - and both AI features remain off until one is configured. The suite stands at 498 tests. Still open, and not code: the AI provider values themselves, workspace framework, External Member sharing, Drive scopes, dynamic templates, real-account permission tests, notification delivery, WebMCP, large-transfer and concurrency testing, backup/restore proof, approved upload limits, release-bound UAT and go-live ownership.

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
