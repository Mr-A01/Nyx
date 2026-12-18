//! NYX Tauri shell: validated native networking + profile/vault management.
//!
//! Security invariants:
//! - WebView JS can only call the commands below; there is no generic
//!   HTTP/filesystem/shell command.
//! - Every relay request is pinned to the active profile's base and
//!   validated by `nyx_client_core::request` before sending.
//! - Redirects are never followed; TLS verification is always on.
//! - Session tokens live Rust-side in the encrypted vault and are injected
//!   as `Authorization: Bearer` headers. Auth responses are intercepted
//!   here: the token is captured into the vault and replaced with a
//!   sentinel before the envelope reaches JS (see core::session), so the
//!   token never enters WebView storage, URLs, or logs.
//! - Vault: encrypted file (Argon2id + XChaCha20-Poly1305, core::vault)
//!   unlocked with a passphrase prompted in the shell. No OS-keyring
//!   crate is available in this build, so the passphrase vault is the v1
//!   secret store on every platform (documented in client/README.md);
//!   there is no plaintext fallback — a locked vault means no relay
//!   requests and no session.

use nyx_client_core::bundle::{export_from_vault, import_into_vault, IdentityBundle};
use nyx_client_core::profile::{ProfileStore, ServerProfile};
use nyx_client_core::relay::probe_candidates;
use nyx_client_core::request::{build_api_url, protocol_compatible, Method};
use nyx_client_core::session::{
    capture_and_strip_token, is_auth_capture_path, is_logout_path, strip_sentinel_fields,
};
use nyx_client_core::vault::Vault;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use std::path::{Path, PathBuf};
use std::sync::Mutex;
use std::time::Duration;
use tauri::{Manager, State};

const PROFILES_FILE: &str = "profiles.json";
const VAULT_FILE: &str = "vault.nyxvault";
const MAX_JSON_BYTES: usize = 16 * 1024 * 1024;
const MAX_ATTACHMENT_BYTES: usize = 12 * 1024 * 1024;

struct UnlockedVault {
    vault: Vault,
    passphrase: String,
}

pub struct AppState {
    profiles: Mutex<ProfileStore>,
    /// Profile ids removed while the vault was locked; their vault
    /// namespaces are purged on next unlock.
    pending_purge: Mutex<Vec<String>>,
    vault: Mutex<Option<UnlockedVault>>,
    data_dir: Mutex<Option<PathBuf>>,
    http: std::sync::OnceLock<Result<reqwest::Client, String>>,
}

#[derive(Serialize, Deserialize, Default)]
struct ProfilesFile {
    store: ProfileStore,
    #[serde(default)]
    pending_purge: Vec<String>,
}

fn http_client() -> Result<reqwest::Client, String> {
    // Built lazily on first relay use, never during app startup: a TLS/
    // resolver init failure on a device must surface as a command error
    // in the UI, not abort the process before the first frame (the
    // reported Android launch crash class).
    reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .connect_timeout(Duration::from_secs(10))
        .timeout(Duration::from_secs(35))
        .user_agent(concat!("NYX-Client/", env!("CARGO_PKG_VERSION")))
        .build()
        .map_err(|e| format!("HTTP client init failed: {e}"))
}

fn profile_id_from_url(url: &str) -> String {
    // Stable, filesystem-safe id from the normalised base.
    use std::collections::hash_map::DefaultHasher;
    use std::hash::{Hash, Hasher};
    let mut h = DefaultHasher::new();
    url.hash(&mut h);
    format!("srv-{:016x}", h.finish())
}

/// Atomic file write (tmp + rename), 0600 on Unix.
fn write_atomic(path: &Path, bytes: &[u8]) -> Result<(), String> {
    if let Some(parent) = path.parent() {
        std::fs::create_dir_all(parent).map_err(|e| format!("create data dir: {e}"))?;
    }
    let tmp = path.with_extension("tmp");
    std::fs::write(&tmp, bytes).map_err(|e| format!("write {}: {e}", tmp.display()))?;
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        let _ = std::fs::set_permissions(&tmp, std::fs::Permissions::from_mode(0o600));
    }
    std::fs::rename(&tmp, path).map_err(|e| format!("rename {}: {e}", path.display()))
}

impl AppState {
    fn http(&self) -> Result<reqwest::Client, String> {
        self.http.get_or_init(http_client).clone()
    }

    fn data_dir(&self) -> Result<PathBuf, String> {
        self.data_dir
            .lock()
            .unwrap()
            .clone()
            .ok_or_else(|| "data directory not initialised".to_string())
    }

    fn save_profiles(&self) -> Result<(), String> {
        let file = ProfilesFile {
            store: self.profiles.lock().unwrap().clone(),
            pending_purge: self.pending_purge.lock().unwrap().clone(),
        };
        let bytes = serde_json::to_vec_pretty(&file).map_err(|e| e.to_string())?;
        write_atomic(&self.data_dir()?.join(PROFILES_FILE), &bytes)
    }

    fn load_profiles(&self) {
        let Ok(dir) = self.data_dir() else { return };
        let path = dir.join(PROFILES_FILE);
        if let Ok(bytes) = std::fs::read(&path) {
            match serde_json::from_slice::<ProfilesFile>(&bytes) {
                Ok(file) => {
                    *self.profiles.lock().unwrap() = file.store;
                    *self.pending_purge.lock().unwrap() = file.pending_purge;
                }
                Err(e) => eprintln!("NYX: ignoring unreadable profiles file: {e}"),
            }
        }
    }

