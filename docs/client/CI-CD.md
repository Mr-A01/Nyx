# CI/CD

- `client-ci.yml` — PRs to fork `main` touching client/frontend/docs:
  Rust fmt/clippy/test, node tests, staging drift check, version sync.
  Read-only permissions.
- `client-build.yml` — manual/PR cross-platform build matrix (Windows,
  Linux, Arch container, Android), named artifacts, package validation.
- `client-release.yml` — `client-v*` tags only: version check, full build,
  assert exactly the 12 release assets, publish GitHub Release in
  `MHDLabs/Nyx`. `contents: write` only in the release job.

All actions are pinned to immutable commit SHAs with version comments and
run on Node 24. No signing secrets exist (Android keystore is ephemeral per
run; Windows is unsigned); no `pull_request_target` with secrets.
