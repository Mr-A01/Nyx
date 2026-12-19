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

**Startup gate:** CI runs an `android-emulator` job (x86_64 APK on an
API 35 emulator): bounded boot wait, install, launch, process-alive
assertion, logcat FATAL/crash detection, screenshot + logcat artifacts.
A build that compiles but crashes on launch fails the workflow.
arm64-v8a/armeabi-v7a launch is not emulator-verified and still needs a
physical device; that limitation is stated, not hidden. The app must
reach the server/onboarding screen with no relay configured, no network,
an empty/unreachable registry, and a locked vault.
