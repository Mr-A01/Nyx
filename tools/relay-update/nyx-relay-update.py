#!/usr/bin/env python3
"""Verified NYX relay updater (manual + Docker installs).

Trust model: the manifest is fetched over HTTPS from the official
MHDLabs/Nyx GitHub release; the artifact itself is only trusted after its
SHA-256 matches the manifest. No downgrade, no unverified execution,
backup before swap, atomic rename activation, rollback on health failure.
Stdlib only. See docs/deployment/RELAY-UPDATES.md.
"""
import argparse, hashlib, json, os, random, re, shlex, shutil, subprocess, sys
import tarfile, tempfile, time, urllib.request, urllib.parse
from pathlib import Path

SEMVER = re.compile(r"^(\d+)\.(\d+)\.(\d+)$")
SHA256 = re.compile(r"^[0-9a-f]{64}$")
MAX_MANIFEST = 1 << 20          # 1 MiB
MAX_ARTIFACT = 512 << 20        # 512 MiB

class UpdateError(Exception):
    pass

def parse_version(v):
    m = SEMVER.match(v or "")
    if not m:
        raise UpdateError(f"invalid version: {v!r}")
    return tuple(int(x) for x in m.groups())

def fetch(url, limit, allow_file=False):
    parsed = urllib.parse.urlparse(url)
    scheme = parsed.scheme
    if scheme == "https":
        if not url.startswith("https://") or not parsed.hostname or parsed.username:
            raise UpdateError(f"refusing malformed HTTPS URL: {url}")
        req = urllib.request.Request(url, headers={"User-Agent": "nyx-relay-update/1"})
        with urllib.request.urlopen(req, timeout=60) as r:
            if urllib.parse.urlparse(r.geturl()).scheme != "https":
                raise UpdateError("redirect downgraded from HTTPS")
            data = r.read(limit + 1)
    elif scheme == "file" and allow_file:  # tests / offline mirrors only
        data = Path(urllib.parse.urlparse(url).path).read_bytes()[: limit + 1]
    else:
        raise UpdateError(f"refusing non-HTTPS URL: {url}")
    if len(data) > limit:
        raise UpdateError(f"response exceeds {limit} bytes: {url}")
    return data

def load_manifest(url, allow_file=False):
    raw = fetch(url, MAX_MANIFEST, allow_file)
    try:
        m = json.loads(raw)
    except json.JSONDecodeError as e:
        raise UpdateError(f"manifest is not valid JSON: {e}")
    if m.get("schema") != 1:
        raise UpdateError(f"unsupported manifest schema: {m.get('schema')!r}")
    parse_version(m.get("version"))
    for key in ("channel", "released_at_utc", "artifacts"):
        if key not in m:
            raise UpdateError(f"manifest missing {key}")
    if not isinstance(m["artifacts"], dict) or not m["artifacts"]:
        raise UpdateError("manifest artifacts must be a non-empty object")
    for name, a in m["artifacts"].items():
        if not isinstance(a, dict) or not a.get("url"):
            raise UpdateError(f"artifact {name}: missing url")
        if not SHA256.match(a.get("sha256", "")):
            raise UpdateError(f"artifact {name}: sha256 missing/invalid")
    return m

def check_version(manifest, current, allow_downgrade=False):
    new, cur = parse_version(manifest["version"]), parse_version(current)
    if new == cur:
        return False  # already up to date
    if new < cur and not allow_downgrade:
        raise UpdateError(f"downgrade refused: {current} -> {manifest['version']} "
                          "(pass --allow-downgrade explicitly to override)")
    min_from = manifest.get("min_from_version")
    if min_from and cur < parse_version(min_from):
        raise UpdateError(f"upgrade path unsupported: current {current} < min_from {min_from}")
    return True

def safe_extract(tar_path, dest):
    dest = Path(dest).resolve()
    with tarfile.open(tar_path, "r:*") as tf:
        for member in tf.getmembers():
            target = (dest / member.name).resolve()
            if not str(target).startswith(str(dest) + os.sep) and target != dest:
                raise UpdateError(f"unsafe path in artifact: {member.name}")
            if member.isdir():
                target.mkdir(parents=True, exist_ok=True)
            elif member.isreg():
                target.parent.mkdir(parents=True, exist_ok=True)
                src = tf.extractfile(member)
                if src is None:
                    raise UpdateError(f"unreadable file in artifact: {member.name}")
                with src, open(target, "wb") as out:
                    shutil.copyfileobj(src, out)
            else:  # links, devices, fifos: never materialise
                raise UpdateError(f"unsupported entry in artifact: {member.name}")

def health_check(cmd, timeout=120):
    if not cmd:
        return True
    # Operator-supplied command, executed as argv (no shell): pipes and
    # redirection are intentionally unsupported.
    r = subprocess.run(shlex.split(cmd), timeout=timeout)
    return r.returncode == 0

