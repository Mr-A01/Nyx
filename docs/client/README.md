# NYX Client documentation

- [Architecture](ARCHITECTURE.md) · [Security](SECURITY.md) ·
  [Identity migration](IDENTITY-MIGRATION.md) · [Build](BUILD.md) ·
  [Windows](WINDOWS.md) · [Linux](LINUX.md) · [Arch](ARCH.md) ·
  [Android](ANDROID.md) · [CI/CD](CI-CD.md) · [Release](RELEASE.md) ·
  [Testing](TESTING.md) · [Troubleshooting](TROUBLESHOOTING.md) ·
  [API compatibility](API-COMPATIBILITY.md) · [Features](FEATURES.md)

NYX Client is a Tauri 2 application connecting to user-configured NYX relays
(API v3). It is not a wrapper around a fixed website: the frontend is
packaged locally and all relay traffic runs through a native Rust layer
constrained to the selected server. Client version is independent of the
relay version (`client/VERSION`).
