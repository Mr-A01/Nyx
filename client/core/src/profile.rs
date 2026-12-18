//! Server profiles with per-profile isolation namespaces.

use crate::error::{CoreError, Result};
use crate::relay::{validate_relay_base, RelayBase};
use serde::{Deserialize, Serialize};

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct ServerProfile {
    pub id: String,
    pub name: String,
    pub relay: RelayBase,
    /// Last verified protocol integer (must be 3 to be usable).
    pub protocol: Option<u32>,
}

impl ServerProfile {
    pub fn new(id: &str, name: &str, url: &str, allow_private: bool) -> Result<Self> {
        if id.is_empty()
            || !id
                .chars()
                .all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_')
        {
            return Err(CoreError::InvalidRelay("profile id charset".into()));
        }
        Ok(Self {
            id: id.to_string(),
            name: if name.trim().is_empty() {
                url.trim().to_string()
            } else {
                name.trim().to_string()
            },
            relay: validate_relay_base(url, allow_private)?,
            protocol: None,
        })
    }

    /// Vault namespace prefix; credentials/identities never cross profiles.
    pub fn vault_prefix(&self) -> String {
        format!("profile/{}/", self.id)
    }

    pub fn account_key(&self, username: &str, item: &str) -> String {
        format!("{}account/{}/{}", self.vault_prefix(), username, item)
    }
}

#[derive(Debug, Default, Clone, Serialize, Deserialize)]
pub struct ProfileStore {
    pub profiles: Vec<ServerProfile>,
    pub active_id: Option<String>,
}

impl ProfileStore {
    pub fn add(&mut self, p: ServerProfile) -> Result<()> {
        if self.profiles.iter().any(|x| x.id == p.id) {
            return Err(CoreError::InvalidRelay(format!(
                "duplicate profile {}",
                p.id
            )));
        }
        if self.active_id.is_none() {
            self.active_id = Some(p.id.clone());
        }
        self.profiles.push(p);
        Ok(())
    }

    pub fn remove(&mut self, id: &str) -> Result<ServerProfile> {
        let pos = self
            .profiles
            .iter()
            .position(|x| x.id == id)
            .ok_or_else(|| CoreError::ProfileNotFound(id.into()))?;
        let removed = self.profiles.remove(pos);
        if self.active_id.as_deref() == Some(id) {
            self.active_id = self.profiles.first().map(|p| p.id.clone());
        }
        Ok(removed)
    }

    pub fn active(&self) -> Option<&ServerProfile> {
        let id = self.active_id.as_ref()?;
        self.profiles.iter().find(|p| &p.id == id)
    }

    pub fn set_active(&mut self, id: &str) -> Result<()> {
        if !self.profiles.iter().any(|p| p.id == id) {
            return Err(CoreError::ProfileNotFound(id.into()));
        }
        self.active_id = Some(id.to_string());
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn profile_isolation_namespaces() {
        let a = ServerProfile::new("a", "A", "https://a.example/nyx", false).unwrap();
        let b = ServerProfile::new("b", "B", "https://b.example/nyx", false).unwrap();
        assert_ne!(
            a.account_key("mahdi", "session"),
            b.account_key("mahdi", "session")
        );
        assert_eq!(
            a.account_key("mahdi", "session"),
            "profile/a/account/mahdi/session"
        );
    }

    #[test]
    fn store_add_remove_active() {
        let mut s = ProfileStore::default();
        s.add(ServerProfile::new("a", "", "https://a.example", false).unwrap())
            .unwrap();
        s.add(ServerProfile::new("b", "", "https://b.example", false).unwrap())
            .unwrap();
        assert_eq!(s.active().unwrap().id, "a");
        s.set_active("b").unwrap();
        s.remove("b").unwrap();
        assert_eq!(s.active().unwrap().id, "a");
        assert!(s.remove("nope").is_err());
        assert!(s
            .add(ServerProfile::new("a", "", "https://x.example", false).unwrap())
            .is_err());
    }
}