    fn vault_path(&self) -> Result<PathBuf, String> {
        Ok(self.data_dir()?.join(VAULT_FILE))
    }

    fn vault_exists(&self) -> bool {
        self.vault_path().map(|p| p.exists()).unwrap_or(false)
    }

    fn persist_vault(&self, unlocked: &UnlockedVault) -> Result<(), String> {
        let sealed = unlocked
            .vault
            .seal(&unlocked.passphrase)
            .map_err(|e| e.to_string())?;
        write_atomic(&self.vault_path()?, &sealed)
    }

    fn active_profile(&self) -> Result<ServerProfile, String> {
        self.profiles
            .lock()
            .unwrap()
            .active()
            .cloned()
            .ok_or_else(|| "no active server profile".to_string())
    }

    /// Session token for a profile from the unlocked vault, if any.
    fn session_token(&self, profile_id: &str) -> Option<String> {
        let guard = self.vault.lock().unwrap();
        let unlocked = guard.as_ref()?;
        unlocked
            .vault
            .get(&format!("profile/{profile_id}/session/token"))
            .map(str::to_string)
    }

    fn require_unlocked(&self) -> Result<(), String> {
        if self.vault.lock().unwrap().is_some() {
            Ok(())
        } else if self.vault_exists() {
            Err("vault is locked — unlock it in the NYX shell first".into())
        } else {
            Err("no vault yet — create one in the NYX shell first".into())
        }
    }
}

#[derive(Serialize)]
struct HealthInfo {
    protocol: u32,
    version: Option<String>,
    data_writable: Option<bool>,
}

async fn probe(http: &reqwest::Client, base: &str) -> Result<HealthInfo, String> {
    let url = format!("{base}/api/v3/health");
    let resp = http
        .get(&url)
        .send()
        .await
        .map_err(|e| format!("connect: {e}"))?;
    if resp.status().is_redirection() {
        return Err(format!("relay redirected health check ({})", resp.status()));
    }
    if !resp.status().is_success() {
        return Err(format!("health check HTTP {}", resp.status()));
    }
    let body: Value = resp.json().await.map_err(|e| format!("health JSON: {e}"))?;
    let data = body.get("data").ok_or("health envelope missing data")?;
    let protocol = data.get("protocol").and_then(Value::as_u64);
    if !protocol_compatible(protocol) {
        return Err(format!("incompatible protocol: {protocol:?} (need 3)"));
    }
    if data.get("data_writable").and_then(Value::as_bool) == Some(false) {
        return Err("relay reports data directory not writable".into());
    }
    Ok(HealthInfo {
        protocol: 3,
        version: data
            .get("version")
            .and_then(Value::as_str)
            .map(str::to_string),
        data_writable: data.get("data_writable").and_then(Value::as_bool),
    })
}

/// Probe the as-configured base, then the `/nyx`-suffixed candidate;
/// on success pin the verified base + protocol onto the profile.
async fn verify_profile(
    http: &reqwest::Client,
    profile: &mut ServerProfile,
) -> Result<HealthInfo, String> {
    let mut last_err = String::new();
    for candidate in probe_candidates(&profile.relay) {
        match probe(http, &candidate).await {
            Ok(health) => {
                profile.relay.base = candidate;
                profile.protocol = Some(health.protocol);
                return Ok(health);
            }
            Err(e) => last_err = e,
        }
    }
    Err(format!("server test failed: {last_err}"))
}

#[tauri::command]
fn list_profiles(state: State<AppState>) -> Vec<ServerProfile> {
    state.profiles.lock().unwrap().profiles.clone()
}

#[tauri::command]
async fn add_profile(
    state: State<'_, AppState>,
    name: String,
    url: String,
    allow_private: bool,
) -> Result<ServerProfile, String> {
    let id = profile_id_from_url(&url);
    let mut profile =
        ServerProfile::new(&id, &name, &url, allow_private).map_err(|e| e.to_string())?;
    verify_profile(&state.http()?, &mut profile).await?;
    {
        let mut store = state.profiles.lock().unwrap();
        if let Some(existing) = store.profiles.iter_mut().find(|p| p.id == profile.id) {
            *existing = profile.clone();
        } else {
            store.add(profile.clone()).map_err(|e| e.to_string())?;
        }
        store.set_active(&profile.id).map_err(|e| e.to_string())?;
    }
    state.save_profiles()?;
    Ok(profile)
}

#[tauri::command]
async fn update_profile(
    state: State<'_, AppState>,
    id: String,
    name: String,
    url: String,
    allow_private: bool,
) -> Result<ServerProfile, String> {
    let old_base = {
        let store = state.profiles.lock().unwrap();
        store
            .profiles
            .iter()
            .find(|p| p.id == id)
            .map(|p| p.relay.base.clone())
            .ok_or_else(|| format!("profile not found: {id}"))?
    };
    let mut profile =
        ServerProfile::new(&id, &name, &url, allow_private).map_err(|e| e.to_string())?;
    verify_profile(&state.http()?, &mut profile).await?;
    {
        let mut store = state.profiles.lock().unwrap();
        let slot = store
            .profiles
            .iter_mut()
            .find(|p| p.id == id)
            .ok_or_else(|| format!("profile not found: {id}"))?;
        *slot = profile.clone();
    }
    state.save_profiles()?;
    if profile.relay.base != old_base {
        // A session token belongs to one relay; never carry it to another.
        clear_session_for(&state, &id)?;
    }
    Ok(profile)
}

