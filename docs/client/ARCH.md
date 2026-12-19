# Arch Linux

Install the release package:

```bash
sudo pacman -U nyx-client-x86_64.pkg.tar.zst
```

It is a real pacman package built with `makepkg` in an Arch container in CI
(not Tauri's AUR source archive), validated with `pacman -U` and `namcap`.
`client/packaging/arch/PKGBUILD` and `.SRCINFO` are kept suitable for future
AUR publication. Dependencies: `webkit2gtk-4.1`, `gtk3`.
