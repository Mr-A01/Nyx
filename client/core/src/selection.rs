//! Relay registry parsing and deterministic, load-aware relay selection.
//!
//! Implements the shared mission contracts: registry schema 1, eligibility
//! (enabled, verified trust or user-added manual relay, protocol 3, live
//! health ok, capacity not full), score
//! `0.55*load + 0.30*latency + 0.15*failure` (lower is better), stable
//! tie-breaking by hash of relay id + install id, hysteresis (challenger
//! must beat current by 20% after a 10-minute dwell, or current fails 3
//! consecutive checks), and exponential backoff with deterministic jitter
//! capped at 5 minutes. Unknown metrics are `None` and score neutrally
//! (0.5) rather than being invented as zero.

use crate::error::{CoreError, Result};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};

pub const REGISTRY_SCHEMA: u32 = 1;
pub const REGISTRY_MAX_BYTES: usize = 256 * 1024;
pub const REGISTRY_MAX_RELAYS: usize = 512;
pub const PROTOCOL: u32 = 3;
pub const MIN_DWELL_SECS: i64 = 600;
pub const HYSTERESIS_FACTOR: f64 = 0.8;
pub const FAILOVER_FAILURES: u32 = 3;
pub const BACKOFF_CAP_SECS: u64 = 300;
/// Registry older than this is shown as stale (still usable as cache).
pub const REGISTRY_STALE_SECS: i64 = 48 * 3600;

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Registry {
    pub schema: u32,
    pub generated_at_utc: Option<String>,
    pub relays: Vec<RelayEntry>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct RelayEntry {
    pub id: String,
    pub url: String,
    pub name: String,
    pub region: Option<String>,
    pub protocol: u32,
    pub version: Option<String>,
    #[serde(default)]
    pub capabilities: Vec<String>,
    pub status: String,
    pub enabled: bool,
    pub trust: String,
    pub last_ok_utc: Option<String>,
    pub last_fail_utc: Option<String>,
    pub last_check_utc: Option<String>,
    pub latency_ms: Option<f64>,
    pub consecutive_failures: u32,
    pub active_users: Option<u64>,
    pub capacity: Option<u64>,
    pub min_client: Option<String>,
}

/// Live health snapshot from GET /api/v3/health (contract fields only).
#[derive(Debug, Clone, PartialEq)]
pub struct HealthSnapshot {
    pub status: String, // ok | degraded | maintenance
    pub protocol: u32,
    pub active_users: Option<u64>,
    pub capacity: Option<u64>,
    pub load_pct: Option<f64>,
    pub latency_ms: Option<f64>,
}

const STATUSES: [&str; 8] = [
    "online",
    "degraded",
    "unresponsive",
    "offline",
    "maintenance",
    "disabled",
    "incompatible",
    "unverified",
];

/// Parse an ISO-8601 UTC timestamp (`YYYY-MM-DDTHH:MM:SSZ`, optional
/// fractional seconds) to unix seconds. Returns None on any deviation.
pub fn parse_iso8601_utc(s: &str) -> Option<i64> {
    let b = s.as_bytes();
    if b.len() < 20 || !s.ends_with('Z') {
        return None;
    }
    let num = |a: usize, n: usize| -> Option<i64> {
        s.get(a..a + n)?
            .parse::<i64>()
            .ok()
            .filter(|_| s[a..a + n].bytes().all(|c| c.is_ascii_digit()))
    };
    if &s[4..5] != "-"
        || &s[7..8] != "-"
        || &s[10..11] != "T"
        || &s[13..14] != ":"
        || &s[16..17] != ":"
    {
        return None;
    }
    let (y, mo, d, h, mi, sec) = (
        num(0, 4)?,
        num(5, 2)?,
        num(8, 2)?,
        num(11, 2)?,
        num(14, 2)?,
        num(17, 2)?,
    );
    if !(1..=12).contains(&mo) || !(1..=31).contains(&d) || h > 23 || mi > 59 || sec > 60 {
        return None;
    }
    // days-from-civil (Howard Hinnant's algorithm)
    let yy = if mo <= 2 { y - 1 } else { y };
    let era = if yy >= 0 { yy } else { yy - 399 } / 400;
    let yoe = yy - era * 400;
    let mp = (mo + 9) % 12;
    let doy = (153 * mp + 2) / 5 + d - 1;
    let doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
    let days = era * 146097 + doe - 719468;
    Some(days * 86400 + h * 3600 + mi * 60 + sec)
}

/// Parse and validate a registry document. `cached_generated_at` (unix secs)
/// enables rollback protection: a registry generated earlier than the cache
/// is rejected. Malformed or oversized input is rejected wholesale.
pub fn parse_registry(bytes: &[u8], cached_generated_at: Option<i64>) -> Result<Registry> {
    if bytes.len() > REGISTRY_MAX_BYTES {
        return Err(CoreError::InvalidRelay(format!(
            "registry too large: {} bytes",
            bytes.len()
        )));
    }
    let reg: Registry = serde_json::from_slice(bytes)
        .map_err(|e| CoreError::InvalidRelay(format!("registry parse failed: {e}")))?;
    if reg.schema != REGISTRY_SCHEMA {
        return Err(CoreError::InvalidRelay(format!(
            "unsupported registry schema {}",
            reg.schema
        )));
    }
    if reg.relays.len() > REGISTRY_MAX_RELAYS {
        return Err(CoreError::InvalidRelay(
            "too many relays in registry".into(),
        ));
    }
    if let Some(ts) = &reg.generated_at_utc {
        let gen = parse_iso8601_utc(ts)
            .ok_or_else(|| CoreError::InvalidRelay("bad generated_at_utc".into()))?;
        if let Some(cached) = cached_generated_at {
            if gen < cached {
                return Err(CoreError::InvalidRelay(
                    "registry rollback rejected (older than cache)".into(),
                ));
            }
        }
    }
    let mut ids = std::collections::HashSet::new();
    for r in &reg.relays {
        if r.id.is_empty() || r.id.len() > 128 || !ids.insert(r.id.clone()) {
            return Err(CoreError::InvalidRelay(format!(
                "duplicate or invalid relay id {:?}",
                r.id
            )));
        }
        if !STATUSES.contains(&r.status.as_str()) {
            return Err(CoreError::InvalidRelay(format!(
                "unknown relay status {:?}",
                r.status
            )));
        }
        if r.trust != "verified" && r.trust != "unverified" {
            return Err(CoreError::InvalidRelay(format!(
                "unknown trust value {:?}",
                r.trust
            )));
        }
        // Registry relays must be public https; private/LAN relays are only
        // ever user-added manually, never registry-supplied.
        crate::relay::validate_relay_base(&r.url, false).map_err(|e| {
            CoreError::InvalidRelay(format!("registry relay {} url rejected: {e}", r.id))
        })?;
        if let Some(lat) = r.latency_ms {
            if !lat.is_finite() || lat < 0.0 {
                return Err(CoreError::InvalidRelay("invalid latency_ms".into()));
            }
        }
    }
    Ok(reg)
}

/// True when the registry is older than REGISTRY_STALE_SECS (or undated).
pub fn registry_is_stale(reg: &Registry, now_unix: i64) -> bool {
    match &reg.generated_at_utc {
        Some(ts) => match parse_iso8601_utc(ts) {
            Some(gen) => now_unix - gen > REGISTRY_STALE_SECS,
            None => true,
        },
        None => true,
    }
}

/// A relay candidate: registry entry (or manual profile) plus live health.
/// `health: None` means the live check failed / has not run: ineligible.
#[derive(Debug, Clone)]
pub struct Candidate {
    pub entry: RelayEntry,
    pub manual: bool,
    pub health: Option<HealthSnapshot>,
}

pub fn eligible(c: &Candidate) -> bool {
    let e = &c.entry;
    if !e.enabled || e.protocol != PROTOCOL {
        return false;
    }
    if !(e.trust == "verified" || c.manual) {
        return false;
    }
    if matches!(
        e.status.as_str(),
        "disabled" | "maintenance" | "incompatible"
    ) {
        return false;
    }
    let Some(h) = &c.health else { return false };
    if h.protocol != PROTOCOL || h.status == "maintenance" {
        return false;
    }
    if h.status != "ok" && h.status != "degraded" {
        return false;
    }
    // Capacity: live health wins over registry values.
    let users = h.active_users.or(e.active_users);
    let cap = h.capacity.or(e.capacity);
    if let (Some(u), Some(cap)) = (users, cap) {
        if cap > 0 && u >= cap {
            return false;
        }
    }
    true
}

/// Deterministic score, lower is better. Unknown load/latency score 0.5
/// (neutral), never zero.
pub fn score(c: &Candidate) -> f64 {
    let e = &c.entry;
    let h = c.health.as_ref();
    let load_norm = match h.and_then(|h| h.load_pct) {
        Some(p) if p.is_finite() => (p / 100.0).clamp(0.0, 1.0),
        _ => {
            let users = h.and_then(|h| h.active_users).or(e.active_users);
            let cap = h.and_then(|h| h.capacity).or(e.capacity);
            match (users, cap) {
                (Some(u), Some(cap)) if cap > 0 => (u as f64 / cap as f64).clamp(0.0, 1.0),
                _ => 0.5,
            }
        }
    };
    let latency = h.and_then(|h| h.latency_ms).or(e.latency_ms);
    // 0ms -> 0, 1000ms+ -> 1 (saturating, deterministic).
    let latency_norm = match latency {
        Some(ms) if ms.is_finite() && ms >= 0.0 => (ms / 1000.0).clamp(0.0, 1.0),
        _ => 0.5,
    };
    let failure_penalty = (e.consecutive_failures as f64 / 5.0).clamp(0.0, 1.0);
    0.55 * load_norm + 0.30 * latency_norm + 0.15 * failure_penalty
}

fn tie_hash(relay_id: &str, install_id: &str) -> [u8; 32] {
    let mut hasher = Sha256::new();
    hasher.update(relay_id.as_bytes());
    hasher.update([0u8]);
    hasher.update(install_id.as_bytes());
    hasher.finalize().into()
}

/// Pick the best eligible relay. Scores within 1e-9 tie-break by
/// hash(relay_id, install_id): stable per install, spread across installs.
pub fn select<'a>(candidates: &'a [Candidate], install_id: &str) -> Option<&'a Candidate> {
    let mut best: Option<(&Candidate, f64, [u8; 32])> = None;
    for c in candidates.iter().filter(|c| eligible(c)) {
        let s = score(c);
        let t = tie_hash(&c.entry.id, install_id);
        match best {
            None => best = Some((c, s, t)),
            Some((_, bs, bt)) => {
                if s < bs - 1e-9 || ((s - bs).abs() <= 1e-9 && t < bt) {
                    best = Some((c, s, t));
                }
            }
        }
    }
    best.map(|(c, _, _)| c)
}

