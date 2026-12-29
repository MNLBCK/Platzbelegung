"""Tests für storage.py (JSON-Snapshot-Verwaltung)."""

from __future__ import annotations

import json
from datetime import time
from pathlib import Path

import pytest

from platzbelegung.models import ScrapedGame, TrainingSession
from platzbelegung.storage import (
    games_from_snapshot,
    list_snapshots,
    load_latest_snapshot,
    load_snapshot,
    save_snapshot,
    training_sessions_from_snapshot,
)


def _make_games() -> list[ScrapedGame]:
    return [
        ScrapedGame(
            venue_id="V1",
            venue_name="Platz 1",
            date="01.04.2026",
            time="15:00",
            home_team="SKV Hochberg",
            guest_team="FC Muster",
            competition="Kreisliga A",
            start_date="2026-04-01T15:00:00",
            scraped_at="2026-03-30T10:00:00Z",
        ),
        ScrapedGame(
            venue_id="V2",
            venue_name="Platz 2",
            date="05.04.2026",
            time="11:00",
            home_team="SKV Hochberg II",
            guest_team="SV Test",
            competition="Kreisliga B",
            start_date="2026-04-05T11:00:00",
            scraped_at="2026-03-30T10:00:00Z",
        ),
    ]


class TestSaveSnapshot:
    def test_creates_snapshot_file(self, tmp_path):
        games = _make_games()
        snap_path = save_snapshot(
            games,
            config_meta={"club_id": "TEST"},
            snapshots_dir=str(tmp_path / "snapshots"),
        )
        assert snap_path.exists()

    def test_snapshot_contains_games(self, tmp_path):
        games = _make_games()
        snap_path = save_snapshot(
            games,
            config_meta={"club_id": "TEST"},
            snapshots_dir=str(tmp_path / "snapshots"),
        )
        with open(snap_path, encoding="utf-8") as f:
            data = json.load(f)
        assert len(data["games"]) == 2
        assert data["games"][0]["venueId"] == "V1"

    def test_creates_latest_json(self, tmp_path):
        games = _make_games()
        snapshots_dir = tmp_path / "snapshots"
        save_snapshot(
            games,
            config_meta={},
            snapshots_dir=str(snapshots_dir),
        )
        latest = tmp_path / "latest.json"
        assert latest.exists()

    def test_config_meta_is_stored(self, tmp_path):
        meta = {"club_id": "CLUB001", "season": "2526"}
        snap_path = save_snapshot(
            _make_games(),
            config_meta=meta,
            snapshots_dir=str(tmp_path / "snapshots"),
        )
        with open(snap_path, encoding="utf-8") as f:
            data = json.load(f)
        assert data["config"]["club_id"] == "CLUB001"

    def test_generated_at_is_present(self, tmp_path):
        snap_path = save_snapshot(
            _make_games(),
            config_meta={},
            snapshots_dir=str(tmp_path / "snapshots"),
        )
        with open(snap_path, encoding="utf-8") as f:
            data = json.load(f)
        assert "generated_at" in data
        assert "T" in data["generated_at"]


class TestLoadLatestSnapshot:
    def test_returns_none_when_missing(self, tmp_path):
        result = load_latest_snapshot(str(tmp_path))
        assert result is None

    def test_returns_snapshot_after_save(self, tmp_path):
        save_snapshot(
            _make_games(),
            config_meta={"club_id": "X"},
            snapshots_dir=str(tmp_path / "snapshots"),
        )
        snapshot = load_latest_snapshot(str(tmp_path))
        assert snapshot is not None
        assert len(snapshot["games"]) == 2


class TestListSnapshots:
    def test_empty_dir_returns_empty_list(self, tmp_path):
        assert list_snapshots(str(tmp_path)) == []

    def test_returns_snapshot_paths(self, tmp_path):
        snap_dir = str(tmp_path / "snapshots")
        save_snapshot(_make_games(), config_meta={}, snapshots_dir=snap_dir)
        snaps = list_snapshots(snap_dir)
        assert len(snaps) == 1
        assert snaps[0].suffix == ".json"

    def test_multiple_snapshots_sorted(self, tmp_path):
        snap_dir = str(tmp_path / "snapshots")
        save_snapshot(_make_games(), config_meta={}, snapshots_dir=snap_dir)
        save_snapshot(_make_games(), config_meta={}, snapshots_dir=snap_dir)
        snaps = list_snapshots(snap_dir)
        assert len(snaps) == 2
        assert snaps[0] <= snaps[1]


