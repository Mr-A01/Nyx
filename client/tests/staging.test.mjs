import test from "node:test";
import assert from "node:assert/strict";
import { stageHtml } from "../scripts/stage-frontend.mjs";

// Minimal fixtures carrying exactly the anchors staging requires, so
// transform behaviour is tested without depending on public/ drift.
// (Real staging against public/ is exercised by `npm run stage`.)
function clientFixture() {
  const origins = Array.from({ length: 20 }, () => "location.origin").join(" + ");
  return `<!doctype html><html><head>
<link rel="manifest" href="manifest.webmanifest"/>
<script src="https://static.cloudflareinsights.com/beacon.min.js/x"></script>
<script data-cfasync="false">
(function(){
  window.sodium = window.sodium || window.Sodium || null;
})();
</script>
</head><body>
<script>
navigator.serviceWorker.register('sw.js?v=3', { scope: './' }).catch(function(){});
const HttpDriver = {
base: '', token: '', username: '',
_bases() {
const origin = location.origin;
return [origin + '/nyx'];
},
async req(method, path, body, { timeout = 45000, idem } = {}) {
const res = await fetch(base + rel, { method });
return res;
},
async health() { return this.req('GET', '/api/v3/ops/info'); },
async uploadFile(blob, { name, mime, isVoice, onProgress } = {}) {
const fname = name || 'file';
const mimeClean = mime || 'application/octet-stream';
const report = (p) => {};
const xhrPost = (url, { headers, body, timeoutMs }) => new Promise((resolve, reject) => {
  const xhr = new XMLHttpRequest();
  xhr.send(body);
});
return xhrPost('/api/v3/uploads/raw', { body: blob });
}
};
async function hydrate(src) {
  const headers = {};
  const res = await fetch(src, { headers, credentials: 'omit', mode: 'cors' });
  return res;
}
async function voice(src) {
  const r = await fetch(src, { credentials: 'omit', mode: 'cors', cache: 'no-cache' });
  return r;
}
async function sticker(url) {
  const res = await fetch(url, { mode: 'cors' }).catch(() => null);
  return res;
}
async function att(ent) {
  const headers = {};
  const res = await fetch(ent.src, { headers, credentials: 'omit', mode: 'cors' });
  return res;
}
async function verify(f) {
  const hr = await fetch(f.url, { method: 'HEAD', mode: 'cors' });
  const cl = Number(hr.headers.get('content-length') || 0);
  return cl;
}
async function translateText(text, toLang) {
  const res = await fetch('https://api.mymemory.translated.net/get?q=x');
  return res;
}
function summarizeConversation(cid) { return cid; }
const gifs = ['https://media.giphy.com/media/x/giphy.gif'];
(function(){
  if (window.__NYX_UPDATE_LISTENER__) return;
  fetch(url, { credentials: 'same-origin', cache: 'no-store' });
})();
function captureHashSession() { return true; }
function recoverSession() {
  const hash = location.hash || '';
  if (/from=identity|login=ok|t=nxs1/.test(hash)) { return 1; }
  return 0;
}
function doSignOut() { Sync.post({ type: 'logout', account: ACCOUNT_ID }); }
const scatter = ${origins};
</script>
<script src="/cdn-cgi/scripts/x/cloudflare-static/rocket-loader.min.js" defer></script>
</body></html>`;
}

