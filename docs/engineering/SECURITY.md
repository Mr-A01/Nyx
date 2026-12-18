# NYX Security Specification

## Authentication & Authorization
- Token-based session authentication via `SessionAuthenticator` using cryptographically secure tokens.
- Password hashing using PHP standard `password_hash` (bcrypt/argon2).
- Rate limiting on sensitive endpoints (login, registration).

## E2EE & Cryptography
- Message E2EE is WebCrypto ECDH P-256 + AES-256-GCM with static identity keys (see root SECURITY.md for exact scheme/limits; no libsodium/X25519/double-ratchet in the messenger).
- Strict validation of message integrity and signatures.
- No plaintext storage of sensitive cryptographic materials or master keys.
- No hardcoded secrets or default test tokens in production code.
