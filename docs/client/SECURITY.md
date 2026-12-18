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
  requests. The E2EE private JWK still lives in WebView localStorage while
  the messenger runs (same as web), namespaced per server profile.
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
