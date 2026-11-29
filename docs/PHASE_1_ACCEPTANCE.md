# Phase 1 foundation — acceptance register

## Automated acceptance

The Phase 1 GitHub Actions workflow validates:

- Shell syntax for bootstrap, upgrade, ESXi export and upgrade failure-recovery scripts.
- OVF-to-OVA packaging using a mocked govc exporter, including archive readability and SHA-256 verification.
- Docker Compose configuration.
- A clean installation against a fresh PostgreSQL/Redis stack and Laravel migration status.
- Bootstrap idempotency: a second run must preserve the installed Laravel APP_KEY and database password.
- A controlled upgrade with database, persistent-storage and restricted .env backups.
- PostgreSQL custom dump readability (pg_restore --list), a full restore into an isolated disposable database with schema verification, storage archive extraction, byte-for-byte .env verification and backup permissions.
- Fault injection of a failed migration, confirming the upgrade script exits unsuccessfully, retains its pre-upgrade backups and clears Laravel maintenance mode.

These tests validate the scripted container deployment and failure recovery path. They do not claim a full database rollback after a partially applied migration or a successful production restore on the target ESXi host.

## Target-host acceptance — still required

The following cannot be truthfully marked complete until tested on the actual 128 GB ESXi host:

- [ ] Confirm ESXi version/build, CPU model/features, datastore capacity/latency and network port groups.
- [ ] Validate the proposed 16-vCPU, 48-GB RAM, 1-TB thin-provisioned VM profile against host contention and representative concurrent-user load.
- [ ] Build the guest VM on the target ESXi version and export it using the authorized govc account.
- [ ] Import the resulting OVA into a separate non-production inventory and verify virtual hardware, firmware, boot and network mapping.
- [ ] Verify database, Redis and uploaded-file persistence after VM reboot and container recreation.
- [ ] Perform an isolated full restore of PostgreSQL, storage and the exact .env/APP_KEY backup.
- [ ] Perform and record a controlled application rollback/recovery drill; confirm the database migration rollback strategy for the actual release.
- [ ] Record OVA filename, SHA-256, ESXi build, import date, test operator and evidence references.

## Release decision

**Status: automated foundation checks implemented; physical ESXi and production recovery acceptance pending.**

Do not describe Phase 1 as fully complete or production-ready until every target-host acceptance item above has evidence and is reviewed. The current workflow uses a mock ESXi exporter; no live ESXi credentials or target-host access are stored in the repository.
