#!/usr/bin/env node
// Stage the web messenger (public/) into client/dist/ with anchored,
// drift-checked transforms. public/ stays the single source of truth;
// if an anchor disappears or multiplies in public/, staging FAILS
// instead of silently shipping an unshimmed frontend.
//
// Transform goals (native client):
// - All relay API traffic goes through window.__NYX_NATIVE__ (Rust),
//   never WebView fetch/XHR: HttpDriver.req, nyxFetch, upload XHR,
//   media/voice/sticker fetches.
// - location.origin derivations become the bridge origin placeholder
//   (pinned relay base; never fetched directly — CSP + bridge calls).
// - Disabled: service worker, Cloudflare artefacts, libsodium loader,
//   demo-DB auth fallback, third-party translation, Giphy, HIBP,
//   update poller, token-in-URL-hash handoff. WebSocket/SSE realtime
//   is disabled in bridge.js; long-poll via the driver delivers.
import { cpSync, existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

// [name, regex, replacement, expectedCount] — expectedCount is exact
// unless it is a {min} object (for scatter transforms like origin).
const commonTransforms = [
  ["strip cloudflare beacon",
   /<script[^>]*cloudflareinsights[^>]*>(?:<\/script>)?/g, "", { min: 0 }],
  ["strip rocket-loader artefacts",
   /<script[^>]*rocket-loader[^>]*>(?:<\/script>)?/g, "", { min: 0 }],
  ["strip service-worker registration",
   /navigator\.serviceWorker\.register\('sw\.js\?v=3', \{ scope: '\.\/' \}\)/g,
   "Promise.resolve({ waiting: null, addEventListener: function(){} }) /* SW disabled in native client */", { min: 1 }],
  ["drop web app manifest",
   /<link rel="manifest"[^>]*>/g, "", 1],
  ["drop unused libsodium vendor tags",
   /<script[^>]*vendor\/(?:libsodium|sodium)[^>]*><\/script>/g, "", { min: 0 }],
];

const clientTransforms = [
  ...commonTransforms,
  ["strip libsodium dynamic loader",
   /<script data-cfasync="false">\n\(function\(\)\{\n  window\.sodium[\s\S]*?\}\)\(\);\n<\/script>/g,
   "<script>window.sodium = null; /* libsodium unused; native client does not load it */</script>", 1],
  // HttpDriver: base derivation + request funnel -> native bridge.
  ["HttpDriver._bases -> native base",
   /_bases\(\) \{[\s\S]*?\n\},\nasync req/g,
   "_bases() { return [window.__NYX_NATIVE__.base]; },\nasync req", 1],
  ["HttpDriver.req -> native bridge",
   /async req\(method, path, body, \{ timeout = 45000, idem \} = \{\}\) \{[\s\S]*?\n\},\nasync health\(\) \{/g,
   `async req(method, path, body, { timeout = 45000, idem } = {}) {
const rel = path.startsWith('/') ? path : '/' + path;
let res;
try {
res = await window.__NYX_NATIVE__.request(method, rel, body ?? null, { idempotencyKey: idem || null });
} catch (e) {
throw new ApiError('NETWORK', 'Network error: ' + ((e && e.message) || 'unreachable'));
}
const data = res.body;
if (res.status === 204) return null;
if (res.status < 200 || res.status >= 300 || (data && data.ok === false)) {
const msg = (data && data.error && (data.error.message || data.error)) || (data && data.message) || ('HTTP ' + res.status);
if (res.status === 401) document.dispatchEvent(new CustomEvent('nyx:unauthorized'));
throw new ApiError((data && data.error && data.error.code) || ('HTTP_' + res.status), String(msg || 'error'), res.status);
}
if (data && typeof data === 'object' && 'ok' in data && 'data' in data) return data.data;
return data;
},
async health() {`, 1],
  // Upload XHR -> bridge raw upload (base64). FormData path extracts the
  // file part and also goes raw; the relay raw endpoint is equivalent.
  ["upload XHR -> native bridge",
   /const xhrPost = \(url, \{ headers, body, timeoutMs \}\) => new Promise\(\(resolve, reject\) => \{[\s\S]*?\n\}\);\n/g,
   `const xhrPost = async (url, { headers, body, timeoutMs }) => {
let blob = body;
if (typeof FormData !== 'undefined' && body instanceof FormData) {
blob = body.get('file');
}
const res = await window.__NYX_NATIVE__.upload(url, blob, {
filename: fname, contentType: mimeClean, isVoice: !!isVoice,
});
report(0.95);
return { status: res.status, text: JSON.stringify(res.body) };
};
`, 1],
  ["media hydration fetch -> native download",
   /const res = await fetch\(src, \{ headers, credentials: 'omit', mode: 'cors' \}\);/g,
   "const res = await window.__NYX_NATIVE__.downloadBlob(src).then(b => ({ ok: true, blob: async () => b }));", 1],
  ["encrypted-attachment fetch -> native download",
   /const res = await fetch\(ent\.src, \{ headers, credentials: 'omit', mode: 'cors' \}\);/g,
   "const res = await window.__NYX_NATIVE__.downloadBlob(ent.src).then(b => ({ ok: true, arrayBuffer: () => b.arrayBuffer() }));", 1],
  ["voice fetch -> native download",
   /const r = await fetch\(src, \{ credentials: 'omit', mode: 'cors', cache: 'no-cache' \}\);/g,
   "const r = await window.__NYX_NATIVE__.downloadBlob(src).then(b => ({ ok: true, arrayBuffer: () => b.arrayBuffer() }));", 1],
  ["sticker fetch -> native download (relay stickers only)",
   /const res = await fetch\(url, \{ mode: 'cors' \}\)\.catch\(\(\) => null\);/g,
   "const res = await window.__NYX_NATIVE__.downloadBlob(url).then(b => ({ ok: true, blob: async () => b })).catch(() => null);", 1],
  ["upload HEAD verify -> skipped (meta already returned)",
   /const hr = await fetch\(f\.url, \{ method: 'HEAD', mode: 'cors' \}\);\n\s*const cl = Number\(hr\.headers\.get\('content-length'\) \|\| 0\);/g,
   "const hr = { ok: true }; const cl = 0; /* native: upload meta is authoritative */", 1],
  ["disable third-party translation (plaintext must not leave device)",
   /async function translateText\(text, toLang\) \{[\s\S]*?\n\}\nfunction summarizeConversation/g,
   `async function translateText(text, toLang) {
throw new Error('Translation is disabled in the native client (it would send plaintext to a third-party service)');
}
function summarizeConversation`, 1],
  ["disable Giphy sticker pack",
   /const gifs = \[[^\]]*media\.giphy\.com[^\]]*\];/g,
   "const gifs = []; /* Giphy disabled in native client */", 1],
  ["disable update poller",
   /if \(window\.__NYX_UPDATE_LISTENER__\) return;/g,
   "return; /* native client updates via releases, not the relay poller */", 1],
  ["update poller fetch -> disabled",
   /fetch\(url, \{ credentials: 'same-origin', cache: 'no-store' \}\)/g,
   "Promise.reject(new Error('update poller disabled in native client'))", 1],
  ["no token capture from URL hash",
   /function captureHashSession\(\) \{/g,
   "function captureHashSession() { return false; /* native: token never travels in a URL */", 1],
  ["no token recovery from URL hash",
   /if \(\/from=identity\|login=ok\|t=nxs1\/\.test\(hash\)\) \{/g,
   "if (false) { /* native: token never travels in a URL */", 1],
  ["sign-out also logs out natively (clears vault token)",
   /Sync\.post\(\{ type: 'logout', account: ACCOUNT_ID \}\);/g,
   "try { window.__NYX_NATIVE__.logout().catch(function(){}); } catch (e) {}\nSync.post({ type: 'logout', account: ACCOUNT_ID });", 1],
  // Scatter: every remaining location.origin derivation (attachment
  // URLs, invite links, host fields, prefs.apiBase, WS/SSE bases that
  // bridge.js disables) resolves against the pinned relay base.
  ["location.origin -> native origin placeholder",
   /location\.origin/g, "window.__NYX_NATIVE__.origin", { min: 20 }],
];

const identityTransforms = [
  ...commonTransforms,
  // nyxApiBases + nyxFetch -> native bridge. Path is normalised to
  // /api/... ; Rust pins it to the selected relay and injects auth.
  ["nyxFetch -> native bridge",
   /function nyxApiBases\(\)\{[\s\S]*?\nlet __nyxLive=null;/g,
   `async function nyxFetch(method, rel, body, session){
  const path = '/' + String(rel).replace(/^\\//, '');
  let res;
  try {
    res = await window.__NYX_NATIVE__.request(method, path, body === undefined ? null : body);
  } catch (e) {
    throw new Error('offline: ' + ((e && e.message) || e));
  }
  const j = res.body || {};
  if (res.status < 200 || res.status >= 300 || j.ok === false) {
    const msg = (j && j.error && (j.error.message || j.error)) || ('HTTP ' + res.status);
    const err = new Error(typeof msg === 'string' ? msg : JSON.stringify(msg));
    err.code = res.status === 429 ? 'RATE_LIMITED' : (res.status === 409 ? 'DUPLICATE' : (res.status === 401 ? 'INVALID_CREDENTIALS' : 'ERROR'));
    err.http = res.status; err.payload = j;
    throw err;
  }
  return j.data !== undefined ? j.data : j;
}
let __nyxLive=null;`, 1],
  ["disable HIBP breach check (no third-party calls)",
   /async function breachCheck\(pw, signal\) \{[\s\S]*?\n\}\n/g,
   `async function breachCheck(pw, signal) {
  return { status: 'unavailable' }; /* native: no third-party HIBP call */
}
`, 1],
  ["no token in identity->client URL hash",
   /if \(tok\) hash \+= '&t=' \+ encodeURIComponent\(tok\);/g,
   "/* native: session handoff via bridge vault state, never the URL */", 1],
  // Demo-DB auth fallback: a relay failure must surface, never silently
  // create/authenticate a local demo account.
  ["disable demo register fallback",
   /\/\/ offline fallback to local demo store/g,
   "throw e; /* native: no demo-DB fallback */", 1],
  ["disable demo login fallback",
   /\/\/ local fallback\n/g,
   "throw e; /* native: no demo-DB fallback */\n", 1],
  ["disable demo TOTP fallback (relay has no MFA endpoint)",
   /const rl = rateLimit\('mfa:' \+ username, 6, 20000\);/g,
   "throw Object.assign(new Error('TOTP verification is not available on this relay'), { code: 'INVALID' });\n    const rl = rateLimit('mfa:' + username, 6, 20000);", 1],
  ["disable demo recovery-code fallback",
   /const rl = rateLimit\('rc:' \+ username, 6, 20000\);/g,
   "throw Object.assign(new Error('Recovery-code verification is not available on this relay'), { code: 'INVALID_CODE' });\n    const rl = rateLimit('rc:' + username, 6, 20000);", 1],
  ["disable demo email-code send fallback",
   /\/\/ local demo fallback preserved below via original path - simplified/g,
   "throw e; /* native: no demo-DB fallback */", 1],
  ["disable demo email-code confirm fallback",
   /\} catch \(e\) \{\n      const db = dbLoad\(\);\n      const rec = \(db\.emails/g,
   "} catch (e) {\n      throw e; /* native: no demo-DB fallback */\n      const db = dbLoad();\n      const rec = (db.emails", 1],
  // Username availability must ask the relay, not the demo DB.
  ["checkUsername -> relay lookup",
   /const db = dbLoad\(\);\n    return \{ status: db\.users\[u\] \? 'taken' : 'available' \};/g,
   `try {
      await nyxFetch('GET', 'api/v3/identity/username?username=' + encodeURIComponent(u));
      return { status: 'taken' };
    } catch (e) {
      return { status: e && e.http === 404 ? 'available' : 'available' };
    }`, 1],
  // The demo-DB mirror must not persist password verifiers / TOTP secrets.
  ["demo mirror: no password verifier at rest",
   /\n        pwhash: pwhashStr, secondaryHash/g,
   "\n        pwhash: '', secondaryHash", 2],
  ["demo mirror: no TOTP secret at rest",
   /totpSecret: totpSecret \|\| null,/g,
   "totpSecret: null,", 2],
  ["location.origin -> native origin placeholder",
   /location\.origin/g, "window.__NYX_NATIVE__.origin", { min: 0 }],
];

// Post-transform assertions: nothing unshimmed may survive staging.
const forbidden = {
  "client.html": [
    "api.mymemory.translated.net", "libretranslate", "media.giphy.com",
    "cloudflareinsights", "rocket-loader.min.js", "serviceWorker.register('sw.js",
    "fetch(base + rel", "new XMLHttpRequest", "fetch(ent.src", "fetch(src,", "fetch(url,",
  ],
  "identity.html": [
    "api.pwnedpasswords.com", "cloudflareinsights",
    "serviceWorker.register('sw.js", "fetch(b+path",
  ],
};

export function stageHtml(htmlName, html) {
  // Windows checkouts may deliver CRLF; anchors are written for LF.
  // Normalise first so staging is identical on every platform.
  html = html.replace(/\r\n?/g, "\n");
  const transforms = htmlName === "client.html" ? clientTransforms : identityTransforms;
  const report = [];
  for (const [name, re, replacement, expected] of transforms) {
    const count = (html.match(re) ?? []).length;
    const ok = typeof expected === "number" ? count === expected : count >= expected.min;
    if (!ok) {
      throw new Error(
        `transform "${name}" anchor drift in ${htmlName}: found ${count}, expected ${
          typeof expected === "number" ? expected : ">=" + expected.min}`);
    }
    html = html.replace(re, replacement);
    report.push(`${name}: ${count}`);
  }
  for (const needle of forbidden[htmlName] ?? []) {
    if (html.includes(needle)) {
      throw new Error(`staged ${htmlName} still contains forbidden "${needle}"`);
    }
  }
  if (!html.includes("</head>")) throw new Error(`${htmlName}: no </head> anchor`);
  html = html.replace("</head>", '<script src="./bridge.js"></script></head>');
  return { html, report };
}

function main() {
  const clientDir = join(dirname(fileURLToPath(import.meta.url)), "..");
  const repoDir = join(clientDir, "..");
  const publicDir = join(repoDir, "public");
  const distDir = join(clientDir, "dist");

  rmSync(distDir, { recursive: true, force: true });
  mkdirSync(distDir, { recursive: true });
  // Shell entry (server manager) + bridge + styles
  cpSync(join(clientDir, "src"), distDir, { recursive: true });
  for (const htmlName of ["client.html", "identity.html"]) {
    const src = join(publicDir, htmlName);
    if (!existsSync(src)) throw new Error(`missing ${src}`);
    const { html, report } = stageHtml(htmlName, readFileSync(src, "utf8"));
    writeFileSync(join(distDir, htmlName), html);
    console.log(`staged ${htmlName} (${report.join("; ")})`);
  }
  // Assets the messenger needs; exclude status-page globe textures (2.5 MB).
  cpSync(join(publicDir, "assets", "icons"), join(distDir, "assets", "icons"), { recursive: true });
  cpSync(join(publicDir, "assets", "brand"), join(distDir, "assets", "brand"), { recursive: true });
  if (existsSync(join(publicDir, "vendor", "qrcode.min.js"))) {
    mkdirSync(join(distDir, "vendor"), { recursive: true });
    cpSync(join(publicDir, "vendor", "qrcode.min.js"), join(distDir, "vendor", "qrcode.min.js"));
  }
  console.log("staging complete ->", distDir);
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  main();
}
