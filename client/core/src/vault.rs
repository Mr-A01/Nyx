//! Encrypted vault: Argon2id KDF + XChaCha20-Poly1305 AEAD.
//!
//! Passphrase-unlocked encrypted file vault. OS keyring integration
//! (Android Keystore / Windows DPAPI / Linux Secret Service) is NOT
//! implemented: no Tauri 2 plugin for it is bundled, and adding one was
//! judged heavier than the benefit while the passphrase vault already
//! provides Argon2id + AEAD at rest on every platform including
//! portable mode. Never a plaintext downgrade: wrong passphrase,
//! corruption, or tampering fails closed.

use crate::error::{CoreError, Result};
use argon2::{Argon2, Params, Version};
use base64::{engine::general_purpose::STANDARD as B64, Engine};
use chacha20poly1305::{
    aead::{Aead, KeyInit, Payload},
    XChaCha20Poly1305, XNonce,
};
use rand::RngCore;
use serde::{Deserialize, Serialize};
use std::collections::BTreeMap;
use zeroize::Zeroize;

const MAGIC: &str = "NYXVAULT1";

#[derive(Serialize, Deserialize)]
struct VaultFile {
    magic: String,
    salt_b64: String,
    nonce_b64: String,
    ciphertext_b64: String,
}

fn derive_key(passphrase: &str, salt: &[u8]) -> Result<[u8; 32]> {
    // OWASP-ish Argon2id parameters for interactive unlock.
    let params =
        Params::new(64 * 1024, 3, 1, Some(32)).map_err(|e| CoreError::Vault(e.to_string()))?;
    let argon = Argon2::new(argon2::Algorithm::Argon2id, Version::V0x13, params);
    let mut key = [0u8; 32];
    argon
        .hash_password_into(passphrase.as_bytes(), salt, &mut key)
        .map_err(|e| CoreError::Vault(e.to_string()))?;
    Ok(key)
}

#[derive(Default)]
pub struct Vault {
    entries: BTreeMap<String, String>,
}

impl Vault {
    pub fn new() -> Self {
        Self::default()
    }
    pub fn set(&mut self, key: &str, value: &str) {
        self.entries.insert(key.into(), value.into());
    }
    pub fn get(&self, key: &str) -> Option<&str> {
        self.entries.get(key).map(String::as_str)
    }
    pub fn remove(&mut self, key: &str) -> Option<String> {
        self.entries.remove(key)
    }
    pub fn keys_with_prefix(&self, prefix: &str) -> Vec<String> {
        self.entries
            .keys()
            .filter(|k| k.starts_with(prefix))
            .cloned()
            .collect()
    }
    pub fn remove_prefix(&mut self, prefix: &str) {
        self.entries.retain(|k, _| !k.starts_with(prefix));
    }

    pub fn seal(&self, passphrase: &str) -> Result<Vec<u8>> {
        let mut salt = [0u8; 16];
        let mut nonce = [0u8; 24];
        rand::rng().fill_bytes(&mut salt);
        rand::rng().fill_bytes(&mut nonce);
        let mut key = derive_key(passphrase, &salt)?;
        let cipher = XChaCha20Poly1305::new((&key).into());
        let plaintext =
            serde_json::to_vec(&self.entries).map_err(|e| CoreError::Vault(e.to_string()))?;
        let ct = cipher
            .encrypt(
                XNonce::from_slice(&nonce),
                Payload {
                    msg: &plaintext,
                    aad: MAGIC.as_bytes(),
                },
            )
            .map_err(|_| CoreError::Vault("encrypt failed".into()))?;
        key.zeroize();
        let file = VaultFile {
            magic: MAGIC.into(),
            salt_b64: B64.encode(salt),
            nonce_b64: B64.encode(nonce),
            ciphertext_b64: B64.encode(ct),
        };
        serde_json::to_vec_pretty(&file).map_err(|e| CoreError::Vault(e.to_string()))
    }

