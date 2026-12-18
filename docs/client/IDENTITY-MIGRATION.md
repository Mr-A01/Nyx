# Identity migration

Existing web identities keep their ECDH P-256 keypair — keys are never
regenerated silently and the wire format is unchanged.

1. In the web client (identity page), export a `.nyxkey` bundle: the private
   + public JWK encrypted with a passphrase you choose (Argon2id +
   XChaCha20-Poly1305). The old `.nyxid` file does not contain E2EE keys.
2. In NYX Client, import the bundle. Import is transactional: decrypt,
   validate the JWK pair, write to the vault under a temporary key, verify
   read-back, then commit. A failed import leaves the previous identity
   untouched.
3. Only after import does the client offer to publish the public key.

If the web browser storage is already gone and no bundle was exported, the
old identity and its encrypted history are unrecoverable; creating a new key
warns before overwriting the server's key slot.
