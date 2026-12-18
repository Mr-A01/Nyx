#!/usr/bin/env node
// NYX relay registry monitor.
//
// Reads the trusted seed list (registry/seeds.json), health-checks every
// eligible relay (GET {url}/api/v3/health, https only, no redirects, TLS
// verified by fetch, timeout + size cap), validates the health contract,
// measures latency, and rewrites registry/relays.json — only when the
// relay data actually changed (generated_at_utc alone never triggers a
// write/commit). Failed relays stay in the registry with status
// unresponsive (1-2 consecutive failures) or offline (>=3); they are
// never auto-deleted. Unknown values stay null; nothing is invented.
//
// Usage:
//   node scripts/relay-monitor.mjs [--dry-run] [--seeds PATH]
//        [--registry PATH] [--fixture PATH] [--now ISO8601Z]
// --fixture: JSON map of url -> {status, body} or {error} for tests;
//            no network access is made in fixture mode.
import { readFileSync, writeFileSync, existsSync } from "node:fs";
import { pathToFileURL } from "node:url";

export const PROTOCOL = 3;
export const OFFLINE_THRESHOLD = 3;
const TIMEOUT_MS = 10_000;
const MAX_BODY_BYTES = 64 * 1024;

export function validateSeeds(doc) {
  if (!doc || doc.schema !== 1 || !Array.isArray(doc.relays)) {
    throw new Error("seeds: expected {schema:1, relays:[]}");
  }
  const ids = new Set();
  const urls = new Set();
  for (const s of doc.relays) {
    if (!s.id || typeof s.id !== "string" || ids.has(s.id)) throw new Error(`seeds: bad/duplicate id ${s.id}`);
    ids.add(s.id);
    const u = new URL(s.url); // throws on garbage
    if (u.protocol !== "https:") throw new Error(`seeds: ${s.id} url must be https`);
    if (u.username || u.password) throw new Error(`seeds: ${s.id} url must not contain credentials`);
    const norm = s.url.replace(/\/+$/, "");
    if (urls.has(norm)) throw new Error(`seeds: duplicate url ${norm}`);
    urls.add(norm);
    if (s.trust !== "verified" && s.trust !== "unverified") throw new Error(`seeds: ${s.id} bad trust`);
  }
  return doc.relays;
}

// Validate the health contract; returns {kind, data?} where kind is one of
// ok | degraded | maintenance | incompatible | invalid.
export function classifyHealth(httpStatus, body) {
  if (httpStatus !== 200 || !body || body.ok !== true || typeof body.data !== "object" || body.data === null) {
    return { kind: "invalid" };
  }
  const d = body.data;
  if (typeof d.protocol !== "number") return { kind: "invalid" };
  if (d.protocol !== PROTOCOL) return { kind: "incompatible", data: d };
  if (!["ok", "degraded", "maintenance"].includes(d.status)) return { kind: "invalid" };
  for (const k of ["active_users", "capacity"]) {
    if (d[k] !== null && d[k] !== undefined && (!Number.isInteger(d[k]) || d[k] < 0)) return { kind: "invalid" };
  }
  if (d.capabilities !== undefined && !Array.isArray(d.capabilities)) return { kind: "invalid" };
  return { kind: d.status === "ok" ? "ok" : d.status, data: d };
}

async function checkRelay(seed, fixture) {
  const url = `${seed.url.replace(/\/+$/, "")}/api/v3/health`;
  const started = performance.now();
  try {
    let status, body;
    if (fixture) {
      const f = fixture[seed.url] ?? fixture[url];
      if (!f) return { ok: false, reason: "no fixture" };
      if (f.error) return { ok: false, reason: String(f.error) };
      status = f.status ?? 200;
      body = f.body;
    } else {
      const res = await fetch(url, {
        redirect: "error", // redirect-based SSRF / downgrade: refuse
        signal: AbortSignal.timeout(TIMEOUT_MS),
        headers: { accept: "application/json", "user-agent": "nyx-relay-monitor/1" },
      });
      status = res.status;
      const text = await res.text();
      if (text.length > MAX_BODY_BYTES) return { ok: false, reason: "health body too large" };
      try { body = JSON.parse(text); } catch { return { ok: false, reason: "health body not JSON" }; }
    }
    const latency = Math.round((performance.now() - started) * 10) / 10;
    const { kind, data } = classifyHealth(status, body);
    if (kind === "invalid") return { ok: false, reason: `invalid health response (http ${status})` };
    return { ok: true, kind, data, latency_ms: fixture ? (fixture[seed.url]?.latency_ms ?? null) : latency };
  } catch (e) {
    return { ok: false, reason: e?.name === "TimeoutError" ? "timeout" : String(e?.cause?.code ?? e?.message ?? e) };
  }
}