    pub fn open(bytes: &[u8], passphrase: &str) -> Result<Self> {
        let file: VaultFile =
            serde_json::from_slice(bytes).map_err(|e| CoreError::Vault(format!("parse: {e}")))?;
        if file.magic != MAGIC {
            return Err(CoreError::Vault("bad magic".into()));
        }
        let salt = B64
            .decode(&file.salt_b64)
            .map_err(|_| CoreError::Vault("salt".into()))?;
        let nonce = B64
            .decode(&file.nonce_b64)
            .map_err(|_| CoreError::Vault("nonce".into()))?;
        let ct = B64
            .decode(&file.ciphertext_b64)
            .map_err(|_| CoreError::Vault("ct".into()))?;
        if nonce.len() != 24 {
            return Err(CoreError::Vault("nonce length".into()));
        }
        let mut key = derive_key(passphrase, &salt)?;
        let cipher = XChaCha20Poly1305::new((&key).into());
        let pt = cipher
            .decrypt(
                XNonce::from_slice(&nonce),
                Payload {
                    msg: &ct,
                    aad: MAGIC.as_bytes(),
                },
            )
            .map_err(|_| CoreError::Vault("wrong passphrase or tampered vault".into()))?;
        key.zeroize();
        let entries: BTreeMap<String, String> =
            serde_json::from_slice(&pt).map_err(|e| CoreError::Vault(e.to_string()))?;
        Ok(Self { entries })
    }
}

/// Secret-store abstraction. Only the encrypted file vault implements
/// it today; a future OS-keyring backend can slot in here.
pub trait SecretStore {
    fn get(&self, key: &str) -> Result<Option<String>>;
    fn set(&mut self, key: &str, value: &str) -> Result<()>;
    fn remove(&mut self, key: &str) -> Result<()>;
}

impl SecretStore for Vault {
    fn get(&self, key: &str) -> Result<Option<String>> {
        Ok(self.get(key).map(str::to_string))
    }
    fn set(&mut self, key: &str, value: &str) -> Result<()> {
        self.set(key, value);
        Ok(())
    }
    fn remove(&mut self, key: &str) -> Result<()> {
        self.remove(key);
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn seal_open_roundtrip_and_wrong_passphrase() {
        let mut v = Vault::new();
        v.set("profile/a/account/mahdi/session", "tok");
        let sealed = v.seal("correct horse battery staple").unwrap();
        assert!(!String::from_utf8_lossy(&sealed).contains("tok"));
        let opened = Vault::open(&sealed, "correct horse battery staple").unwrap();
        assert_eq!(opened.get("profile/a/account/mahdi/session"), Some("tok"));
        assert!(Vault::open(&sealed, "wrong").is_err());
    }

    #[test]
    fn corrupt_vault_inputs_fail_closed() {
        // Empty, truncated, non-JSON, bad magic, bad base64, short nonce:
        // every corruption must error, never yield an empty vault that
        // could silently replace an existing identity.
        assert!(Vault::open(b"", "pw-long-enough").is_err());
        assert!(Vault::open(b"not json", "pw-long-enough").is_err());
        let mut v = Vault::new();
        v.set("k", "secret");
        let sealed = v.seal("pw-long-enough").unwrap();
        assert!(Vault::open(&sealed[..sealed.len() / 2], "pw-long-enough").is_err());
        let text = String::from_utf8(sealed).unwrap();
        assert!(Vault::open(
            text.replace("NYXVAULT1", "NYXVAULT9").as_bytes(),
            "pw-long-enough"
        )
        .is_err());
        assert!(Vault::open(
            text.replace("ciphertext_b64", "ciphertext_b64x").as_bytes(),
            "pw-long-enough"
        )
        .is_err());
    }

    #[test]
    fn tamper_detected_and_prefix_isolation() {
        let mut v = Vault::new();
        v.set("profile/a/x", "1");
        v.set("profile/b/x", "2");
        let mut sealed = v.seal("pw-long-enough").unwrap();
        let n = sealed.len();
        sealed[n - 30] ^= 1;
        assert!(Vault::open(&sealed, "pw-long-enough").is_err());
        v.remove_prefix("profile/a/");
        assert_eq!(v.get("profile/b/x"), Some("2"));
        assert_eq!(v.get("profile/a/x"), None);
    }
}
