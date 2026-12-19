# Relay automatic updates

Verified updater: `tools/relay-update/nyx-relay-update.py` (Python 3 stdlib
only). Manifest schema: `tools/relay-update/manifest.schema.json`; example:
`tools/relay-update/manifest.example.json` (placeholder digests).

## Trust model

- Manifest fetched over **HTTPS only** from the official MHDLabs/Nyx GitHub
  release; redirects that downgrade from HTTPS are refused; size caps apply.
- Artifact trusted only after its **SHA-256 matches the manifest**.
- **No downgrade** unless the admin passes `--allow-downgrade` explicitly;
  `min_from_version` blocks unsupported upgrade paths.
- Tar extraction rejects absolute/`..` paths and links.
- Backup of the previous tree before activation; **atomic rename swap** on the
  same filesystem; optional `--health-cmd` — nonzero exit rolls back to the
  backup automatically and keeps the failed tree for inspection.
- `--jitter-max N` sleeps a random 0..N seconds first so a fleet does not
  update simultaneously. Schedule from cron/systemd-timer at a sensible
  interval (e.g. daily with `--jitter-max 21600`); security channel manifests
  may be checked more often. Never execute an unverified script/binary and
  never `git pull`/`latest` as an update mechanism.

## Manual (PHP) install

```bash
python3 tools/relay-update/nyx-relay-update.py \
  --manifest-url https://github.com/MHDLabs/Nyx/releases/download/relay-vX.Y.Z/update-manifest.json \
  --current-version "$(cat VERSION)" \
  --mode manual --install-dir /srv/nyx \
  --health-cmd "curl -fsS https://relay.example/api/v3/health" \
  --jitter-max 21600
```

Data directories outside the install tree are untouched; the previous tree is
kept as `<install>.backup-<version>-<timestamp>` until the admin removes it.

## Docker install

The compose service must reference the pinned image variable, e.g.
`image: ${NYX_IMAGE:-ghcr.io/mhdlabs/nyx:latest}`. The updater pulls
`ghcr.io/mhdlabs/nyx@sha256:<manifest digest>` (never blind `:latest`),
recreates the service with `NYX_IMAGE` pinned to that digest, and runs the
health command. Persistent volumes are not touched. On health failure it
reports the failure; restore by setting `NYX_IMAGE` back to the previous
digest and `docker compose up -d`.

```bash
python3 tools/relay-update/nyx-relay-update.py \
  --manifest-url https://github.com/MHDLabs/Nyx/releases/download/relay-vX.Y.Z/update-manifest.json \
  --current-version 1.45.0 --mode docker \
  --health-cmd "curl -fsS https://relay.example/api/v3/health"
```

## Honest limits

- Manifest authenticity rests on HTTPS + GitHub release integrity; detached
  signature verification is not implemented yet (schema is versioned for it).
- Database migrations inside the artifact remain the relay's own job; the
  updater backs up code, not the database — snapshot data separately before
  major upgrades.
- `--allow-file` exists only for tests/offline mirrors and must not be used
  for production update sources.
