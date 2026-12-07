"""Operate on the isolated repository mount using a separate retention key."""

import argparse
import csv
import json
import os
import sqlite3
import subprocess
import sys
import tempfile
from datetime import datetime, timedelta, timezone
from pathlib import Path

from media import manifest_key, object_key, sync_repository
from settings import DIGEST, LABEL, UUID, BackupError, media_config, pg_config, private_settings, repository_id

SETTINGS = "/run/secrets/kufang-backup-retention.json"
MOUNT = Path("/run/kufang-retention")
ROLE = ["setpriv", "--reuid=61002", "--regid=61001", "--clear-groups", "--inh-caps", "+dac_override",
        "--ambient-caps", "+dac_override", "--"]


def configure(root, expected):
    config = private_settings(SETTINGS)
    if repository_id(config) != expected["repositoryId"]:
        raise BackupError("retention settings refer to a different repository")
    root.chmod(0o711)
    paths = (root / "pgbackrest.conf", root / "rclone.conf")
    for path, content in zip(paths, (pg_config(config), media_config(config)), strict=True):
        path.write_text(content)
        path.chmod(0o400)
        os.chown(path, 61002, 61001)
    return paths


def pg(config, command, *options):
    output = subprocess.run(
        ROLE + ["pgbackrest", f"--config={config}", "--stanza=kufang", "--lock-path=/tmp",
                command, *options],
        stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=900, check=False,
    )
    if output.returncode:
        raise BackupError("retention PostgreSQL repository operation failed")
    return output.stdout


def list_backups(config, expected):
    data = json.loads(pg(config, "info", "--output=json"))
    if (len(data) != 1 or data[0]["name"] != "kufang" or data[0]["status"]["code"]
            or not any(str(db["system-id"]) == expected["systemIdentifier"] for db in data[0]["db"])):
        raise BackupError("retention physical repository does not match the current database")
    labels = [row["label"] for row in data[0]["backup"] if not row.get("error")]
    if not labels or not all(LABEL.fullmatch(label) for label in labels):
        raise BackupError("retention physical repository has no valid backups")
    return labels


def roots_index(db, filename):
    db.execute("CREATE TABLE roots (kind TEXT NOT NULL, key TEXT NOT NULL, PRIMARY KEY (kind, key)) WITHOUT ROWID")
    with filename.open() as rows:
        for entry in csv.reader(rows, strict=True):
            if not entry:
                continue
            if len(entry) != 2:
                raise BackupError("invalid retention catalog row")
            kind, value = entry
            if kind not in ("point", "blob", "oldest"):
                raise BackupError("invalid retention catalog root type")
            pattern = DIGEST if kind == "blob" else UUID
            if not pattern.fullmatch(value):
                raise BackupError("invalid retention catalog root")
            db.execute("INSERT INTO roots VALUES (?, ?)", (kind, value))
    if db.execute("SELECT count(*) FROM roots WHERE kind = 'oldest'").fetchone()[0] != 1:
        raise BackupError("retention requires a surviving verified checkpoint")


def prune(config, roots, workdir):
    cutoff = datetime.now(timezone.utc) - timedelta(days=35)
    removed = 0
    with sqlite3.connect(workdir / "roots.sqlite") as db:
        roots_index(db, roots)
        for key, kind in (("manifests", "point"), ("objects", "blob")):
            with tempfile.TemporaryFile(mode="w+t", encoding="ascii", newline="") as listing:
                result = subprocess.run(
                    ROLE + ["rclone", "--config", str(config), "--contimeout", "5s", "--timeout", "30s",
                            "lsf", "--format", "tp", "--csv", "--recursive", "--files-only", f"media:{key}"],
                    stdout=listing, stderr=subprocess.DEVNULL, timeout=300, check=False,
                )
                if result.returncode:
                    raise BackupError("could not list retained media repository")
                listing.seek(0)
                for modified, file in csv.reader(listing, strict=True):
                    path = f"{key}/{file}"
                    value = file.removesuffix(".jsonl") if kind == "point" else file.rsplit("/", 1)[-1]
                    if kind == "point":
                        expected = manifest_key(value)
                    elif DIGEST.fullmatch(value):
                        expected = object_key(value)
                    else:
                        raise BackupError("invalid repository entry")
                    if path != expected:
                        raise BackupError("unexpected repository path")
                    age = datetime.fromisoformat(modified).replace(tzinfo=timezone.utc)
                    if age >= cutoff or db.execute("SELECT 1 FROM roots WHERE kind = ? AND key = ?", (kind, value)).fetchone():
                        continue
                    result = subprocess.run(ROLE + ["rclone", "--config", str(config),
                                                   "deletefile", f"media:{path}"],
                                            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                                            timeout=120, check=False)
                    if result.returncode:
                        raise BackupError("repository media expiry failed")
                    removed += 1
    if "type = local\n" in config.read_text():
        sync_repository()
    return removed


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("action", choices=("expire", "prune"))
    args = parser.parse_args()
    expected = json.loads((MOUNT / "hold.json").read_bytes())
    with tempfile.TemporaryDirectory(prefix="retention-") as directory:
        root = Path(directory)
        pg_file, media_file = configure(root, expected)
        before = list_backups(pg_file, expected)
        if args.action == "expire":
            pg(pg_file, "expire")
            after = list_backups(pg_file, expected)
            if not set(after).issubset(before):
                raise BackupError("repository changed concurrently during expiry")
            print(json.dumps(after))
        else:
            print(json.dumps({"mediaRemoved": prune(media_file, MOUNT / "roots.csv", root)}))


if __name__ == "__main__":
    os.umask(0o077)
    try:
        main()
    except (BackupError, OSError, subprocess.SubprocessError) as exc:
        print(f"retention: {exc}", file=sys.stderr)
        raise SystemExit(1) from None