export async function buildRegistry(seeds, previous, { fixture = null, now = new Date() } = {}) {
  const prevById = new Map((previous?.relays ?? []).map((r) => [r.id, r]));
  const nowIso = now.toISOString().replace(/\.\d{3}Z$/, "Z");
  const relays = [];
  for (const seed of seeds) {
    const prev = prevById.get(seed.id) ?? {};
    const base = {
      id: seed.id,
      url: seed.url.replace(/\/+$/, ""),
      name: seed.name ?? seed.id,
      region: seed.region ?? null,
      protocol: prev.protocol ?? PROTOCOL,
      version: prev.version ?? null,
      capabilities: prev.capabilities ?? [],
      status: "unverified",
      enabled: seed.enabled !== false,
      trust: seed.trust,
      last_ok_utc: prev.last_ok_utc ?? null,
      last_fail_utc: prev.last_fail_utc ?? null,
      last_check_utc: prev.last_check_utc ?? null,
      latency_ms: prev.latency_ms ?? null,
      consecutive_failures: prev.consecutive_failures ?? 0,
      active_users: prev.active_users ?? null,
      capacity: prev.capacity ?? null,
      min_client: seed.min_client ?? null,
    };
    if (!base.enabled) {
      base.status = "disabled";
      relays.push(base);
      continue;
    }
    const r = await checkRelay(seed, fixture);
    base.last_check_utc = nowIso;
    if (r.ok && (r.kind === "ok" || r.kind === "degraded" || r.kind === "maintenance")) {
      base.status = r.kind === "ok" ? "online" : r.kind;
      base.protocol = r.data.protocol;
      base.version = typeof r.data.version === "string" ? r.data.version : null;
      base.capabilities = (r.data.capabilities ?? []).filter((c) => typeof c === "string").slice(0, 64);
      base.active_users = r.data.active_users ?? null;
      base.capacity = r.data.capacity ?? null;
      base.latency_ms = r.latency_ms;
      base.consecutive_failures = 0;
      base.last_ok_utc = nowIso;
    } else if (r.ok && r.kind === "incompatible") {
      base.status = "incompatible";
      base.protocol = r.data.protocol;
      base.consecutive_failures = (prev.consecutive_failures ?? 0) + 1;
      base.last_fail_utc = nowIso;
      base.latency_ms = r.latency_ms;
    } else {
      base.consecutive_failures = (prev.consecutive_failures ?? 0) + 1;
      base.status = base.consecutive_failures >= OFFLINE_THRESHOLD ? "offline" : "unresponsive";
      base.last_fail_utc = nowIso;
      base.active_users = null; // stale load must not be presented as live
    }
    relays.push(base);
  }
  relays.sort((a, b) => a.id.localeCompare(b.id));
  return { schema: 1, generated_at_utc: nowIso, relays };
}

// True if relay data changed (ignoring generated_at_utc and last_check_utc
// churn when nothing else moved is still a change worth recording only if
// status/metrics changed; timestamps alone do not justify a commit).
export function registryChanged(prev, next) {
  const strip = (doc) =>
    JSON.stringify(
      (doc?.relays ?? []).map(({ last_check_utc, last_ok_utc, last_fail_utc, latency_ms, ...rest }) => rest),
    );
  if (strip(prev) !== strip(next)) return true;
  // Latency-only drift >25% counts; small jitter does not.
  const prevById = new Map((prev?.relays ?? []).map((r) => [r.id, r]));
  for (const r of next.relays) {
    const p = prevById.get(r.id);
    if (!p) return true;
    if ((p.latency_ms === null) !== (r.latency_ms === null)) return true;
    if (p.latency_ms && r.latency_ms && Math.abs(r.latency_ms - p.latency_ms) / p.latency_ms > 0.25) return true;
  }
  return false;
}

async function main(argv) {
  const args = { dryRun: false, seeds: "registry/seeds.json", registry: "registry/relays.json", fixture: null, now: null };
  for (let i = 0; i < argv.length; i++) {
    const a = argv[i];
    if (a === "--dry-run") args.dryRun = true;
    else if (a === "--seeds") args.seeds = argv[++i];
    else if (a === "--registry") args.registry = argv[++i];
    else if (a === "--fixture") args.fixture = argv[++i];
    else if (a === "--now") args.now = argv[++i];
    else throw new Error(`unknown argument ${a}`);
  }
  const seeds = validateSeeds(JSON.parse(readFileSync(args.seeds, "utf8")));
  const previous = existsSync(args.registry) ? JSON.parse(readFileSync(args.registry, "utf8")) : null;
  const fixture = args.fixture ? JSON.parse(readFileSync(args.fixture, "utf8")) : null;
  const now = args.now ? new Date(args.now) : new Date();
  if (Number.isNaN(now.getTime())) throw new Error("--now is not a valid date");
  const next = await buildRegistry(seeds, previous, { fixture, now });
  for (const r of next.relays) {
    console.log(`${r.id}: ${r.status} failures=${r.consecutive_failures} latency=${r.latency_ms ?? "unknown"}`);
  }
  if (!registryChanged(previous, next)) {
    console.log("registry unchanged; not writing");
    return 0;
  }
  const out = JSON.stringify(next, null, 2) + "\n";
  if (args.dryRun) {
    console.log("dry-run: would write registry:\n" + out);
  } else {
    writeFileSync(args.registry, out);
    console.log(`wrote ${args.registry}`);
  }
  return 0;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  main(process.argv.slice(2)).then(
    (code) => process.exit(code),
    (e) => { console.error(`relay-monitor: ${e.message}`); process.exit(1); },
  );
}
