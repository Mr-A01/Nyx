// E2EE wire-compatibility tests (AUDIT §4/§8.2).
// Independent re-implementation of the shipped formats so a drift in
// public/client.html breaks here:
//   e2ee2: base64(iv12 || AES-256-GCM ct), key = ECDH P-256 deriveKey
//          directly to AES-GCM-256 (no KDF/AAD — legacy format, preserved).
//   e2ee3: per-message AES key, wrapped per recipient with the same ECDH
//          derivation (|wk:uid:base64(iv12||ct)).
// Frozen vector keys below are test-only, generated for this file.
import test from "node:test";
import assert from "node:assert/strict";

const subtle = crypto.subtle;
const b64 = (buf) => Buffer.from(buf).toString("base64");
const unb64 = (s) => new Uint8Array(Buffer.from(s, "base64"));

const VECTOR = {
  aPub: { kty: "EC", crv: "P-256", x: "JOD9b-8o0fhRywa9cwiPwsfE4-aZAi-FLj6HXB5niJM", y: "lDEm5qDwnGRrqT7_EAz7UATaGoBgV8waKY_fUBjy_pU" },
  aPriv: { kty: "EC", crv: "P-256", x: "JOD9b-8o0fhRywa9cwiPwsfE4-aZAi-FLj6HXB5niJM", y: "lDEm5qDwnGRrqT7_EAz7UATaGoBgV8waKY_fUBjy_pU", d: "0paeIJHo9aoVCneXQw-BbNm4Q-ez50iuESpdXLoLD1k" },
  bPub: { kty: "EC", crv: "P-256", x: "IxygI9R6I2Rn00dFGc558QZSeN0ImsJ0PB8UESPL1I8", y: "TWwdwM7_ESlhxj6LJ-mCbX3rWKZ-XKWpMoZE0sGNBdY" },
  bPriv: { kty: "EC", crv: "P-256", x: "IxygI9R6I2Rn00dFGc558QZSeN0ImsJ0PB8UESPL1I8", y: "TWwdwM7_ESlhxj6LJ-mCbX3rWKZ-XKWpMoZE0sGNBdY", d: "SLx_ox6LAG5wAQRvZ-FFNFKrZC5IksJ9FAnbov9uYAg" },
  ciphertext: "e2ee2:AQIDBAUGBwgJCgsMIcYZEdAwLPLrhIkuDJCiMQSJ+SXCHQEVMvX1LxTr06OsNg==",
  plaintext: "nyx-e2ee-vector-v1",
};

async function identity() {
  const pair = await subtle.generateKey(
    { name: "ECDH", namedCurve: "P-256" }, true, ["deriveBits", "deriveKey"]);
  return {
    pair,
    pubJwk: await subtle.exportKey("jwk", pair.publicKey),
    privJwk: await subtle.exportKey("jwk", pair.privateKey),
  };
}
const importPub = (jwk) => subtle.importKey("jwk", jwk,
  { name: "ECDH", namedCurve: "P-256" }, true, []);
const importPriv = (jwk) => subtle.importKey("jwk", jwk,
  { name: "ECDH", namedCurve: "P-256" }, false, ["deriveBits", "deriveKey"]);
async function dmKey(myPriv, peerPubJwk, usages) {
  return subtle.deriveKey(
    { name: "ECDH", public: await importPub(peerPubJwk) }, myPriv,
    { name: "AES-GCM", length: 256 }, false, usages);
}
async function encryptDm(myPriv, peerPubJwk, text) {
  const key = await dmKey(myPriv, peerPubJwk, ["encrypt"]);
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const ct = await subtle.encrypt({ name: "AES-GCM", iv }, key,
    new TextEncoder().encode(text));
  const buf = new Uint8Array(12 + ct.byteLength);
  buf.set(iv); buf.set(new Uint8Array(ct), 12);
  return "e2ee2:" + b64(buf);
}
async function decryptDm(myPriv, peerPubJwk, ciphertext) {
  assert.ok(ciphertext.startsWith("e2ee2:"));
  const buf = unb64(ciphertext.slice(6));
  const key = await dmKey(myPriv, peerPubJwk, ["decrypt"]);
  const pt = await subtle.decrypt(
    { name: "AES-GCM", iv: buf.slice(0, 12) }, key, buf.slice(12));
  return new TextDecoder().decode(pt);
}