#[tauri::command]
async fn test_profile(state: State<'_, AppState>, id: String) -> Result<HealthInfo, String> {
    let base = {
        let store = state.profiles.lock().unwrap();
        store
            .profiles
            .iter()
            .find(|p| p.id == id)
            .map(|p| p.relay.base.clone())
            .ok_or_else(|| format!("profile not found: {id}"))?
    };
    probe(&state.http()?, &base).await
}

#[tauri::command]
fn remove_profile(state: State<AppState>, id: String) -> Result<(), String> {
    state
        .profiles
        .lock()
        .unwrap()
        .remove(&id)
        .map_err(|e| e.to_string())?;
    // Purge the profile's vault namespace now if unlocked, else queue it.
    let purged = {
        let mut guard = state.vault.lock().unwrap();
        match guard.as_mut() {
            Some(unlocked) => {
                unlocked.vault.remove_prefix(&format!("profile/{id}/"));
                state.persist_vault(unlocked)?;
                true
            }
            None => false,
        }
    };
    if !purged && state.vault_exists() {
        state.pending_purge.lock().unwrap().push(id);
    }
    state.save_profiles()
}

#[tauri::command]
fn set_active_profile(state: State<AppState>, id: String) -> Result<(), String> {
    state
        .profiles
        .lock()
        .unwrap()
        .set_active(&id)
        .map_err(|e| e.to_string())?;
    state.save_profiles()
}

// ---------------------------------------------------------------- vault

#[derive(Serialize)]
struct VaultStatus {
    exists: bool,
    unlocked: bool,
}

#[tauri::command]
fn vault_status(state: State<AppState>) -> VaultStatus {
    VaultStatus {
        exists: state.vault_exists(),
        unlocked: state.vault.lock().unwrap().is_some(),
    }
}

/// Create the vault on first use, otherwise unlock it. One passphrase
/// prompt in the shell covers both; a wrong passphrase fails AEAD
/// verification and nothing is overwritten.
#[tauri::command]
fn vault_unlock_or_create(
    state: State<AppState>,
    passphrase: String,
) -> Result<VaultStatus, String> {
    if passphrase.chars().count() < 10 {
        return Err("vault passphrase must be at least 10 characters".into());
    }
    let path = state.vault_path()?;
    let vault = if path.exists() {
        let bytes = std::fs::read(&path).map_err(|e| format!("read vault: {e}"))?;
        Vault::open(&bytes, &passphrase).map_err(|e| e.to_string())?
    } else {
        Vault::new()
    };
    let mut unlocked = UnlockedVault { vault, passphrase };
    // Purge namespaces of profiles removed while locked.
    let pending: Vec<String> = std::mem::take(&mut *state.pending_purge.lock().unwrap());
    for id in &pending {
        unlocked.vault.remove_prefix(&format!("profile/{id}/"));
    }
    state.persist_vault(&unlocked)?;
    if !pending.is_empty() {
        state.save_profiles()?;
    }
    *state.vault.lock().unwrap() = Some(unlocked);
    Ok(vault_status(state))
}

#[tauri::command]
fn vault_lock(state: State<AppState>) -> VaultStatus {
    *state.vault.lock().unwrap() = None;
    vault_status(state)
}

// ---------------------------------------------------------------- session

#[derive(Serialize)]
struct SessionState {
    authenticated: bool,
    username: Option<String>,
    user_id: Option<String>,
    display_name: Option<String>,
    profile_id: Option<String>,
    relay_base: Option<String>,
    vault_exists: bool,
    vault_unlocked: bool,
}

/// Bridge session state for the identity→client handoff. Never carries
/// the token itself.
#[tauri::command]
fn session_state(state: State<AppState>) -> SessionState {
    let profile = state.profiles.lock().unwrap().active().cloned();
    let mut out = SessionState {
        authenticated: false,
        username: None,
        user_id: None,
        display_name: None,
        profile_id: profile.as_ref().map(|p| p.id.clone()),
        relay_base: profile.as_ref().map(|p| p.relay.base.clone()),
        vault_exists: state.vault_exists(),
        vault_unlocked: state.vault.lock().unwrap().is_some(),
    };
    if let Some(profile) = profile {
        let guard = state.vault.lock().unwrap();
        if let Some(unlocked) = guard.as_ref() {
            let prefix = format!("profile/{}/session/", profile.id);
            out.authenticated = unlocked.vault.get(&format!("{prefix}token")).is_some();
            out.username = unlocked
                .vault
                .get(&format!("{prefix}username"))
                .map(str::to_string);
            out.user_id = unlocked
                .vault
                .get(&format!("{prefix}user_id"))
                .map(str::to_string);
            out.display_name = unlocked
                .vault
                .get(&format!("{prefix}display_name"))
                .map(str::to_string);
        }
    }
    out
}

