import { validateRelayUrl } from "./lib/relay-url.js";
import { decryptNyxid, bytesToB64, b64ToBytes } from "./lib/identity-file.js";

const invoke = window.__TAURI__?.core?.invoke;
const $ = (id) => document.getElementById(id);
let editingId = null;
let vault = { exists: false, unlocked: false };

// Automatic relay selection status. The native core owns registry fetch,
// validation and scoring (client/core/src/selection.rs); the shell only
// displays the last cached registry summary the native side stored.
// No cached registry = explicit manual-only state, never a fake relay.
async function refreshAutoRelay() {
  const el = $("auto-relay-status");
  if (!el) return;
  if (invoke) {
    try {
      const r = await invoke("registry_status");
      try {
        localStorage.setItem("nyx.registry.cache", JSON.stringify({
          generated_at_utc: r.generated_at_utc,
          relays: Array.from({ length: r.total || 0 }, (_, i) => ({ status: i < (r.online || 0) ? "online" : "offline" })),
        }));
      } catch { /* cache summary only */ }
      if (r.source === "none") {
        el.textContent = "No relay registry available yet. Add a server manually below; automatic selection starts once a verified registry is reachable.";
        return;
      }
      el.textContent = `Registry (${r.source}${r.stale ? ", stale" : ""}): ${r.online} relay(s) online of ${r.total} known`
        + (r.generated_at_utc ? `, updated ${r.generated_at_utc}` : "")
        + (r.selected ? `. Automatic selection: ${r.selected.name || r.selected.id} (${r.selected.url}).` : ". No eligible relay right now.")
        + (r.error ? ` Last fetch issue: ${r.error}` : "");
      return;
    } catch { /* fall through to cached summary */ }
  }
  try {
    const raw = localStorage.getItem("nyx.registry.cache");
    if (!raw) {
      el.textContent = "No relay registry cached yet. Add a server manually below; automatic selection starts once a verified registry is available.";
      return;
    }
    const reg = JSON.parse(raw);
    const online = (reg.relays || []).filter((r) => r.status === "online").length;
    const generated = reg.generated_at_utc ? Date.parse(reg.generated_at_utc) : NaN;
    const stale = !Number.isFinite(generated) || Date.now() - generated > 48 * 3600 * 1000;
    el.textContent = `Registry: ${online} relay(s) online of ${(reg.relays || []).length} known`
      + (reg.generated_at_utc ? `, updated ${reg.generated_at_utc}` : "")
      + (stale ? " (stale — showing last known data)" : "") + ".";
  } catch {
    el.textContent = "Cached relay registry is unreadable; manual servers below still work.";
  }
}

function setError(msg) { $("error").textContent = msg || ""; }
function setStatus(msg) { $("status").textContent = msg || ""; }

async function refreshVault() {
  if (!invoke) { $("vault-status").textContent = "Native bridge unavailable (browser preview)."; return; }
  vault = await invoke("vault_status");
  $("vault-status").textContent = vault.unlocked
    ? "Vault unlocked."
    : vault.exists
      ? "Vault locked. Unlock it to sign in."
      : "No vault yet. Choose a passphrase to create one.";
  $("vault-submit").textContent = vault.exists ? "Unlock vault" : "Create vault";
  $("vault-lock").hidden = !vault.unlocked;
  $("vault-form").querySelector("label").hidden = vault.unlocked;
  $("vault-submit").hidden = vault.unlocked;
  await refreshSession();
}

async function refreshSession() {
  if (!invoke) return;
  try {
    const s = await invoke("session_state");
    $("session-status").textContent = s.authenticated
      ? `Signed in as ${s.username || "unknown"} on ${s.relay_base || "selected server"}.`
      : "Not signed in on the selected server.";
  } catch (e) { /* status only */ }
}

async function refresh() {
  const box = $("servers");
  box.innerHTML = "";
  if (!invoke) { setStatus("Native bridge unavailable (browser preview)."); return; }
  let profiles;
  try {
    profiles = await invoke("list_profiles");
  } catch (err) {
    box.innerHTML = "<p class=\"sub\">Could not load servers. Restart the app; " +
      "your vault and profiles are stored locally and were not changed.</p>";
    setError(String(err));
    return;
  }
  if (!profiles.length) {
    box.innerHTML = "<p class=\"sub\">No servers yet. Add a relay below to sign in. " +
      "Nothing connects until you add and open a server.</p>";
  }
  for (const p of profiles) {
    const row = document.createElement("div");
    row.className = "server";
    const label = document.createElement("div");
    label.textContent = p.name;
    const small = document.createElement("small");
    small.textContent = p.relay.base + (p.protocol ? ` · protocol ${p.protocol}` : "")
      + (p.relay.allow_private ? " · private/LAN" : "");
    label.append(small);
    const actions = document.createElement("div");
    actions.className = "row";
    const open = document.createElement("button");
    open.textContent = "Open";
    open.onclick = async () => {
      setError("");
      if (!vault.unlocked) { setError("Unlock the vault first."); return; }
      await invoke("set_active_profile", { id: p.id });
      // Non-secret cache so bridge.js can namespace storage and derive
      // URLs synchronously on the staged pages.
      localStorage.setItem("nyx.native.profile",
        JSON.stringify({ id: p.id, base: p.relay.base }));
      location.href = "./identity.html";
    };
    const test = document.createElement("button");
    test.textContent = "Test";
    test.onclick = async () => {
      setError(""); setStatus(`Testing ${p.relay.base}…`);
      try {
        const h = await invoke("test_profile", { id: p.id });
        setStatus(`OK: protocol ${h.protocol}`
          + (h.version ? `, relay ${h.version}` : "")
          + (h.data_writable === false ? ", data NOT writable" : "")
          + (typeof h.active_users === "number" ? `, ${h.active_users} active users` : "")
          + (typeof h.load_pct === "number" ? `, load ${Math.round(h.load_pct)}%` : ""));
      } catch (err) { setStatus(""); setError(String(err)); }
    };
    const edit = document.createElement("button");
    edit.textContent = "Edit";
    edit.onclick = () => {
      editingId = p.id;
      $("name").value = p.name;
      $("url").value = p.relay.base;
      $("allow-private").checked = Boolean(p.relay.allow_private);
      $("add-submit").textContent = "Test & save server";
      $("edit-cancel").hidden = false;
      $("url").focus();
    };
    const del = document.createElement("button");
    del.textContent = "Remove";
    del.onclick = async () => {
      setError("");
      try {
        await invoke("remove_profile", { id: p.id });
        setStatus(`Removed ${p.name}. Its vault entries were purged`
          + (vault.unlocked ? "." : " (queued until next unlock)."));
        await refresh(); await refreshSession();
      } catch (err) { setError(String(err)); }
    };
    actions.append(open, test, edit, del);
    row.append(label, actions);
    box.append(row);
  }
}

