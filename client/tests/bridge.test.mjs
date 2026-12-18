import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";

const bridgeSrc = readFileSync(new URL("../src/bridge.js", import.meta.url), "utf8");

class FakeStorage {
  constructor() { this.map = new Map(); }
  getItem(k) { return this.map.has(k) ? this.map.get(k) : null; }
  setItem(k, v) { this.map.set(String(k), String(v)); }
  removeItem(k) { this.map.delete(k); }
  key(i) { return [...this.map.keys()][i] ?? null; }
  get length() { return this.map.size; }
}

function loadBridge({ session, invokeImpl, pathname = "/client.html", seedLocal = {} } = {}) {
  const calls = [];
  const localStorage = new FakeStorage();
  const sessionStorage = new FakeStorage();
  for (const [k, v] of Object.entries(seedLocal)) localStorage.setItem(k, v);
  localStorage.setItem("nyx.native.profile",
    JSON.stringify({ id: "srv-abc", base: "https://relay.example/nyx" }));
  const invoke = async (cmd, args) => {
    calls.push([cmd, args]);
    if (invokeImpl) return invokeImpl(cmd, args);
    if (cmd === "session_state") return session;
    if (cmd === "identity_jwk") return null;
    return { status: 200, body: { ok: true, data: {} } };
  };
  const document = {
    addEventListener() {},
    dispatchEvent() { return true; },
    createElement() { return { style: {}, click() {}, remove() {}, select() {} }; },
    body: { appendChild() {} },
    execCommand() { return true; },
  };
  const window = {
    __TAURI__: { core: { invoke } },
    localStorage,
    sessionStorage,
    location: { pathname, replace() {} },
    document,
    navigator: {},
    setInterval: () => 0,
    clearInterval() {},
    setTimeout,
    CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
    Blob,
    URL,
    atob,
    btoa,
  };
  window.window = window;
  const ctx = vm.createContext({
    window,
    document,
    navigator: window.navigator,
    localStorage,
    sessionStorage,
    CustomEvent: window.CustomEvent,
    Blob,
    URL,
    atob,
    btoa,
    setInterval: () => 0,
    clearInterval() {},
    setTimeout,
    console,
  });
  vm.runInContext(bridgeSrc, ctx);
  return { window, localStorage, sessionStorage, calls, native: window.__NYX_NATIVE__ };
}

const authedSession = {
  authenticated: true, username: "mahdi", user_id: "u1", display_name: "Mahdi",
  profile_id: "srv-abc", relay_base: "https://relay.example/nyx",
  vault_exists: true, vault_unlocked: true,
};

test("bridge namespaces nyx storage keys per profile", async () => {
  const { window, localStorage, native } = loadBridge({ session: authedSession });
  await native.ready;
  window.localStorage.setItem("nyx.session.v1", "x");
  assert.equal(localStorage.map.get("nyx@srv-abc:nyx.session.v1"), "x");
  assert.equal(window.localStorage.getItem("nyx.session.v1"), "x");
  // Non-nyx keys and the profile cache stay unprefixed.
  window.localStorage.setItem("other", "y");
  assert.equal(localStorage.map.get("other"), "y");
  assert.ok(localStorage.map.get("nyx.native.profile"));
});

test("bridge seeds only the sentinel session, never a real token", async () => {
  const { localStorage, native } = loadBridge({ session: authedSession });
  await native.ready;
  const raw = localStorage.map.get("nyx@srv-abc:nyx.session.v1");
  const sess = JSON.parse(raw);
  assert.equal(sess.token, "nxs1.native-vault");
  assert.equal(sess.username, "mahdi");
  assert.equal(localStorage.map.get("nyx@srv-abc:nyx.session.token"), "nxs1.native-vault");
});

test("bridge request delegates to relay_request with idempotency key", async () => {
  const { native, calls } = loadBridge({ session: authedSession });
  await native.ready;
  const res = await native.request("post", "api/v3/messages/send", { text: "hi" },
    { idempotencyKey: "k1" });
  assert.equal(res.status, 200);
  const call = calls.find(([c]) => c === "relay_request");
  // vm-realm object: compare structurally via JSON.
  assert.deepEqual(JSON.parse(JSON.stringify(call[1])), {
    method: "POST", path: "/api/v3/messages/send",
    body: { text: "hi" }, idempotencyKey: "k1",
  });
});

