"""Role-scoped backup files. Nothing secret is passed on an argv."""

import json
import re
import stat
from pathlib import Path


PRIVATE = Path("/run/kufang-backup")
REPOSITORY = Path("/var/lib/kufang-backup-repository")
LABEL = re.compile(r"\d{8}-\d{6}F(?:_\d{8}-\d{6}[DI])?\Z")
DIGEST = re.compile(r"[a-f0-9]{64}\Z")
UUID = re.compile(r"[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\Z")
PREFIX = re.compile(r"[a-z0-9][a-z0-9.-]{1,62}\Z")
ENDPOINT = re.compile(r"[A-Za-z0-9.-]+(?::[1-9][0-9]{0,4})?\Z")


class BackupError(Exception):
    pass


def private_settings(file):
    path = Path(file)
    metadata = path.lstat()
    if not stat.S_ISREG(metadata.st_mode) or metadata.st_mode & 0o077 or metadata.st_size > 4096:
        raise BackupError("backup settings must be a private regular file")
    data = json.loads(path.read_bytes())
    if not isinstance(data, dict):
        raise BackupError("invalid backup settings")
    return data


def value(data, key):
    result = data.get(key)
    if not isinstance(result, str) or not result or any(char in result for char in "\n\r\x00"):
        raise BackupError(f"invalid backup setting: {key}")
    return result


def pg_config(data):
    kind = value(data, "type")
    if kind not in ("posix", "s3"):
        raise BackupError("invalid repository type")
    retention_days = data.get("retentionFullDays", 35)
    if type(retention_days) is not int or not 1 <= retention_days <= 365:
        raise BackupError("retentionFullDays must be an integer from 1 to 365")
    lines = {
        "repo1-path": str(REPOSITORY / "db"),
        "repo1-type": kind,
        "repo1-cipher-type": "aes-256-cbc",
        "repo1-cipher-pass": value(data, "dbCipherPass"),
        "repo1-retention-full-type": "time",
        "repo1-retention-full": retention_days,
        "repo1-retention-archive-type": "full",
        "archive-async": "n",
        "expire-auto": "n",
        "log-level-console": "error",
        "log-level-file": "off",
    }
    if kind == "s3":
        prefix = value(data, "prefix")
        bucket = value(data, "bucket")
        endpoint = value(data, "endpoint")
        if not PREFIX.fullmatch(prefix) or not PREFIX.fullmatch(bucket) or not ENDPOINT.fullmatch(endpoint):
            raise BackupError("invalid S3 repository location")
        host, _, port = endpoint.partition(":")
        lines.update({
            "repo1-path": f"/{prefix}/db",
            "repo1-s3-bucket": bucket,
            "repo1-s3-endpoint": host,
            "repo1-s3-uri-style": "path",
            "repo1-s3-region": value(data, "region"),
            "repo1-s3-key": value(data, "accessKey"),
            "repo1-s3-key-secret": value(data, "secretKey"),
            "repo1-storage-verify-tls": "y",
        })
        if port:
            lines["repo1-storage-port"] = port
    return "[global]\n" + "".join(f"{key}={item}\n" for key, item in lines.items()) + "\n[kufang]\n"


def media_config(data):
    backend = "[backend]\ntype = local\n"
    remote = str(REPOSITORY / "media")
    if value(data, "type") == "s3":
        backend = (
            "[backend]\ntype = s3\nprovider = Other\nforce_path_style = true\n"
            f"endpoint = https://{value(data, 'endpoint')}\n"
            f"region = {value(data, 'region')}\n"
            f"access_key_id = {value(data, 'accessKey')}\n"
            f"secret_access_key = {value(data, 'secretKey')}\n"
            "no_check_bucket = true\n"
        )
        remote = f"{value(data, 'bucket')}/{value(data, 'prefix')}/media"
    return (
        f"{backend}\n[media]\ntype = crypt\nremote = backend:{remote}\n"
        "filename_encryption = standard\ndirectory_name_encryption = true\n"
        f"password = {value(data, 'mediaCryptPass')}\npassword2 = {value(data, 'mediaCryptSalt')}\n"
    )


def repository_id(data):
    identity = value(data, "repositoryId")
    if not UUID.fullmatch(identity):
        raise BackupError("invalid repository identity")
    return identity