def update_manual(manifest, artifact_name, install_dir, current,
                  allow_file=False, allow_downgrade=False, health_cmd=None,
                  dry_run=False):
    if not check_version(manifest, current, allow_downgrade):
        print(f"already at {current}; nothing to do")
        return 0
    art = manifest["artifacts"].get(artifact_name)
    if not art:
        raise UpdateError(f"manifest has no artifact {artifact_name!r}")
    install_dir = Path(install_dir).resolve()
    if dry_run:
        print(f"would update {current} -> {manifest['version']} from {art['url']}")
        return 0
    parent = install_dir.parent
    staging = Path(tempfile.mkdtemp(prefix=".nyx-update-", dir=parent))
    backup = parent / f"{install_dir.name}.backup-{current}-{int(time.time())}"
    try:
        blob = fetch(art["url"], MAX_ARTIFACT, allow_file)
        digest = hashlib.sha256(blob).hexdigest()
        if digest != art["sha256"]:
            raise UpdateError(f"SHA-256 mismatch: got {digest}, manifest {art['sha256']}")
        tar_path = staging / "artifact.tar"
        tar_path.write_bytes(blob)
        extracted = staging / "tree"
        extracted.mkdir()
        safe_extract(tar_path, extracted)
        # artifact may wrap everything in one top-level directory
        entries = [p for p in extracted.iterdir()]
        new_tree = entries[0] if len(entries) == 1 and entries[0].is_dir() else extracted
        if install_dir.exists():
            os.rename(install_dir, backup)          # backup before activation
        try:
            os.rename(new_tree, install_dir)        # atomic same-filesystem swap
        except OSError:
            if backup.exists() and not install_dir.exists():
                os.rename(backup, install_dir)
            raise
        if not health_check(health_cmd):
            failed = parent / f"{install_dir.name}.failed-{manifest['version']}"
            os.rename(install_dir, failed)
            if backup.exists():
                os.rename(backup, install_dir)
            raise UpdateError(f"health check failed; rolled back to {current} "
                              f"(failed tree kept at {failed})")
        print(f"updated {current} -> {manifest['version']}; backup: {backup}")
        return 0
    finally:
        shutil.rmtree(staging, ignore_errors=True)

def update_docker(manifest, current, compose_file, service, image,
                  allow_downgrade=False, health_cmd=None, dry_run=False):
    """Pin the compose image to the manifest digest; never pull :latest blind."""
    if not check_version(manifest, current, allow_downgrade):
        print(f"already at {current}; nothing to do")
        return 0
    art = manifest["artifacts"].get("docker")
    if not art or not SHA256.match(art.get("sha256", "")):
        raise UpdateError("manifest has no docker artifact with image digest")
    pinned = f"{image}@sha256:{art['sha256']}"
    cmds = [["docker", "pull", pinned],
            ["docker", "compose", "-f", compose_file, "up", "-d", service]]
    env = dict(os.environ, NYX_IMAGE=pinned)
    if dry_run:
        print("would run:", " ".join(cmds[0]), "&&", " ".join(cmds[1]),
              f"(NYX_IMAGE={pinned}; compose must reference ${{NYX_IMAGE}})")
        return 0
    for cmd in cmds:
        subprocess.run(cmd, check=True, env=env)
    if not health_check(health_cmd):
        raise UpdateError("health check failed after docker update; restore the "
                          "previous NYX_IMAGE pin and re-run compose up -d")
    print(f"docker service {service} updated to {pinned}")
    return 0

def main(argv=None):
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--manifest-url", required=True, help="HTTPS URL of update manifest")
    p.add_argument("--current-version", required=True)
    p.add_argument("--mode", choices=["manual", "docker"], default="manual")
    p.add_argument("--artifact", default="relay", help="manual artifact key")
    p.add_argument("--install-dir", help="manual install directory")
    p.add_argument("--compose-file", default="docker-compose.yml")
    p.add_argument("--service", default="nyx")
    p.add_argument("--image", default="ghcr.io/mhdlabs/nyx")
    p.add_argument("--health-cmd", help="command (argv, no shell); nonzero exit rolls back")
    p.add_argument("--allow-downgrade", action="store_true")
    p.add_argument("--allow-file", action="store_true",
                   help="TEST/OFFLINE ONLY: allow file:// manifest+artifact")
    p.add_argument("--jitter-max", type=int, default=0,
                   help="sleep random 0..N seconds first (fleet de-synchronisation)")
    p.add_argument("--dry-run", action="store_true")
    a = p.parse_args(argv)
    if a.jitter_max > 0:
        delay = random.uniform(0, a.jitter_max)
        print(f"jitter sleep {delay:.0f}s")
        time.sleep(delay)
    try:
        manifest = load_manifest(a.manifest_url, a.allow_file)
        if a.mode == "manual":
            if not a.install_dir:
                raise UpdateError("--install-dir required for manual mode")
            return update_manual(manifest, a.artifact, a.install_dir,
                                 a.current_version, a.allow_file,
                                 a.allow_downgrade, a.health_cmd, a.dry_run)
        return update_docker(manifest, a.current_version, a.compose_file,
                             a.service, a.image, a.allow_downgrade,
                             a.health_cmd, a.dry_run)
    except UpdateError as e:
        print(f"update refused/failed: {e}", file=sys.stderr)
        return 1

if __name__ == "__main__":
    sys.exit(main())
