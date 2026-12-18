//! NYX client core logic, independent of Tauri so it can be unit-tested
//! everywhere (including Android/Windows CI without a WebView).

pub mod bundle;
pub mod error;
pub mod profile;
pub mod relay;
pub mod request;
pub mod selection;
pub mod session;
pub mod vault;

pub use error::{CoreError, Result};
