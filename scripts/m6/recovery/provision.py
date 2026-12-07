"""Generate a private POSIX repository settings file for a synthetic fixture."""

import argparse
import base64
import json
import os
import secrets
import subprocess
import uuid
from pathlib import Path


def conceal(image, plaintext):
    if image:
        # rclone's obscure output is config encoding, not secret escrow. Feed
        # the plaintext via stdin so it never appears in the process arguments.
        result = subprocess.run(
            ["docker", "run", "--rm", "-i", "--network", "none", "--memory", "64m", "--cpus", ".1",
             "--name", "kufang2-m6-rclone-provision", "--entrypoint", "rclone", image, "obscure", "-"],
            input=plaintext + "\n", text=True, check=True, stdout=subprocess.PIPE,
        )
        return result.stdout.strip()
    # Use OpenSSL's AES implementation with rclone's public config-obscuring
    # key. Real encryption uses the independent random input to this encoding.
    key = "9c935b48730a554d6bfd7c63c886a92bd390198eb8128afbf4de162b8b95f638"
    iv = secrets.token_bytes(16)
    result = subprocess.run(
        ["openssl", "enc", "-aes-256-ctr", "-K", key, "-iv", iv.hex()],
        input=plaintext.encode(), check=True, stdout=subprocess.PIPE,
    )
    return base64.urlsafe_b64encode(iv + result.stdout).rstrip(b"=").decode()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--file", required=True, type=Path)
    parser.add_argument("--image")
    args = parser.parse_args()
    config = {
        "type": "posix",
        "repositoryId": str(uuid.uuid4()),
        "dbCipherPass": secrets.token_urlsafe(48),
        "mediaCryptPass": conceal(args.image, secrets.token_urlsafe(48)),
        "mediaCryptSalt": conceal(args.image, secrets.token_urlsafe(48)),
    }
    fd = os.open(args.file, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, "w") as output:
        json.dump(config, output)
        output.write("\n")
        output.flush()
        os.fsync(output.fileno())


if __name__ == "__main__":
    main()
