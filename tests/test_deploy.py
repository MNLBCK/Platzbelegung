"""Trockenlauf ohne Netzwerk oder echte Deployment-Konfiguration."""

import os
from pathlib import Path
import shutil
import subprocess

import pytest


@pytest.mark.parametrize("method,upload_password", [("ftps", 0), ("rsync", 1)])
def test_deploy_uploads_parser_and_preserves_local_metadata(tmp_path, method, upload_password):
    root = Path(__file__).resolve().parents[1]
    scripts = tmp_path / "scripts"
    scripts.mkdir()
    deploy = shutil.copy(root / "scripts/deploy.sh", scripts)
    (tmp_path / "VERSION").write_text("v1.0.0")
    (tmp_path / ".stats_password").write_text("dummy")
    metadata = tmp_path / "BUILD_META.json"
    metadata.write_text("original")
    config = tmp_path / "test.env"
    config.write_text(f"""DEPLOY_METHOD={method}
DEPLOY_HOST=example.invalid
DEPLOY_REMOTE_DIR=/app
DEPLOY_USER=test
DEPLOY_PASS=dummy
UPLOAD_STATS_PASSWORD={upload_password}
""")
    for tool in ["lftp", "ssh", "rsync"]:
        stub = tmp_path / tool
        stub.write_text('#!/bin/sh\necho "$@" >> calls\n')
        stub.chmod(0o700)
    env = dict(os.environ, PATH=str(tmp_path) + os.pathsep + os.environ["PATH"])
    subprocess.run(["bash", deploy, config], env=env, check=True, timeout=15)
    calls = (tmp_path / "calls").read_text()
    assert "src/platzbelegung/parse_matchplan.php" in calls
    assert "BUILD_META.json" in calls
    assert "latest.json" not in calls
    assert (".stats_password" in calls) == bool(upload_password)
    assert metadata.read_text() == "original"
