<p align="center">
  <img src="docs/assets/nyx-banner.svg" alt="NYX Messenger" width="100%" />
</p>

<p align="center">
  <strong>Federated end-to-end encrypted messenger</strong><br/>
  Shared-hosting relays · Mesh federation · Activity-metered work-chain · PWA
</p>

<p align="center">
  <a href="https://github.com/Mr-A01/Nyx/actions"><img src="https://img.shields.io/github/actions/workflow/status/Mr-A01/Nyx/docker-publish.yml?branch=main&label=Docker%20GHCR&style=for-the-badge" alt="CI" /></a>
  <a href="https://github.com/Mr-A01/Nyx/stargazers"><img src="https://img.shields.io/github/stars/Mr-A01/Nyx?style=for-the-badge" alt="Stars" /></a>
  <a href="https://github.com/Mr-A01/Nyx/network/members"><img src="https://img.shields.io/github/forks/Mr-A01/Nyx?style=for-the-badge" alt="Forks" /></a>
  <img src="https://img.shields.io/badge/PHP-8.1%2B-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP" />
  <img src="https://img.shields.io/badge/Protocol-v3-3B6FD4?style=for-the-badge" alt="Protocol" />
  <img src="https://img.shields.io/badge/E2EE-ECDH%20P--256%20%2B%20AES--256--GCM-6C5CE7?style=for-the-badge" alt="E2EE: ECDH P-256 + AES-256-GCM" />
</p>

<p align="center">
  <a href="docs/site/index.html">Docs site</a> ·
  <a href="README-fa.md">فارسی</a> ·
  <a href="docs/INSTALL.md">Install</a> ·
  <a href="docs/MINING.md">Mining</a> ·
  <a href="docs/SECURITY_AUDIT_49.md">Security tracker</a> ·
  <a href="https://github.com/Mr-A01/Nyx/issues">Issues</a>
</p>

---

## Project website

Live (GitHub Pages): **https://mr-a01.github.io/Nyx/**

| Page | Path |
|------|------|
| Product site | `/` ← `docs/Whitpaper-and-Doucument/Nyx-V-04.html` |
| Whitepaper | `/whitepaper.html` |
| Documentation | `/documentation.html` |

Source of truth for the three pages: [`docs/Whitpaper-and-Doucument/`](docs/Whitpaper-and-Doucument/).

## Why NYX?

Most messengers lock you into a single cloud. **NYX** is a **relay mesh**: each node is a small PHP app that can live on ordinary shared hosting. Clients speak a stable **API v3**, encrypt on-device, and treat servers as transport + optional durable store — not as the source of truth for private content.

| Pillar | What you get |
|--------|----------------|
| **Privacy** | Client-side E2EE for DMs/private groups (WebCrypto ECDH P-256 + AES-256-GCM; public conversations are plaintext) · relay stores ciphertext for private conversations |
| **Federation** | Multi-domain topology · gossip · peer signatures |
| **Resilience** | 10+ production relays · selftest · mesh health |
| **Incentives** | **Activity-metered** NYX credits for *real* relay work (not idle hashing) |
| **Portable** | Shared hosting *or* Docker (`ghcr.io/mr-a01/nyx`) · PWA installable UI |

<p align="center">
  <img src="docs/assets/architecture.svg" alt="Architecture diagram" width="90%" />
</p>

---

## Quick start

### Shared hosting (production style)

1. Deploy so the web root is **`public/`** (see root `.htaccess` rewrite).
2. Ensure `data/` (or configured `DATA_DIR`) is writable and **not** web-exposed.
3. Open:
   - `/client.html` — messenger PWA  
   - `/status.html` — live mesh globe  
   - `/api/v3/ops/selftest` — health JSON  

### Local

```bash
composer install
cp .env.example .env
php -S 0.0.0.0:8080 -t public
```

### Docker

```bash
docker pull ghcr.io/mr-a01/nyx:latest
docker run -p 8080:80 -v nyx-data:/var/www/html/data ghcr.io/mr-a01/nyx:latest
```

Images publish from `main` via GitHub Actions → **GHCR**.

---

## Architecture (hexagonal / modular)

```
public/          → web entry, assets, PWA shell
app/Core         → HTTP, routing, security, rate limits, maintenance GC
app/Modules/*    → Identity · Messaging · Federation · Mining · Ledger · Settlement …
app/Shared       → FileStore, AccessGuard, AuthContext, envelopes
data/            → JSON source of truth (optional MESSAGE_DB=sqlite index only)
docs/            → install, mining, chain, security audit, site/
```

