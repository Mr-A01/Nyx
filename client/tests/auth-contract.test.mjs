import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const identity = readFileSync(join(root, "public/identity.html"), "utf8");
const routes = readFileSync(join(root, "routes/api/v3/modular.php"), "utf8");
const bridge = readFileSync(join(root, "client/src/bridge.js"), "utf8");

// Every auth endpoint the identity UI calls must exist as a real route
// (v1 aliases are registered in the same loop as v3).
const AUTH_PATHS = [
  "auth/register", "auth/login", "auth/logout", "auth/mfa/enroll",
  "auth/mfa/disable", "auth/mfa/verify", "auth/secondary/verify",
  "auth/recovery-codes/store", "auth/password/change",
  "auth/password/reset", "email/verify/start", "email/verify/confirm",
  "account/security", "account/settings", "security/sessions",
  "security/sessions/revoke", "sessions/revoke-others",
  "identity/username",
];
test("identity UI auth endpoints all have backend routes", () => {
  for (const path of AUTH_PATHS) {
    assert.ok(routes.includes(`"/api/$v/${path}"`) || routes.includes(`'/api/v3/${path}'`)
      || routes.includes(`'/api/v1/${path}'`), `missing route for ${path}`);
  }
});

test("demo auth is explicit localhost opt-in only", () => {
  assert.ok(identity.includes("get('demo') === '1'"));
  assert.ok(identity.includes("['localhost', '127.0.0.1', '']"));
  // Fallbacks must rethrow in production, never fake local success.
  const guards = identity.match(/if \(!NYX_DEMO\) throw/g) ?? [];
  assert.ok(guards.length >= 6, `expected >=6 demo guards, got ${guards.length}`);
  assert.ok(identity.includes("demoGuard(); // real sessions"));
});

test("passkey and security-factor changes are not faked locally", () => {
  assert.ok(identity.includes("Passkey registration is not supported by this relay yet"));
  assert.ok(identity.includes("api/v3/auth/mfa/enroll"));
  assert.ok(identity.includes("api/v3/auth/mfa/disable"));
});

test("bridge exposes version and capabilities with graceful errors", () => {
  assert.ok(bridge.includes("BRIDGE_VERSION = 2"));
  assert.ok(bridge.includes("hasCapability"));
  assert.ok(bridge.includes("CAPABILITY_UNAVAILABLE"));
  for (const cap of ["relay-request", "relay-upload", "relay-download",
                     "open-external", "session-state"]) {
    assert.ok(bridge.includes(`requireCap("${cap}")`), cap);
  }
});
