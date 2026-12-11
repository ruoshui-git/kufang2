"""Serve only the backup writer protocol over the isolated socket volume."""

import os
import re
import shlex
import socket
import socketserver
import struct
import subprocess
from pathlib import Path

from media import serve_media
from settings import PRIVATE, REPOSITORY, BackupError, media_config, pg_config, private_settings, repository_id

CONTROL = Path("/run/kufang-backup-control")
PG_CONFIG = PRIVATE / "pgbackrest.conf"
RCLONE_CONFIG = PRIVATE / "rclone.conf"
POSTGRES_UID = 999
REPO_UID = 61001
MEDIA_UID = 33

# The pgBackRest protocol expects these operation-specific remote commands.
# Retention, restore and raw repo access are separate operator entry points.
PG_WRITER_COMMANDS = {
    "archive-push:remote", "archive-get:remote", "backup:remote", "check:remote", "info:remote",
    "stanza-create:remote",
}
SERVER_OPTIONS = {
    "--config", "--exec-id", "--log-level-console", "--log-level-file", "--log-level-stderr",
    "--log-subprocess", "--no-log-timestamp", "--process", "--protocol-timeout", "--remote-type",
    "--repo", "--stanza", "--no-archive-async", "--no-expire-auto", "--start-fast", "--lock", "--pg1-database", "--pg1-path", "--pg1-user", "--repo1-path",
}


def pg_arguments(line):
    argv = shlex.split(line)
    if len(argv) == 2 and argv[0] == "repo-ls" and re.fullmatch(r"archive/kufang/18-[1-9][0-9]*/[0-9A-F]{16}", argv[1]):
        # Allow metadata for one WAL directory, with fixed local configuration.
        return ["/usr/bin/pgbackrest", f"--config={PG_CONFIG}", "--stanza=kufang",
                "repo-ls", "--output=json", argv[1]]
    if len(argv) < 2 or argv[0] not in ("pgbackrest", "/usr/bin/pgbackrest") or argv[-1] not in PG_WRITER_COMMANDS:
        raise BackupError("command outside backup writer permissions")
    for argument in argv[1:-1]:
        if argument.split("=", 1)[0] not in SERVER_OPTIONS:
            raise BackupError("option outside backup writer permissions")
    if not {"--remote-type=repo", "--stanza=kufang", f"--config={PG_CONFIG}"}.issubset(argv):
        raise BackupError("unexpected repository protocol settings")
    for argument in argv[1:-1]:
        if argument.startswith("--config=") and argument != f"--config={PG_CONFIG}":
            raise BackupError("unexpected repository configuration")
    fixed = {
        "--repo1-path": "/var/lib/kufang-backup-repository/db",
        "--pg1-path": "/var/lib/postgresql/18/docker",
        "--pg1-database": "kufang",
        "--pg1-user": "kufang_physical",
        "--remote-type": "repo",
        "--stanza": "kufang",
        "--repo": "1",
        "--log-level-stderr": "error",
        "--log-level-file": "off",
        "--log-level-console": "off",
    }
    for argument in argv[1:-1]:
        option, _, value = argument.partition("=")
        if option in fixed and value != fixed[option]:
            raise BackupError("unexpected repository path or database identity")
        if option == "--lock" and value not in {f"kufang-{kind}-1.lock" for kind in ("archive", "backup", "restore")}:
            raise BackupError("unexpected repository lock")
    # A POSIX-looking client path must not override the destination configured
    # locally by the repository owner, especially when that target is S3.
    return ["/usr/bin/pgbackrest", *(argument for argument in argv[1:] if not argument.startswith("--repo1-path="))]


class Broker(socketserver.ForkingMixIn, socketserver.UnixStreamServer):
    max_children = 8
    block_on_close = False


class Request(socketserver.BaseRequestHandler):
    def handle(self):
        _, uid, _ = struct.unpack("3i", self.request.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
        if uid != POSTGRES_UID:
            return
        if self.server.media:
            serve_media(self.request, RCLONE_CONFIG, self.server.repository_id)
            return
        try:
            command = bytearray()
            while len(command) < 8192:
                char = self.request.recv(1)
                if not char or char == b"\n":
                    break
                command.extend(char)
            if char != b"\n":
                raise BackupError("missing repository command")
            argv = pg_arguments(command.decode())
        except (BackupError, UnicodeError, ValueError):
            self.request.sendall(b"-")
            return
        self.request.sendall(b"+")
        subprocess.run(argv, stdin=self.request, stdout=self.request, stderr=subprocess.DEVNULL, check=False)


def protected_config(path, content, uid):
    path.write_text(content)
    os.chmod(path, 0o400)
    os.chown(path, uid, uid)


def directory(path, owner, group, mode):
    path.mkdir(exist_ok=True)
    if path.is_symlink() or not path.is_dir():
        raise BackupError("unsafe repository directory")
    os.chown(path, owner, group)
    os.chmod(path, mode)


def main():
    config = private_settings("/run/secrets/kufang-backup-writer.json")
    directory(PRIVATE, 0, 0, 0o711)
    directory(CONTROL, 0, POSTGRES_UID, 0o750)
    directory(REPOSITORY, 0, 0, 0o711)
    directory(REPOSITORY / "db", REPO_UID, REPO_UID, 0o750)
    directory(REPOSITORY / "media", MEDIA_UID, MEDIA_UID, 0o700)
    protected_config(PG_CONFIG, pg_config(config), REPO_UID)
    protected_config(RCLONE_CONFIG, media_config(config), MEDIA_UID)
    identity = repository_id(config)
    identity_file = CONTROL / ".repository-id"
    protected_config(identity_file, identity + "\n", POSTGRES_UID)
    identity_file.replace(CONTROL / "repository-id")
    for name, uid in (("pg", REPO_UID), ("media", MEDIA_UID)):
        path = CONTROL / f"{name}.sock"
        path.unlink(missing_ok=True)
        server = Broker(str(path), Request)
        server.media = name == "media"
        server.repository_id = identity
        os.chown(path, 0, POSTGRES_UID)
        os.chmod(path, 0o660)
        if name == "pg" and os.fork():
            server.server_close()
            continue
        os.setgroups([])
        os.setgid(uid)
        os.setuid(uid)
        server.serve_forever()


if __name__ == "__main__":
    main()
