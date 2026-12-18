# NYX Client

Cross-platform NYX messenger client (Tauri 2 + Rust) for Windows, Linux and
Android. Connects to user-configured NYX relays (API v3); no fixed server.
The frontend is packaged locally — no remote HTML/JS is loaded — and all relay
traffic goes through a native Rust layer constrained to the selected relay.

Version: see `VERSION` (independent of the relay version).
Docs: `../docs/client/`. Licence: proprietary, see repository README.

## Develop

```bash
cd client
npm install
npm run stage        # stage public/ frontend into dist/ (drift-checked)
npm test             # node tests
cargo test --manifest-path core/Cargo.toml
npm run tauri dev
```

Android signing: each release build generates a fresh ephemeral keystore in
CI, so the signature changes every release — uninstall the old build before
installing a newer one. Windows installers are currently unsigned.

## How the messenger is integrated

`public/client.html` + `public/identity.html` stay the single source of
truth. `scripts/stage-frontend.mjs` copies them into `dist/` with anchored,
drift-checked transforms (staging fails if an anchor moves) and injects
`src/bridge.js` before any app script. The shell (`src/index.html`) owns
server selection and the vault passphrase prompt, then navigates to the
staged `identity.html`; identity hands off to `client.html` through bridge
session state — never a token in the URL/hash.

### Token contract (JS never sees the session token)

- Rust intercepts auth responses (`auth/login|register|session`, v3 and
  the routed v1 aliases): the real token is captured into the encrypted
  vault under `profile/<id>/session/token` and every `token`/`session`
  field in the envelope returned to JS is replaced with the sentinel
  `nxs1.native-vault` (not a credential; the relay rejects it).
- The staged frontend stores only the sentinel. Rust strips sentinel
  `session`/`token` fields from outgoing bodies and injects the real
  token as `Authorization: Bearer` on `relay_request`, `relay_upload_raw`
  and `relay_download`. Logout (endpoint or bridge) clears the vault entry.
- `session_state` returns `{authenticated, username, user_id,
  display_name, profile_id, relay_base, vault_exists, vault_unlocked}` —
  no token. The bridge seeds the frontend's session keys with the sentinel
  when authenticated and wipes them when not.

### Vault and persistence

- Profiles persist to `profiles.json` in the app data dir (atomic write);
  portable mode (`NYX_PORTABLE_DATA_DIR` env or a `portable.txt` marker
  beside the executable) keeps data beside the executable instead.
- Secrets live in `vault.nyxvault`: Argon2id + XChaCha20-Poly1305
  (`core/src/vault.rs`), unlocked with a passphrase prompted in the shell.
  No OS-keyring crate is bundled in this build, so the passphrase vault is
  the v1 secret store on every platform. There is no plaintext fallback:
  while the vault is locked, relay requests are refused and staged pages
  bounce back to the shell.
- Per-profile isolation: vault entries are namespaced `profile/<id>/…`
  (removing a profile purges its namespace, queued until unlock if
  needed), and the bridge transparently prefixes every `nyx*`
  localStorage/sessionStorage key with the profile id, so profiles cannot
  read each other's session/E2EE/draft state. Switching profile switches
  token and identity namespace with it.

### Bridge API (`window.__NYX_NATIVE__`)

- `request(method, path, body, {idempotencyKey})` → `{status, body}`
  (envelope). Path must be `/api/v3/…` or a routed `/api/v1/…` alias;
  Rust pins it to the selected profile, validates it, never follows
  redirects, and caps response size.
- `upload(path, blob, {filename, contentType, isVoice})` → `{status, body}`
  (raw binary, 12 MiB relay cap, base64 over IPC).
- `downloadBlob(urlOrPath)` / `downloadBlobUrl(...)` — authenticated
  attachment download returned as a Blob/blob URL.
- `openExternal(url)` — http(s) only, no credentials, opened via the OS
  default browser (`xdg-open` / `open` / `rundll32`, direct spawn, no
  shell). Not supported on Android in v1 (returns an error).
- `sessionState()`, `logout()`, `ready`, `base`/`origin` (pinned relay
  base placeholders for staged URL derivations; the WebView never fetches
  them directly — CSP blocks it and every fetch path is transformed).
- Shims: external/download anchors, `window.open`, clipboard fallback,
  inert `Notification` stub when the WebView lacks the API (in-page
  toasts cover it; no OS/background notifications in v1), service-worker
  registration disabled.

### Realtime

WebSocket and SSE are disabled in the bridge (relay SSE is
unauthenticated; WS would put the token in a query string). New messages
arrive via the frontend's existing long-poll loops — `messages/wait`,
`events/poll` and `livePollSync` — all routed through
`__NYX_NATIVE__.request`. Limits: the active conversation long-polls;
other conversations update on the poll cadence, and nothing arrives while
the app is closed (the relay has no push sender).

### Staging transforms (what is disabled and why)

Service worker, Cloudflare beacon/rocket-loader artefacts, libsodium
loader (unused), web manifest, demo-DB auth fallback (a relay failure now
surfaces instead of silently creating a local account; the demo DB remains
only as a non-authoritative mirror without password verifiers/TOTP
secrets), third-party translation (would send plaintext out), Giphy,
HIBP breach check, relay update poller, and token-in-hash capture.
`HttpDriver.req`, `nyxFetch`, the upload XHR, and media/voice/sticker/
encrypted-attachment fetches are routed through the bridge; every
`location.origin` derivation resolves against the pinned relay base.
Username availability asks the relay. Relay gaps that stay broken
honestly: MFA/TOTP, email verification and account-security endpoints do
not exist on the relay, so those identity flows error instead of falling
back to demo behaviour.

### Identity import/export

- `.nyxkey` (E2EE private+public JWK, Argon2id + XChaCha20-Poly1305):
  decrypted Rust-side and imported transactionally into the vault
  (validate → temp key → read-back verify → commit; failure leaves the
  previous identity untouched). Export seals the vault bundle back to a
  `.nyxkey` download.
- `.nyxid` (PBKDF2 + AES-GCM metadata container): decrypted in the shell
  with WebCrypto (no AES-GCM Rust crate in this build) and stored as
  validated metadata in the vault. It contains no E2EE key, so importing
  it does not restore encrypted history.
- The bridge seeds the staged frontend's E2EE key storage from the vault
  after import (only when absent) and stores a locally generated key back
  into the vault once. That JWK is the one secret deliberately handed to
  staged JS, because the web E2EE implementation runs in JS; the session
  token is never handed over.
