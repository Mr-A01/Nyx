// .nyxid container decryption (identity metadata backup).
//
// Format v1 (public/identity.html NYXID): 62-byte header, PBKDF2-HMAC-
// SHA256 with iterations = clamp(ops * 100000, 100000, 600000),
// AES-256-GCM with IV = nonce[0:12] and AAD = header[0:58]. The native
// build has no AES-GCM Rust crate, so decryption happens here with
// WebCrypto and only the validated metadata payload is passed to the
// Rust vault (import_identity_payload). The payload contains no E2EE
// key and no session token. Secrets are never logged.

export function parseNyxid(bytes) {
  const fail = (msg) => { throw new Error(msg); };
  if (!(bytes instanceof Uint8Array)) fail("Unable to read file.");
  if (bytes.length > 1024 * 1024) fail("Identity file exceeds the 1 MiB size limit.");
  if (bytes.length < 62 + 17) fail("Malformed identity file (truncated).");
  const magic = new TextEncoder().encode("NYXID01\n");
  for (let i = 0; i < 8; i++) {
    if (bytes[i] !== magic[i]) fail("Unsupported format — not a NYXID container.");
  }
  const dv = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  if (dv.getUint8(8) !== 1) fail(`Unsupported key-derivation id (${dv.getUint8(8)}).`);
  const ops = dv.getUint32(9);
  const memKiB = dv.getUint32(13);
  if (ops < 1 || ops > 32) fail("KDF parameters outside allowed bounds.");
  if (memKiB < 8192 || memKiB > 1048576) fail("KDF memory parameter outside allowed bounds.");
  if (dv.getUint8(33) !== 1) fail(`Unsupported encryption id (${dv.getUint8(33)}).`);
  const ctLen = dv.getUint32(58);
  if (ctLen < 1 || ctLen > 1024 * 1024) fail("Ciphertext length outside allowed bounds.");
  if (bytes.length !== 62 + ctLen) fail("Malformed identity file (length mismatch).");
  return {
    ops,
    memKiB,
    salt: bytes.slice(17, 33),
    nonce: bytes.slice(34, 58),
    ct: bytes.slice(62),
    aad: bytes.slice(0, 58),
  };
}

export async function decryptNyxid(bytes, password, subtle = globalThis.crypto?.subtle) {
  if (!subtle) throw new Error("WebCrypto unavailable");
  const c = parseNyxid(bytes);
  const iterations = Math.max(100000, Math.min(600000, (c.ops || 3) * 100000));
  const base = await subtle.importKey(
    "raw", new TextEncoder().encode(password), "PBKDF2", false, ["deriveBits"]);
  const bits = await subtle.deriveBits(
    { name: "PBKDF2", salt: c.salt, iterations, hash: "SHA-256" }, base, 256);
  const key = await subtle.importKey("raw", bits, { name: "AES-GCM" }, false, ["decrypt"]);
  let pt;
  try {
    pt = await subtle.decrypt(
      { name: "AES-GCM", iv: c.nonce.slice(0, 12), additionalData: c.aad, tagLength: 128 },
      key, c.ct);
  } catch (e) {
    // Wrong password or tampering — intentionally indistinguishable.
    throw new Error("Unable to unlock identity file (wrong password or corrupted file).");
  }
  let obj;
  try {
    obj = JSON.parse(new TextDecoder().decode(pt));
  } catch (e) {
    throw new Error("Unable to unlock identity file (wrong password or corrupted file).");
  }
  if (!obj || obj.v !== 1 || typeof obj.username !== "string"
      || !/^[a-z0-9_]{3,32}$/.test(obj.username)) {
    throw new Error("Unable to unlock identity file (wrong password or corrupted file).");
  }
  return obj;
}

export function bytesToB64(bytes) {
  let bin = "";
  const chunk = 0x8000;
  for (let i = 0; i < bytes.length; i += chunk) {
    bin += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
  }
  return btoa(bin);
}

export function b64ToBytes(b64) {
  const bin = atob(b64);
  const bytes = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
  return bytes;
}
