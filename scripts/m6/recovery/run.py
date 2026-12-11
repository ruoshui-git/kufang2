#!/usr/bin/env python3
"""Build and run the isolated M6 physical recovery drill."""
import argparse
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "load"))
from stack import ROOT, Stack, revision, run  # noqa: E402


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--revision", default="HEAD", help="committed M6 build")
    parser.add_argument("--output", type=Path, required=True, help="new report outside the checkout")
    args = parser.parse_args()
    output = args.output.resolve()
    if output.is_relative_to(ROOT):
        parser.error("put raw reports outside the checkout")

    # The orchestrator runs this part on its own loopback block. All data,
    # credentials, and volumes are generated specifically for this one drill.
    os.environ["KUFANG_M6_PORT_BLOCK"] = "8340"
    tools = ROOT / "scripts/m6/recovery"
    with output.open("x") as report, tempfile.TemporaryDirectory(prefix="kufang2-m6-physical-") as temp:
        stack = Stack(temp, "load", memory=3072, backup=True)
        try:
            ref = revision(args.revision)
            image = stack.build(ref, "production-test")
            stack.env["KUFANG_BACKUP_BUILD"] = ref
            stack.configure(image, ROOT / "kufang/ops/backup/compose.yml")
            stack.compose("build", "db", "backup-repository", timeout=1800)
            writer = Path(stack.env["KUFANG_BACKUP_WRITER_FILE"])
            reader = Path(temp) / "reader.json"
            run([str(tools / "backup"), "provision", "--file", str(writer), "--image",
                 stack.project + "-db:backup"], env=stack.env)
            shutil.copyfile(writer, reader)
            reader.chmod(0o600)
            stack.start_database()
            stack.compose("exec", "-T", "db", "/opt/kufang-backup/provision-db")
            with (tools / "check_catalog.py").open() as check:
                stack.compose("exec", "-T", "--user", "postgres", "db",
                              "env", "PYTHONPATH=/opt/kufang-backup", "python3", "-", stdin=check)
            stack.sql("""
                TRUNCATE m6_recovery_hold, m6_recovery_root_span, m6_recovery_point,
                    m6_recovery_catalog, m6_media_requirement;
            """)
            stack.start_app()
            stack.compose("create", "--no-build", "worker")
            run([str(tools / "backup"), "--project", stack.project, "bootstrap"],
                env=stack.env, stdout=subprocess.DEVNULL, timeout=900)
            run([str(tools / "drill"), "--project", stack.project, "--origin", stack.origin,
                 "--reader-file", str(reader)], env=stack.env, stdout=report, timeout=7500)
        finally:
            stack.close()


if __name__ == "__main__":
    main()