$("edit-cancel").addEventListener("click", () => {
  editingId = null;
  $("add-form").reset();
  $("add-submit").textContent = "Test & add server";
  $("edit-cancel").hidden = true;
});

$("add-form").addEventListener("submit", async (e) => {
  e.preventDefault();
  setError("");
  const name = $("name").value;
  const url = $("url").value;
  const allowPrivate = $("allow-private").checked;
  const check = validateRelayUrl(url, allowPrivate);
  if (!check.ok) { setError(check.error); return; }
  if (!invoke) { setError("Native bridge unavailable."); return; }
  setStatus("Testing connection…");
  try {
    const result = editingId
      ? await invoke("update_profile", { id: editingId, name, url, allowPrivate })
      : await invoke("add_profile", { name, url, allowPrivate });
    setStatus(`Connected: protocol ${result.protocol} at ${result.relay.base}`);
    editingId = null;
    $("add-form").reset();
    $("add-submit").textContent = "Test & add server";
    $("edit-cancel").hidden = true;
    await refresh();
  } catch (err) {
    setStatus("");
    setError(String(err));
  }
});

$("vault-form").addEventListener("submit", async (e) => {
  e.preventDefault();
  setError("");
  if (!invoke) { setError("Native bridge unavailable."); return; }
  const passphrase = $("vault-passphrase").value;
  setStatus(vault.exists ? "Unlocking vault…" : "Creating vault…");
  try {
    await invoke("vault_unlock_or_create", { passphrase });
    $("vault-passphrase").value = "";
    setStatus("Vault unlocked.");
    await refreshVault();
  } catch (err) {
    setStatus("");
    setError(String(err));
  }
});

$("vault-lock").addEventListener("click", async () => {
  if (!invoke) return;
  window.__NYX_NATIVE__?.clearSensitiveMemory();
  await invoke("vault_lock");
  setStatus("Vault locked.");
  await refreshVault();
});

$("import-form").addEventListener("submit", async (e) => {
  e.preventDefault();
  setError("");
  if (!invoke) { setError("Native bridge unavailable."); return; }
  if (!vault.unlocked) { setError("Unlock the vault first."); return; }
  const file = $("import-file").files?.[0];
  if (!file) { setError("Choose an identity file first."); return; }
  const passphrase = $("import-passphrase").value;
  setStatus(`Importing ${file.name}…`);
  try {
    const bytes = new Uint8Array(await file.arrayBuffer());
    let result;
    if (file.name.toLowerCase().endsWith(".nyxid")) {
      // PBKDF2 + AES-GCM container: decrypt with WebCrypto here, store
      // only the validated metadata payload in the Rust vault.
      const payload = await decryptNyxid(bytes, passphrase);
      result = await invoke("import_identity_payload", { payload });
    } else {
      result = await invoke("import_identity", {
        bytesB64: bytesToB64(bytes),
        passphrase,
      });
    }
    $("import-passphrase").value = "";
    setStatus(`Imported ${result.kind} identity for ${result.username}`
      + (result.has_e2ee_key
        ? " (E2EE key stored in vault)."
        : " (metadata only — no E2EE key in .nyxid)."));
  } catch (err) {
    setStatus("");
    setError(String(err?.message || err));
  }
});

$("export-form").addEventListener("submit", async (e) => {
  e.preventDefault();
  setError("");
  if (!invoke) { setError("Native bridge unavailable."); return; }
  if (!vault.unlocked) { setError("Unlock the vault first."); return; }
  setStatus("Exporting identity…");
  try {
    const result = await invoke("export_identity", {
      username: $("export-username").value.trim() || null,
      passphrase: $("export-passphrase").value,
    });
    $("export-passphrase").value = "";
    const blob = new Blob([b64ToBytes(result.bytes_b64)],
      { type: "application/octet-stream" });
    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    a.href = url;
    a.download = result.filename;
    document.body.appendChild(a);
    a.click();
    setTimeout(() => { URL.revokeObjectURL(url); a.remove(); }, 800);
    setStatus(`Exported ${result.filename}. Keep it and its passphrase safe.`);
  } catch (err) {
    setStatus("");
    setError(String(err));
  }
});

window.addEventListener("offline", () =>
  setStatus("You are offline. Servers stay saved; sign-in needs a connection."));
window.addEventListener("online", () => setStatus("Back online."));
if (!navigator.onLine) setStatus("You are offline. Servers stay saved; sign-in needs a connection.");
refreshAutoRelay();
refreshVault().then(refresh).catch((err) => setError(String(err)));
