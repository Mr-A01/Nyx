# Troubleshooting

- **Server test fails / incompatible protocol:** the relay must answer
  `GET /api/v3/health` with `protocol: 3`. Try the address with and without
  the `/nyx` suffix; the client probes both.
- **Private/LAN server refused:** tick the private-server option when adding
  it; http is only allowed for opted-in private relays.
- **Android update fails to install:** if the installed build is v0.1.0
  (one-off ephemeral key), uninstall it first; fixed-key builds update
  in place (see ANDROID.md).
- **Windows SmartScreen warning:** installers are unsigned for now.
- **Portable build won't start (Windows):** install the WebView2 Evergreen
  Runtime. **Linux:** install `webkit2gtk-4.1` and `gtk3`.
