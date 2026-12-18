// Tests for scripts/relay-monitor.mjs — fixture mode only, no network.
// Run: node --test scripts/relay-monitor.test.mjs
import { test } from "node:test";
import assert from "node:assert/strict";
import { validateSeeds, classifyHealth, buildRegistry, registryChanged } from "./relay-monitor.mjs";

const seed = (id, extra = {}) => ({
  id, url: `https://${id}.example.com`, name: id, region: null,
  enabled: true, trust: "verified", min_client: null, ...extra,
});
const healthBody = (data = {}) => ({
  ok: true,
  data: { relay_id: "r", version: "1.0", protocol: 3, status: "ok", data_writable: true,
          db_ok: true, active_users: 5, capacity: 100, load_pct: 5, capabilities: ["e2ee"],
          time_utc: "2026-12-18T03:17:00Z", ...data },
});
const NOW = new Date("2026-12-18T03:17:00Z");

test("seeds validation rejects http, credentials, duplicates", () => {
  assert.throws(() => validateSeeds({ schema: 1, relays: [seed("a", { url: "http://a.example.com" })] }));
  assert.throws(() => validateSeeds({ schema: 1, relays: [seed("a", { url: "https://u:p@a.example.com" })] }));
  assert.throws(() => validateSeeds({ schema: 1, relays: [seed("a"), seed("a")] }));
  assert.equal(validateSeeds({ schema: 1, relays: [seed("a")] }).length, 1);
  assert.equal(validateSeeds({ schema: 1, relays: [] }).length, 0);
});

test("classifyHealth: ok / degraded / incompatible / invalid", () => {
  assert.equal(classifyHealth(200, healthBody()).kind, "ok");
  assert.equal(classifyHealth(200, healthBody({ status: "degraded" })).kind, "degraded");
  assert.equal(classifyHealth(200, healthBody({ status: "maintenance" })).kind, "maintenance");
  assert.equal(classifyHealth(200, healthBody({ protocol: 2 })).kind, "incompatible");
  assert.equal(classifyHealth(500, healthBody()).kind, "invalid");
  assert.equal(classifyHealth(200, { ok: false }).kind, "invalid");
  assert.equal(classifyHealth(200, healthBody({ active_users: -1 })).kind, "invalid");
  assert.equal(classifyHealth(200, null).kind, "invalid");
});

test("healthy relay becomes online with real metrics", async () => {
  const fixture = { "https://a.example.com": { status: 200, body: healthBody(), latency_ms: 42 } };
  const reg = await buildRegistry([seed("a")], null, { fixture, now: NOW });
  const r = reg.relays[0];
  assert.equal(r.status, "online");
  assert.equal(r.latency_ms, 42);
  assert.equal(r.active_users, 5);
  assert.equal(r.consecutive_failures, 0);
  assert.equal(r.last_ok_utc, "2026-12-18T03:17:00Z");
  assert.equal(reg.generated_at_utc, "2026-12-18T03:17:00Z");
});

test("failures: unresponsive then offline at threshold, never deleted", async () => {
  const fixture = { "https://a.example.com": { error: "ECONNREFUSED" } };
  let reg = null;
  for (let i = 1; i <= 4; i++) {
    reg = await buildRegistry([seed("a")], reg, { fixture, now: NOW });
    assert.equal(reg.relays.length, 1);
    assert.equal(reg.relays[0].consecutive_failures, i);
    assert.equal(reg.relays[0].status, i >= 3 ? "offline" : "unresponsive");
    assert.equal(reg.relays[0].active_users, null);
  }
});

test("recovery resets failures", async () => {
  const down = { "https://a.example.com": { error: "timeout" } };
  let reg = await buildRegistry([seed("a")], null, { fixture: down, now: NOW });
  reg = await buildRegistry([seed("a")], reg, { fixture: down, now: NOW });
  const up = { "https://a.example.com": { status: 200, body: healthBody(), latency_ms: 10 } };
  reg = await buildRegistry([seed("a")], reg, { fixture: up, now: NOW });
  assert.equal(reg.relays[0].status, "online");
  assert.equal(reg.relays[0].consecutive_failures, 0);
});

test("incompatible and disabled relays", async () => {
  const fixture = { "https://a.example.com": { status: 200, body: healthBody({ protocol: 2 }), latency_ms: 5 } };
  const reg = await buildRegistry([seed("a"), seed("b", { enabled: false })], null, { fixture, now: NOW });
  assert.equal(reg.relays.find((r) => r.id === "a").status, "incompatible");
  assert.equal(reg.relays.find((r) => r.id === "a").protocol, 2);
  assert.equal(reg.relays.find((r) => r.id === "b").status, "disabled");
});

test("unknown metrics stay null, not invented", async () => {
  const body = healthBody({ active_users: null, capacity: null, version: undefined, capabilities: undefined });
  const fixture = { "https://a.example.com": { status: 200, body, latency_ms: null } };
  const reg = await buildRegistry([seed("a")], null, { fixture, now: NOW });
  assert.equal(reg.relays[0].active_users, null);
  assert.equal(reg.relays[0].capacity, null);
  assert.equal(reg.relays[0].version, null);
});

test("registryChanged ignores timestamp/latency jitter, catches status change", async () => {
  const fixture = { "https://a.example.com": { status: 200, body: healthBody(), latency_ms: 100 } };
  const reg1 = await buildRegistry([seed("a")], null, { fixture, now: NOW });
  const later = new Date("2026-12-19T03:17:00Z");
  const fixture2 = { "https://a.example.com": { status: 200, body: healthBody(), latency_ms: 110 } };
  const reg2 = await buildRegistry([seed("a")], reg1, { fixture: fixture2, now: later });
  assert.equal(registryChanged(reg1, reg2), false);
  const down = { "https://a.example.com": { error: "x" } };
  const reg3 = await buildRegistry([seed("a")], reg1, { fixture: down, now: later });
  assert.equal(registryChanged(reg1, reg3), true);
  assert.equal(registryChanged(null, reg1), true);
  assert.equal(registryChanged({ schema: 1, generated_at_utc: null, relays: [] },
                               { schema: 1, generated_at_utc: "2026-12-19T03:17:00Z", relays: [] }), false);
});