class TestGamesFromSnapshot:
    def test_extracts_scraped_games(self, tmp_path):
        snap_path = save_snapshot(
            _make_games(),
            config_meta={},
            snapshots_dir=str(tmp_path / "snapshots"),
        )
        snapshot = load_snapshot(snap_path)
        games = games_from_snapshot(snapshot)
        assert len(games) == 2
        assert isinstance(games[0], ScrapedGame)
        assert games[0].venue_id == "V1"

    def test_empty_snapshot_returns_empty_list(self):
        games = games_from_snapshot({"games": []})
        assert games == []


def _make_training_sessions() -> list[TrainingSession]:
    return [
        TrainingSession(
            club_name="SKV Hochberg",
            team_name="Herren",
            weekday=1,
            start_time=time(19, 0),
            end_time=time(20, 30),
            venue_name="Sportplatz SKV",
            source_url="https://www.skv-hochberg.de/training",
            scraped_at="2026-04-10T00:00:00Z",
            duration_minutes=90,
        )
    ]


class TestTrainingSessionsInSnapshot:
    def test_training_sessions_saved_and_loaded(self, tmp_path):
        sessions = _make_training_sessions()
        snap_path = save_snapshot(
            _make_games(),
            config_meta={},
            snapshots_dir=str(tmp_path / "snapshots"),
            training_sessions=sessions,
        )
        snapshot = load_snapshot(snap_path)
        loaded = training_sessions_from_snapshot(snapshot)
        assert len(loaded) == 1
        assert loaded[0].club_name == "SKV Hochberg"
        assert loaded[0].team_name == "Herren"
        assert loaded[0].weekday == 1
        assert loaded[0].start_time == time(19, 0)
        assert loaded[0].source_url == "https://www.skv-hochberg.de/training"

    def test_snapshot_without_training_returns_empty(self):
        snapshot = {"games": [], "generated_at": "2026-04-10T00:00:00Z"}
        loaded = training_sessions_from_snapshot(snapshot)
        assert loaded == []

    def test_save_without_training_sessions_key_exists(self, tmp_path):
        snap_path = save_snapshot(
            _make_games(),
            config_meta={},
            snapshots_dir=str(tmp_path / "snapshots"),
        )
        with open(snap_path, encoding="utf-8") as f:
            data = json.load(f)
        assert "training_sessions" in data
        assert data["training_sessions"] == []


def test_snapshot_separate_output_and_archive(tmp_path):
    archive = save_snapshot(_make_games(), {}, tmp_path / "archive", data_dir=tmp_path / "web")
    assert archive.read_bytes() == (tmp_path / "web/latest.json").read_bytes()
    assert not (tmp_path / "latest.json").exists()


def test_failed_write_preserves_previous_data(tmp_path):
    from platzbelegung.storage import write_json

    target = tmp_path / "store.json"
    target.write_text("[]")
    with pytest.raises(TypeError):
        write_json(target, [object()])
    assert target.read_text() == "[]"
    assert list(tmp_path.iterdir()) == [target]


def test_broken_training_sources_are_preserved(tmp_path, monkeypatch):
    from platzbelegung import agent_interface as agent

    monkeypatch.setattr(agent, "PENDING_DIR", str(tmp_path / "pending"))
    monkeypatch.setattr(agent, "PROCESSED_DIR", str(tmp_path / "processed"))
    monkeypatch.setattr(agent, "TRAINING_SOURCES", str(tmp_path / "sources.json"))
    for _ in range(2):
        assert agent.main(["submit", "--text", "Montag"]) == 0
    files = list((tmp_path / "pending").glob("*.json"))
    assert len(files) == 2
    (tmp_path / "sources.json").write_text("[")
    assert agent.main(["approve", files[0].name, "--yes"]) == 2
    assert (tmp_path / "sources.json").read_text() == "["
    assert files[0].exists()
