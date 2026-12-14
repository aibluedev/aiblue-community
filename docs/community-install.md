# Community local installation test

Use this guide for an isolated local source test. Use the
[Ubuntu runtime-package guide](community-ubuntu-install.md) to install a signed
package with the browser setup.

The local test uses unsigned source isolated from operational data. The
[Community license scope](licensing/SCOPE.md) documents Apache-2.0 for original
Community code. Third-party terms remain in the
[provenance notices](provenance/NOTICE.md) and the installed dependencies.

The test bundle contains source at the commit recorded in its adjacent manifest,
not an owner environment, database, private Core, provider credentials or license.
Its `signed: false` field must not be mistaken for release provenance. Verify the
archive SHA-256 against the independently provided manifest before extraction.
The application can run Community without Core or a paid extension. A simulated
provider result is not evidence of live provider behavior.

## Prerequisites and isolation

- Docker with Compose 2.24.4 or later (required for the official
  [`!override` merge syntax](https://docs.docker.com/reference/compose-file/merge/#replace-value)), Python 3, network access to the public
  package registries during setup, and available localhost ports 8091 and 8092.
- The existing development guidance recommends at least 10 GiB free before fresh
  builds and 4 GiB allocated to Docker. These are operational margins, not a
  measured minimum for every machine. Measure the host before building; do not
  remove someone else's images, volumes or files to create space.
- Extract into a new private directory. Use a new, unused Compose project name;
  the example below uses `aiblue-community-smoke`. Do not point it at an existing
  installation, environment file, private objects or database.
- `docker/compose.community-test.yaml` is **only** for this local test: it binds
  the web and development mailbox to loopback, uses separate image names, keeps
  the document/audio processors offline, disables the website fetcher's network,
  and maps supported AI provider hostnames to loopback. Do not enter real API
  credentials or use this override as a production security boundary.

## First setup

The frontend compilation uses a 1536 MiB limit for its one-shot container.
The application and its workers keep their ordinary service limits.

From the extracted source directory, after checking that the example project
name and ports are unused:

```sh
python3 scripts/configure-local.py --locale pt_BR
community_compose() {
  docker compose -p aiblue-community-smoke -f compose.yaml -f docker/compose.community-test.yaml "$@"
}
community_compose build app parser word-parser audio-parser website-fetcher
community_compose up -d --wait postgres redis mailpit
community_compose run --rm app composer install --no-interaction --prefer-dist
community_compose run --rm app npm ci
community_compose run --rm app php artisan wayfinder:generate --with-form
build_override="$(mktemp)"
printf 'services:\n  app:\n    mem_limit: 1536m\n' > "$build_override"
build_status=0
community_compose -f "$build_override" run --rm app npm run build || build_status=$?
rm -f -- "$build_override"
test "$build_status" -eq 0 || exit "$build_status"
community_compose run --rm app php scripts/release-inventory.php
community_compose run --rm app php artisan migrate --database=migrator --force
community_compose run --rm app sh -c 'chgrp www-data .env && chmod 0640 .env'
community_compose run --rm app chown -R www-data:www-data storage bootstrap/cache
community_compose run --rm --user www-data app php artisan platform:initialize admin@example.test
community_compose up -d app web worker documents-worker voice-worker transcription-worker websites-worker heartbeat-worker scheduler parser word-parser audio-parser website-fetcher
```

The initialization command privately prompts for a new password of at least 12
characters and refuses to initialize a second account. The address above is for
synthetic local tests only. Open `http://localhost:8091`, verify its test email in
`http://localhost:8092`, then enroll your own MFA if testing administrator flows.
No existing account, registration policy or MFA configuration is copied.

The generated `.env` contains new local secrets and must remain private. The
setup gives the application group read access while keeping other users out. Never
include it in a source archive or share it in a support request. If changing
`COMMUNITY_TEST_HTTP_PORT` or `COMMUNITY_TEST_MAIL_PORT`, set them consistently
for every Compose command; the application URL follows the HTTP port.

## Stop and restart

```sh
community_compose ps
community_compose stop
community_compose up -d
```

These commands target only the chosen project and retain its named volumes.
Do not use `down -v`, broad Docker pruning or initialization on an existing
installation. `/up` is liveness and `/ready` is readiness; readiness also needs
the initialized database and active worker/scheduler heartbeats.

## Recovery and update status

Database, private objects and the matching `.env`/encryption key are all needed
for recovery. A database-only copy is insufficient. Store backup encryption keys
separately, test restoration in another isolated project, and never print secrets.
The 2026-11-04 synthetic ARM64 installation rehearsal passed: writers were stopped
only in the new test project; `pg_dump -Fc`, the private object tree and matching
local environment were archived privately, then encrypted/decrypted using
`scripts/backup-crypt.php` and a separate 32-byte key. The authenticated roundtrip
matched exactly. The dump was restored into a new database and objects into a new
directory; an application-level check verified document revision 2 and its object
checksum. Writers restarted and `/up`, `/ready` and `/login` returned HTTP 200.

An additional migration rehearsal applied the exact 43 baseline migrations from
`3c06fbb5191c6ebb9ec44c263f9cc62891099962`, inserted a fictitious user, and applied
all six new migrations without losing that record. This is schema compatibility
evidence using the current runner, not a full previous-binary upgrade or a pilot
data migration.

For another installation, independently verify the backup and restored application
before changing its active database or objects. Never restore over the source
installation as a rehearsal. Pilot backup/restore and AMD64 candidate checks remain
separate release gates. Keep private staging files and the encryption key outside
public/distribution archives; do not include a backup key inside its encrypted
payload.

This document and its commands must be corrected if the clean installation reveals
any mismatch before a test package is offered to another instance.
