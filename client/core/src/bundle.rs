//! `.nyxkey` identity export/import bundle (passphrase-encrypted).
//!
//! Carries the existing WebCrypto ECDH P-256 identity (private+public JWK)
//! from the web client into the native vault without changing keys or wire
//! format. Import is transactional at the vault layer: validate first,
//! write under a temp key, verify read-back, then commit.

use crate::error::{CoreError, Result};
use crate::vault::Vault;
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct IdentityBundle {
    pub format: String, // "nyxkey1"
    pub username: String,
    pub relay_hint: Option<String>,
    pub created_at_ms: u64,
    /// WebCrypto JWK objects exactly as exported by the web client.
    pub private_jwk: serde_json::Value,
    pub public_jwk: serde_json::Value,
}

pub fn validate_ecdh_jwk(jwk: &serde_json::Value, private: bool) -> Result<()> {
    let get = |k: &str| jwk.get(k).and_then(|v| v.as_str());
    if get("kty") != Some("EC") || get("crv") != Some("P-256") {
        return Err(CoreError::Bundle("not an EC P-256 JWK".into()));
    }
    for coord in ["x", "y"] {
        let v = get(coord).ok_or_else(|| CoreError::Bundle(format!("missing {coord}")))?;
        if v.len() < 40 {
            return Err(CoreError::Bundle(format!("{coord} too short for P-256")));
        }
    }
    if private {
        let d = get("d").ok_or_else(|| CoreError::Bundle("private JWK missing d".into()))?;
        if d.len() < 40 {
            return Err(CoreError::Bundle("d too short for P-256".into()));
        }
    }
    Ok(())
}

impl IdentityBundle {
    pub fn validate(&self) -> Result<()> {
        if self.format != "nyxkey1" {
            return Err(CoreError::Bundle(format!("unknown format {}", self.format)));
        }
        if self.username.trim().is_empty() {
            return Err(CoreError::Bundle("empty username".into()));
        }
        validate_ecdh_jwk(&self.private_jwk, true)?;
        validate_ecdh_jwk(&self.public_jwk, false)?;
        // Public coordinates must match the private JWK's public part.
        for coord in ["x", "y"] {
            if self.private_jwk.get(coord) != self.public_jwk.get(coord) {
                return Err(CoreError::Bundle(format!(
                    "public/private {coord} mismatch"
                )));
            }
        }
        Ok(())
    }

    /// Seal as an encrypted vault file containing one entry (reuses the
    /// audited Argon2id + XChaCha20-Poly1305 construction).
    pub fn seal(&self, passphrase: &str) -> Result<Vec<u8>> {
        self.validate()?;
        let mut v = Vault::new();
        v.set(
            "bundle",
            &serde_json::to_string(self).map_err(|e| CoreError::Bundle(e.to_string()))?,
        );
        v.seal(passphrase)
    }

    pub fn open(bytes: &[u8], passphrase: &str) -> Result<Self> {
        let v = Vault::open(bytes, passphrase).map_err(|e| CoreError::Bundle(e.to_string()))?;
        let raw = v
            .get("bundle")
            .ok_or_else(|| CoreError::Bundle("no bundle entry".into()))?;
        let bundle: IdentityBundle =
            serde_json::from_str(raw).map_err(|e| CoreError::Bundle(e.to_string()))?;
        bundle.validate()?;
        Ok(bundle)
    }
}

/// Vault key for an account's E2EE identity bundle under a profile prefix
/// (see `ServerProfile::vault_prefix` / `account_key`).
pub fn identity_vault_key(profile_prefix: &str, username: &str) -> String {
    format!("{profile_prefix}account/{username}/identity-bundle")
}

/// Transactional import into the vault: validate, write under a temp key,
/// verify the read-back parses and matches, then commit to the real key.
/// On any failure the previous identity (if any) is left untouched.
pub fn import_into_vault(
    vault: &mut Vault,
    profile_prefix: &str,
    bundle: &IdentityBundle,
) -> Result<String> {
    bundle.validate()?;
    let username = bundle.username.trim().to_lowercase();
    let key = identity_vault_key(profile_prefix, &username);
    let tmp_key = format!("{key}.tmp-import");
    let raw = serde_json::to_string(bundle).map_err(|e| CoreError::Bundle(e.to_string()))?;
    vault.set(&tmp_key, &raw);
    let read_back = vault
        .get(&tmp_key)
        .ok_or_else(|| CoreError::Bundle("import read-back missing".into()))?
        .to_string();
    let parsed: IdentityBundle = serde_json::from_str(&read_back)
        .map_err(|e| CoreError::Bundle(format!("import read-back parse: {e}")))?;
    if parsed.validate().is_err() || parsed.username.trim().to_lowercase() != username {
        vault.remove(&tmp_key);
        return Err(CoreError::Bundle("import read-back mismatch".into()));
    }
    vault.set(&key, &read_back);
    vault.remove(&tmp_key);
    Ok(key)
}

