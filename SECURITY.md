# Security Policy

## Supported versions
`main` branch on GitHub and the production relay mesh.

## Reporting
1. Prefer a **private** channel to the maintainers when the issue is exploitable.
2. Otherwise open a GitHub issue with label guidance from maintainers — omit weaponized payloads.
3. Track remediation in `docs/SECURITY_AUDIT_49.md` when appropriate.

## Hardening expectations
- No client-controlled account identifiers on register
- Conversation membership checks on read/write paths
- Rate limits · path jail on storage · optional peer signatures on federation

## Encryption: what is actually implemented

Message encryption in the web client (`public/client.html`) is **WebCrypto
ECDH P-256 + AES-256-GCM**. It is not libsodium/X25519/Ed25519/XChaCha20,
and there is no double ratchet, sender-key protocol, or sealed sender in
this build.

- **DMs** (`e2ee2:`): AES-256-GCM key derived directly from static-static
  ECDH between the two identity keys. No forward secrecy or
  post-compromise recovery; identity-key compromise exposes past and
  future DM content encrypted to that key.
- **Private groups** (`e2ee3:`): fresh random AES-256-GCM message key,
  wrapped per member with static ECDH (plus a sender-local sealed copy).
- **Public conversations** are plaintext by design.
- **Attachments** in DMs/private groups are sealed with a random
  AES-256-GCM key; the key/IV travel in the message's `e2ee_file_meta`,
  so attachment confidentiality against the relay itself is limited —
  treat the relay as able to decrypt sealed attachments until the meta
  is wrapped inside the encrypted payload.
- **Key trust**: peer public keys are pinned on first use in the browser;
  a changed key blocks sending until the user accepts the new
  fingerprint. Safety numbers are SHA-256 over both real public keys.
  The relay is still trusted for key distribution on first contact.
- **Identity files**: `.nyxid` is PBKDF2-HMAC-SHA256 (200,000 iterations
  at generation) + AES-256-GCM and contains identity metadata only — not
  the E2EE private key. `.nyxkey` export (Argon2id 64 MiB/t=3 +
  XChaCha20-Poly1305) carries the ECDH identity key for native-client
  import; losing both the browser profile and any `.nyxkey` export makes
  encrypted history unrecoverable.
- The relay sees account/conversation metadata (membership, timing,
  sizes, sender ids) even for encrypted conversations.
