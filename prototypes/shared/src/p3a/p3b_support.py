"""P3b fixture connections, independent observations and engine control adapters."""

import errno
import hashlib
import os
import pty
import re
import select
import subprocess
import termios
import time
from contextlib import contextmanager
from pathlib import Path

from .setup import principal
from .wire import request_digest

# Published Argon2id test vector for the synthetic input below, with a 16-byte salt.
FIXTURE_PASSWORD = "P3b synthetic pass phrase"
FIXTURE_PHC = (
    "$argon2id$v=19$m=19456,t=2,p=1$cDNiLWZpeHR1cmUtc2FsdA"
    "$59bSSzlqGvQ1itPptCnj/lUvSNzS51aqs/qfwNIL17s"
)


def sha256(content):
    return hashlib.sha256(content).hexdigest()


def account(case, name, *, enabled=True):
    identity = principal(name).id
    login = "synthetic-" + name
    case.seed.execute("""
        INSERT INTO kufang.account (id,login,password_hash,enabled) VALUES (%s,%s,%s,%s)
    """, (identity, login, FIXTURE_PHC, enabled))
    return identity, login


def grant(name, place=None, mode="direct"):
    return {"name": name, "placeId": place, "mode": mode}


def set_grants(case, account_id, grants):
    key = case.request_key()
    body = {"accountId": account_id, "grants": grants}
    result = case.mutate("/admin/grants", body, request_key=key, method="PUT", status=200)
    expected = sorted(grants, key=lambda entry: (entry["name"], entry["placeId"] or ""))
    case.equal(result, body | {"grants": expected}, "canonical complete grant replacement response")
    verify_receipt(case, principal("admin").id, key, "PUT /admin/grants", 200, result,
                   request_digest("PUT /admin/grants", body | {"grants": expected}))
    actual = rows(case, """SELECT name,place_id::text AS "placeId", mode FROM capability
                WHERE account_id=%s ORDER BY name COLLATE "C", place_id NULLS FIRST""", account_id)
    case.equal(actual, expected, "grant replacement persisted exactly and retained no old grants")
    return result


def row(case, query, *args):
    with case.db.snapshot():
        return case.db.one(query, args)


def rows(case, query, *args):
    with case.db.snapshot():
        return case.db.rows(query, args)


def verify_receipt(case, actor_id, request_key, command, status, data, expected_digest):
    saved = case.db.receipt(actor_id, request_key, command)
    case.check(saved is not None, "finished receipt persisted")
    case.equal(saved["digest"], expected_digest, "independent request digest")
    case.equal(saved["response"], {"data": data}, "receipt stores the exact response envelope")
    case.equal(saved["http_status"], status, "receipt stores original status")
    return saved["targets"]


def worker_invariants(case):
    try:
        mismatch = rows(case, """
            SELECT o.id FROM outbox o LEFT JOIN outbox_effect e ON e.outbox_id=o.id
            WHERE (o.state='done') <> (e.outbox_id IS NOT NULL) ORDER BY o.id
        """)
        case.equal(mismatch, [], "exactly one effect for every completed job and no premature effects")
    except Exception:
        case.result.reconciliation_failures += 1
        raise


class Adapter:
    def __init__(self, executable):
        path = Path(executable)
        if not path.is_absolute() or not path.is_file() or not os.access(path, os.X_OK):
            raise ValueError("P3B_ENGINE_RUN must name an absolute executable wrapper")
        self.executable = path

    def run(self, *argv, env=None, input_=None):
        try:
            result = subprocess.run(
                [self.executable, *argv], env=os.environ | (env or {}),
                input=input_, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=30, check=False,
            )
        except subprocess.TimeoutExpired as error:
            raise TimeoutError(f"{argv[0]} exceeded the control timeout") from error
        if result.returncode:
            raise RuntimeError(f"{argv[0]} exited {result.returncode}")
        return result.stdout

    def worker(self, job, *, clock, before=None, after=None, fault=None):
        assert re.fullmatch(r"[1-9][0-9]*", job)
        env = {"P3B_WORKER_CLOCK": clock}
        for key, gate in (("BEFORE_PUBLISH", before), ("AFTER_COMMIT", after)):
            if gate is not None:
                env[f"P3B_WORKER_GATE_{key}"] = str(gate)
        if fault is not None:
            env["P3B_WORKER_FAULT"] = fault
        self.run("worker-once", job, env=env)

    def media(self, action, digest, data=None):
        assert action in ("read", "remove", "restore") and re.fullmatch("[a-f0-9]{64}", digest)
        return self.run("test-media", action, digest, input_=data)

    @contextmanager
    def missing_media(self, digest):
        content = self.media("read", digest)
        if sha256(content) != digest:
            raise AssertionError("durable fixture bytes differed before the missing-file simulation")
        self.media("remove", digest)
        try:
            yield
        finally:
            self.media("restore", digest, content)

    def reset(self, account_id, reason, password, *, before=None):
        env = os.environ.copy()
        if before is not None:
            env["P3B_RESET_GATE_BEFORE_COMMIT"] = str(before)
        pid, tty = pty.fork()
        if pid == 0:
            os.execve(self.executable, [str(self.executable), "password-reset",
                                       "--account", account_id, "--reason", reason], env)
        deadline = time.monotonic() + 25
        reaped = False
        try:
            for _ in range(2):
                wait_hidden_prompt(tty, deadline)
                os.write(tty, password.encode() + b"\n")
            while time.monotonic() < deadline:
                if select.select([tty], [], [], 0.05)[0]:
                    try:
                        os.read(tty, 4096)
                    except OSError as error:
                        if error.errno != errno.EIO:
                            raise
                done, status = os.waitpid(pid, os.WNOHANG)
                if done:
                    reaped = True
                    if os.waitstatus_to_exitcode(status):
                        raise RuntimeError("password-reset exited unsuccessfully")
                    return
            raise TimeoutError("password-reset did not finish")
        finally:
            os.close(tty)
            if not reaped:
                try:
                    os.kill(pid, 9)
                except ProcessLookupError:
                    pass
                os.waitpid(pid, 0)


def wait_hidden_prompt(tty, deadline):
    seen = b""
    while time.monotonic() < deadline:
        if select.select([tty], [], [], 0.05)[0]:
            try:
                chunk = os.read(tty, 4096)
            except OSError as error:
                if error.errno != errno.EIO:
                    raise
                raise RuntimeError("password-reset closed before both hidden prompts") from error
            seen = (seen + chunk)[-4096:]
        if seen and not termios.tcgetattr(tty)[3] & termios.ECHO:
            return
    raise TimeoutError("password-reset did not show a hidden terminal prompt")
