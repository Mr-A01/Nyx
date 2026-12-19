# CI/CD

- `client-ci.yml` — PRs to fork `main` touching client/frontend/docs:
  Rust fmt/clippy/test, node tests, staging drift check, version sync.
  Read-only permissions.
- `client-build.yml` — manual/PR cross-platform build matrix (Windows,
  Linux, Arch container, Android), named artifacts, package validation.
- `client-release.yml` — `v*` tags (legacy `client-v*` also accepted): version check, full build,
  assert exactly the 12 release assets, publish GitHub Release in
  this repository. `contents: write` only in the release job.

All actions are pinned to immutable commit SHAs with version comments and
run on Node 24. Android signing uses the fixed release key from the
`ANDROID_KEYSTORE_*` / `ANDROID_KEY_*` Actions secrets (fail-closed if
absent; Windows is unsigned); no `pull_request_target` with secrets.

## v0.1.1 CI hardening

- No `|| true` bypasses on required checks: `namcap` is strict, Android
  signing asserts the exact fixed-key certificate SHA-256
  (`8E:B0:52:14:…:B0:C4:43:85`) for every APK and the AAB, and the keystore
  fingerprint is asserted before building.
- All actions SHA-pinned, Node 24, least-privilege `permissions`
  (top-level `permissions: {}` where jobs declare their own), and
  `persist-credentials: false` on checkouts.
- Install/startup smoke tests: Windows NSIS silent install + launch (runner
  ships WebView2; portable build still needs WebView2 present on user
  machines), Linux DEB install + DEB/AppImage launch under Xvfb, Arch package
  `pacman -U` install + launch under Xvfb in the Arch container. These prove
  the process starts and stays alive ~12s in CI; they are not a substitute
  for physical-device or real-desktop testing.
- Relay updater tests and workflow YAML validity run in Client CI.
