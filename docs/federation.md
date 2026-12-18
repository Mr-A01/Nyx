# Federation, health contract & auth endpoints

## Federation (fail-closed)

- Gossip (federation/chain/settlement) **always** requires a valid peer
  signature over the canonical payload `timestamp_ms.nonce.body`
  (`X-Nyx-Peer-Ts`, `X-Nyx-Peer-Nonce`, `X-Nyx-Peer-Sig` headers), a fresh
  timestamp (±5 minutes) and a one-time nonce (replay cache). Unsigned,
  invalid, expired or replayed messages are rejected. A missing
  `NYX_FEDERATION_SECRET` rejects everything — verification is never
  silently disabled, and the secret is never auto-created on the verify
  path.
- Peer registration is ed25519 challenge-response: step 1 returns a 202
  challenge and registers nothing; step 2 must sign
  `nyx-peer-register:<challenge>:<url>`. Key mismatch for an existing host
  is a 409. Peers are untrusted unless the host is listed in
  `NYX_TRUSTED_PEERS` or `NYX_AUTO_TRUST_PEERS=1`. Revocation is admin-only
  (`POST /api/v3/federation/peers/revoke`, `X-Nyx-Admin-Token`), as is
  `POST /api/v3/ops/gc`.
- SSRF guard (`SsrfGuard`): hostnames are resolved (A+AAAA) and **any**
  non-public record rejects the target — loopback, private, link-local,
  multicast, reserved, CGNAT, documentation, cloud-metadata and
  IPv4-mapped IPv6 included; `.local`/`.internal`/`localhost`, userinfo
  and non-http(s) schemes are rejected. Fetches follow no redirects,
  verify TLS, and are time/size capped. Private/LAN peers are possible
  only with the explicit admin flag `NYX_ALLOW_PRIVATE_PEERS=1`.
  Residual: DNS is not pinned between resolve and connect (TOCTOU);
  documented in the class docblock.
- Topology reports real registered peers; `heal` re-checks trusted peers'
  health through the SSRF guard and reports real counts — it never
  returns fake success. Update checks query real GitHub releases and
  report `unknown` on failure instead of a fabricated `false`.

Env knobs: `NYX_FEDERATION_SECRET`, `NYX_TRUSTED_PEERS`,
`NYX_AUTO_TRUST_PEERS`, `NYX_ALLOW_PRIVATE_PEERS`, `NYX_RELAY_ID`,
`NYX_RELAY_CAPACITY`, `NYX_MAINTENANCE`, `NYX_PUBLIC_URL`.

## Health contract

`GET /api/v3/health` (envelope `{ok,data,error}`): `relay_id`, `version`,
`protocol` (3), `status` (`ok|degraded|maintenance`), `data_writable`,
`db_ok`, `active_users` (distinct users with a session seen in the last
5 minutes, or `null` when not measurable), `capacity` (from
`NYX_RELAY_CAPACITY`, else `null`), `load_pct` (only when both inputs are
real), `capabilities` (incl. `group-affinity-v1`), `time_utc`. Overall
status is `ok` only when storage is writable and readable; degraded
returns HTTP 503. Relay metrics that cannot be measured are `null` —
uptime/success/latency percentiles are never invented.

## Group affinity (foundation)

`POST /api/v3/groups/affinity {conv_id, migrate?}` — members only.
Returns one backend-controlled assignment record per group (stable
`assignment_id`, `relay_id`, `version`, 7-day expiry), created/renewed/
migrated under a per-group lock so concurrent members converge on the
same record instead of splitting across relays by per-device selection.
This is the assignment contract; coordinated cross-relay group-state
migration is future work and is not claimed.

## Auth endpoints

Real backend endpoints under `/api/v3/auth/*` (register, login, session
validate/revoke, logout, `auth/mfa/enroll|disable|verify`,
`auth/recovery-codes/store`, `auth/secondary/verify`,
`auth/password/change|reset`, `account/security`, `account/settings`)
and `email/verify/start|confirm`. No demo/localStorage simulation in
production (demo is gated to explicit `?demo=1` on localhost/file).
Email delivery requires `NYX_MAIL_FROM`; without it the endpoint returns
an explicit **501** instead of pretending mail was sent
(`NYX_DEV_EMAIL_CODES=1` exposes the code for development only).
Login for a TOTP-enrolled account issues a **pending-MFA session**
(10 minutes) that can only call `auth/mfa/verify` or `auth/logout`;
every other endpoint rejects it until MFA succeeds. Passkey/WebAuthn is
not implemented and the UI says so.
