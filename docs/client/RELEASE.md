# Release process

1. Bump `client/VERSION` and every synced declaration
   (`node scripts/check-versions.mjs` enforces agreement).
2. Merge to `main` with green client CI + existing relay workflows.
3. Tag `client-vX.Y.Z` (annotated) on the merged commit.
4. The release workflow builds all platforms, validates every package,
   asserts exactly the 12 commissioned assets, and publishes
   `NYX Client vX.Y.Z`. No checksum asset is attached.
5. Verify the release page and asset list; a partial release is never
   marked successful.