test("frozen e2ee2 vector decrypts for both parties", async () => {
  const bPriv = await importPriv(VECTOR.bPriv);
  const aPriv = await importPriv(VECTOR.aPriv);
  assert.equal(await decryptDm(bPriv, VECTOR.aPub, VECTOR.ciphertext),
    VECTOR.plaintext);
  assert.equal(await decryptDm(aPriv, VECTOR.bPub, VECTOR.ciphertext),
    VECTOR.plaintext);
});

test("two independent identities roundtrip both directions", async () => {
  const alice = await identity();
  const bob = await identity();
  const ct1 = await encryptDm(alice.pair.privateKey, bob.pubJwk, "salam bob");
  assert.equal(await decryptDm(bob.pair.privateKey, alice.pubJwk, ct1),
    "salam bob");
  const ct2 = await encryptDm(bob.pair.privateKey, alice.pubJwk, "salam alice");
  assert.equal(await decryptDm(alice.pair.privateKey, bob.pubJwk, ct2),
    "salam alice");
  assert.ok(!ct1.includes("salam"), "ciphertext must not contain plaintext");
});

test("wrong key is rejected (AES-GCM tag)", async () => {
  const alice = await identity();
  const bob = await identity();
  const eve = await identity();
  const ct = await encryptDm(alice.pair.privateKey, bob.pubJwk, "secret");
  await assert.rejects(decryptDm(eve.pair.privateKey, alice.pubJwk, ct));
  await assert.rejects(decryptDm(bob.pair.privateKey, eve.pubJwk, ct));
});

test("identity JWK export/import roundtrip preserves decryption (migration)", async () => {
  const alice = await identity();
  const bob = await identity();
  const ct = await encryptDm(alice.pair.privateKey, bob.pubJwk, "before move");
  // Simulate .nyxkey migration: only JWK JSON survives the move.
  const movedPriv = await importPriv(JSON.parse(JSON.stringify(bob.privJwk)));
  assert.equal(await decryptDm(movedPriv, alice.pubJwk, ct), "before move");
});

test("e2ee3 group wrap: recipient unwraps, outsider cannot", async () => {
  const sender = await identity();
  const member = await identity();
  const outsider = await identity();
  const msgKey = await subtle.generateKey(
    { name: "AES-GCM", length: 256 }, true, ["encrypt", "decrypt"]);
  const raw = await subtle.exportKey("raw", msgKey);
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const ct = await subtle.encrypt({ name: "AES-GCM", iv }, msgKey,
    new TextEncoder().encode("group hello"));
  const buf = new Uint8Array(12 + ct.byteLength);
  buf.set(iv); buf.set(new Uint8Array(ct), 12);
  const wrapKey = await dmKey(sender.pair.privateKey, member.pubJwk, ["encrypt"]);
  const ivw = crypto.getRandomValues(new Uint8Array(12));
  const ctw = await subtle.encrypt({ name: "AES-GCM", iv: ivw }, wrapKey, raw);
  const bufw = new Uint8Array(12 + ctw.byteLength);
  bufw.set(ivw); bufw.set(new Uint8Array(ctw), 12);
  const wire = `e2ee3:${b64(buf)}|wk:member:${b64(bufw)}`;

  const [, wrapPart] = wire.split("|wk:");
  const wrapped = unb64(wrapPart.split(":").slice(1).join(":"));
  const unwrapKey = await dmKey(member.pair.privateKey, sender.pubJwk, ["decrypt"]);
  const rawOut = await subtle.decrypt(
    { name: "AES-GCM", iv: wrapped.slice(0, 12) }, unwrapKey, wrapped.slice(12));
  const keyOut = await subtle.importKey("raw", rawOut,
    { name: "AES-GCM" }, false, ["decrypt"]);
  const main = unb64(wire.split("|")[0].slice(6));
  const pt = await subtle.decrypt(
    { name: "AES-GCM", iv: main.slice(0, 12) }, keyOut, main.slice(12));
  assert.equal(new TextDecoder().decode(pt), "group hello");

  const badKey = await dmKey(outsider.pair.privateKey, sender.pubJwk, ["decrypt"]);
  await assert.rejects(subtle.decrypt(
    { name: "AES-GCM", iv: wrapped.slice(0, 12) }, badKey, wrapped.slice(12)));
});

