#!/usr/bin/env node
// client/VERSION is the single source; package.json, core, src-tauri and
// tauri.conf.json must agree. Relay VERSION is unrelated and untouched.
import { readFileSync } from "node:fs";
const root = new URL("..", import.meta.url).pathname;
const version = readFileSync(`${root}VERSION`, "utf8").trim();
if (!/^\d+\.\d+\.\d+$/.test(version)) { console.error(`VERSION not semver: ${version}`); process.exit(1); }
const checks = [
  ["package.json", JSON.parse(readFileSync(`${root}package.json`, "utf8")).version],
  ["src-tauri/tauri.conf.json", JSON.parse(readFileSync(`${root}src-tauri/tauri.conf.json`, "utf8")).version],
];
for (const [file, found] of checks) {
  if (found !== version) { console.error(`${file}: ${found} != VERSION ${version}`); process.exit(1); }
}
for (const file of ["core/Cargo.toml", "src-tauri/Cargo.toml"]) {
  const m = readFileSync(`${root}${file}`, "utf8").match(/^version = "([^"]+)"/m);
  if (!m || m[1] !== version) { console.error(`${file}: ${m?.[1]} != VERSION ${version}`); process.exit(1); }
}
console.log(`OK: client version ${version} consistent`);