Namespace: **`Nyx\`** → `app/` (PSR-4).

---

## Mining model (activity-based)

NYX does **not** burn CPU on proof-of-work hashes.

1. Useful node activity is **metered on the server** (e.g. successful `message_relay` after a real send, `selftest_pass`).
2. Miners **claim unclaimed units** for those types — empty meter ⇒ no reward.
3. Credits land on the **ledger** and are sealed into a local **work-chain** (hash-linked, optional operator Ed25519 signatures).

See [`docs/MINING.md`](docs/MINING.md) for rates, caps, nonces (anti-replay only), and env flags.

---

## Security posture

Recent hardening (issue **#49** batches):

- Server-generated user IDs (no client takeover)
- Conversation ACL on sync / events / threads / forward
- Federation is **fail-closed**: unsigned/invalid/expired/replayed gossip is rejected, peer registration is ed25519 challenge-response with explicit trust (`NYX_TRUSTED_PEERS` / `NYX_AUTO_TRUST_PEERS`), and outbound peer fetches go through an SSRF guard (A/AAAA resolution, non-public addresses rejected incl. metadata and IPv4-mapped IPv6, no redirects, TLS verified, size/time caps; private peers only with `NYX_ALLOW_PRIVATE_PEERS=1`). See [`docs/federation.md`](docs/federation.md)
- Session + soft device bind · strict mode available
- Attachment & push ownership checks
- Ledger transfer locks · settlement finalize gates
- Message E2EE is WebCrypto **ECDH P-256 + AES-256-GCM** with static identity keys (no forward secrecy, no double ratchet, no sealed sender in this build); see [`SECURITY.md`](SECURITY.md) for the exact scheme and limits

Tracker: [`docs/SECURITY_AUDIT_49.md`](docs/SECURITY_AUDIT_49.md)

Report sensitive issues privately when possible; public tracking via GitHub Issues.

---

## NYX Client (desktop & Android)

A native cross-platform client (Tauri 2 + Rust) lives in [`client/`](client/):
it packages the web messenger locally, connects to **user-configured NYX
relays** (API v3, protocol 3) through a constrained native networking layer,
keeps the session token Rust-side in an encrypted vault, and supports
`.nyxkey` identity import/export. Platform packages (Windows NSIS/MSI/
portable, Linux AppImage/DEB/Arch/portable, Android APK variants + AAB) are
built by GitHub Actions and published as `NYX Client vX.Y.Z` releases in this
repository when a `client-v*` tag is cut (v0.1.0 is published; v0.1.1 adds
the relay registry with automatic load-aware selection, Android emulator
startup gating in CI, and the fixes below). Build from source per
[`docs/client/BUILD.md`](docs/client/BUILD.md). Android builds are signed with the project's fixed release key
(in-place updates work from the first fixed-key release onward; the
v0.1.0 ephemeral-signed build must be uninstalled first); Windows
installers are currently unsigned. Docs: [`docs/client/`](docs/client/README.md).

Relay network: a validated, versioned registry lives in
[`registry/relays.json`](registry/relays.json), refreshed daily at
**03:17 UTC** by GitHub Actions from the trusted seed list; the client
fetches it over HTTPS (size-capped, rollback-checked, atomic cache),
live-probes candidate relays, and selects deterministically
(`0.55·load + 0.30·latency + 0.15·failure penalty`, hysteresis + dwell +
failover). Unknown metrics are `null`, never invented. Group affinity
(`group-affinity-v1`) is a backend-controlled assignment contract —
members read one shared assignment record; full cross-relay state
migration is not yet implemented and is not claimed. Details:
[`docs/relay-registry.md`](docs/relay-registry.md),
[`docs/federation.md`](docs/federation.md),
[`docs/deployment/RELAY-UPDATES.md`](docs/deployment/RELAY-UPDATES.md)
(verified updater; no detached signature yet, DB backup stays the
admin's job).

## Repository layout & docs

| Path | Purpose |
|------|---------|
| [`docs/INSTALL.md`](docs/INSTALL.md) | Deploy on shared hosting |
| [`docs/NODE.md`](docs/NODE.md) | Operator runbook + `POST /api/v3/ops/gc` |
| [`docs/CHAIN.md`](docs/CHAIN.md) | Work-chain format |
| [`docs/SETTLEMENT.md`](docs/SETTLEMENT.md) | Settlement batches |
| [`docs/site/`](docs/site/) | GitHub Pages landing |
| [`CONTRIBUTING.md`](CONTRIBUTING.md) | Branch → PR workflow |
| [`SECURITY.md`](SECURITY.md) | Vulnerability reporting |
| [`CODE_OF_CONDUCT.md`](CODE_OF_CONDUCT.md) | Community standards |
| [`docs/README.md`](docs/README.md) | Docs index |
| [`client/`](client/) | NYX Client (Tauri 2 desktop/Android) |
| [`docs/client/`](docs/client/README.md) | Client documentation |

---

## Development workflow

```text
Issue → branch (fix/… or feat/…) → host/test → Pull Request → merge → delete branch
```

Never land experimental patches straight on `main` without a PR.

```bash
git checkout -b feat/my-change
# … implement & test …
git push -u origin HEAD
# open PR → review → squash merge
```

---

## Status API cheatsheet

| Endpoint | Auth | Notes |
|----------|------|-------|
| `GET /api/v3/ops/selftest` | public | Node health |
| `GET /api/v3/ops/network` | public | Mesh snapshot |
| `POST /api/v3/ops/gc` | `X-Nyx-Admin-Token` | Maintenance GC (admin only) |
| `GET /api/v3/health` | public | Truthful health contract (relay_id, status, db_ok, data_writable, active_users, capacity, load_pct, capabilities; 503 when degraded) |
| `GET /api/v3/mining/status` | optional | Rates + **activity meter** |
| `POST /api/v3/mining/submit` | Bearer | Claim **metered** units |
| `GET /api/v3/chain/tip` | public | Local chain tip |

---

## License

Proprietary — all rights reserved unless a separate license file states otherwise.

<p align="center">
  <img src="docs/assets/nyx-logo.png" width="72" alt="NYX" /><br/>
  <sub>Built for real relays — not idle hashing.</sub>
</p>