fn clear_session_for(state: &AppState, profile_id: &str) -> Result<(), String> {
    let mut guard = state.vault.lock().unwrap();
    if let Some(unlocked) = guard.as_mut() {
        unlocked
            .vault
            .remove_prefix(&format!("profile/{profile_id}/session/"));
        state.persist_vault(unlocked)?;
    }
    Ok(())
}

/// Local logout: drop the stored token for the active profile. The
/// bridge calls the relay logout endpoint first (which also clears).
#[tauri::command]
fn clear_session(state: State<AppState>) -> Result<(), String> {
    let profile = state.active_profile()?;
    clear_session_for(&state, &profile.id)
}

fn store_captured_session(
    state: &AppState,
    profile_id: &str,
    captured: &nyx_client_core::session::CapturedSession,
    request_body: Option<&Value>,
) -> Result<(), String> {
    let mut guard = state.vault.lock().unwrap();
    let unlocked = guard.as_mut().ok_or("vault locked; cannot store session")?;
    let prefix = format!("profile/{profile_id}/session/");
    unlocked
        .vault
        .set(&format!("{prefix}token"), &captured.token);
    // Username may only be present in the request body on some relays.
    let username = captured.username.clone().or_else(|| {
        request_body
            .and_then(|b| b.get("username"))
            .and_then(Value::as_str)
            .map(|u| u.trim().to_lowercase())
    });
    if let Some(u) = username {
        unlocked.vault.set(&format!("{prefix}username"), &u);
    }
    if let Some(id) = &captured.user_id {
        unlocked.vault.set(&format!("{prefix}user_id"), id);
    }
    if let Some(name) = &captured.display_name {
        unlocked.vault.set(&format!("{prefix}display_name"), name);
    }
    state.persist_vault(unlocked)
}

// ---------------------------------------------------------------- relay

#[derive(Serialize)]
struct RelayResponse {
    status: u16,
    body: Value,
}

/// Constrained relay request. `path` must be `/api/v3/...` (or a routed
/// `/api/v1/...` alias); the absolute URL is built Rust-side on the
/// active profile's pinned base, the vault token is injected as a
/// header, and auth responses are captured/stripped (core::session).
#[tauri::command]
async fn relay_request(
    state: State<'_, AppState>,
    method: String,
    path: String,
    body: Option<Value>,
    idempotency_key: Option<String>,
) -> Result<RelayResponse, String> {
    state.require_unlocked()?;
    let profile = state.active_profile()?;
    let method_parsed = Method::parse(&method).map_err(|e| e.to_string())?;
    let url = build_api_url(&profile.relay, &path).map_err(|e| e.to_string())?;
    let mut body = body;
    if let Some(b) = body.as_mut() {
        strip_sentinel_fields(b);
    }
    let mut req = match method_parsed {
        Method::Get => state.http()?.get(&url),
        Method::Post => state.http()?.post(&url),
        Method::Put => state.http()?.put(&url),
        Method::Patch => state.http()?.patch(&url),
        Method::Delete => state.http()?.delete(&url),
    };
    if let Some(token) = state.session_token(&profile.id) {
        req = req.bearer_auth(token);
    }
    if let Some(key) = idempotency_key.filter(|k| !k.is_empty()) {
        req = req.header("Idempotency-Key", key);
    }
    if let Some(b) = &body {
        req = req.json(b);
    }
    let resp = req.send().await.map_err(|e| format!("request: {e}"))?;
    if resp.status().is_redirection() {
        return Err(format!("relay redirect refused ({})", resp.status()));
    }
    let status = resp.status().as_u16();
    let text = resp.text().await.map_err(|e| format!("read body: {e}"))?;
    if text.len() > MAX_JSON_BYTES {
        return Err("response too large".into());
    }
    let mut value: Value = serde_json::from_str(&text).unwrap_or_else(|_| {
        json!({"ok": false, "data": null,
            "error": {"message": format!("non-JSON response (HTTP {status})")}})
    });
    if is_auth_capture_path(&method, &path) {
        if let Some(captured) = capture_and_strip_token(&mut value) {
            store_captured_session(&state, &profile.id, &captured, body.as_ref())?;
        }
    } else if is_logout_path(&method, &path) {
        clear_session_for(&state, &profile.id)?;
    }
    Ok(RelayResponse {
        status,
        body: value,
    })
}

