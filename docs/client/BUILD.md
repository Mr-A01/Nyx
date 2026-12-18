# Building from source

Prerequisites: Node 24, Rust 1.92+ (Tauri 2.13 MSRV), platform WebView deps
(Windows: WebView2 + MSVC; Linux: webkit2gtk-4.1, gtk3; Android: JDK 17,
Android SDK/NDK).

```bash
cd client
npm install
npm run stage
npm test
cargo test --manifest-path core/Cargo.toml
npm run tauri build
```

Authoritative builds run in GitHub Actions; see CI-CD.md.
