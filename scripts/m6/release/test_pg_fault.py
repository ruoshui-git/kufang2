import struct
import unittest

from pg_fault import Tripwire, messages


def frame(kind, body):
    return kind + struct.pack("!I", len(body) + 4) + body


class WireTests(unittest.TestCase):
    def test_fragmented_startup_followed_by_multiple_v3_frames(self):
        handshake = struct.pack("!II", 8, 196608)
        select = frame(b"Q", b"SELECT 1\0")
        commit = frame(b"Q", b"COMMIT\0")
        pending = bytearray(handshake[:6])
        self.assertEqual(list(messages(pending, True)), [])
        pending.extend(handshake[6:] + select + commit[:3])
        self.assertEqual(list(messages(pending, True)), [(handshake, True), (select, False)])
        pending.extend(commit[3:])
        self.assertEqual(list(messages(pending)), [(commit, False)])
        self.assertEqual(pending, b"")

    def test_reject_invalid_message_length(self):
        with self.assertRaises(ValueError):
            list(messages(bytearray(b"Q" + struct.pack("!I", 3))))

    def test_blob_insert_is_withheld_after_the_worker_durable_write(self):
        for mode in ("before-effect", "oom-before-effect"):
            with self.subTest(mode=mode):
                ctl = Tripwire(mode)
                self.assertIsNone(ctl.inspect(True, frame(b"Q", b'SELECT * FROM "blob"\0')))
                self.assertEqual(ctl.inspect(True, frame(b"P", b'\0insert into "kufang"."blob" values ($1)\0')),
                                 "derivative durable, first blob write unsent")

    def test_exact_commit_ack_is_withheld_after_publication_write(self):
        ctl = Tripwire("after-commit")
        commit = frame(b"Q", b"COMMIT\0")
        ack = frame(b"C", b"COMMIT\0")
        self.assertIsNone(ctl.inspect(True, commit))
        self.assertIsNone(ctl.inspect(False, ack))
        self.assertIsNone(ctl.inspect(True, frame(b"P", b'\0insert into "outbox_effect" values ($1)\0')))
        self.assertIsNone(ctl.inspect(False, frame(b"C", b"INSERT 0 1\0")))
        self.assertIsNone(ctl.inspect(True, commit))
        self.assertEqual(ctl.inspect(False, ack), "PostgreSQL confirmed COMMIT; CommandComplete withheld")

    def test_error_or_rollback_ack_never_counts_as_a_commit(self):
        ctl = Tripwire("after-commit")
        ctl.inspect(True, frame(b"P", b'\0insert into "kufang"."outbox_effect" values ($1)\0'))
        ctl.inspect(True, frame(b"Q", b"COMMIT\0"))
        self.assertIsNone(ctl.inspect(False, frame(b"E", b"ROLLBACK\0")))
        self.assertIsNone(ctl.inspect(False, frame(b"C", b"ROLLBACK\0")))


if __name__ == "__main__":
    unittest.main()
