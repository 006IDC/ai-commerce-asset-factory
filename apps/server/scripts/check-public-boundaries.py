#!/usr/bin/env python3
"""Reject operational data and retired services from the public tracked tree."""
from pathlib import Path, PurePosixPath
import re
import subprocess

root = Path(__file__).resolve().parents[3]
files = subprocess.check_output(["git", "ls-files", "-z"], cwd=root).decode().split("\0")
for name in filter(None, files):
    parts = PurePosixPath(name).parts
    assert not any(part in {".runtime", ".env", "AGENTS.md"} for part in parts), name
    assert not name.endswith((".sqlite", ".sqlite3", ".log")), name
    assert not name.startswith(("services/ark-bridge/", "services/comfyui-asset-factory-nodes/")), name
sample = (root / "apps/server/.example.env").read_text()
for field in ["APP_KEY", "ADMIN_INITIAL_PASSWORD", "VIDEO_SERVICE_KEY", "GEETEST_PRIVATE_KEY", "SMTP_PASSWORD"]:
    assert re.search(r"^" + field + r"\s*=\s*$", sample, re.MULTILINE), field
for name in ["LICENSE", "NOTICE", "docs/repository-guide.md", "apps/server/README_INSTALL.md"]:
    assert (root / name).is_file(), name
assert not (root / ".env.example").exists(), "Use the app-local .example.env"
print("Public source, configuration and license boundary: passed")
