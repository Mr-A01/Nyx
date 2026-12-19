# Testing

- Rust core: `cargo test --manifest-path client/core/Cargo.toml`
  (relay validation, profile isolation, request allowlist, vault
  seal/open/tamper, identity bundle, safety numbers).
- Frontend logic: `cd client && npm test` (node:test).
- Staging drift: `npm run stage` fails if `public/` anchors move.
- Integration: mock NYX API v3 fixture (health/auth/messages/attachments)
  exercised in CI; no production relay or real accounts in tests.
- Package validation per platform in `client-build.yml` (installer/MSI
  structure, AppImage extraction, DEB metadata, Arch `pacman -U`/namcap,
  APK ABI/signature checks, AAB validation, emulator install/start).
- Build validation, emulator testing, and physical-device testing are
  reported separately and never conflated.