test("bridge disables WebSocket/EventSource realtime", async () => {
  const { window, native } = loadBridge({ session: authedSession });
  await native.ready;
  assert.equal(window.__NYX_ENABLE_WS__, false);
  assert.equal(window.WebSocket, undefined);
  assert.equal(window.EventSource, undefined);
});

test("bridge origin/base derive from pinned relay base", async () => {
  const { native } = loadBridge({ session: authedSession });
  await native.ready;
  assert.equal(native.base, "https://relay.example/nyx");
  assert.equal(native.origin, "https://relay.example");
  assert.equal(
    native._test.apiPathFromUrl("https://relay.example/nyx/api/v3/attachments/download?id=9"),
    "/api/v3/attachments/download?id=9");
});

test("bridge download turns relay bytes into a blob", async () => {
  const { native } = loadBridge({
    session: authedSession,
    invokeImpl: async (cmd) => {
      if (cmd === "session_state") return authedSession;
      if (cmd === "identity_jwk") return null;
      if (cmd === "relay_download") {
        return { status: 200, content_type: "text/plain", bytes_b64: btoa("hello") };
      }
      throw new Error(cmd);
    },
  });
  await native.ready;
  const blob = await native.downloadBlob("/api/v3/attachments/download?id=1");
  assert.equal(await blob.text(), "hello");
  assert.equal(blob.type, "text/plain");
});

test("bridge logout calls relay logout then clears vault session", async () => {
  const { native, calls, localStorage } = loadBridge({ session: authedSession });
  await native.ready;
  await native.logout();
  const cmds = calls.map(([c]) => c);
  assert.ok(cmds.includes("relay_request"));
  assert.ok(cmds.includes("clear_session"));
  assert.equal(localStorage.map.get("nyx@srv-abc:nyx.session.v1"), undefined);
});

// ---- E2EE private-key isolation & legacy migration -------------------
const JWK_PRIV = { kty: "EC", crv: "P-256", x: "X".repeat(43), y: "Y".repeat(43), d: "D".repeat(43) };
const JWK_PUB = { kty: "EC", crv: "P-256", x: JWK_PRIV.x, y: JWK_PRIV.y };
const LS_KEY = "nyx.e2ee.ecdh.v2.mahdi";
const RAW_KEY = "nyx@srv-abc:" + LS_KEY;
const legacyValue = JSON.stringify({ publicKey: JWK_PUB, privateKey: JWK_PRIV, alg: "P-256", created: 1 });
const flush = () => new Promise((r) => setTimeout(r, 20));
function vaultInvoke(state) {
  return async (cmd, args) => {
    if (cmd === "session_state") return authedSession;
    if (cmd === "identity_jwk") {
      if (state.locked) throw new Error("vault locked");
      return state.bundle;
    }
    if (cmd === "store_identity_jwk") {
      if (state.storeFails) throw new Error("persist failed");
      if (!state.verifyFails) {
        state.bundle = { username: "mahdi", private_jwk: args.privateJwk, public_jwk: args.publicJwk };
      }
      return true;
    }
    return { status: 200, body: { ok: true, data: {} } };
  };
}
const noJwkPersisted = (localStorage) =>
  ![...localStorage.map.entries()].some(([k, v]) => k.includes("e2ee.ecdh") || v.includes(JWK_PRIV.d));

test("sensitive keys are memory-only, never persisted or enumerated raw", async () => {
  const { window, localStorage, native } = loadBridge({ session: authedSession });
  await native.ready; await flush();
  window.localStorage.setItem(LS_KEY, legacyValue);
  window.localStorage.setItem("nyx_msg_seed_v1_mahdi_open", "seed");
  window.localStorage.setItem("nyx.demo.db.v1", "{}");
  assert.ok(noJwkPersisted(localStorage));
  assert.equal(localStorage.map.has("nyx@srv-abc:nyx_msg_seed_v1_mahdi_open"), false);
  assert.equal(window.localStorage.getItem(LS_KEY), legacyValue);
  assert.ok(native._test.sensitiveKeys().includes(LS_KEY));
});

