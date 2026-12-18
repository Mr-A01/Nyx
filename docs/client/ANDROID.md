# Android

Assets: `NYX-Universal.apk`, `NYX-arm64-v8a.apk`, `NYX-armeabi-v7a.apk`,
`NYX-x86_64.apk`, `NYX.aab`. Minimum Android version: API 24 (Android 7.0).

**Signing:** every release build generates a fresh random ephemeral
keystore in CI and signs all five artifacts with it. The signature therefore
changes each release: **uninstall the previous build before installing a
newer one** (in-place updates are not possible), and the AAB cannot sustain
Google Play distribution. Only the public certificate fingerprint is
published in the build log.