/// Raw attachment upload (relay cap 12 MiB), pinned + allowlisted like
/// `relay_request`; body arrives base64 from the WebView file picker.
#[tauri::command]
async fn relay_upload_raw(
    state: State<'_, AppState>,
    path: String,
    bytes_b64: String,
    content_type: String,
    filename: Option<String>,
    is_voice: Option<bool>,
) -> Result<RelayResponse, String> {
    use base64::Engine;
    state.require_unlocked()?;
    let profile = state.active_profile()?;
    let url = build_api_url(&profile.relay, &path).map_err(|e| e.to_string())?;
    let bytes = base64::engine::general_purpose::STANDARD
        .decode(&bytes_b64)
        .map_err(|_| "invalid base64 upload".to_string())?;
    if bytes.len() > MAX_ATTACHMENT_BYTES {
        return Err("attachment exceeds relay 12 MiB cap".into());
    }
    let mut req = state
        .http()?
        .post(&url)
        .header(reqwest::header::CONTENT_TYPE, &content_type)
        .header("X-Nyx-Mime", &content_type);
    if let Some(name) = filename.filter(|n| !n.is_empty()) {
        // Header values must stay printable ASCII; strip anything else.
        let safe: String = name
            .chars()
            .filter(|c| c.is_ascii_graphic() || *c == ' ')
            .collect();
        if !safe.is_empty() {
            req = req.header("X-Nyx-Filename", safe);
        }
    }
    if is_voice == Some(true) {
        req = req.header("X-Nyx-Is-Voice", "1");
    }
    if let Some(token) = state.session_token(&profile.id) {
        req = req.bearer_auth(token);
    }
    let resp = req
        .body(bytes)
        .send()
        .await
        .map_err(|e| format!("upload: {e}"))?;
    if resp.status().is_redirection() {
        return Err(format!("relay redirect refused ({})", resp.status()));
    }
    let status = resp.status().as_u16();
    let text = resp.text().await.map_err(|e| format!("read body: {e}"))?;
    if text.len() > MAX_JSON_BYTES {
        return Err("response too large".into());
    }
    let value: Value = serde_json::from_str(&text).unwrap_or_else(|_| {
        json!({"ok": false, "data": null,
            "error": {"message": format!("non-JSON response (HTTP {status})")}})
    });
    Ok(RelayResponse {
        status,
        body: value,
    })
}

#[derive(Serialize)]
struct DownloadResponse {
    status: u16,
    content_type: String,
    bytes_b64: String,
}

/// Authenticated attachment download; bytes return base64 and the bridge
/// turns them into a blob URL. Same pinning/allowlist as relay_request.
#[tauri::command]
async fn relay_download(
    state: State<'_, AppState>,
    path: String,
) -> Result<DownloadResponse, String> {
    use base64::Engine;
    state.require_unlocked()?;
    let profile = state.active_profile()?;
    let url = build_api_url(&profile.relay, &path).map_err(|e| e.to_string())?;
    let mut req = state.http()?.get(&url);
    if let Some(token) = state.session_token(&profile.id) {
        req = req.bearer_auth(token);
    }
    let resp = req.send().await.map_err(|e| format!("download: {e}"))?;
    if resp.status().is_redirection() {
        return Err(format!("relay redirect refused ({})", resp.status()));
    }
    let status = resp.status().as_u16();
    let content_type = resp
        .headers()
        .get(reqwest::header::CONTENT_TYPE)
        .and_then(|v| v.to_str().ok())
        .unwrap_or("application/octet-stream")
        .to_string();
    let bytes = resp.bytes().await.map_err(|e| format!("read body: {e}"))?;
    if bytes.len() > MAX_ATTACHMENT_BYTES + 1024 * 1024 {
        return Err("download too large".into());
    }
    Ok(DownloadResponse {
        status,
        content_type,
        bytes_b64: base64::engine::general_purpose::STANDARD.encode(&bytes),
    })
}

// ---------------------------------------------------------------- identity

#[derive(Serialize)]
struct ImportResult {
    username: String,
    kind: String,
    has_e2ee_key: bool,
}

/// Import a `.nyxkey` bundle (Argon2id + XChaCha20-Poly1305, decrypted
/// Rust-side) into the active profile's vault namespace, transactionally.
#[tauri::command]
fn import_identity(
    state: State<AppState>,
    bytes_b64: String,
    passphrase: String,
) -> Result<ImportResult, String> {
    use base64::Engine;
    state.require_unlocked()?;
    let profile = state.active_profile()?;
    let bytes = base64::engine::general_purpose::STANDARD
        .decode(&bytes_b64)
        .map_err(|_| "invalid base64 identity file".to_string())?;
    if bytes.len() > 1024 * 1024 {
        return Err("identity file exceeds 1 MiB".into());
    }
    let bundle = IdentityBundle::open(&bytes, &passphrase).map_err(|e| e.to_string())?;
    let username = bundle.username.trim().to_lowercase();
    let mut guard = state.vault.lock().unwrap();
    let unlocked = guard.as_mut().ok_or("vault locked")?;
    import_into_vault(&mut unlocked.vault, &profile.vault_prefix(), &bundle)
        .map_err(|e| e.to_string())?;
    state.persist_vault(unlocked)?;
    Ok(ImportResult {
        username,
        kind: "nyxkey".into(),
        has_e2ee_key: true,
    })
}

