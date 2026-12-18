# Android

Assets: `NYX-Universal.apk`, `NYX-arm64-v8a.apk`, `NYX-armeabi-v7a.apk`,
`NYX-x86_64.apk`, `NYX.aab`. Minimum Android version: API 24 (Android 7.0).

**Signing:** release builds are signed with the project's fixed release
key, supplied to CI only through the `ANDROID_KEYSTORE_BASE64`,
`ANDROID_KEYSTORE_PASSWORD`, `ANDROID_KEY_ALIAS` and
`ANDROID_KEY_PASSWORD` Actions secrets; the build fails closed if any is
missing. The signature is stable, so in-place updates work — except from
the v0.1.0 build, which used a one-off ephemeral key and must be
uninstalled first. Only the public certificate fingerprint is published
in the build log.
