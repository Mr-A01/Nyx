// JS mirror of core relay validation for instant UI feedback.
// Rust re-validates everything; this never authorises anything by itself.
export function validateRelayUrl(input, allowPrivate = false) {
  const trimmed = String(input ?? "").trim();
  if (!trimmed) return { ok: false, error: "empty" };
  let url;
  try { url = new URL(trimmed); } catch { return { ok: false, error: "parse failed" }; }
  if (url.username || url.password) return { ok: false, error: "credentials in URL not allowed" };
  if (url.search || url.hash) return { ok: false, error: "query/fragment in base not allowed" };
  const host = url.hostname.toLowerCase();
  const priv = host === "localhost" || host.endsWith(".local") || host.endsWith(".lan")
    || /^10\./.test(host) || /^192\.168\./.test(host) || /^172\.(1[6-9]|2\d|3[01])\./.test(host)
    || /^127\./.test(host) || host === "::1" || host.startsWith("fe80:") || host.startsWith("fc") || host.startsWith("fd");
  if (priv && !allowPrivate) return { ok: false, error: "private relay requires explicit opt-in", needsPrivateOptIn: true };
  if (url.protocol === "http:") {
    if (!(priv && allowPrivate)) return { ok: false, error: "http only for opted-in private/LAN relays" };
  } else if (url.protocol !== "https:") {
    return { ok: false, error: "https required" };
  }
  const path = url.pathname.replace(/\/+$/, "");
  if (path.split("/").some((s) => s === ".." || s === ".")) return { ok: false, error: "dot segments not allowed" };
  const base = `${url.protocol}//${url.host}${path}`;
  return { ok: true, base, private: priv };
}

export const RELEASE_ASSETS = [
  "NYX-Setup-x64.exe", "NYX-x64.msi", "NYX-Portable-x64.zip",
  "NYX-x86_64.AppImage", "NYX-amd64.deb", "nyx-client-x86_64.pkg.tar.zst",
  "NYX-Linux-Portable-x86_64.zip",
  "NYX-Universal.apk", "NYX-arm64-v8a.apk", "NYX-armeabi-v7a.apk",
  "NYX-x86_64.apk", "NYX.aab",
];
