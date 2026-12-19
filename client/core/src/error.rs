use thiserror::Error;

pub type Result<T> = std::result::Result<T, CoreError>;

#[derive(Debug, Error)]
pub enum CoreError {
    #[error("invalid relay URL: {0}")]
    InvalidRelay(String),
    #[error("relay requires explicit private-network opt-in: {0}")]
    PrivateRelayNotAllowed(String),
    #[error("request not allowed: {0}")]
    RequestNotAllowed(String),
    #[error("profile not found: {0}")]
    ProfileNotFound(String),
    #[error("vault error: {0}")]
    Vault(String),
    #[error("identity bundle error: {0}")]
    Bundle(String),
    #[error("io error: {0}")]
    Io(String),
}
