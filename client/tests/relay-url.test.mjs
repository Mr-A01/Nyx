import test from "node:test";
import assert from "node:assert/strict";
import { validateRelayUrl, RELEASE_ASSETS } from "../src/lib/relay-url.js";

test("accepts https relay with /nyx path", () => {
  assert.deepEqual(validateRelayUrl("https://example.com/nyx/"),
    { ok: true, base: "https://example.com/nyx", private: false });
});
test("rejects http public and credentials", () => {
  assert.equal(validateRelayUrl("http://example.com").ok, false);
  assert.equal(validateRelayUrl("https://u:p@example.com").ok, false);
});
test("private requires opt-in", () => {
  assert.equal(validateRelayUrl("http://192.168.1.5:8080/nyx").needsPrivateOptIn, true);
  assert.equal(validateRelayUrl("http://192.168.1.5:8080/nyx", true).ok, true);
});
test("release asset matrix is exactly 12", () => {
  assert.equal(RELEASE_ASSETS.length, 12);
  assert.equal(new Set(RELEASE_ASSETS).size, 12);
});
