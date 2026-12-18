# NYX Client changelog

## 0.1.1

- Official NYX logo adopted as client/project icon (Android, Windows, Linux, web/PWA).
- Android signed with the project's fixed release key; CI now asserts the exact
  certificate SHA-256 fingerprint and fails on any other key. Uninstall the
  ephemeral-signed v0.1.0 before installing; in-place updates work afterwards.
- CI: install/startup smoke tests (Windows NSIS silent install + launch, Linux
  DEB/AppImage launch under Xvfb, Arch package install + launch), strict namcap,
  no `|| true` bypasses on required checks, least-privilege workflow permissions.
- Relay auto-update: verified update manifest + updater for manual/Docker
  installs (docs/deployment/RELAY-UPDATES.md).

## 0.1.0

- Initial Tauri 2 client: server profiles, native relay networking, secure vault, staged web messenger frontend.
- Messenger integration: persisted profiles, passphrase vault with Rust-side session-token capture/injection (JS only ever sees a sentinel), per-profile storage isolation, staged client/identity routed through the native bridge (long-poll realtime; WS/SSE, demo-DB fallback, third-party translation/Giphy/HIBP disabled), attachment upload/download via bridge, external links via OS browser, .nyxkey/.nyxid identity import and .nyxkey export.
- Android builds are signed with the project's fixed release key from Actions secrets (fail-closed); v0.1.0 was ephemeral-signed and must be uninstalled before the first fixed-key build. Windows installers are unsigned.
