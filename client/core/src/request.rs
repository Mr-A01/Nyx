//! Request allowlist: the WebView can never turn the native layer into a
//! generic HTTP proxy. JS supplies a path; Rust pins it to the selected
//! profile base and validates method + path shape.

use crate::error::{CoreError, Result};
use crate::relay::RelayBase;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Method {
    Get,
    Post,
    Put,
    Patch,
    Delete,
}

impl Method {
    pub fn parse(s: &str) -> Result<Self> {
        Ok(match s.to_ascii_uppercase().as_str() {
            "GET" => Self::Get,
            "POST" => Self::Post,
            "PUT" => Self::Put,
            "PATCH" => Self::Patch,
            "DELETE" => Self::Delete,
            other => return Err(CoreError::RequestNotAllowed(format!("method {other}"))),
        })
    }
    pub fn as_str(&self) -> &'static str {
        match self {
            Self::Get => "GET",
            Self::Post => "POST",
            Self::Put => "PUT",
            Self::Patch => "PATCH",
            Self::Delete => "DELETE",
        }
    }
}

/// Validate a JS-supplied API path and build the absolute URL on the pinned
/// base. Only `/api/v3/...` paths and the `/api/v1/...` aliases the relay
/// still routes (auth/identity, used by the staged identity page) are
/// allowed; query string is preserved but any `token` parameter is
/// stripped (auth is header-only natively).
pub fn build_api_url(base: &RelayBase, path: &str) -> Result<String> {
    if path.contains("://") || path.starts_with("//") {
        return Err(CoreError::RequestNotAllowed(
            "absolute URL from frontend".into(),
        ));
    }
    let (raw_path, query) = match path.split_once('?') {
        Some((p, q)) => (p, Some(q)),
        None => (path, None),
    };
    let allowed = raw_path == "/api/v3"
        || raw_path.starts_with("/api/v3/")
        || raw_path.starts_with("/api/v1/");
    if !allowed {
        return Err(CoreError::RequestNotAllowed(format!(
            "path {raw_path} outside /api/v3"
        )));
    }
    if raw_path.contains("..") || raw_path.contains('\\') || raw_path.contains('#') {
        return Err(CoreError::RequestNotAllowed(
            "path traversal characters".into(),
        ));
    }
    if raw_path.chars().any(|c| c.is_control() || c == ' ') {
        return Err(CoreError::RequestNotAllowed("control/space in path".into()));
    }
    let mut url = format!("{}{}", base.base, raw_path);
    if let Some(q) = query {
        let kept: Vec<&str> = q
            .split('&')
            .filter(|kv| !kv.is_empty() && kv.split('=').next() != Some("token"))
            .collect();
        if !kept.is_empty() {
            url.push('?');
            url.push_str(&kept.join("&"));
        }
    }
    Ok(url)
}

/// Redirect policy: API redirects are never followed (a redirect could move
/// credentials to another origin). Caller surfaces 3xx as an error.
pub fn redirect_allowed(_status: u16, _location: Option<&str>) -> bool {
    false
}

/// Health/compat verdict from a decoded `/api/v3/health` envelope `data`.
pub fn protocol_compatible(protocol: Option<u64>) -> bool {
    protocol == Some(3)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::relay::validate_relay_base;

    fn base() -> RelayBase {
        validate_relay_base("https://example.com/nyx", false).unwrap()
    }

    #[test]
    fn builds_pinned_url_and_strips_token_query() {
        assert_eq!(
            build_api_url(&base(), "/api/v3/messages/sync?since_ms=5&token=secret").unwrap(),
            "https://example.com/nyx/api/v3/messages/sync?since_ms=5"
        );
    }

    #[test]
    fn allows_v1_aliases_used_by_identity_page() {
        assert_eq!(
            build_api_url(&base(), "/api/v1/auth/login").unwrap(),
            "https://example.com/nyx/api/v1/auth/login"
        );
    }

    #[test]
    fn rejects_absolute_and_outside_paths() {
        for p in [
            "https://evil.example/api/v3/health",
            "//evil.example/x",
            "/api/v2/auth/login",
            "/admin",
            "/api/v3/../secret",
            "/api/v3/messages sync",
            "api/v3/health",
        ] {
            assert!(build_api_url(&base(), p).is_err(), "{p}");
        }
    }

    #[test]
    fn methods_and_redirects() {
        assert_eq!(Method::parse("post").unwrap(), Method::Post);
        assert!(Method::parse("TRACE").is_err());
        assert!(!redirect_allowed(
            302,
            Some("https://example.com/nyx/api/v3/health")
        ));
        assert!(protocol_compatible(Some(3)));
        assert!(!protocol_compatible(Some(2)));
        assert!(!protocol_compatible(None));
    }
}
