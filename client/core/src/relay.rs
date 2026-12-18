//! Relay base-URL validation and normalisation.
//!
//! A relay base is pinned per profile. Rules:
//! - https required, except http for private/loopback hosts when the profile
//!   explicitly opted in (`allow_private`).
//! - No credentials, fragment, or query in the base.
//! - Path is kept (self-hosted relays may live under `/nyx`), trailing slash
//!   removed, `..` segments rejected by the URL parser normalisation check.
//! - Private/loopback/link-local hosts require explicit opt-in so a pasted
//!   URL can never silently point the client at LAN services.

use crate::error::{CoreError, Result};
use serde::{Deserialize, Serialize};
use std::net::IpAddr;
use url::{Host, Url};

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct RelayBase {
    /// Normalised base, no trailing slash, e.g. `https://example.com/nyx`.
    pub base: String,
    pub allow_private: bool,
}

pub fn is_private_host(host: &Host<String>) -> bool {
    match host {
        Host::Domain(d) => {
            let d = d.to_ascii_lowercase();
            d == "localhost" || d.ends_with(".local") || d.ends_with(".lan") || d.ends_with(".home")
        }
        Host::Ipv4(ip) => {
            ip.is_private() || ip.is_loopback() || ip.is_link_local() || ip.is_unspecified()
        }
        Host::Ipv6(ip) => ip.is_loopback() || ip.is_unspecified() || is_unique_local(ip),
    }
}

fn is_unique_local(ip: &std::net::Ipv6Addr) -> bool {
    (ip.segments()[0] & 0xfe00) == 0xfc00 || (ip.segments()[0] & 0xffc0) == 0xfe80
}

pub fn validate_relay_base(input: &str, allow_private: bool) -> Result<RelayBase> {
    let trimmed = input.trim();
    if trimmed.is_empty() {
        return Err(CoreError::InvalidRelay("empty".into()));
    }
    // Reject scheme-relative and bare-host input: the user must see the scheme.
    let url =
        Url::parse(trimmed).map_err(|e| CoreError::InvalidRelay(format!("parse failed: {e}")))?;
    match url.scheme() {
        "https" => {}
        "http" => {
            // http only ever for explicitly opted-in private relays (below).
        }
        other => {
            return Err(CoreError::InvalidRelay(format!(
                "scheme {other:?} not allowed (https required)"
            )))
        }
    }
    if !url.username().is_empty() || url.password().is_some() {
        return Err(CoreError::InvalidRelay(
            "credentials in URL not allowed".into(),
        ));
    }
    if url.fragment().is_some() || url.query().is_some() {
        return Err(CoreError::InvalidRelay(
            "query/fragment in base not allowed".into(),
        ));
    }
    let host = url
        .host()
        .ok_or_else(|| CoreError::InvalidRelay("missing host".into()))?
        .to_owned();
    let private = is_private_host(&host);
    if private && !allow_private {
        return Err(CoreError::PrivateRelayNotAllowed(host.to_string()));
    }
    if url.scheme() == "http" && !(private && allow_private) {
        return Err(CoreError::InvalidRelay(
            "http only allowed for explicitly opted-in private/LAN relays".into(),
        ));
    }
    if let Some(port) = url.port() {
        if port == 0 {
            return Err(CoreError::InvalidRelay("port 0 not allowed".into()));
        }
    }
    let path = url.path().trim_end_matches('/');
    if path.split('/').any(|seg| seg == ".." || seg == ".") {
        return Err(CoreError::InvalidRelay(
            "dot segments in path not allowed".into(),
        ));
    }
    let mut base = format!("{}://{}", url.scheme(), host);
    if let Some(port) = url.port() {
        base.push_str(&format!(":{port}"));
    }
    base.push_str(path);
    Ok(RelayBase {
        base,
        allow_private,
    })
}

/// Candidate bases to probe for compatibility: as configured, then with the
/// conventional `/nyx` suffix appended (shared-hosting layout).
pub fn probe_candidates(base: &RelayBase) -> Vec<String> {
    let mut out = vec![base.base.clone()];
    if !base.base.ends_with("/nyx") {
        out.push(format!("{}/nyx", base.base));
    }
    out
}

pub fn ip_is_private(ip: IpAddr) -> bool {
    match ip {
        IpAddr::V4(v4) => is_private_host(&Host::Ipv4(v4)),
        IpAddr::V6(v6) => is_private_host(&Host::Ipv6(v6)),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn accepts_https_with_nyx_path_and_port() {
        let b = validate_relay_base("https://example.com:8443/nyx/", false).unwrap();
        assert_eq!(b.base, "https://example.com:8443/nyx");
    }

    #[test]
    fn accepts_https_root() {
        assert_eq!(
            validate_relay_base("https://relay.example.org", false)
                .unwrap()
                .base,
            "https://relay.example.org"
        );
    }

    #[test]
    fn rejects_http_public() {
        assert!(validate_relay_base("http://example.com/nyx", false).is_err());
        assert!(validate_relay_base("http://example.com/nyx", true).is_err());
    }

    #[test]
    fn private_requires_opt_in() {
        assert!(matches!(
            validate_relay_base("https://192.168.1.10/nyx", false),
            Err(CoreError::PrivateRelayNotAllowed(_))
        ));
        assert!(validate_relay_base("http://192.168.1.10:8080/nyx", true).is_ok());
        assert!(validate_relay_base("http://localhost:8080", true).is_ok());
        assert!(validate_relay_base("http://127.0.0.1:8080", false).is_err());
        assert!(validate_relay_base("https://[::1]/nyx", false).is_err());
        assert!(validate_relay_base("https://nas.local/nyx", false).is_err());
    }

    #[test]
    fn rejects_credentials_fragment_query_and_bad_scheme() {
        for u in [
            "https://user:pass@example.com/nyx",
            "https://example.com/nyx#frag",
            "https://example.com/nyx?x=1",
            "ftp://example.com",
            "javascript:alert(1)",
            "example.com/nyx",
            "",
        ] {
            assert!(validate_relay_base(u, true).is_err(), "{u}");
        }
    }

    #[test]
    fn probe_candidates_append_nyx_once() {
        let b = validate_relay_base("https://example.com", false).unwrap();
        assert_eq!(
            probe_candidates(&b),
            vec!["https://example.com", "https://example.com/nyx"]
        );
        let b = validate_relay_base("https://example.com/nyx", false).unwrap();
        assert_eq!(probe_candidates(&b), vec!["https://example.com/nyx"]);
    }
}
