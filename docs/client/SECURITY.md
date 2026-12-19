# Security model

- Threat model: malicious/compromised relay, malicious message content,
  other local apps, stolen device/backup. The relay is untrusted transport;
  E2EE keys never leave the device and are never sent to the relay.
- Actual E2EE today: WebCrypto ECDH P-256 + AES-256-GCM (`e2ee2:` DMs,
  `e2ee3:` groups). libsodium is not used by the client; older docs/UI
  claiming X25519/ratchet/sender-keys were incorrect.
- Native networking: pinned per-profile base, https required (http only for
  explicitly opted-in private/LAN relays), TLS verification always on,
  redirects refused, response caps, auth token Rust-side in the vault and
  injected as a header — never in URLs or WebView storage.
- Secrets at rest (v0.1.0): passphrase-unlocked Argon2id +
  XChaCha20-Poly1305 vault file (`vault.nyxvault` in the app-data or
  portable data dir); passphrase required every launch, no OS-keyring
  integration yet. No plaintext downgrade: a locked vault refuses relay
  requests. The E2EE private JWK is never persisted in WebView
  localStorage: the vault is the source of truth and the bridge serves
  the staged frontend's key storage from memory only for the session,
  cleared on logout/vault lock. Legacy localStorage copies from older
  builds are migrated verify-then-delete (kept untouched on failure or
  on a vault/legacy key conflict, which is reported, never silently
  resolved). The plaintext seed and demo-DB (TOTP) keys get the same
  memory-only treatment. Residual exposure: while the messenger runs,
  the private JWK exists in WebView JS memory because the E2EE
  implementation itself is JS (same as web); moving ECDH into Rust is
  future work. OS keyring (Android Keystore/DPAPI/Secret Service) is
  not implemented — no Tauri 2 plugin is bundled for it.
- Peer keys are pinned per profile; a key change blocks with a warning and
  real SHA-256 safety numbers.
- Attachment file keys: sealed attachments use `e2ee_file_meta` v2 — the
  per-file AES key is wrapped per recipient (ECDH, same construction as
  `e2ee3` wraps) at send time; the raw key never reaches the relay.
  Legacy v1 meta (raw key in the message record, relay-visible) is still
  readable for old attachments. Forwarding a message with a v2 sealed
  attachment is blocked in the UI because the relay copies meta verbatim
  and the wraps are conversation-scoped. Group members without a
  published key are named in a confirmation before sending; they cannot
  read the message. Server-side scheduled messages are only used for
  public conversations (E2EE conversations use the device queue so
  plaintext and file keys never reach the relay).
- Known limitations: no background push (relay has no push sender), public
  conversations are plaintext by design, relay metadata (membership, timing,
  sizes, recipient uids in group wraps) is visible to the relay operator,
  legacy ownerless attachments need an explicit conversation link to be
  downloadable (knowing the id is not enough), public-flagged attachments
  are downloadable without auth (nothing currently sets that flag), and
  static ECDH keys give no forward secrecy.
