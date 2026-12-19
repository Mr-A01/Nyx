#!/usr/bin/env node
// Assert a directory contains exactly the 12 commissioned release assets.
import { readdirSync } from "node:fs";
import { RELEASE_ASSETS } from "../src/lib/relay-url.js";

const dir = process.argv[2];
if (!dir) { console.error("usage: validate-release.mjs <dir>"); process.exit(2); }
const present = new Set(readdirSync(dir));
const missing = RELEASE_ASSETS.filter((a) => !present.has(a));
const extra = [...present].filter((a) => !RELEASE_ASSETS.includes(a));
if (missing.length) console.error("MISSING:", missing.join(", "));
if (extra.length) console.error("EXTRA (not commissioned):", extra.join(", "));
if (missing.length || extra.length) process.exit(1);
console.log(`OK: exactly ${RELEASE_ASSETS.length} release assets in ${dir}`);
