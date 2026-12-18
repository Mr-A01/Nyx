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

function loadBridge({ session, invokeImpl, pathname = "/client.html" } = {}) {
  const calls = [];
  const localStorage = new FakeStorage();
  const sessionStorage = new FakeStorage();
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
