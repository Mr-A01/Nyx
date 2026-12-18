# Architecture

- `client/src/` packaged shell (server manager) + `bridge.js`.
- `client/scripts/stage-frontend.mjs` stages `public/client.html` and
  `public/identity.html` into `client/dist/` with anchored, drift-checked
  transforms (strip service worker/Cloudflare artefacts/unused libsodium,
  inject bridge). `public/` remains the single source of truth.
- `client/core/` (`nyx-client-core`, no Tauri dependency): relay URL
  validation, profile isolation, request allowlist (`/api/v3/...` only,
  pinned to the selected profile, redirects refused, token query stripped),
  Argon2id + XChaCha20-Poly1305 vault, `.nyxkey` identity bundle, safety
  numbers. Unit-tested on every platform.
- `client/src-tauri/`: Tauri 2 shell. Commands: profile CRUD + server test
  (health probe, protocol must be 3), constrained `relay_request`,
  `relay_upload_raw` (12 MiB cap), external-link opener (http/https only).
  No generic HTTP/filesystem/shell command exists. Least-privilege
  capability (`capabilities/default.json`), restrictive CSP, no remote
  HTML/JS in the privileged WebView.
- Realtime: Rust long-poll (`messages/wait` + `events/poll`) with backoff;
  the relay WebSocket/SSE paths are not used (SSE is unauthenticated).
- Portable mode: `portable.txt` beside the executable keeps data in a
  sibling `data/` directory.
