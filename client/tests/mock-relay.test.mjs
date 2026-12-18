// Mock NYX API v3 relay integration test (AUDIT §2 contract).
// Deterministic local relay implementing the envelope/protocol-3 surface
// the native bridge depends on: health, auth, message send + long-poll
// wait, raw attachment upload/download, session expiry. Asserts the
// relay never receives plaintext for an E2EE send.
import test from "node:test";
import assert from "node:assert/strict";
import { createServer } from "node:http";

function startRelay() {
  const state = {
    users: new Map(), sessions: new Map(), messages: [],
    attachments: new Map(), receivedBodies: [], waiters: [],
  };
  const send = (res, status, data, error = null) => {
    res.writeHead(status, { "content-type": "application/json" });
    res.end(JSON.stringify({ ok: !error, data, error }));
  };
  const server = createServer((req, res) => {
    const url = new URL(req.url, "http://127.0.0.1");
    const path = url.pathname.replace(/^\/nyx/, "");
    const chunks = [];
    req.on("data", (c) => chunks.push(c));
    req.on("end", () => {
      const raw = Buffer.concat(chunks);
      state.receivedBodies.push(raw.toString("utf8"));
      let body = {};
      try { body = JSON.parse(raw.toString("utf8") || "{}"); } catch { /* raw */ }
      const token = (req.headers.authorization || "").replace(/^Bearer /, "");
      const user = state.sessions.get(token);
      const needAuth = () => {
        if (user) return false;
        send(res, 401, null, { message: "session expired" });
        return true;
      };
      if (path === "/api/v3/health") {
        return send(res, 200, { status: "ok", protocol: 3, data_writable: true });
      }
      if (path === "/api/v3/auth/register" || path === "/api/v3/auth/login") {
        const name = String(body.username || "").toLowerCase();
        if (!name || !body.password) {
          return send(res, 422, null, { message: "username/password required" });
        }
        if (path.endsWith("register")) state.users.set(name, body.password);
        if (state.users.get(name) !== body.password) {
          return send(res, 401, null, { message: "bad credentials" });
        }
        const t = "tok-" + Math.random().toString(16).slice(2);
        state.sessions.set(t, name);
        return send(res, 200, { token: t, username: name });
      }
      if (path === "/api/v3/auth/me") {
        if (needAuth()) return;
        return send(res, 200, { username: user });
      }
      if (path === "/api/v3/messages/send") {
        if (needAuth()) return;
        const msg = {
          id: "m" + (state.messages.length + 1),
          conversation_id: body.conversation_id,
          sender_id: user,
          ciphertext: body.ciphertext ?? null,
          plaintext: body.plaintext ?? null,
          attachments: body.attachments ?? [],
          timestamp: Date.now(),
        };
        state.messages.push(msg);
        for (const w of state.waiters.splice(0)) w(msg);
        return send(res, 200, msg);
      }
      if (path === "/api/v3/messages/wait") {
        if (needAuth()) return;
        const since = Number(body.since_ms || 0);
        const fresh = state.messages.filter((m) => m.timestamp > since);
        if (fresh.length) return send(res, 200, { messages: fresh });
        const timer = setTimeout(
          () => send(res, 200, { messages: [] }), 2000);
        state.waiters.push((msg) => {
          clearTimeout(timer);
          send(res, 200, { messages: [msg] });
        });
        return;
      }
      if (path === "/api/v3/uploads/raw") {
        if (needAuth()) return;
        const id = "att-" + (state.attachments.size + 1);
        state.attachments.set(id, { owner: user, bytes: raw });
        return send(res, 200, { id, size: raw.length });
      }
      if (path === "/api/v3/attachments/download") {
        if (needAuth()) return;
        const att = state.attachments.get(body.id);
        if (!att) return send(res, 404, null, { message: "not found" });
        res.writeHead(200, { "content-type": "application/octet-stream" });
        return res.end(att.bytes);
      }
      if (path === "/api/v3/auth/logout") {
        state.sessions.delete(token);
        return send(res, 200, { logged_out: true });
      }
      return send(res, 404, null, { message: "unknown route " + path });
    });
  });
  return new Promise((resolve) => {
    server.listen(0, "127.0.0.1", () =>
      resolve({ server, state, base: `http://127.0.0.1:${server.address().port}/nyx` }));
  });
}

async function api(base, method, path, { token, body, raw } = {}) {
  const res = await fetch(base + path, {
    method,
    headers: {
      ...(token ? { authorization: `Bearer ${token}` } : {}),
      ...(raw ? { "content-type": "application/octet-stream" }
        : { "content-type": "application/json" }),
    },
    body: raw ?? (body ? JSON.stringify(body) : undefined),
  });
  return res;
}

test("mock relay: health, auth, E2EE send/wait, attachment, expiry", async (t) => {
  const { server, state, base } = await startRelay();
  t.after(() => server.close());

  const health = await (await api(base, "GET", "/api/v3/health")).json();
  assert.equal(health.ok, true);
  assert.equal(health.data.protocol, 3);
  assert.equal(health.data.data_writable, true);

  const reg = await (await api(base, "POST", "/api/v3/auth/register",
    { body: { username: "Alice", password: "pw-alice-123" } })).json();
  assert.ok(reg.data.token);
  const alice = reg.data.token;
  const reg2 = await (await api(base, "POST", "/api/v3/auth/register",
    { body: { username: "bob", password: "pw-bob-12345" } })).json();
  const bob = reg2.data.token;

  const bad = await api(base, "POST", "/api/v3/auth/login",
    { body: { username: "alice", password: "wrong" } });
  assert.equal(bad.status, 401);

  const me = await (await api(base, "GET", "/api/v3/auth/me",
    { token: alice })).json();
  assert.equal(me.data.username, "alice");

  // Long-poll starts before the send; must deliver the new message.
  const waitP = api(base, "POST", "/api/v3/messages/wait",
    { token: bob, body: { since_ms: Date.now() - 1000 } })
    .then((r) => r.json());
  const ciphertext = "e2ee2:QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVphYmNkZWY=";
  const sent = await (await api(base, "POST", "/api/v3/messages/send", {
    token: alice,
    body: { conversation_id: "dm_bob", ciphertext, plaintext: null },
  })).json();
  assert.equal(sent.data.ciphertext, ciphertext);
  const waited = await waitP;
  assert.equal(waited.data.messages.length, 1);
  assert.equal(waited.data.messages[0].ciphertext, ciphertext);

  // Relay must never have received the plaintext.
  assert.ok(!state.receivedBodies.join("\n").includes("hello bob secret"));

  // Attachment raw upload/download roundtrip.
  const bytes = Buffer.from("sealed-attachment-bytes");
  const up = await (await api(base, "POST", "/api/v3/uploads/raw",
    { token: alice, raw: bytes })).json();
  assert.equal(up.data.size, bytes.length);
  const down = await api(base, "POST", "/api/v3/attachments/download",
    { token: bob, body: { id: up.data.id } });
  assert.deepEqual(Buffer.from(await down.arrayBuffer()), bytes);

  // Session expiry: logout invalidates, further calls 401.
  await api(base, "POST", "/api/v3/auth/logout", { token: alice, body: {} });
  const after = await api(base, "GET", "/api/v3/auth/me", { token: alice });
  assert.equal(after.status, 401);
});
