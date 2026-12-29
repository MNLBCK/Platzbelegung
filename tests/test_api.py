"""HTTP-Tests mit isolierten Daten und eigener Konfiguration."""

import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import sys
import time

import pytest
import requests


@pytest.fixture
def api(tmp_path):
    root = Path(__file__).resolve().parents[1]
    shutil.copy(root / "backend.php", tmp_path)
    (tmp_path / "src").symlink_to(root / "src")
    (tmp_path / "config.yaml").write_text("club: {id: EXAMPLE}\nseason: '2627'\n")
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        address = sock.getsockname()
        host = f"127.0.0.1:{address[1]}"
    env = dict(os.environ, PLATZBELEGUNG_STATS_PASSWORD="test",
               PATH=str(Path(sys.executable).parent) + os.pathsep + os.environ["PATH"])
    with subprocess.Popen(["php", "-S", host, "backend.php"], cwd=tmp_path, env=env) as server:
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(address, timeout=1):
                        break
                except ConnectionRefusedError:
                    time.sleep(0.02)
            yield f"http://{host}/api"
        finally:
            server.terminate()


ADMIN = {"X-Admin-Password": "test"}


def test_config_edits_require_admin_and_preserve_other_fields(api, tmp_path):
    assert requests.get(api + "/admin/dashboard?password=test").status_code == 401
    for route in ["/config/club", "/config/venues"]:
        assert requests.put(api + route, json={}).status_code == 401
    assert requests.put(api + "/config/club", headers=ADMIN, json={"id": "NEW"}).ok
    config = requests.get(api + "/admin/config", headers=ADMIN).json()
    assert config == {"club": {"id": "NEW"}, "season": "2627"}
    path = tmp_path / "config.yaml"
    path.write_text("invalid: [")
    assert requests.put(api + "/config/venues", headers=ADMIN, json={"venues": []}).status_code == 500
    assert path.read_text() == "invalid: ["


def test_shared_config_is_not_overwritten(api, tmp_path):
    url = api + "/shared-config"
    data = {"club": {"id": "CLUB"}, "id": "PLAN1"}
    assert requests.post(url, json=data).ok
    assert requests.post(url, json={**data, "club": {"id": "OTHER"}}).status_code == 409
    assert requests.head(url + "?id=PLAN1").ok
    assert requests.get(url + "?id=PLAN1").json()["club"]["id"] == "CLUB"
    saved = requests.get(api + "/admin/shared-configs", headers=ADMIN).json()["configs"]
    assert saved[0]["hits"] == 1
    assert requests.delete(api + "/admin/shared-config?id=PLAN1").status_code == 401
    path = tmp_path / "data/shared_configs.json"
    path.write_text('{"configs":')
    assert requests.post(url, json=data).status_code == 500
    assert path.read_text() == '{"configs":'


def test_training_requests_are_counted_and_not_overwritten(api, tmp_path):
    data = tmp_path / "data"
    data.mkdir()
    (data / "club_parse_stats.json").write_text(json.dumps({"clubs": {"A": {"name": "SV A"}}}))
    for _ in range(2):
        response = requests.post(api + "/requests/submit", json={"club_name": "SV A", "text": "Mo 17 Uhr"})
        assert response.ok
    stats = requests.get(api + "/admin/club-parse-stats", headers=ADMIN).json()
    assert stats["clubs"][0]["trainingRequested"] == 2
    assert len(list((data / "requests/pending").glob("*.json"))) == 2