// e2ee_file_meta v2: per-file AES key wrapped per recipient with the same
// ECDH derivation as e2ee3 |wk: (wraps[uid] = b64(iv12||ct)); meta carries
// {e2ee_file, v:2, alg, iv, sender, wraps} and NO raw key. v1 meta
// ({key, iv}) remains readable.
async function wrapRawKey(senderPriv, recipientPubJwk, raw) {
  const wrapKey = await dmKey(senderPriv, recipientPubJwk, ["encrypt"]);
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const ct = await subtle.encrypt({ name: "AES-GCM", iv }, wrapKey, raw);
  const buf = new Uint8Array(12 + ct.byteLength);
  buf.set(iv); buf.set(new Uint8Array(ct), 12);
  return b64(buf);
}
async function unwrapRawKey(myPriv, senderPubJwk, blob) {
  const wrapKey = await dmKey(myPriv, senderPubJwk, ["decrypt"]);
  const buf = unb64(blob);
  return new Uint8Array(await subtle.decrypt(
    { name: "AES-GCM", iv: buf.slice(0, 12) }, wrapKey, buf.slice(12)));
}

test("e2ee_file_meta v2: recipient unwraps and opens blob, relay/outsider cannot", async () => {
  const alice = await identity();
  const bob = await identity();
  const eve = await identity();
  const fileKey = crypto.getRandomValues(new Uint8Array(32));
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const aes = await subtle.importKey("raw", fileKey, { name: "AES-GCM" }, false, ["encrypt", "decrypt"]);
  const blobCt = await subtle.encrypt({ name: "AES-GCM", iv }, aes,
    new TextEncoder().encode("sealed file bytes"));
  const meta = {
    e2ee_file: true, v: 2, alg: "AES-GCM-256", iv: b64(iv), sender: "alice",
    wraps: {
      bob: await wrapRawKey(alice.pair.privateKey, bob.pubJwk, fileKey),
      alice: await wrapRawKey(alice.pair.privateKey, alice.pubJwk, fileKey),
    },
  };
  assert.ok(!("key" in meta), "v2 meta must not carry the raw file key");
  assert.ok(!JSON.stringify(meta).includes(b64(fileKey)),
    "raw file key must not appear anywhere in v2 meta");
  // Bob unwraps with ECDH(bobPriv, alicePub) and opens the blob.
  const bobRaw = await unwrapRawKey(bob.pair.privateKey, alice.pubJwk, meta.wraps.bob);
  assert.deepEqual(bobRaw, fileKey);
  const bobAes = await subtle.importKey("raw", bobRaw, { name: "AES-GCM" }, false, ["decrypt"]);
  const pt = await subtle.decrypt({ name: "AES-GCM", iv: unb64(meta.iv) }, bobAes, blobCt);
  assert.equal(new TextDecoder().decode(pt), "sealed file bytes");
  // Alice opens her own wrap; Eve (outsider / relay holding only meta) cannot.
  assert.deepEqual(
    await unwrapRawKey(alice.pair.privateKey, alice.pubJwk, meta.wraps.alice), fileKey);
  await assert.rejects(unwrapRawKey(eve.pair.privateKey, alice.pubJwk, meta.wraps.bob));
  // Spoofed sender hint fails the GCM tag.
  await assert.rejects(unwrapRawKey(bob.pair.privateKey, eve.pubJwk, meta.wraps.bob));
});

test("client.html send path wraps file keys and surfaces keyless members", async () => {
  const { readFile } = await import("node:fs/promises");
  const src = await readFile(new URL("../../public/client.html", import.meta.url), "utf8");
  assert.ok(src.includes("E2EE.wrapRawKey(id, raw)"),
    "sendMessage must wrap the raw file key per recipient");
  assert.ok(src.includes("v: 2, alg: meta.alg"),
    "sendMessage must emit e2ee_file_meta v2");
  assert.ok(!src.includes("e2ee_file_meta: a.e2ee_file_meta || a.e2eeFileMeta || null"),
    "raw e2ee_file_meta must not be copied verbatim into the send payload");
  assert.ok(src.includes("attachment_not_sealed"),
    "unsealed attachment in E2EE conversation must fail closed");
  assert.ok(src.includes("members_without_keys") && src.includes("missingMembers.push(mid)"),
    "keyless group members must be collected and surfaced, not silently skipped");
  assert.ok(src.includes("group_members_unknown"),
    "unknown group membership must fail closed");
  assert.ok(src.includes("Only public conversations may use it"),
    "server scheduling must be public-conversation only");
});
