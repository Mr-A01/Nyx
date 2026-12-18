// Regression guards for the Android launch-crash class: startup must not
// panic on optional subsystems, desktop-only window permissions must not
// be requested on mobile, and CI must actually launch the APK.
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const lib = readFileSync(new URL("../src-tauri/src/lib.rs", import.meta.url), "utf8");
const wf = readFileSync(new URL("../../.github/workflows/client-build.yml", import.meta.url), "utf8");
const desktopCap = JSON.parse(readFileSync(new URL("../src-tauri/capabilities/default.json", import.meta.url), "utf8"));
const mobileCap = JSON.parse(readFileSync(new URL("../src-tauri/capabilities/mobile.json", import.meta.url), "utf8"));

test("no panic-on-startup paths in the shell entry", () => {
  assert.ok(!lib.includes(".expect("), "expect() can abort before first frame");
  assert.ok(lib.includes("get_or_init(http_client)"), "HTTP client must be lazy");
  assert.ok(lib.includes("#[cfg_attr(mobile, tauri::mobile_entry_point)]"));
});

test("desktop window permissions are desktop-only; mobile cap is minimal", () => {
  assert.deepEqual(desktopCap.platforms, ["linux", "macOS", "windows"]);
  assert.deepEqual(mobileCap.platforms, ["android", "iOS"]);
  assert.ok(!mobileCap.permissions.some((p) => p.includes("window:allow")));
});

test("CI launches the x86_64 APK on an emulator and fails on crash", () => {
  for (const needle of ["android-emulator:", "sys.boot_completed",
    "adb install -r dist-release/NYX-x86_64.apk", "pidof org.mhdlabs.nyx",
    "FATAL EXCEPTION", "screencap"]) {
    assert.ok(wf.includes(needle), `workflow missing: ${needle}`);
  }
});