/// Import a decrypted `.nyxid` payload. The `.nyxid` container is
/// PBKDF2 + AES-GCM, which the shell decrypts with WebCrypto (no
/// AES-GCM crate in this build) and passes here as JSON; Rust validates
/// and stores it in the vault. `.nyxid` carries identity metadata only —
/// no E2EE key — so `has_e2ee_key` is honestly false.
#[tauri::command]
fn import_identity_payload(state: State<AppState>, payload: Value) -> Result<ImportResult, String> {
    state.require_unlocked()?;
    let profile = state.active_profile()?;
    let username = payload
        .get("username")
        .and_then(Value::as_str)
        .map(|u| u.trim().to_lowercase())
        .filter(|u| {
            (3..=32).contains(&u.len())
                && u.chars()
                    .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '_')
        })
        .ok_or("identity payload has no valid username")?;
    // Keep only known metadata fields; never persist secrets from the file.
    let mut stored = json!({"format": "nyxid1", "username": username});
    for key in ["kid", "displayName", "email", "emailVerified", "createdAt"] {
        if let Some(v) = payload.get(key) {
            stored[key] = v.clone();
        }
    }
    let key = format!(
        "{}account/{}/identity-nyxid",
        profile.vault_prefix(),
        username
    );
    let tmp_key = format!("{key}.tmp-import");
    let raw = stored.to_string();
    let mut guard = state.vault.lock().unwrap();
    let unlocked = guard.as_mut().ok_or("vault locked")?;
    unlocked.vault.set(&tmp_key, &raw);
    if unlocked.vault.get(&tmp_key) != Some(raw.as_str()) {
        unlocked.vault.remove(&tmp_key);
        return Err("identity import read-back mismatch".into());
    }
    unlocked.vault.set(&key, &raw);
    unlocked.vault.remove(&tmp_key);
    state.persist_vault(unlocked)?;
    Ok(ImportResult {
        username,
        kind: "nyxid".into(),
        has_e2ee_key: false,
    })
}

#[derive(Serialize)]
struct ExportResult {
    filename: String,
    bytes_b64: String,
}

/// Export the vault identity bundle for `username` (default: the signed-in
/// account) as a passphrase-encrypted `.nyxkey` file.
#[tauri::command]
fn export_identity(
    state: State<AppState>,
    username: Option<String>,
    passphrase: String,
) -> Result<ExportResult, String> {
    use base64::Engine;
    if passphrase.chars().count() < 10 {
        return Err("export passphrase must be at least 10 characters".into());
    }
    state.require_unlocked()?;
    let profile = state.active_profile()?;
    let username = match username.filter(|u| !u.trim().is_empty()) {
        Some(u) => u.trim().to_lowercase(),
        None => session_state(state.clone())
            .username
            .ok_or("no signed-in account; specify a username")?,
    };
    let bundle = {
        let guard = state.vault.lock().unwrap();
        let unlocked = guard.as_ref().ok_or("vault locked")?;
        export_from_vault(&unlocked.vault, &profile.vault_prefix(), &username)
            .map_err(|e| e.to_string())?
            .ok_or_else(|| format!("no identity bundle in vault for {username}"))?
    };
    let sealed = bundle.seal(&passphrase).map_err(|e| e.to_string())?;
    Ok(ExportResult {
        filename: format!("{username}.nyxkey"),
        bytes_b64: base64::engine::general_purpose::STANDARD.encode(sealed),
    })
}

/// E2EE identity JWK for the signed-in account, so the bridge can seed
/// the staged frontend's key storage after a `.nyxkey` import. This is
/// the one secret deliberately handed to staged JS, because the web
/// E2EE implementation itself runs in JS (same exposure as the web
/// client); the session token is never handed over.
#[tauri::command]
fn identity_jwk(state: State<AppState>) -> Result<Option<Value>, String> {
    state.require_unlocked()?;
    let profile = state.active_profile()?;
    let Some(username) = session_state(state.clone()).username else {
        return Ok(None);
    };
    let guard = state.vault.lock().unwrap();
    let unlocked = guard.as_ref().ok_or("vault locked")?;
    let bundle = export_from_vault(&unlocked.vault, &profile.vault_prefix(), &username)
        .map_err(|e| e.to_string())?;
    Ok(bundle.map(|b| {
        json!({
            "username": b.username.trim().to_lowercase(),
            "private_jwk": b.private_jwk,
            "public_jwk": b.public_jwk,
        })
    }))
}

/// Store an E2EE identity JWK generated by the staged frontend into the
/// vault (so it survives WebView storage loss and can be exported).
/// No-op when the vault already holds a bundle for the account — an
/// imported identity is never silently overwritten.
#[tauri::command]
fn store_identity_jwk(
    state: State<AppState>,
    private_jwk: Value,
    public_jwk: Value,
) -> Result<bool, String> {
    state.require_unlocked()?;
    let profile = state.active_profile()?;
    let Some(username) = session_state(state.clone()).username else {
        return Ok(false);
    };
    let mut guard = state.vault.lock().unwrap();
    let unlocked = guard.as_mut().ok_or("vault locked")?;
    if export_from_vault(&unlocked.vault, &profile.vault_prefix(), &username)
        .map_err(|e| e.to_string())?
        .is_some()
    {
        return Ok(false);
    }
    let bundle = IdentityBundle {
        format: "nyxkey1".into(),
        username: username.clone(),
        relay_hint: Some(profile.relay.base.clone()),
        created_at_ms: std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)
            .map(|d| d.as_millis() as u64)
            .unwrap_or(0),
        private_jwk,
        public_jwk,
    };
    import_into_vault(&mut unlocked.vault, &profile.vault_prefix(), &bundle)
        .map_err(|e| e.to_string())?;
    state.persist_vault(unlocked)?;
    Ok(true)
}

// ---------------------------------------------------------------- opener

/// External links: http(s) only, opened by the OS default browser via a
/// direct process spawn (no shell, no interpolation). No opener plugin
/// is bundled in this build.
#[tauri::command]
fn open_external(url: String) -> Result<(), String> {
    let parsed = url::Url::parse(&url).map_err(|_| "invalid URL".to_string())?;
    if !matches!(parsed.scheme(), "http" | "https") {
        return Err("only http(s) external links allowed".into());
    }
    if !parsed.username().is_empty() || parsed.password().is_some() {
        return Err("URLs with credentials are not opened".into());
    }
    spawn_opener(parsed.as_str())
}