/// Exponential backoff with deterministic jitter, capped at 5 minutes.
/// attempt 0 -> ~1s, doubling per attempt.
pub fn backoff_secs(attempt: u32, relay_id: &str, install_id: &str) -> u64 {
    let base = 1u64.checked_shl(attempt.min(8)).unwrap_or(256);
    let h = tie_hash(relay_id, install_id);
    let jitter = (h[0] as u64) % base.max(1); // 0..base
    (base + jitter).min(BACKOFF_CAP_SECS)
}

/// Selection state machine: dwell + hysteresis + failover.
#[derive(Debug, Clone, Default)]
pub struct Selector {
    pub current_id: Option<String>,
    pub current_since: i64,
    pub current_failures: u32,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Decision {
    Stay(String),
    Switch(String),
    None,
}

impl Selector {
    pub fn new() -> Self {
        Self::default()
    }

    /// Record a live-check outcome for the current relay.
    pub fn note_current_check(&mut self, ok: bool) {
        if ok {
            self.current_failures = 0;
        } else {
            self.current_failures = self.current_failures.saturating_add(1);
        }
    }

    /// Decide whether to stay or switch given fresh candidates.
    pub fn decide(
        &mut self,
        candidates: &[Candidate],
        install_id: &str,
        now_unix: i64,
    ) -> Decision {
        let best = select(candidates, install_id);
        let Some(best) = best else {
            // No eligible relay: keep current identity (do not flap to
            // nothing); caller shows explicit no-relay state.
            return match &self.current_id {
                Some(id) => Decision::Stay(id.clone()),
                None => Decision::None,
            };
        };
        let Some(current_id) = self.current_id.clone() else {
            self.current_id = Some(best.entry.id.clone());
            self.current_since = now_unix;
            self.current_failures = 0;
            return Decision::Switch(best.entry.id.clone());
        };
        if best.entry.id == current_id {
            return Decision::Stay(current_id);
        }
        let current = candidates.iter().find(|c| c.entry.id == current_id);
        let current_eligible = current.map(eligible).unwrap_or(false);
        let dwell_ok = now_unix - self.current_since >= MIN_DWELL_SECS;
        let failover = self.current_failures >= FAILOVER_FAILURES || !current_eligible;
        let challenger_wins = match current {
            Some(cur) => score(best) < score(cur) * HYSTERESIS_FACTOR,
            None => true,
        };
        if failover || (dwell_ok && challenger_wins) {
            self.current_id = Some(best.entry.id.clone());
            self.current_since = now_unix;
            self.current_failures = 0;
            Decision::Switch(best.entry.id.clone())
        } else {
            Decision::Stay(current_id)
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn entry(id: &str) -> RelayEntry {
        RelayEntry {
            id: id.into(),
            url: format!("https://{id}.example.com"),
            name: id.into(),
            region: None,
            protocol: 3,
            version: None,
            capabilities: vec![],
            status: "online".into(),
            enabled: true,
            trust: "verified".into(),
            last_ok_utc: None,
            last_fail_utc: None,
            last_check_utc: None,
            latency_ms: Some(100.0),
            consecutive_failures: 0,
            active_users: Some(10),
            capacity: Some(100),
            min_client: None,
        }
    }
    fn health(load: f64, latency: f64) -> Option<HealthSnapshot> {
        Some(HealthSnapshot {
            status: "ok".into(),
            protocol: 3,
            active_users: None,
            capacity: None,
            load_pct: Some(load),
            latency_ms: Some(latency),
        })
    }
    fn cand(id: &str, load: f64, latency: f64) -> Candidate {
        Candidate {
            entry: entry(id),
            manual: false,
            health: health(load, latency),
        }
    }

    #[test]
    fn lowest_load_healthy_wins() {
        let cs = vec![cand("a", 80.0, 50.0), cand("b", 10.0, 50.0)];
        assert_eq!(select(&cs, "install-1").unwrap().entry.id, "b");
    }
    #[test]
    fn offline_and_unhealthy_ineligible() {
        let mut a = cand("a", 0.0, 10.0);
        a.health = None;
        let cs = vec![a, cand("b", 90.0, 900.0)];
        assert_eq!(select(&cs, "i").unwrap().entry.id, "b");
    }
    #[test]
    fn full_capacity_ineligible() {
        let mut a = cand("a", 0.0, 10.0);
        a.entry.active_users = Some(100);
        a.entry.capacity = Some(100);
        let cs = vec![a, cand("b", 90.0, 900.0)];
        assert_eq!(select(&cs, "i").unwrap().entry.id, "b");
    }
    #[test]
    fn incompatible_protocol_ineligible() {
        let mut a = cand("a", 0.0, 10.0);
        a.entry.protocol = 2;
        let mut b = cand("b", 0.0, 10.0);
        b.health.as_mut().unwrap().protocol = 2;
        assert!(select(&[a, b], "i").is_none());
    }
    #[test]
    fn unverified_registry_relay_ineligible_but_manual_ok() {
        let mut a = cand("a", 0.0, 10.0);
        a.entry.trust = "unverified".into();
        assert!(select(&[a.clone()], "i").is_none());
        a.manual = true;
        assert!(select(&[a], "i").is_some());
    }
    #[test]
    fn disabled_and_maintenance_ineligible() {
        let mut a = cand("a", 0.0, 10.0);
        a.entry.enabled = false;
        let mut b = cand("b", 0.0, 10.0);
        b.entry.status = "maintenance".into();
        assert!(select(&[a, b], "i").is_none());
    }
    #[test]
    fn high_latency_loses_despite_lower_load() {
        // a: load 0, latency 1000 -> .30 ; b: load 40, latency 0 -> .22
        let cs = vec![cand("a", 0.0, 1000.0), cand("b", 40.0, 0.0)];
        assert_eq!(select(&cs, "i").unwrap().entry.id, "b");
    }
    #[test]
    fn tie_break_deterministic_and_spread() {
        let cs = vec![cand("a", 50.0, 100.0), cand("b", 50.0, 100.0)];
        let first = select(&cs, "install-x").unwrap().entry.id.clone();
        for _ in 0..5 {
            assert_eq!(select(&cs, "install-x").unwrap().entry.id, first);
        }
        let mut seen = std::collections::HashSet::new();
        for i in 0..50 {
            seen.insert(
                select(&cs, &format!("install-{i}"))
                    .unwrap()
                    .entry
                    .id
                    .clone(),
            );
        }
        assert_eq!(seen.len(), 2, "tie-break must spread across installs");
    }
    #[test]
    fn no_eligible_returns_none() {
        assert!(select(&[], "i").is_none());
    }
    #[test]
    fn unknown_metrics_score_neutral_not_zero() {
        let mut a = cand("a", 0.0, 0.0);
        a.health.as_mut().unwrap().load_pct = None;
        a.health.as_mut().unwrap().latency_ms = None;
        a.entry.active_users = None;
        a.entry.capacity = None;
        a.entry.latency_ms = None;
        assert!((score(&a) - (0.55 * 0.5 + 0.30 * 0.5)).abs() < 1e-9);
    }
    #[test]
    fn hysteresis_blocks_small_improvement_and_dwell() {
        let mut sel = Selector::new();
        let cs = vec![cand("a", 50.0, 100.0), cand("b", 90.0, 100.0)];
        assert_eq!(sel.decide(&cs, "i", 0), Decision::Switch("a".into()));
        // b slightly better but within hysteresis and dwell: stay.
        let cs2 = vec![cand("a", 50.0, 100.0), cand("b", 45.0, 100.0)];
        assert_eq!(sel.decide(&cs2, "i", 60), Decision::Stay("a".into()));
        // b much better but dwell not met: stay.
        let cs3 = vec![cand("a", 90.0, 100.0), cand("b", 0.0, 0.0)];
        assert_eq!(sel.decide(&cs3, "i", 120), Decision::Stay("a".into()));
        // After dwell, challenger wins by >20%: switch.
        assert_eq!(
            sel.decide(&cs3, "i", MIN_DWELL_SECS + 1),
            Decision::Switch("b".into())
        );
    }
    #[test]
    fn failover_after_three_failures_and_recovery() {
        let mut sel = Selector::new();
        let cs = vec![cand("a", 10.0, 50.0), cand("b", 20.0, 50.0)];
        sel.decide(&cs, "i", 0);
        sel.note_current_check(false);
        sel.note_current_check(false);
        assert_eq!(sel.decide(&cs, "i", 10), Decision::Stay("a".into()));
        sel.note_current_check(false);
        // a now fails live check (health None) -> failover to b immediately.
        let mut a_down = cand("a", 10.0, 50.0);
        a_down.health = None;
        let cs2 = vec![a_down, cand("b", 20.0, 50.0)];
        assert_eq!(sel.decide(&cs2, "i", 20), Decision::Switch("b".into()));
        // Recovery: a back and much better, after dwell switch back.
        let cs3 = vec![cand("a", 0.0, 0.0), cand("b", 90.0, 900.0)];
        assert_eq!(
            sel.decide(&cs3, "i", 20 + MIN_DWELL_SECS + 1),
            Decision::Switch("a".into())
        );
    }
    #[test]
    fn backoff_capped_and_grows() {
        assert!(backoff_secs(0, "a", "i") <= 2);
        assert!(backoff_secs(20, "a", "i") <= BACKOFF_CAP_SECS);
        assert!(backoff_secs(5, "a", "i") >= 32);
    }
    #[test]
    fn registry_parse_and_rollback() {
        let doc = r#"{"schema":1,"generated_at_utc":"2026-12-18T03:17:00Z","relays":[
          {"id":"r1","url":"https://relay.example.com","name":"R1","region":null,
           "protocol":3,"version":null,"capabilities":[],"status":"online","enabled":true,
           "trust":"verified","last_ok_utc":null,"last_fail_utc":null,"last_check_utc":null,
           "latency_ms":null,"consecutive_failures":0,"active_users":null,"capacity":null,
           "min_client":null}]}"#;
        let reg = parse_registry(doc.as_bytes(), None).unwrap();
        assert_eq!(reg.relays.len(), 1);
        let gen = parse_iso8601_utc("2026-12-18T03:17:00Z").unwrap();
        assert!(
            parse_registry(doc.as_bytes(), Some(gen + 1)).is_err(),
            "rollback rejected"
        );
        assert!(parse_registry(doc.as_bytes(), Some(gen)).is_ok());
        assert!(!registry_is_stale(&reg, gen + 3600));
        assert!(registry_is_stale(&reg, gen + REGISTRY_STALE_SECS + 1));
    }
    #[test]
    fn registry_rejects_bad_inputs() {
        assert!(parse_registry(b"not json", None).is_err());
        assert!(
            parse_registry(br#"{"schema":2,"generated_at_utc":null,"relays":[]}"#, None).is_err()
        );
        // private/http registry URL rejected
        let bad = r#"{"schema":1,"generated_at_utc":null,"relays":[
          {"id":"r1","url":"http://127.0.0.1:8080","name":"x","region":null,"protocol":3,
           "version":null,"capabilities":[],"status":"online","enabled":true,"trust":"verified",
           "last_ok_utc":null,"last_fail_utc":null,"last_check_utc":null,"latency_ms":null,
           "consecutive_failures":0,"active_users":null,"capacity":null,"min_client":null}]}"#;
        assert!(parse_registry(bad.as_bytes(), None).is_err());
        // oversized
        assert!(parse_registry(&vec![b' '; REGISTRY_MAX_BYTES + 1], None).is_err());
        // duplicate ids
        let dup = bad.replace("http://127.0.0.1:8080", "https://a.example.com");
        let dup = format!(
            "{{\"schema\":1,\"generated_at_utc\":null,\"relays\":[{},{}]}}",
            dup.split("\"relays\":[")
                .nth(1)
                .unwrap()
                .trim_end_matches("]}"),
            dup.split("\"relays\":[")
                .nth(1)
                .unwrap()
                .trim_end_matches("]}")
        );
        assert!(parse_registry(dup.as_bytes(), None).is_err());
    }
    #[test]
    fn iso8601_parser() {
        assert_eq!(parse_iso8601_utc("1970-01-01T00:00:00Z"), Some(0));
        assert_eq!(parse_iso8601_utc("2026-12-18T03:17:00Z"), Some(1797563820));
        assert_eq!(parse_iso8601_utc("2026-13-01T00:00:00Z"), None);
        assert_eq!(parse_iso8601_utc("garbage"), None);
    }
}
