"""In-container TCP relay for a single release worker. Never mount this in a shipping image."""
import json
import os
from pathlib import Path
import re
import selectors
import socket
import struct
import subprocess
import sys
import threading

MAX_MESSAGE = 16 * 1024 * 1024
INSERT_BLOB = re.compile(rb'insert\s+into\s+"(?:kufang"\.")?blob"', re.I)
INSERT_EFFECT = re.compile(rb'insert\s+into\s+"(?:kufang"\.")?outbox_effect"', re.I)


def messages(buffer, startup=False):
    """Yield complete PostgreSQL v3 frames without interpreting SQL parameters."""
    while len(buffer) >= (4 if startup else 5):
        prefix = 0 if startup else 1
        length = struct.unpack_from("!I", buffer, prefix)[0]
        if length < 4 or length > MAX_MESSAGE:
            raise ValueError("unexpected PostgreSQL frame size")
        end = prefix + length
        if len(buffer) < end:
            return
        frame = bytes(buffer[:end])
        del buffer[:end]
        yield frame, startup
        startup = False


class Tripwire:
    def __init__(self, mode):
        self.mode = mode
        self.wrote_effect = False
        self.commit_sent = False

    def inspect(self, frontend, frame):
        payload = frame[5:]
        if frontend and frame[:1] in (b"Q", b"P"):
            if INSERT_BLOB.search(payload) and self.mode in ("before-effect", "oom-before-effect"):
                return "derivative durable, first blob write unsent"
            if INSERT_EFFECT.search(payload):
                self.wrote_effect = True
            if self.wrote_effect and frame[:1] == b"Q" and payload.rstrip(b";\0 ").upper() == b"COMMIT":
                self.commit_sent = True
        if not frontend and self.mode == "after-commit" and self.commit_sent:
            if frame[:1] == b"C" and payload == b"COMMIT\0":
                return "PostgreSQL confirmed COMMIT; CommandComplete withheld"
        return None


def relay(client, destination, mode, trip):
    with client, socket.create_connection((destination, 5432), timeout=10) as upstream, selectors.DefaultSelector() as sel:
        sel.register(client, selectors.EVENT_READ, True)
        sel.register(upstream, selectors.EVENT_READ, False)
        buffers = {True: bytearray(), False: bytearray()}
        startup = True
        wire = Tripwire(mode)
        while True:
            for key, _ in sel.select(timeout=15):
                frontend = key.data
                data = key.fileobj.recv(65536)
                if not data:
                    return
                buffers[frontend].extend(data)
                for frame, initial in messages(buffers[frontend], startup and frontend):
                    if initial:
                        if frame[4:8] != b"\x00\x03\x00\x00":
                            raise ValueError("worker must connect with PostgreSQL v3 and SSL disabled")
                        startup = False
                    else:
                        fault = wire.inspect(frontend, frame)
                        if fault:
                            trip(fault)
                            return
                    (upstream if frontend else client).sendall(frame)


def force_cgroup_oom(worker):
    cgroup = Path("/sys/fs/cgroup")
    limit = int((cgroup / "memory.max").read_text())
    if limit != 320 * 1024**2 or (cgroup / "memory.swap.max").read_text().strip() != "0":
        raise ValueError("OOM fixture requires the exact stress worker cap and no swap")

    def oom_kills():
        return int(dict(line.split() for line in (cgroup / "memory.events").read_text().splitlines())["oom_kill"])

    before = oom_kills()
    # Select the stalled worker as the kernel's victim and charge the pressure
    # generator to the same bounded cgroup. The relay stays alive to record proof.
    Path(f"/proc/{worker.pid}/oom_score_adj").write_text("1000")
    pressure = []
    for _ in range(80):
        if worker.poll() is not None:
            break
        allocation = bytearray(4 * 1024**2)
        allocation[::4096] = bytes([1]) * (len(allocation) // 4096)
        pressure.append(allocation)
    if worker.wait(timeout=5) != -9 or oom_kills() != before + 1:
        raise ValueError("the kernel did not OOM-kill exactly the stalled worker")
    return {"memoryMaxBytes": limit, "swapMaxBytes": 0, "oomKills": 1}


def main(mode, job_id):
    if mode not in ("before-effect", "after-commit", "oom-before-effect") or not job_id.isdigit():
        raise SystemExit("usage: pg_fault.py {before-effect|after-commit|oom-before-effect} JOB_ID")
    destination = os.environ["DB_HOST"]
    if destination != "db":
        raise SystemExit("S2 relay must use its own Compose database")
    with socket.create_server(("127.0.0.1", 0)) as listener:
        listener.settimeout(.25)
        env = os.environ | {"DB_HOST": "127.0.0.1", "DB_PORT": str(listener.getsockname()[1]),
                            "DB_SSLMODE": "disable", "PGGSSENCMODE": "disable"}
        with subprocess.Popen(["php", "artisan", "kufang:worker-once", job_id], env=env) as worker:
            triggered = threading.Event()
            reasons = []
            threads = []
            proof = {}

            def trip(reason):
                if mode == "oom-before-effect":
                    proof.update(force_cgroup_oom(worker))
                else:
                    worker.kill()
                reasons.append(reason)
                triggered.set()

            def serve(client):
                try:
                    relay(client, destination, mode, trip)
                except (OSError, ValueError) as error:
                    if not triggered.is_set():
                        print(type(error).__name__, str(error), file=sys.stderr, flush=True)

            while worker.poll() is None and not triggered.is_set():
                try:
                    client, _ = listener.accept()
                except TimeoutError:
                    continue
                thread = threading.Thread(target=serve, args=(client,), daemon=True)
                threads.append(thread)
                thread.start()
            status = worker.wait(timeout=10)
            for thread in threads:
                thread.join(timeout=.25)
    print(json.dumps({"mode": mode, "fault": reasons[0] if reasons else None, "workerExit": status} | proof))
    return 0 if reasons and status == -9 else 1


if __name__ == "__main__":
    raise SystemExit(main(*sys.argv[1:]))
