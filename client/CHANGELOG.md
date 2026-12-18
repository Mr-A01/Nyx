# NYX Client changelog

## 0.1.0 (unreleased)

- Initial Tauri 2 client: server profiles, native relay networking, secure vault, staged web messenger frontend.
- Messenger integration: persisted profiles, passphrase vault with Rust-side session-token capture/injection (JS only ever sees a sentinel), per-profile storage isolation, staged client/identity routed through the native bridge (long-poll realtime; WS/SSE, demo-DB fallback, third-party translation/Giphy/HIBP disabled), attachment upload/download via bridge, external links via OS browser, .nyxkey/.nyxid identity import and .nyxkey export.
- Android builds are signed with a fresh ephemeral key per release (uninstall before updating). Windows installers are unsigned.
