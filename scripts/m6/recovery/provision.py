"""Generate a private POSIX repository settings file for a synthetic fixture."""

import argparse
import json
import os
import secrets
import shutil
import subprocess
import uuid
from pathlib import Path


def conceal(image, plaintext, prefix):
    command = ["rclone", "obscure", "-"]
    if image:
        command = [
            "docker", "--host", "unix:///var/run/docker.sock", "run", "--rm", "-i",
            "--pull=never", "--network", "none", "--memory", "64m", "--cpus", ".1",
            "--name", prefix + "-rclone-provision-" + secrets.token_hex(4),
            "--entrypoint", "rclone", image, "obscure", "-",
        ]
    result = subprocess.run(command, input=plaintext + "\n", text=True, check=True,
                            stdout=subprocess.PIPE)
    return result.stdout.strip()


def provision(file, image, prefix="kufang2-m6"):
    config = {
        "type": "posix",
        "repositoryId": str(uuid.uuid4()),
        "dbCipherPass": secrets.token_urlsafe(48),
        "mediaCryptPass": conceal(image, secrets.token_urlsafe(48), prefix),
        "mediaCryptSalt": conceal(image, secrets.token_urlsafe(48), prefix),
    }
    fd = os.open(file, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, "w") as output:
        json.dump(config, output)
        output.write("\n")
        output.flush()
        os.fsync(output.fileno())


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--file", required=True, type=Path)
    parser.add_argument("--image")
    args = parser.parse_args()
    if args.image is None and shutil.which("rclone") is None:
        parser.error("use --image with a locally loaded backup image when rclone is unavailable")
    provision(args.file, args.image)


if __name__ == "__main__":
    main()