/// Read a previously imported bundle back out of the vault.
pub fn export_from_vault(
    vault: &Vault,
    profile_prefix: &str,
    username: &str,
) -> Result<Option<IdentityBundle>> {
    let key = identity_vault_key(profile_prefix, &username.trim().to_lowercase());
    match vault.get(&key) {
        None => Ok(None),
        Some(raw) => {
            let bundle: IdentityBundle =
                serde_json::from_str(raw).map_err(|e| CoreError::Bundle(e.to_string()))?;
            bundle.validate()?;
            Ok(Some(bundle))
        }
    }
}

/// Real safety number: grouped hex of SHA-256 over both public keys
/// (x||y, sorted), replacing the shipped username-hash placeholder.
pub fn safety_number(a: &serde_json::Value, b: &serde_json::Value) -> Result<String> {
    let coords = |j: &serde_json::Value| -> Result<String> {
        validate_ecdh_jwk(j, false)?;
        Ok(format!(
            "{}.{}",
            j["x"].as_str().unwrap(),
            j["y"].as_str().unwrap()
        ))
    };
    let (mut x, mut y) = (coords(a)?, coords(b)?);
    if x > y {
        std::mem::swap(&mut x, &mut y);
    }
    let digest = Sha256::digest(format!("nyx-safety-v1|{x}|{y}").as_bytes());
    let hex = digest
        .iter()
        .map(|b| format!("{b:02x}"))
        .collect::<String>();
    Ok(hex
        .as_bytes()
        .chunks(8)
        .map(|c| std::str::from_utf8(c).unwrap().to_string())
        .collect::<Vec<_>>()
        .join(" "))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn jwk(private: bool) -> serde_json::Value {
        let mut v = serde_json::json!({
            "kty": "EC", "crv": "P-256",
            "x": "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA",
            "y": "BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB"
        });
        if private {
            v["d"] = serde_json::json!("CCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCC");
        }
        v
    }

    #[test]
    fn bundle_roundtrip_and_validation() {
        let b = IdentityBundle {
            format: "nyxkey1".into(),
            username: "mahdi".into(),
            relay_hint: Some("https://example.com/nyx".into()),
            created_at_ms: 1,
            private_jwk: jwk(true),
            public_jwk: jwk(false),
        };
        let sealed = b.seal("passphrase-long").unwrap();
        let opened = IdentityBundle::open(&sealed, "passphrase-long").unwrap();
        assert_eq!(opened.username, "mahdi");
        assert!(IdentityBundle::open(&sealed, "nope").is_err());
        let mut bad = b.clone();
        bad.public_jwk["x"] = serde_json::json!("DDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDD");
        assert!(bad.validate().is_err());
    }

    #[test]
    fn transactional_import_and_export() {
        let b = IdentityBundle {
            format: "nyxkey1".into(),
            username: "Mahdi".into(),
            relay_hint: None,
            created_at_ms: 2,
            private_jwk: jwk(true),
            public_jwk: jwk(false),
        };
        let mut v = Vault::new();
        let key = import_into_vault(&mut v, "profile/a/", &b).unwrap();
        assert_eq!(key, "profile/a/account/mahdi/identity-bundle");
        assert!(v.get(&format!("{key}.tmp-import")).is_none());
        let out = export_from_vault(&v, "profile/a/", "mahdi")
            .unwrap()
            .unwrap();
        assert_eq!(out.username, "Mahdi");
        // Other profile namespace stays empty (isolation).
        assert!(export_from_vault(&v, "profile/b/", "mahdi")
            .unwrap()
            .is_none());
        // Invalid bundle leaves the previous identity untouched.
        let mut bad = b.clone();
        bad.public_jwk["x"] = serde_json::json!("DDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDD");
        assert!(import_into_vault(&mut v, "profile/a/", &bad).is_err());
        assert!(export_from_vault(&v, "profile/a/", "mahdi")
            .unwrap()
            .is_some());
    }

    #[test]
    fn safety_number_is_symmetric_and_key_bound() {
        let a = jwk(false);
        let mut b = jwk(false);
        b["x"] = serde_json::json!("EEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEE");
        assert_eq!(
            safety_number(&a, &b).unwrap(),
            safety_number(&b, &a).unwrap()
        );
        assert_ne!(
            safety_number(&a, &b).unwrap(),
            safety_number(&a, &a).unwrap()
        );
    }
}