function identityFixture() {
  return `<!doctype html><html><head>
<link rel="manifest" href="manifest.webmanifest"/>
</head><body>
<script>
navigator.serviceWorker.register('sw.js?v=3', { scope: './' }).then(function(reg){});
function nyxApiBases(){
  const bases = [location.origin+'/nyx/'];
  return bases;
}
async function nyxFetch(method, rel, body, session){
  const r=await fetch(b+path, {});
  return r;
}
let __nyxLive=null;
async function breachCheck(pw, signal) {
  const res = await fetch(\`https://api.pwnedpasswords.com/range/ABC\`, { signal });
  return { status: 'clean' };
}
function enterChatApp() {
  let hash = '#from=identity&login=ok';
  if (tok) hash += '&t=' + encodeURIComponent(tok);
  location.href = 'client.html' + hash;
}
const NYX_DEMO = (() => { return false; })();
const demoApi = {
  async checkUsername(raw) {
    const u = String(raw || '').trim().toLowerCase();
    try {
      await nyxFetch('GET', 'api/v3/identity/username?username=' + encodeURIComponent(u));
      return { status: 'taken' };
    } catch (e) { return { status: e.http === 404 ? 'available' : 'unknown' }; }
  },
  async register({ username, pwhashStr, totpSecret }) {
    try {
      const d = await nyxFetch('POST', 'api/v1/auth/register', {});
      const db = dbLoad();
      db.users[username] = {
        pwhash: pwhashStr, secondaryHash: null,
        totpSecret: totpSecret || null,
      };
      return d;
    } catch (e) {
      if (!NYX_DEMO) throw e;
      const db = dbLoad();
      db.users[username] = {
        pwhash: pwhashStr, secondaryHash: null,
        totpSecret: totpSecret || null,
      };
      return { id: 'kid' };
    }
  },
  async login(username, password) {
    try {
      return await nyxFetch('POST', 'api/v1/auth/login', { username, password });
    } catch (e) {
      if (!NYX_DEMO) throw e;
      return { username };
    }
  },
  async verifyTotp(username, code) {
    try {
      return await nyxFetch('POST', 'api/v1/auth/mfa/verify', { username, code });
    } catch (e) {
      if (e.http === 401) throw e;
    }
    const rl = rateLimit('mfa:' + username, 6, 20000);
    return rl;
  },
  async verifyRecoveryCode(username, code) {
    try {
      return await nyxFetch('POST', 'api/v1/auth/mfa/verify', { username });
    } catch (e) {
      if (e.http === 401) throw e;
    }
    const rl = rateLimit('rc:' + username, 6, 20000);
    return rl;
  },
  async sendEmailCode(usernameOrEmail, purpose) {
    try {
      return await nyxFetch('POST', 'api/v1/email/verify/start', {});
    } catch (e) {
      if (!NYX_DEMO) throw e;
      return { generic: true };
    }
  },
  async confirmEmailCode(to, code) {
    try {
      return await nyxFetch('POST', 'api/v1/email/verify/confirm', {});
    } catch (e) {
      if (!NYX_DEMO) throw e;
      const db = dbLoad();
      const rec = (db.emails || {})[to];
      return rec;
    }
  },
};
</script>
<script src="https://static.cloudflareinsights.com/beacon.min.js/x"></script>
</body></html>`;
}

test("client staging routes driver/upload/media through native bridge", () => {
  const { html } = stageHtml("client.html", clientFixture());
  assert.ok(html.includes("__NYX_NATIVE__.request(method, rel"));
  assert.ok(html.includes("__NYX_NATIVE__.upload(url, blob"));
  assert.ok(html.includes("__NYX_NATIVE__.downloadBlob(src)"));
  assert.ok(html.includes("__NYX_NATIVE__.downloadBlob(ent.src)"));
  assert.ok(!html.includes("fetch("), "no WebView fetch survives staging");
  assert.ok(!html.includes("XMLHttpRequest"));
  assert.ok(!html.includes("location.origin"));
  assert.ok(html.includes("__NYX_NATIVE__.origin"));
  assert.ok(html.includes('<script src="./bridge.js"></script></head>'));
});

test("client staging disables translation/giphy/update/hash-token", () => {
  const { html } = stageHtml("client.html", clientFixture());
  assert.ok(!html.includes("mymemory"));
  assert.ok(!html.includes("media.giphy.com"));
  assert.ok(html.includes("Translation is disabled in the native client"));
  assert.ok(html.includes("function captureHashSession() { return false;"));
  assert.ok(html.includes("__NYX_NATIVE__.logout()"));
});

test("identity staging routes nyxFetch through bridge, kills demo fallback", () => {
  const { html } = stageHtml("identity.html", identityFixture());
  assert.ok(html.includes("__NYX_NATIVE__.request(method, path"));
  assert.ok(!html.includes("fetch("));
  assert.ok(!html.includes("pwnedpasswords"));
  assert.ok(!html.includes("hash += '&t='"));
  assert.ok(html.includes("const NYX_DEMO = false;"), "demo auth forced off natively");
  assert.ok(!html.includes("const NYX_DEMO = (() =>"));
  assert.ok(html.includes("api/v3/identity/username?username="));
  assert.ok(!html.includes("pwhash: pwhashStr, secondaryHash"));
  assert.ok(!html.includes("totpSecret: totpSecret"));
});

test("staging is CRLF-tolerant (Windows checkout)", () => {
  const lf = stageHtml("client.html", clientFixture()).html;
  const crlf = stageHtml("client.html", clientFixture().replace(/\n/g, "\r\n")).html;
  assert.equal(crlf, lf);
  const lfId = stageHtml("identity.html", identityFixture()).html;
  const crlfId = stageHtml("identity.html", identityFixture().replace(/\n/g, "\r\n")).html;
  assert.equal(crlfId, lfId);
});

test("staging fails loudly on anchor drift", () => {
  assert.throws(
    () => stageHtml("client.html", "<html><head></head><body></body></html>"),
    /anchor drift/);
  const broken = identityFixture().replace("async function nyxFetch", "async function renamedFetch");
  // nyxFetch is inside the replaced block; renaming the definition still
  // matches the block anchor, so break the block terminator instead.
  const broken2 = identityFixture().replace("let __nyxLive=null;", "let other=null;");
  assert.throws(() => stageHtml("identity.html", broken2), /anchor drift/);
  assert.ok(broken.length > 0);
});
