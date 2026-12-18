//! Session-token capture contract between the relay, Rust and the WebView.
//!
//! The real bearer token never enters JavaScript: when an auth endpoint
//! (login / register / session) returns one, Rust stores it in the vault
//! and replaces every `token`/`session` field in the envelope handed to
//! the WebView with [`SENTINEL`]. The staged frontend only ever sees and
//! stores the sentinel (it satisfies the frontend's `nxs1.` shape check
//! and truthiness gates); Rust strips sentinel fields back out of
//! outgoing request bodies and injects the real token as an
//! `Authorization: Bearer` header instead.

use serde_json::Value;

/// Placeholder the WebView sees instead of the real session token.
/// Not a credential: the relay rejects it, and Rust never forwards it.
pub const SENTINEL: &str = "nxs1.native-vault";

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct CapturedSession {
    pub token: String,
    pub username: Option<String>,
    pub user_id: Option<String>,
    pub display_name: Option<String>,
}

fn path_only(path: &str) -> &str {
    path.split('?').next().unwrap_or(path)
}

/// Auth endpoints whose successful response carries a fresh session token.
/// Both the canonical `/api/v3` routes and the `/api/v1` aliases the
/// identity page still calls are recognised.
pub fn is_auth_capture_path(method: &str, path: &str) -> bool {
    if !method.eq_ignore_ascii_case("POST") {
        return false;
    }
    matches!(
        path_only(path),
        "/api/v3/auth/login"
            | "/api/v1/auth/login"
            | "/api/v3/auth/register"
            | "/api/v1/auth/register"
            | "/api/v3/identity/register"
            | "/api/v1/identity/register"
            | "/api/v3/auth/session"
            | "/api/v1/auth/session"
    )
}

pub fn is_logout_path(method: &str, path: &str) -> bool {
    method.eq_ignore_ascii_case("POST")
        && matches!(
            path_only(path),
            "/api/v3/auth/logout" | "/api/v1/auth/logout"
        )
}

fn str_field(obj: &Value, keys: &[&str]) -> Option<String> {
    keys.iter()
        .find_map(|k| obj.get(k).and_then(Value::as_str))
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string)
}

/// Extract the real token from an auth response envelope and replace it
/// with [`SENTINEL`] everywhere it appears (`data.token`, `data.session`,
/// and top-level equivalents). Returns `None` when the envelope carries
/// no usable token (error responses, already-sentinel values).
pub fn capture_and_strip_token(envelope: &mut Value) -> Option<CapturedSession> {
    fn strip_in(obj: Option<&mut Value>, token: &mut Option<String>) {
        let Some(obj) = obj.and_then(Value::as_object_mut) else {
            return;
        };
        for key in ["token", "session"] {
            if let Some(v) = obj.get_mut(key) {
                if let Some(s) = v.as_str() {
                    let s = s.trim();
                    if !s.is_empty() && s != SENTINEL {
                        if token.is_none() {
                            *token = Some(s.to_string());
                        }
                        *v = Value::String(SENTINEL.to_string());
                    }
                }
            }
        }
    }
    let mut token: Option<String> = None;
    strip_in(envelope.get_mut("data"), &mut token);
    strip_in(Some(envelope), &mut token);
    let token = token?;
    let data = envelope.get("data").cloned().unwrap_or(Value::Null);
    let pick = |keys: &[&str]| str_field(&data, keys).or_else(|| str_field(envelope, keys));
    Some(CapturedSession {
        token,
        username: pick(&["username"]).map(|u| u.to_lowercase()),
        user_id: pick(&["user_id", "userId", "id"]),
        display_name: pick(&["displayName", "display_name"]),
    })
}

/// Remove top-level `session`/`token` body fields that carry only the
/// sentinel, so the placeholder is never sent to the relay. Real values
/// (e.g. an invite token in a `token` field) are left untouched.
pub fn strip_sentinel_fields(body: &mut Value) {
    if let Some(obj) = body.as_object_mut() {
        for key in ["session", "token"] {
            if obj.get(key).and_then(Value::as_str) == Some(SENTINEL) {
                obj.remove(key);
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn capture_replaces_token_with_sentinel_everywhere() {
        let mut env = json!({"ok": true, "error": null, "data": {
            "token": "real-secret-token", "session": "real-secret-token",
            "username": "Mahdi", "user_id": "u1", "displayName": "M"}});
        let cap = capture_and_strip_token(&mut env).unwrap();
        assert_eq!(cap.token, "real-secret-token");
        assert_eq!(cap.username.as_deref(), Some("mahdi"));
        assert_eq!(cap.user_id.as_deref(), Some("u1"));
        let text = env.to_string();
        assert!(!text.contains("real-secret-token"), "{text}");
        assert!(text.contains(SENTINEL));
        // Second pass finds nothing new.
        assert!(capture_and_strip_token(&mut env).is_none());
    }

    #[test]
    fn capture_ignores_errors_and_missing_tokens() {
        let mut err = json!({"ok": false, "data": null, "error": {"message": "no"}});
        assert!(capture_and_strip_token(&mut err).is_none());
        let mut empty = json!({"ok": true, "data": {"token": "  "}});
        assert!(capture_and_strip_token(&mut empty).is_none());
    }

    #[test]
    fn auth_path_recognition() {
        assert!(is_auth_capture_path("POST", "/api/v3/auth/login"));
        assert!(is_auth_capture_path("post", "/api/v1/auth/register?x=1"));
        assert!(is_auth_capture_path("POST", "/api/v3/auth/session"));
        assert!(!is_auth_capture_path("GET", "/api/v3/auth/login"));
        assert!(!is_auth_capture_path("POST", "/api/v3/messages/send"));
        assert!(is_logout_path("POST", "/api/v3/auth/logout"));
        assert!(!is_logout_path("POST", "/api/v3/auth/login"));
    }

    #[test]
    fn strip_only_sentinel_body_fields() {
        let mut body = json!({"session": SENTINEL, "token": "invite-abc", "text": "hi"});
        strip_sentinel_fields(&mut body);
        assert_eq!(body, json!({"token": "invite-abc", "text": "hi"}));
        let mut body2 = json!({"token": SENTINEL});
        strip_sentinel_fields(&mut body2);
        assert_eq!(body2, json!({}));
    }
}