#[cfg(target_os = "linux")]
fn spawn_opener(url: &str) -> Result<(), String> {
    std::process::Command::new("xdg-open")
        .arg(url)
        .stdout(std::process::Stdio::null())
        .stderr(std::process::Stdio::null())
        .spawn()
        .map(|_| ())
        .map_err(|e| format!("xdg-open: {e}"))
}

#[cfg(target_os = "macos")]
fn spawn_opener(url: &str) -> Result<(), String> {
    std::process::Command::new("open")
        .arg(url)
        .stdout(std::process::Stdio::null())
        .stderr(std::process::Stdio::null())
        .spawn()
        .map(|_| ())
        .map_err(|e| format!("open: {e}"))
}

#[cfg(target_os = "windows")]
fn spawn_opener(url: &str) -> Result<(), String> {
    // rundll32 FileProtocolHandler takes the URL as a single argument;
    // no cmd.exe parsing is involved.
    std::process::Command::new("rundll32")
        .arg("url.dll,FileProtocolHandler")
        .arg(url)
        .stdout(std::process::Stdio::null())
        .stderr(std::process::Stdio::null())
        .spawn()
        .map(|_| ())
        .map_err(|e| format!("rundll32: {e}"))
}

#[cfg(not(any(target_os = "linux", target_os = "macos", target_os = "windows")))]
fn spawn_opener(_url: &str) -> Result<(), String> {
    Err("opening external links is not supported on this platform yet".into())
}

// ---- Relay registry (automatic selection) ------------------------------
//
// Fixed HTTPS source in the fork; the URL is not user/JS-controlled.
// Fetch is size-capped, redirects are refused by the shared client
// policy, the document is validated + rollback-checked by core
// selection::parse_registry, and the cache file is written atomically.
// On any fetch/validation failure the last valid cache is used and the
// shell is told the data may be stale; with no cache the result is an
// explicit empty state, never a fabricated relay.
const REGISTRY_URL: &str =
    "https://raw.githubusercontent.com/MHDLabs/Nyx/main/registry/relays.json";
const REGISTRY_CACHE_FILE: &str = "registry-cache.json";

fn registry_summary(
    reg: &nyx_client_core::selection::Registry,
    source: &str,
    decision: &str,
    selected: Option<Value>,
    error: Option<String>,
) -> Value {
    let now = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map(|d| d.as_secs() as i64)
        .unwrap_or(0);
    json!({
        "source": source,
        "generated_at_utc": reg.generated_at_utc,
        "stale": nyx_client_core::selection::registry_is_stale(reg, now),
        "total": reg.relays.len(),
        "online": reg.relays.iter().filter(|r| r.status == "online").count(),
        "decision": decision,
        "selected": selected,
        "error": error,
    })
}