test("legacy JWK migrates to vault, verified, then deleted from storage", async () => {
  const state = { bundle: null };
  const { window, localStorage, native } = loadBridge({
    session: authedSession, invokeImpl: vaultInvoke(state),
    seedLocal: { [RAW_KEY]: legacyValue },
  });
  await native.ready; await flush();
  assert.equal(state.bundle.private_jwk.d, JWK_PRIV.d);
  assert.ok(noJwkPersisted(localStorage), "no JWK left in localStorage after migration");
  assert.equal(JSON.parse(window.localStorage.getItem(LS_KEY)).privateKey.d, JWK_PRIV.d);
  assert.equal(native.identityMigration, "migrated");
});

test("migration store failure keeps legacy copy and key usable (rollback)", async () => {
  const state = { bundle: null, storeFails: true };
  const { window, localStorage, native } = loadBridge({
    session: authedSession, invokeImpl: vaultInvoke(state),
    seedLocal: { [RAW_KEY]: legacyValue },
  });
  await native.ready; await flush();
  assert.equal(localStorage.map.get(RAW_KEY), legacyValue);
  assert.equal(JSON.parse(window.localStorage.getItem(LS_KEY)).privateKey.d, JWK_PRIV.d);
  assert.equal(native.identityMigration, "pending");
});

test("interrupted migration (read-back mismatch) keeps legacy copy", async () => {
  const state = { bundle: null, verifyFails: true };
  const { localStorage, native } = loadBridge({
    session: authedSession, invokeImpl: vaultInvoke(state),
    seedLocal: { [RAW_KEY]: legacyValue },
  });
  await native.ready; await flush();
  assert.equal(localStorage.map.get(RAW_KEY), legacyValue);
  assert.equal(native.identityMigration, "pending");
});

test("locked vault: legacy kept, memory seeded, state locked", async () => {
  const state = { bundle: null, locked: true };
  const { window, localStorage, native } = loadBridge({
    session: authedSession, invokeImpl: vaultInvoke(state),
    seedLocal: { [RAW_KEY]: legacyValue },
  });
  await native.ready; await flush();
  assert.equal(localStorage.map.get(RAW_KEY), legacyValue);
  assert.equal(JSON.parse(window.localStorage.getItem(LS_KEY)).privateKey.d, JWK_PRIV.d);
  assert.equal(native.identityMigration, "locked");
});

test("vault/legacy key conflict never discards either identity", async () => {
  const other = { ...JWK_PRIV, x: "Z".repeat(43), d: "E".repeat(43) };
  const state = { bundle: { username: "mahdi", private_jwk: other, public_jwk: { ...JWK_PUB, x: other.x } } };
  const { window, localStorage, native } = loadBridge({
    session: authedSession, invokeImpl: vaultInvoke(state),
    seedLocal: { [RAW_KEY]: legacyValue },
  });
  await native.ready; await flush();
  assert.equal(localStorage.map.get(RAW_KEY), legacyValue);
  assert.equal(JSON.parse(window.localStorage.getItem(LS_KEY)).privateKey.d, JWK_PRIV.d);
  assert.equal(native.identityMigration, "conflict");
});

test("vault identity seeds memory only; logout clears it", async () => {
  const state = { bundle: { username: "mahdi", private_jwk: JWK_PRIV, public_jwk: JWK_PUB } };
  const { window, localStorage, native } = loadBridge({
    session: authedSession, invokeImpl: vaultInvoke(state),
    seedLocal: { "nyx@srv-abc:nyx_msg_seed_v1_mahdi_open": "seed",
                 "nyx@srv-abc:nyx.demo.db.v1": "{\"totp\":1}" },
  });
  await native.ready; await flush();
  assert.ok(noJwkPersisted(localStorage));
  assert.equal(localStorage.map.has("nyx@srv-abc:nyx_msg_seed_v1_mahdi_open"), false);
  assert.equal(localStorage.map.has("nyx@srv-abc:nyx.demo.db.v1"), false);
  assert.equal(JSON.parse(window.localStorage.getItem(LS_KEY)).privateKey.d, JWK_PRIV.d);
  await native.logout();
  assert.equal(window.localStorage.getItem(LS_KEY), null);
  assert.equal(native._test.sensitiveKeys().length, 0);
});
