import test from "node:test";
import assert from "node:assert/strict";
import { parseNyxid, decryptNyxid } from "../src/lib/identity-file.js";

// Build a .nyxid container exactly as public/identity.html NYXID.encrypt
// does (PBKDF2 iters = clamp(ops*100000), AES-GCM iv = nonce[0:12],
// AAD = header[0:58]) and verify the shell decryptor reads it back.
async function buildNyxid(payload, password, ops = 2) {
  const subtle = globalThis.crypto.subtle;
  const salt = globalThis.crypto.getRandomValues(new Uint8Array(16));
  const nonce = globalThis.crypto.getRandomValues(new Uint8Array(24));
  const header = (ctLen) => {
    const buf = new Uint8Array(62);
    buf.set(new TextEncoder().encode("NYXID01\n"), 0);
    const dv = new DataView(buf.buffer);
    dv.setUint8(8, 1);
    dv.setUint32(9, ops);
    dv.setUint32(13, 65536);
    buf.set(salt, 17);
    dv.setUint8(33, 1);
    buf.set(nonce, 34);
    dv.setUint32(58, ctLen);
    return buf;
  };
  const iterations = Math.max(100000, Math.min(600000, ops * 100000));
  const base = await subtle.importKey(
    "raw", new TextEncoder().encode(password), "PBKDF2", false, ["deriveBits"]);
  const bits = await subtle.deriveBits(
    { name: "PBKDF2", salt, iterations, hash: "SHA-256" }, base, 256);
  const key = await subtle.importKey("raw", bits, { name: "AES-GCM" }, false, ["encrypt"]);
  const pt = new TextEncoder().encode(JSON.stringify({ v: 1, ...payload }));
  const ct = new Uint8Array(await subtle.encrypt(
    { name: "AES-GCM", iv: nonce.slice(0, 12), additionalData: header(0).slice(0, 58), tagLength: 128 },
    key, pt));
  const out = new Uint8Array(62 + ct.length);
  out.set(header(ct.length), 0);
  out.set(ct, 62);
  return out;
}

test("nyxid decrypt roundtrip matches identity.html format", async () => {
  const bytes = await buildNyxid(
    { username: "mahdi", displayName: "Mahdi", kid: "abc" }, "correct horse battery");
  const parsed = parseNyxid(bytes);
  assert.equal(parsed.ops, 2);
  const payload = await decryptNyxid(bytes, "correct horse battery");
  assert.equal(payload.username, "mahdi");
  assert.equal(payload.kid, "abc");
});

test("nyxid wrong password and tampering are rejected", async () => {
  const bytes = await buildNyxid({ username: "mahdi" }, "right-password");
  await assert.rejects(() => decryptNyxid(bytes, "wrong-password"), /Unable to unlock/);
  const tampered = bytes.slice();
  tampered[tampered.length - 1] ^= 1;
  await assert.rejects(() => decryptNyxid(tampered, "right-password"), /Unable to unlock/);
});

test("nyxid parser rejects malformed containers", () => {
  assert.throws(() => parseNyxid(new Uint8Array(10)), /truncated/);
  assert.throws(() => parseNyxid(new Uint8Array(100)), /not a NYXID/);
});