#[tauri::command]
async fn registry_status(state: State<'_, AppState>) -> Result<Value, String> {
    use nyx_client_core::selection::{
        parse_iso8601_utc, parse_registry, Candidate, Decision, HealthSnapshot, Selector,
        REGISTRY_MAX_BYTES,
    };
    let dir = state.data_dir()?;
    let cache_path = dir.join(REGISTRY_CACHE_FILE);
    let cached_bytes = std::fs::read(&cache_path).ok();
    let cached = cached_bytes
        .as_deref()
        .and_then(|b| parse_registry(b, None).ok());
    let cached_gen = cached
        .as_ref()
        .and_then(|r| r.generated_at_utc.as_deref())
        .and_then(parse_iso8601_utc);

    // Short-timeout client: registry must never block startup for long.
    let http = reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .connect_timeout(Duration::from_secs(5))
        .timeout(Duration::from_secs(10))
        .user_agent(concat!("NYX-Client/", env!("CARGO_PKG_VERSION")))
        .build()
        .map_err(|e| format!("HTTP client init failed: {e}"))?;

    let mut fetch_error: Option<String> = None;
    let mut registry = None;
    match http.get(REGISTRY_URL).send().await {
        Ok(resp) if resp.status().is_success() => {
            if resp
                .content_length()
                .map(|n| n as usize > REGISTRY_MAX_BYTES)
                .unwrap_or(false)
            {
                fetch_error = Some("registry response too large".into());
            } else {
                match resp.bytes().await {
                    Ok(bytes) if bytes.len() <= REGISTRY_MAX_BYTES => {
                        match parse_registry(&bytes, cached_gen) {
                            Ok(reg) => {
                                // Atomic cache update only after validation.
                                if let Err(e) = write_atomic(&cache_path, &bytes) {
                                    fetch_error = Some(format!("registry cache write: {e}"));
                                }
                                registry = Some(reg);
                            }
                            Err(e) => fetch_error = Some(format!("registry rejected: {e}")),
                        }
                    }
                    Ok(_) => fetch_error = Some("registry response too large".into()),
                    Err(e) => fetch_error = Some(format!("registry download: {e}")),
                }
            }
        }
        Ok(resp) => fetch_error = Some(format!("registry HTTP {}", resp.status())),
        Err(e) => fetch_error = Some(format!("registry fetch: {e}")),
    }

    let (reg, source) = match (registry, cached) {
        (Some(reg), _) => (reg, "network"),
        (None, Some(reg)) => (reg, "cache"),
        (None, None) => {
            return Ok(json!({
                "source": "none",
                "generated_at_utc": null,
                "stale": true,
                "total": 0,
                "online": 0,
                "decision": "none",
                "selected": null,
                "error": fetch_error,
            }));
        }
    };

    // Live health probes for a bounded set of eligible-by-registry relays;
    // selection itself (eligibility/scoring/hysteresis) is core logic.
    let mut candidates: Vec<Candidate> = Vec::new();
    for entry in reg
        .relays
        .iter()
        .filter(|r| r.enabled && r.trust == "verified" && r.protocol == 3)
        .take(8)
    {
        let t0 = std::time::Instant::now();
        let health = match http
            .get(format!("{}/api/v3/health", entry.url.trim_end_matches('/')))
            .send()
            .await
        {
            Ok(resp) if resp.status().is_success() || resp.status().as_u16() == 503 => {
                match resp.json::<Value>().await {
                    Ok(body) => body.get("data").map(|d| HealthSnapshot {
                        status: d
                            .get("status")
                            .and_then(Value::as_str)
                            .unwrap_or("degraded")
                            .to_string(),
                        protocol: d.get("protocol").and_then(Value::as_u64).unwrap_or(0) as u32,
                        active_users: d.get("active_users").and_then(Value::as_u64),
                        capacity: d.get("capacity").and_then(Value::as_u64),
                        load_pct: d.get("load_pct").and_then(Value::as_f64),
                        latency_ms: Some(t0.elapsed().as_secs_f64() * 1000.0),
                    }),
                    Err(_) => None,
                }
            }
            _ => None,
        };
        candidates.push(Candidate {
            entry: entry.clone(),
            manual: false,
            health,
        });
    }
    // Stable per-install tie-break seed (not an identifier sent anywhere).
    let install_id = profile_id_from_url(&dir.to_string_lossy());
    let now = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map(|d| d.as_secs() as i64)
        .unwrap_or(0);
    let mut selector = Selector::new();
    let decision = selector.decide(&candidates, &install_id, now);
    let (decision_str, selected_id) = match &decision {
        Decision::Stay(id) => ("stay", Some(id.clone())),
        Decision::Switch(id) => ("switch", Some(id.clone())),
        Decision::None => ("none", None),
    };
    let selected = selected_id.and_then(|id| {
        candidates.iter().find(|c| c.entry.id == id).map(|c| {
            json!({
                "id": c.entry.id,
                "url": c.entry.url,
                "name": c.entry.name,
                "score": nyx_client_core::selection::score(c),
            })
        })
    });
    Ok(registry_summary(
        &reg,
        source,
        decision_str,
        selected,
        fetch_error,
    ))
}

#[cfg_attr(mobile, tauri::mobile_entry_point)]
pub fn run() {
    // Surface panics in logcat/stderr with location instead of a silent
    // process death; startup must never depend on optional subsystems.
    std::panic::set_hook(Box::new(|info| {
        eprintln!("NYX panic: {info}");
    }));
    let result = tauri::Builder::default()
        .manage(AppState {
            profiles: Mutex::new(ProfileStore::default()),
            pending_purge: Mutex::new(Vec::new()),
            vault: Mutex::new(None),
            data_dir: Mutex::new(None),
            http: std::sync::OnceLock::new(),
        })
        .setup(|app| {
            // Portable mode: NYX_PORTABLE_DATA_DIR, or a `portable.txt`
            // marker beside the executable, keeps data in the portable
            // folder (Windows/Linux portable ZIPs).
            #[cfg(mobile)]
            let mut dir: Option<PathBuf> = None;
            #[cfg(not(mobile))]
            let mut dir: Option<PathBuf> = std::env::var_os("NYX_PORTABLE_DATA_DIR")
                .filter(|v| !v.is_empty())
                .map(PathBuf::from);
            #[cfg(not(mobile))]
            if dir.is_none() {
                if let Ok(exe) = std::env::current_exe() {
                    if let Some(exe_dir) = exe.parent() {
                        if exe_dir.join("portable.txt").exists() {
                            dir = Some(exe_dir.join("data"));
                        }
                    }
                }
            }
            if dir.is_none() {
                dir = app.path().app_data_dir().ok();
            }
            let state = app.state::<AppState>();
            if let Some(dir) = dir {
                let _ = std::fs::create_dir_all(&dir);
                *state.data_dir.lock().unwrap() = Some(dir);
                state.load_profiles();
            }
            Ok(())
        })
        .invoke_handler(tauri::generate_handler![
            list_profiles,
            add_profile,
            update_profile,
            test_profile,
            remove_profile,
            set_active_profile,
            vault_status,
            vault_unlock_or_create,
            vault_lock,
            session_state,
            clear_session,
            relay_request,
            relay_upload_raw,
            relay_download,
            import_identity,
            import_identity_payload,
            export_identity,
            identity_jwk,
            store_identity_jwk,
            open_external,
            registry_status
        ])
        .run(tauri::generate_context!());
    if let Err(e) = result {
        eprintln!("NYX: fatal startup error: {e}");
    }
}
