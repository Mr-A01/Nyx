import hashlib, io, json, sys, tarfile, tempfile, unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import importlib.util
spec = importlib.util.spec_from_file_location(
    "upd", Path(__file__).resolve().parents[1] / "nyx-relay-update.py")
upd = importlib.util.module_from_spec(spec); spec.loader.exec_module(upd)

def make_tar(files):
    buf = io.BytesIO()
    with tarfile.open(fileobj=buf, mode="w:gz") as tf:
        for name, data in files.items():
            info = tarfile.TarInfo(name); info.size = len(data)
            tf.addfile(info, io.BytesIO(data))
    return buf.getvalue()

class UpdaterTests(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp())
        self.install = self.tmp / "nyx"
        self.install.mkdir(); (self.install / "VERSION").write_text("1.45.0")
        self.blob = make_tar({"nyx-1.46.0/VERSION": b"1.46.0",
                              "nyx-1.46.0/app.php": b"<?php"})
        self.artifact = self.tmp / "relay.tar.gz"; self.artifact.write_bytes(self.blob)

    def manifest(self, version="1.46.0", sha=None, url=None):
        return {"schema": 1, "version": version, "channel": "stable",
                "released_at_utc": "2026-12-18T00:00:00Z",
                "artifacts": {"relay": {
                    "url": url or self.artifact.as_uri(),
                    "sha256": sha or hashlib.sha256(self.blob).hexdigest()}}}

    def test_valid_update_swaps_and_backs_up(self):
        rc = upd.update_manual(self.manifest(), "relay", self.install,
                               "1.45.0", allow_file=True)
        self.assertEqual(rc, 0)
        self.assertEqual((self.install / "VERSION").read_text(), "1.46.0")
        backups = list(self.tmp.glob("nyx.backup-1.45.0-*"))
        self.assertEqual(len(backups), 1)
        self.assertEqual((backups[0] / "VERSION").read_text(), "1.45.0")

    def test_bad_digest_refused_no_swap(self):
        with self.assertRaises(upd.UpdateError):
            upd.update_manual(self.manifest(sha="0" * 64), "relay",
                              self.install, "1.45.0", allow_file=True)
        self.assertEqual((self.install / "VERSION").read_text(), "1.45.0")

    def test_truncated_download_refused(self):
        self.artifact.write_bytes(self.blob[: len(self.blob) // 2])
        with self.assertRaises(upd.UpdateError):
            upd.update_manual(self.manifest(), "relay", self.install,
                              "1.45.0", allow_file=True)
        self.assertEqual((self.install / "VERSION").read_text(), "1.45.0")

    def test_downgrade_refused(self):
        with self.assertRaises(upd.UpdateError):
            upd.update_manual(self.manifest(version="1.44.0"), "relay",
                              self.install, "1.45.0", allow_file=True)

    def test_same_version_noop(self):
        rc = upd.update_manual(self.manifest(version="1.45.0"), "relay",
                               self.install, "1.45.0", allow_file=True)
        self.assertEqual(rc, 0)

    def test_health_failure_rolls_back(self):
        with self.assertRaises(upd.UpdateError):
            upd.update_manual(self.manifest(), "relay", self.install, "1.45.0",
                              allow_file=True, health_cmd="false")
        self.assertEqual((self.install / "VERSION").read_text(), "1.45.0")

    def test_path_traversal_rejected(self):
        evil = make_tar({"../evil.txt": b"x"})
        self.artifact.write_bytes(evil)
        m = self.manifest(sha=hashlib.sha256(evil).hexdigest())
        with self.assertRaises(upd.UpdateError):
            upd.update_manual(m, "relay", self.install, "1.45.0", allow_file=True)
        self.assertFalse((self.tmp / "evil.txt").exists())

    def test_http_manifest_refused(self):
        with self.assertRaises(upd.UpdateError):
            upd.load_manifest("http://example.com/manifest.json")

    def test_docker_dry_run_pins_digest(self):
        m = self.manifest(); m["artifacts"]["docker"] = {
            "url": "https://ghcr.io/mhdlabs/nyx", "sha256": "a" * 64}
        rc = upd.update_docker(m, "1.45.0", "docker-compose.yml", "nyx",
                               "ghcr.io/mhdlabs/nyx", dry_run=True)
        self.assertEqual(rc, 0)

if __name__ == "__main__":
    unittest.main()
