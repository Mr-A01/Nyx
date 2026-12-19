// Native bridge injected into the staged messenger frontend (and loaded
// by the shell). All relay traffic is delegated to Rust commands
// constrained to the selected profile; the WebView never fetches the
// relay directly and never sees the real session token — Rust captures
// it from auth responses, stores it in the encrypted vault, injects it
// as a header, and hands JS only the sentinel below.
//
// Realtime: WebSocket/SSE are disabled here (the relay SSE endpoint is
// unauthenticated and WS would need the token in a query string). The
// staged frontend's own long-poll loops (messages/wait + events/poll +
// livePollSync) run through HttpDriver.req -> __NYX_NATIVE__.request,
// which is the v1 realtime path.
(function () {
  "use strict";
  const invoke = window.__TAURI__?.core?.invoke;
  const SENTINEL = "nxs1.native-vault";
  const PROFILE_CACHE_KEY = "nyx.native.profile"; // non-secret: {id, base}

  // ---- synchronous profile cache (written by the shell on selection) --
  // The staged code derives URLs synchronously at parse time, before any
  // async invoke can answer, so the active profile id/base are cached in
  // raw localStorage by the shell and refreshed from session_state below.
  let cachedProfile = null;
  try {
    cachedProfile = JSON.parse(window.localStorage.getItem(PROFILE_CACHE_KEY) || "null");
  } catch (e) { /* ignore */ }
  const profileId = cachedProfile?.id || null;
  let relayBase = cachedProfile?.base || null;

  // ---- per-profile localStorage/sessionStorage namespacing ------------
  // Every nyx* key (session sentinel, E2EE JWK, drafts, prefs, demo-DB
  // mirror, ...) is transparently prefixed with the profile id so two
  // relay profiles can never read each other's state. The profile cache
  // key itself stays unprefixed. Installed before any app script runs.
  const keyPrefix = profileId ? `nyx@${profileId}:` : null;
  function mapKey(key) {
    const k = String(key);
    if (!keyPrefix || k === PROFILE_CACHE_KEY || !k.startsWith("nyx")) return k;
    return keyPrefix + k;
  }
  // ---- sensitive keys: memory-only, never persisted --------------------
  // The staged web E2EE code stores its ECDH private JWK in localStorage
  // (nyx.e2ee.ecdh.v2.<user>); identity.html also keeps a plaintext seed
  // (nyx_msg_seed_v1_<user>_open) and the demo DB (nyx.demo.db.v1, holds
  // TOTP secrets). In the native client none of these may persist in
  // WebView storage: the encrypted Rust vault is the source of truth for
  // the identity JWK, and JS only ever sees it in memory for the session.
  // Reads/writes of sensitive keys are served from this Map; the
  // underlying storage is never written. Legacy persisted copies are
  // migrated (verify-then-delete) by syncIdentityJwk below and are
  // hidden from enumeration meanwhile.
  const sensitiveMemory = new Map();
  const SENSITIVE_RE = /^(nyx\.e2ee\.ecdh\.v2\.|nyx_msg_seed_v1_.*_open$|nyx\.demo\.db\.v1$)/;
  function isSensitiveKey(key) { return SENSITIVE_RE.test(String(key)); }
  // Raw underlying access (pre-wrap), for legacy migration only.
  const rawLocal = {
    get: window.localStorage.getItem.bind(window.localStorage),
    remove: window.localStorage.removeItem.bind(window.localStorage),
    key: window.localStorage.key.bind(window.localStorage),
  };
  function clearSensitiveMemory() { sensitiveMemory.clear(); }
  function wrapStorage(storage) {
    if (!storage) return;
    const origGet = storage.getItem.bind(storage);
    const origSet = storage.setItem.bind(storage);
    const origRemove = storage.removeItem.bind(storage);
    const origKey = storage.key.bind(storage);
    const visibleKeys = () => {
      const out = [];
      for (let i = 0; ; i++) {
        const k = origKey(i);
        if (k === null) break;
        const logical = keyPrefix && k.startsWith(keyPrefix) ? k.slice(keyPrefix.length)
          : (!k.startsWith("nyx@") ? k : null);
        if (logical === null || isSensitiveKey(logical)) continue;
        out.push(logical);
      }
      for (const k of sensitiveMemory.keys()) if (!out.includes(k)) out.push(k);
      return out;
    };
    try {
      Object.defineProperties(storage, {
        getItem: { value: (k) => isSensitiveKey(k)
          ? (sensitiveMemory.has(String(k)) ? sensitiveMemory.get(String(k)) : null)
          : origGet(mapKey(k)), configurable: true },
        setItem: { value: (k, v) => {
          if (isSensitiveKey(k)) { sensitiveMemory.set(String(k), String(v)); return; }
          origSet(mapKey(k), String(v));
        }, configurable: true },
        removeItem: { value: (k) => {
          if (isSensitiveKey(k)) { sensitiveMemory.delete(String(k)); return; }
          origRemove(mapKey(k));
        }, configurable: true },
        key: { value: (i) => visibleKeys()[i] ?? null, configurable: true },
        length: { get: () => visibleKeys().length, configurable: true },
      });
    } catch (e) { /* storage left unwrapped; isolation degraded, not fatal */ }
  }
  wrapStorage(window.localStorage);
  wrapStorage(window.sessionStorage);

  // ---- disable transports that would leak the token or bypass Rust ----
  window.__NYX_ENABLE_WS__ = false;
  try { window.WebSocket = undefined; } catch (e) { /* ignore */ }
  try { window.EventSource = undefined; } catch (e) { /* ignore */ }
  if (navigator.serviceWorker) {
    // Staging strips registrations; belt-and-braces for any survivor.
    try { navigator.serviceWorker.register = () => Promise.reject(new Error("SW disabled in native client")); } catch (e) { /* ignore */ }
  }

  // ---- helpers ---------------------------------------------------------
  function bytesToB64(bytes) {
    let bin = "";
    const chunk = 0x8000;
    for (let i = 0; i < bytes.length; i += chunk) {
      bin += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
    }
    return btoa(bin);
  }
  function b64ToBytes(b64) {
    const bin = atob(b64);
    const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
    return bytes;
  }
  // Extract the pinned API path from any URL the staged code minted
  // (relay-base URL, origin+'/nyx/...' derivation, or bare path).
  function apiPathFromUrl(url) {
    const s = String(url || "");
    const idx = s.indexOf("/api/");
    if (idx >= 0) return s.slice(idx);
    if (s.startsWith("/")) return s;
    throw new Error("not a relay API URL: " + s.slice(0, 80));
  }

  let session = null; // last session_state from Rust (never a token)
  let readyResolve;
  const ready = new Promise((resolve) => { readyResolve = resolve; });

  // Bridge contract version. Staged frontend checks this + capabilities
  // and degrades gracefully instead of assuming a native feature exists.
  const BRIDGE_VERSION = 2;
  const CAPABILITIES = invoke
    ? ["relay-request", "relay-upload", "relay-download", "open-external",
       "session-state", "vault-session", "identity-jwk"]
    : [];
  function requireCap(cap) {
    if (!CAPABILITIES.includes(cap)) {
      const err = new Error("native capability unavailable: " + cap +
        " (bridge v" + BRIDGE_VERSION + ")");
      err.code = "CAPABILITY_UNAVAILABLE"; err.capability = cap;
      throw err;
    }
  }
  const native = {
    available: Boolean(invoke),
    version: BRIDGE_VERSION,
    capabilities: CAPABILITIES.slice(),
    hasCapability: (cap) => CAPABILITIES.includes(cap),
    requireCapability: requireCap,
    sentinel: SENTINEL,
    profileId,
    // Placeholder base for staged URL derivations. It is the real relay
    // base for display/link-minting, but nothing is ever fetched from it
    // by the WebView: CSP blocks direct loads and every fetch/XHR/media
    // path is transformed to a bridge call that re-derives the API path.
    get base() { return relayBase || "nyx-native://relay"; },
    get origin() {
      // Staged code builds origin + '/nyx/...'; strip a trailing /nyx
      // from the pinned base so that derivation lands back on the base.
      const base = relayBase || "nyx-native://relay";
      return base.endsWith("/nyx") ? base.slice(0, -4) : base;
    },
    ready,
    get session() { return session; },

    /** Relay JSON request. Resolves {status, body} (body = envelope). */
    async request(method, path, body, opts = {}) {
      requireCap("relay-request");
      await ready;
      return invoke("relay_request", {
        method: String(method).toUpperCase(),
        path: String(path).startsWith("/") ? String(path) : "/" + path,
        body: body ?? null,
        idempotencyKey: opts.idempotencyKey ?? null,
      });
    },
    /** Raw attachment upload. Resolves {status, body}. */
    async upload(path, blob, { filename, contentType, isVoice } = {}) {
      requireCap("relay-upload");
      await ready;
      const bytes = new Uint8Array(await blob.arrayBuffer());
      return invoke("relay_upload_raw", {
        path: apiPathFromUrl(path),
        bytesB64: bytesToB64(bytes),
        contentType: contentType || blob.type || "application/octet-stream",
        filename: filename ?? null,
        isVoice: Boolean(isVoice),
      });
    },
    /** Authenticated download -> Blob (bridge turns it into a blob URL). */
    async downloadBlob(urlOrPath) {
      requireCap("relay-download");
      await ready;
      const res = await invoke("relay_download", { path: apiPathFromUrl(urlOrPath) });
      if (res.status < 200 || res.status >= 300) {
        throw new Error("download HTTP " + res.status);
      }
      return new Blob([b64ToBytes(res.bytes_b64)], { type: res.content_type });
    },
    async downloadBlobUrl(urlOrPath) {
      return URL.createObjectURL(await native.downloadBlob(urlOrPath));
    },
    async openExternal(url) {
      requireCap("open-external");
      return invoke("open_external", { url: String(url) });
    },
    async sessionState() {
      requireCap("session-state");
      session = await invoke("session_state");
      if (session?.relay_base) relayBase = session.relay_base;
      return session;
    },
    /** Relay logout (Rust clears the vault token) + local sentinel wipe. */
    async logout() {
      try {
        await native.request("POST", "/api/v3/auth/logout", {});
      } catch (e) { /* still clear locally below */ }
      if (invoke) { try { await invoke("clear_session"); } catch (e) { /* ignore */ } }
      clearSensitiveMemory();
      wipeSentinelSession();
    },
    /** Drop in-memory private-key material (vault lock / logout). */
    clearSensitiveMemory,
    /** Migration state: ok|migrated|pending|conflict|locked|none. */
    get identityMigration() { return identityMigrationState; },
    // Exposed for node contract tests.
    _test: { mapKey, apiPathFromUrl, bytesToB64, b64ToBytes, requireCap, BRIDGE_VERSION, CAPABILITIES,
      isSensitiveKey, sensitiveKeys: () => [...sensitiveMemory.keys()] },
  };
  window.__NYX_NATIVE__ = native;

  // ---- sentinel session seeding ---------------------------------------
  const SESSION_JSON_KEYS = ["nyx.bridge.v1", "nyx.session.v1", "nyx.session"];
  function seedSentinelSession(s) {
    const payload = JSON.stringify({
      token: SENTINEL,
      session: SENTINEL,
      username: s.username || "",
      user_id: s.user_id || "",
      displayName: s.display_name || s.username || "",
      ts: Date.now(),
    });
    for (const store of [window.localStorage, window.sessionStorage]) {
      for (const k of SESSION_JSON_KEYS) { try { store.setItem(k, payload); } catch (e) { /* ignore */ } }
      try { store.setItem("nyx.session.token", SENTINEL); } catch (e) { /* ignore */ }
    }
    if (s.username) {
      try { window.localStorage.setItem("nyx.identity.username", s.username); } catch (e) { /* ignore */ }
    }
    try { window.sessionStorage.removeItem("nyx.msg.signedout"); } catch (e) { /* ignore */ }
  }
  function wipeSentinelSession() {
    for (const store of [window.localStorage, window.sessionStorage]) {
      for (const k of [...SESSION_JSON_KEYS, "nyx.session.token", "nyx_sess_v4", "nyx_sess_v4_persist"]) {
        try { store.removeItem(k); } catch (e) { /* ignore */ }
      }
    }
  }

  // ---- E2EE identity JWK: vault is source of truth --------------------
  // The private JWK is seeded into memory only (sensitiveMemory via the
  // storage wrapper); it is never written to WebView localStorage.
  // Legacy persisted copies (pre-v0.1.1) are migrated transactionally:
  // store into the vault, read back and compare, and only then delete
  // the legacy copy. Any failure leaves the legacy copy untouched and
  // the key usable from memory; the periodic retry re-attempts. An
  // identity is never regenerated or discarded here: if the vault and a
  // legacy copy hold different keys, the legacy (locally used) key stays
  // in memory, the persisted copy is kept, and state reports "conflict"
  // for the shell to surface instead of silently picking one.
  let identityMigrationState = "none";
  function sameJwk(a, b) {
    return Boolean(a && b && a.x === b.x && a.y === b.y &&
      (a.d === undefined || b.d === undefined || a.d === b.d));
  }
  function seedMemoryJwk(lsKey, privateJwk, publicJwk) {
    sensitiveMemory.set(lsKey, JSON.stringify({
      publicKey: publicJwk, privateKey: privateJwk, alg: "P-256", created: Date.now(),
    }));
  }
  async function syncIdentityJwk(s) {
    if (!invoke || !s?.authenticated || !s.username) return;
    const lsKey = "nyx.e2ee.ecdh.v2." + String(s.username).toLowerCase();
    // Legacy persisted copy (namespaced, or unprefixed from older builds).
    let legacy = null, legacyRawKey = null;
    for (const candidate of [mapKey(lsKey), lsKey]) {
      try {
        const parsed = JSON.parse(rawLocal.get(candidate) || "null");
        if (parsed?.privateKey && parsed?.publicKey) { legacy = parsed; legacyRawKey = candidate; break; }
      } catch (e) { /* ignore */ }
    }
    let memory = null;
    try { memory = JSON.parse(sensitiveMemory.get(lsKey) || "null"); } catch (e) { /* ignore */ }
    let fromVault = null;
    try {
      fromVault = await invoke("identity_jwk");
    } catch (e) {
      // Vault locked/corrupt: fail closed for persistence, keep any
      // existing key usable from memory, never delete the legacy copy.
      identityMigrationState = "locked";
      if (!memory && legacy) seedMemoryJwk(lsKey, legacy.privateKey, legacy.publicKey);
      return;
    }
    const local = memory?.privateKey ? memory : legacy;
    if (fromVault && local && !sameJwk(fromVault.private_jwk, local.privateKey)) {
      identityMigrationState = "conflict";
      if (!memory) seedMemoryJwk(lsKey, legacy.privateKey, legacy.publicKey);
      return;
    }
    if (fromVault) {
      if (!memory) seedMemoryJwk(lsKey, fromVault.private_jwk, fromVault.public_jwk);
      if (legacyRawKey) { // verified identical above: safe to delete
        try { rawLocal.remove(legacyRawKey); } catch (e) { /* retry next sync */ }
        identityMigrationState = "migrated";
      } else identityMigrationState = "ok";
      return;
    }
    if (local?.privateKey && local?.publicKey) {
      // Newly generated (memory) or legacy key: persist to vault, verify
      // by read-back, then delete any legacy persisted copy.
      try {
        await invoke("store_identity_jwk", {
          privateJwk: local.privateKey, publicJwk: local.publicKey,
        });
        const verify = await invoke("identity_jwk");
        if (!verify || !sameJwk(verify.private_jwk, local.privateKey)) {
          identityMigrationState = "pending"; // legacy kept; retry later
          if (!memory) seedMemoryJwk(lsKey, legacy.privateKey, legacy.publicKey);
          return;
        }
        if (!memory) seedMemoryJwk(lsKey, local.privateKey, local.publicKey);
        if (legacyRawKey) { try { rawLocal.remove(legacyRawKey); } catch (e) { /* ignore */ } }
        identityMigrationState = legacyRawKey ? "migrated" : "ok";
      } catch (e) {
        identityMigrationState = "pending";
        if (!memory && legacy) seedMemoryJwk(lsKey, legacy.privateKey, legacy.publicKey);
      }
      return;
    }
    identityMigrationState = "none"; // frontend will generate; picked up by retry
  }
  // Legacy plaintext seed / demo-DB copies: move to memory, delete the
  // persisted copy. The seed's encrypted copy (nyx_msg_seed_v1_<user>)
  // remains, and the demo DB is disabled in native staging, so neither
  // deletion can discard an identity.
  function migrateLegacySensitive() {
    const rawKeys = [];
    try {
      for (let i = 0; ; i++) {
        const k = rawLocal.key(i);
        if (k === null) break;
        rawKeys.push(k);
      }
    } catch (e) { /* ignore */ }
    for (const rawKey of rawKeys) {
      const logical = keyPrefix && rawKey.startsWith(keyPrefix)
        ? rawKey.slice(keyPrefix.length) : rawKey;
      // E2EE JWK legacy copies are handled transactionally above.
      if (!isSensitiveKey(logical) || logical.startsWith("nyx.e2ee.ecdh.v2.")) continue;
      try {
        const v = rawLocal.get(rawKey);
        if (v !== null && v !== undefined && !sensitiveMemory.has(logical)) {
          sensitiveMemory.set(logical, v);
        }
        rawLocal.remove(rawKey);
      } catch (e) { /* ignore */ }
    }
  }

  // ---- init: session state, gating, seeding ----------------------------
  const page = (window.location.pathname || "").split("/").pop();
  const isStagedPage = page === "client.html" || page === "identity.html";
  (async () => {
    if (!invoke) { readyResolve(null); return; }
    try {
      const s = await native.sessionState();
      if (s.profile_id && s.relay_base) {
        try {
          // Raw write: bypass the namespacing wrapper via the cache key.
          window.localStorage.setItem(PROFILE_CACHE_KEY,
            JSON.stringify({ id: s.profile_id, base: s.relay_base }));
        } catch (e) { /* ignore */ }
      }
      if (isStagedPage && (!s.profile_id || !s.vault_unlocked)) {
        // No profile selected or vault locked: back to the shell, which
        // owns server selection and the passphrase prompt.
        window.location.replace("./index.html");
        return;
      }
      if (s.authenticated) seedSentinelSession(s);
      else if (isStagedPage) wipeSentinelSession();
      document.dispatchEvent(new CustomEvent("nyx:native-session", { detail: s }));
      readyResolve(s);
      migrateLegacySensitive();
      syncIdentityJwk(s);
      // The frontend may generate its E2EE key after boot; pick it up.
      let tries = 0;
      const iv = setInterval(() => {
        if (++tries > 12) { clearInterval(iv); return; }
        syncIdentityJwk(session);
      }, 10000);
    } catch (e) {
      readyResolve(null);
    }
  })();

  // ---- external links, download anchors, window.open -------------------
  function isRelayApiUrl(href) {
    return typeof href === "string" && href.includes("/api/v3/attachments/download");
  }
  async function downloadViaBridge(href, filename) {
    const blob = await native.downloadBlob(href);
    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    a.href = url;
    a.download = filename || "download";
    document.body.appendChild(a);
    a.click();
    setTimeout(() => { URL.revokeObjectURL(url); a.remove(); }, 800);
  }
  document.addEventListener("click", (e) => {
    const a = e.target.closest?.("a[href]");
    if (!a) return;
    const href = a.getAttribute("href") || "";
    if (isRelayApiUrl(href)) {
      e.preventDefault();
      downloadViaBridge(href, a.getAttribute("download") || undefined).catch(() => {});
    } else if (/^https?:\/\//i.test(href) && !href.startsWith("blob:")) {
      // External (or relay web UI) links open in the system browser,
      // never inside the privileged WebView.
      e.preventDefault();
      native.openExternal(href).catch(() => {});
    }
    // blob:/data: download anchors (exports) keep native behaviour.
  });
  const origOpen = window.open?.bind(window);
  window.open = function (url) {
    if (!url) {
      // Staged code does const w = window.open(); w.location = attUrl.
      const fake = { closed: false, close() { this.closed = true; } };
      Object.defineProperty(fake, "location", {
        set(v) { window.open(v); },
        get() { return window.location; },
      });
      return fake;
    }
    const href = String(url);
    if (isRelayApiUrl(href)) {
      downloadViaBridge(href).catch(() => {});
    } else if (/^https?:\/\//i.test(href)) {
      native.openExternal(href).catch(() => {});
    } else if (origOpen) {
      return origOpen(url);
    }
    return null;
  };

  // ---- clipboard fallback ----------------------------------------------
  // navigator.clipboard may be missing/reject in WebViews without a
  // secure-context grant; fall back to a temporary textarea copy.
  try {
    const clip = navigator.clipboard;
    const origWrite = clip?.writeText?.bind(clip);
    const fallbackWrite = async (text) => {
      const ta = document.createElement("textarea");
      ta.value = String(text);
      ta.style.position = "fixed";
      ta.style.opacity = "0";
      document.body.appendChild(ta);
      ta.select();
      try { document.execCommand("copy"); } finally { ta.remove(); }
    };
    const writeText = async (text) => {
      if (origWrite) {
        try { return await origWrite(text); } catch (e) { /* fall through */ }
      }
      return fallbackWrite(text);
    };
    if (clip) Object.defineProperty(clip, "writeText", { value: writeText, configurable: true });
    else Object.defineProperty(navigator, "clipboard", { value: { writeText }, configurable: true });
  } catch (e) { /* clipboard left as-is */ }

  // ---- notifications -----------------------------------------------------
  // No notification plugin in this build: if the WebView has no
  // Notification API, provide an inert stub so staged code takes its
  // in-page toast path instead of throwing. OS notifications while the
  // app runs in the background are not available in v1 (documented).
  if (typeof window.Notification === "undefined") {
    class NyxNotificationStub {
      static permission = "denied";
      static async requestPermission() { return "denied"; }
      constructor() { /* in-page toasts cover this */ }
      close() {}
    }
    try { window.Notification = NyxNotificationStub; } catch (e) { /* ignore */ }
  }
})();
