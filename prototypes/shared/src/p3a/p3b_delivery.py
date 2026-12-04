"""Private byte delivery, independent export reconciliation and recovery schedules."""

import re
import select
import socket
import struct
import zlib
from datetime import timedelta
from uuid import UUID

from .commands import at, effects, expect_balance, issue, line, move, receipt, time_at
from .p3b_auth import sign_in
from .p3b_support import account, grant, row, rows, set_grants, sha256, verify_receipt, worker_invariants
from .p3b_workflows import create_draft, expect_failed_draft_job
from .runner import Gates
from .seeds import png
from .setup import principal
from .wire import CLOCK, FILTER, instant, request_digest

PNG_HEADER = b"\x89PNG\r\n\x1a\n"
CSV_COLUMNS = ("placeId", "itemId", "lotId", "unitId", "condition", "qty", "baseUnit",
               "itemCode", "itemName", "expiry")


def image(width=320, height=160, color=b"\xab\x12\x23", *, level=zlib.Z_DEFAULT_COMPRESSION):
    def chunk(tag, body):
        return struct.pack(">I", len(body)) + tag + body + struct.pack(">I", zlib.crc32(tag + body))
    compressor = zlib.compressobj(level)
    scanline = b"\0" + color * width
    pixels = b"".join(compressor.compress(scanline) for _ in range(height)) + compressor.flush()
    return (PNG_HEADER + chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0))
            + chunk(b"IDAT", pixels) + chunk(b"IEND", b""))


def png_size(data):
    if not data.startswith(PNG_HEADER):
        raise AssertionError("thumbnail is not PNG")
    pos = len(PNG_HEADER)
    size = None
    compressed = bytearray()
    while pos + 12 <= len(data):
        length, kind = struct.unpack_from(">I4s", data, pos)
        end = pos + 8 + length
        if end + 4 > len(data):
            raise AssertionError("truncated PNG chunk")
        body = data[pos + 8:end]
        if zlib.crc32(kind + body) != struct.unpack_from(">I", data, end)[0]:
            raise AssertionError("incorrect PNG chunk checksum")
        if kind == b"IHDR" and pos == len(PNG_HEADER) and length == 13:
            width, height, depth, color, _, _, interlace = struct.unpack(">IIBBBBB", body)
            size = width, height
        elif kind == b"IDAT":
            compressed.extend(body)
        elif kind == b"IEND" and not length and end + 4 == len(data) and size and compressed:
            channels = {0: 1, 2: 3, 3: 1, 4: 2, 6: 4}.get(color)
            if not channels or not (0 < width <= 256 and 0 < height <= 256):
                raise AssertionError("invalid thumbnail dimensions or pixel format")
            pixel_data = zlib.decompressobj()
            scanlines = pixel_data.decompress(compressed, 1024 * 1024)
            if not pixel_data.eof or pixel_data.unused_data:
                raise AssertionError("invalid or oversized PNG compressed data")
            if not scanlines or (not interlace and len(scanlines) != height * (1 + (width * channels * depth + 7) // 8)):
                raise AssertionError("invalid decoded thumbnail data")
            if not interlace and any(scanlines[j] > 4 for j in range(0, len(scanlines), len(scanlines) // height)):
                raise AssertionError("invalid PNG row filter")
            return size
        pos = end + 4
    raise AssertionError("incomplete PNG file")


def upload(case, data, *, actor="admin", clock=CLOCK, digest=None, media="image/png", request_key=None, **options):
    wanted = digest if digest is not None else sha256(data)
    headers = {"Content-Type": media, "X-P3A-Clock": clock}
    if wanted:
        headers["X-Content-Sha256"] = wanted
    return case.mutate("/uploads", data, actor=actor, request_key=request_key, headers=headers, **options)


def staged(case, data, *, actor="admin", clock=CLOCK, request_key=None, media="image/png"):
    key = request_key or case.request_key()
    wanted = sha256(data)
    got = upload(case, data, actor=actor, clock=clock, request_key=key, media=media)
    case.equal(got, {"uploadId": got["uploadId"], "digest": wanted, "bytes": len(data)}, "upload response")
    metadata = row(case, """SELECT s.actor_id,s.digest,s.expires_at,b.byte_length,b.media_type
        FROM staged_upload s JOIN blob b USING(digest) WHERE s.id=%s""", got["uploadId"])
    case.equal(tuple(metadata.values()), (UUID(principal(actor).id),
                                          wanted, instant(clock) + timedelta(hours=24),
                                          len(data), "image/png"), "exact staging ownership, digest, format and expiry")
    case.equal(case.adapter.media("read", wanted), data, "staged bytes durable before receipt arrives")
    verify_receipt(case, principal(actor).id, key, "POST /uploads", 201, got,
                   request_digest("POST /uploads", {"digest": wanted, "mediaType": "image/png"}))
    return got["uploadId"]


def bearing(item, place, upload_id):
    return receipt(item, place, "3") | {
        "evidence": [{"uploadId": upload_id, "filename": "synthetic-original.png", "required": True}],
    }


def attachment(case, posted, digest):
    case.equal(len(posted["attachmentIds"]), 1, "one visible evidence association")
    aid = posted["attachmentIds"][0]
    saved = row(case, """SELECT event_id,digest,required,detached,role,filename FROM attachment WHERE id=%s""", aid)
    case.equal(saved, {"event_id": int(posted["eventId"]), "digest": digest, "required": True, "detached": False,
                       "role": "evidence", "filename": "synthetic-original.png"}, "required evidence parent and blob")
    job = row(case, """SELECT id,state,effect_key FROM outbox WHERE topic='thumbnail'
                     AND split_part(effect_key, ':', 1)=%s""", digest)
    case.check(job is not None and job["effect_key"].startswith(digest + ":")
               and len(job["effect_key"]) > len(digest) + 1, "one durable logical thumbnail intent")
    return aid, str(job["id"])


def download(case, aid, *, variant="original", actor="admin", headers=None, status=200, code=None):
    response = case.client.exchange("GET", f"/attachments/{aid}/{variant}", actor=actor, headers=headers)
    if status != 200:
        case.expect(response.json(), status, code=code)
        return None
    case.equal(response.status, 200, "authorized private byte delivery status")
    case.check(bool(response.content), "authorized delivery includes complete bytes")
    cache = {part.strip().lower() for name, value in response.headers if name.lower() == "cache-control"
             for part in value.split(",")}
    case.check({"private", "no-store"} <= cache and
               not any(part.partition("=")[0].strip() in {"max-age", "s-maxage"} for part in cache),
               "private delivery requires private and no-store without a cache lifetime")
    case.result.allowed += 1
    return response.content


def upload_validation(case):
    f = case.fixture()
    operator = f.actor("operator", "read", "receipt", "attach")
    item = f.item()
    data = png(601)
    key = case.request_key()
    for supplied in ("", sha256(data).upper(), "a" * 63, "0" * 64):
        upload(case, data, digest=supplied, status=422, code="INVALID_FIELD", field="/digest")
    for content, media in ((data, "application/octet-stream"), (data, "image/png; charset=x"),
                           (data, "image/jpeg"), (data[:-12], "image/png"),
                           (b"not a synthetic image", "image/png")):
        upload(case, content, media=media, request_key=key, status=415, code="UNSUPPORTED_MEDIA")
    oversized = image(2500, 2250, level=0)
    case.check(len(oversized) > 16 * 1024 * 1024, "valid synthetic PNG exceeds the byte limit")
    upload(case, oversized, media="application/octet-stream", request_key=key,
           status=415, code="UNSUPPORTED_MEDIA")
    upload(case, b"x" * len(PNG_HEADER) + oversized[len(PNG_HEADER):], request_key=key, status=413, code="LIMIT")
    # Both PNGs have valid IHDR and IDAT chunks but lack a terminator. The small
    # one above reaches decode, and the large one fails at the dimension check.
    upload(case, image(10001, 5000)[:-12], request_key=key, status=413, code="LIMIT")
    uid = staged(case, data, request_key=key, media="IMAGE/PNG")
    case.equal(upload(case, data, request_key=key, replay=True),
               {"uploadId": uid, "digest": sha256(data), "bytes": len(data)}, "case-normalized upload replay")
    case.mutate("/receipts", bearing(item, f.a, uid), actor=operator, status=404, code="NOT_FOUND")
    held = staged(case, png(602), clock=time_at(-1440, microseconds=-1))
    case.mutate("/receipts", bearing(item, f.a, held), status=409, code="FILE_REQUIRED", field="/evidence/0/uploadId")
    request_key = case.request_key()
    wanted = sha256(data)
    with case.adapter.missing_media(wanted):
        case.mutate("/receipts", bearing(item, f.a, uid), request_key=request_key, status=409, code="FILE_REQUIRED",
                    field="/evidence/0/uploadId")
    posted = case.mutate("/receipts", bearing(item, f.a, uid), request_key=request_key)
    aid, _ = attachment(case, posted, wanted)
    case.equal(download(case, aid), data, "repaired missing staging bytes can post exactly once using original key")
    case.equal(case.mutate("/receipts", bearing(item, f.a, uid), request_key=request_key, replay=True,
                           headers={"X-P3A-Clock": time_at(1441)}), posted, "completed evidence replays after expiry")
    case.reconcile()


def evidence_attach_grant(case):
    f = case.fixture()
    operator = f.actor("operator", "read", "receipt", "attach")
    identity = principal(operator).id
    denied = [grant("read", f.a), grant("receipt", f.a), grant("catalog_read")]
    allowed = [*denied, grant("attach", f.a)]
    item = f.item()
    data = png(704)
    uid = staged(case, data, actor=operator)
    direct = bearing(item, f.a, uid)
    direct_key, confirm_key = case.request_key(), case.request_key()
    path, _ = create_draft(case, f, item, actor=operator, evidence=direct["evidence"])
    confirmed_path = path + "/confirm"
    reviewed = {"expectedVersion": 1}
    set_grants(case, identity, denied)
    case.mutate("/receipts", direct, actor=operator, request_key=direct_key, status=403, code="FORBIDDEN")
    case.mutate(confirmed_path, reviewed, actor=operator, request_key=confirm_key, status=403, code="FORBIDDEN")
    case.mutate(path + "/queue", reviewed, actor=operator, status=403, code="FORBIDDEN")
    expect_balance(case, item, f.a, "0")

    set_grants(case, identity, allowed)
    job = case.mutate(path + "/queue", reviewed, actor=operator, status=202)["jobId"]
    set_grants(case, identity, denied)
    expect_failed_draft_job(case, job, "FORBIDDEN", actor=operator)
    expect_balance(case, item, f.a, "0")

    set_grants(case, identity, allowed)
    posted = case.mutate("/receipts", direct, actor=operator, request_key=direct_key)
    case.posted(posted, kind="receipt", effects=effects((f.stock_key(item), "3")))
    attachment(case, posted, sha256(data))
    posted = case.mutate(confirmed_path, reviewed, actor=operator, request_key=confirm_key)
    case.posted(posted, kind="receipt", effects=effects((f.stock_key(item), "2")))
    attachment(case, posted, sha256(data))
    queued_path, _ = create_draft(case, f, item, actor=operator, index=1, evidence=direct["evidence"])
    job = case.mutate(queued_path + "/queue", reviewed, actor=operator, status=202)["jobId"]
    case.adapter.worker(job, clock=CLOCK)
    final = case.get(f"/jobs/{job}", actor=operator)
    case.equal(final, {"id": job, "status": "done", "eventId": final["eventId"], "errorCode": None},
               "a queued receipt with current attach finishes")
    posted = case.get(f"/events/{final['eventId']}", actor=operator)
    case.posted(posted, kind="receipt", effects=effects((f.stock_key(item), "2")))
    attachment(case, posted, sha256(data))
    expect_balance(case, item, f.a, "7")
    worker_invariants(case)
    case.reconcile()


def duplicate_evidence_digests(case):
    for index, first_required in enumerate((False, True)):
        f = case.fixture(f"-{index}")
        item = f.item()
        data = png(705 + index * 2)
        ids = sorted((staged(case, data), staged(case, data)), reverse=True)
        case.check(ids[0] != ids[1], "two separately staged uploads have distinct identities")
        other = staged(case, png(706 + index * 2))
        evidence = [{"uploadId": uid, "filename": f"synthetic-{n}.png", "required": required}
                    for n, (uid, required) in enumerate(zip(ids, (first_required, not first_required)))]
        clean = [evidence[0], evidence[1] | {"uploadId": other}]
        direct_key, queue_key = case.request_key(), case.request_key()
        body = receipt(item, f.a) | {"evidence": evidence}
        duplicate = {"status": 409, "code": "IDENTITY_CONFLICT", "field": "/evidence/1/uploadId"}
        case.mutate("/receipts", body, request_key=direct_key, **duplicate)
        path, draft = create_draft(case, f, item, evidence=evidence)
        reviewed = {"expectedVersion": 1}
        case.mutate(path + "/confirm", reviewed, **duplicate)
        case.mutate(path + "/queue", reviewed, request_key=queue_key, **duplicate)
        expect_balance(case, item, f.a, "0")

        posted = case.mutate("/receipts", body | {"evidence": clean}, request_key=direct_key)
        case.posted(posted, kind="receipt", effects=effects((f.stock_key(item), "1")))
        case.equal(len(posted["attachmentIds"]), 2, "distinct bytes attach with either required/optional order")
        edited = case.mutate(path, reviewed | {"input": draft["input"] | {"evidence": clean}},
                             method="PUT", status=200)
        job = case.mutate(path + "/queue", {"expectedVersion": edited["version"]},
                          request_key=queue_key, status=202)["jobId"]
        case.adapter.worker(job, clock=CLOCK)
        result = case.get(f"/jobs/{job}")
        case.equal(result, {"id": job, "status": "done", "eventId": result["eventId"], "errorCode": None},
                   "distinct bytes allow the queued workflow to post")
        case.effects(result["eventId"], effects((f.stock_key(item), "2")))
        case.equal(len(rows(case, "SELECT digest FROM attachment WHERE event_id=%s", result["eventId"])),
                   2, "the queued control publishes both distinct associations")
        expect_balance(case, item, f.a, "3")
    worker_invariants(case)
    case.reconcile()


def media_and_fencing(case):
    f = case.fixture()
    operator = f.actor("operator", "read", "receipt", "attach")
    item = f.item()
    data = image()
    wanted = sha256(data)
    a_upload = staged(case, data, actor=operator)
    b_upload = staged(case, data)
    a = case.mutate("/receipts", bearing(item, f.a, a_upload), actor=operator)
    b = case.mutate("/receipts", bearing(item, f.b, b_upload))
    aid, job = attachment(case, a, wanted)
    bid, bjob = attachment(case, b, wanted)
    case.check(aid != bid, "deduplication preserves separate private associations")
    case.equal(bjob, job, "the same digest shares one derivative intent")
    case.equal(download(case, aid, actor=operator), data, "A parent permits original")
    case.equal(download(case, bid), data, "B parent permits original for a scoped administrator")
    download(case, aid, variant="thumbnail", actor=operator, status=409, code="FILE_PENDING")
    download(case, bid, actor=operator, status=404, code="NOT_FOUND")
    download(case, bid, variant="thumbnail", actor=operator, status=404, code="NOT_FOUND")
    download(case, bid, actor=None, status=401, code="UNAUTHENTICATED")
    with Gates(case.controller_dsn, case) as gates:
        old, new = gates.hold("Worker-Old"), gates.hold("Worker-New")
        older = gates.parallel(case.adapter.worker, job, clock=CLOCK, before=Gates.number(old))
        gates.arrived(old)
        leased = row(case, "SELECT state,lease_token,lease_until FROM outbox WHERE id=%s", job)
        case.check(leased["state"] == "leased" and leased["lease_token"] is not None,
                   "first lease commits before producing bytes")
        case.equal(leased["lease_until"], instant(time_at(1)), "60 second worker lease")
        case.equal(row(case, "SELECT * FROM outbox_effect WHERE outbox_id=%s", job), None,
                   "bytes-before-metadata pause has no visible worker effect")
        renewed_at = time_at(1, microseconds=1)
        newer = gates.parallel(case.adapter.worker, job, clock=renewed_at, before=Gates.number(new))
        gates.arrived(new)
        newer_lease = row(case, "SELECT state,lease_token FROM outbox WHERE id=%s", job)
        case.check(newer_lease["state"] == "leased" and newer_lease["lease_token"] != leased["lease_token"],
                   "expired lease reclaimed with a distinct token")
        gates.release(old)
        older.result()
        case.equal(row(case, "SELECT state,lease_token FROM outbox WHERE id=%s", job), newer_lease,
                   "stale worker cannot publish over a newer lease")
        case.equal(row(case, "SELECT * FROM outbox_effect WHERE outbox_id=%s", job), None,
                   "stale worker produced no effect while replacement still paused")
        download(case, aid, variant="thumbnail", status=409, code="FILE_PENDING")
        gates.release(new)
        newer.result()
    case.result.retries += 1
    worker_invariants(case)
    thumbnail(case, aid, wanted, (256, 128))
    case.equal(download(case, aid, variant="thumbnail", actor=operator),
               download(case, bid, variant="thumbnail"), "both authorized parents see the same derivative bytes")
    download(case, bid, variant="thumbnail", actor=operator, status=404, code="NOT_FOUND")

    owner, login = account(case, "p3b-media-viewer")
    set_grants(case, owner, [grant("read", f.a), grant("catalog_read")])
    auth = sign_in(case, owner, login)
    case.equal(download(case, aid, actor=None, headers=auth), data, "separate reader can fetch visible bytes")
    download(case, aid, variant="thumbnail", actor=None, headers=auth)
    set_grants(case, owner, [grant("catalog_read")])
    for variant in ("original", "thumbnail"):
        download(case, aid, variant=variant, actor=None, headers=auth, status=404, code="NOT_FOUND")
    expect_balance(case, item, f.a, "3")
    expect_balance(case, item, f.b, "3")
    case.reconcile()


def thumbnail(case, aid, original_digest, dimensions):
    payload = download(case, aid, variant="thumbnail")
    case.equal(png_size(payload), dimensions, "thumbnail dimensions preserve aspect ratio without upscaling")
    digest = sha256(payload)
    matches = rows(case, """SELECT d.profile,d.digest,b.byte_length,b.media_type FROM derivative d
                         JOIN blob b ON b.digest=d.digest WHERE original_digest=%s""", original_digest)
    case.equal(len(matches), 1, "one published derivative per original fixture")
    case.equal((matches[0]["digest"], matches[0]["byte_length"], matches[0]["media_type"]),
               (digest, len(payload), "image/png"), "DB points to the bytes the private route delivered")
    case.equal(case.adapter.media("read", digest), payload, "independently read derivative volume checksum")


def csv_cell(value):
    text = "" if value is None else str(value)
    return '"' + text.replace('"', '""') + '"'


def literal_text(value):
    return "'" + value if value.lstrip(" ").startswith(("=", "+", "-", "@", "\t", "\r", "\n")) else value


def csv_bytes(records):
    lines = [CSV_COLUMNS]
    for record in records:
        record = dict(record)
        for name in ("itemCode", "itemName"):
            record[name] = literal_text(record[name])
        lines.append(tuple(record[name] for name in CSV_COLUMNS))
    return ("\n".join(",".join(map(csv_cell, row_)) for row_ in lines) + "\n").encode()


def enqueue_report(case, actor_id, auth, filter_, scope, *, request_key=None):
    body = {"filters": filter_}
    request_key = request_key or case.request_key()
    response = case.mutate("/reports", body, actor=None, headers=auth, request_key=request_key, status=202)
    rid = response["id"]
    case.check(re.fullmatch(r"[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}", rid), "server report UUID")
    case.equal(response, {"id": rid, "status": "queued"}, "queued report response")
    case.equal(case.mutate("/reports", {"filters": FILTER | filter_}, actor=None, headers=auth,
                           request_key=request_key, status=202, replay=True), response, "report normalization and replay")
    saved = row(case, "SELECT query,scope,state FROM report WHERE id=%s", rid)
    case.equal((saved["query"], sorted(map(str, saved["scope"])), saved["state"]),
               (FILTER | filter_, sorted(scope), "queued"), "request freezes exact authorized report leaf set")
    verify_receipt(case, actor_id, request_key, "POST /reports", 202, response,
                   request_digest("POST /reports", {"filters": FILTER | filter_}))
    case.equal(case.get(f"/reports/{rid}", actor=None, headers=auth),
               {"id": rid, "status": "queued", "attachmentId": None, "manifest": None}, "visible queued report")
    job = row(case, "SELECT id,effect_key,state FROM outbox WHERE report_id=%s AND topic='holdings_csv'", rid)
    case.equal((job["effect_key"], job["state"]), (rid, "ready"), "report request and intent committed together")
    return rid, str(job["id"])


def ready_report(case, rid, auth, filter_, cutoff, expected):
    try:
        report = case.get(f"/reports/{rid}", actor=None, headers=auth)
        aid = report["attachmentId"]
        payload = csv_bytes(sorted(expected, key=lambda value: (value["placeId"], value["itemId"], value["condition"])))
        manifest = {"query": FILTER | filter_, "asOf": cutoff, "rowCount": str(len(expected)), "digest": sha256(payload)}
        case.equal(report, {"id": rid, "status": "ready", "attachmentId": aid, "manifest": manifest},
                   "exact independently computed CSV manifest")
        case.equal(download(case, aid, actor=None, headers=auth), payload, "exact scoped CSV with literal staff text")
        saved = row(case, """SELECT r.query,r.as_of,r.row_count,r.result_digest,r.snapshot::text AS snapshot,
            a.digest,b.byte_length FROM report r JOIN attachment a ON a.report_id=r.id
            JOIN blob b ON b.digest=a.digest WHERE r.id=%s AND a.id=%s""", rid, aid)
        case.equal(tuple(saved[name] for name in ("query", "as_of", "row_count", "result_digest", "digest", "byte_length")),
                   (manifest["query"], instant(cutoff), len(expected), manifest["digest"], manifest["digest"], len(payload)),
                   "persisted snapshot links to exactly the verified artifact")
        case.check(saved["snapshot"], "recorded PostgreSQL snapshot is retained")
        case.equal(case.adapter.media("read", manifest["digest"]), payload, "independent report file checksum")
        download(case, aid, variant="thumbnail", actor=None, headers=auth, status=404, code="NOT_FOUND")
        return report, saved["snapshot"]
    except Exception:
        case.result.reconciliation_failures += 1
        raise


def csv_record(place, item, code, name, qty):
    return {"placeId": place, "itemId": item, "lotId": None, "unitId": None, "condition": "fit",
            "qty": qty, "baseUnit": "ea", "itemCode": code, "itemName": name, "expiry": "none"}


def reports(case):
    f = case.fixture()
    name, code = '  =SYNTHETIC("sample")', "SYN-P3B-CSV"
    item = f.item(name=name, code=code)
    case.mutate("/receipts", receipt(item, f.a, "5", when=time_at(-30)))
    case.mutate("/issues", issue(item, f.a, "2", when=time_at(-20)))
    case.mutate("/receipts", receipt(item, f.b, "7", when=time_at(-30)))
    a_only = [grant("read", f.a), grant("report", f.a), grant("catalog_read")]
    full = [*a_only, grant("read", f.b), grant("report", f.b)]
    a_reader, a_login = account(case, "p3b-report-a")
    both, both_login = account(case, "p3b-report-ab")
    set_grants(case, a_reader, a_only)
    set_grants(case, both, full)
    auth_a = sign_in(case, a_reader, a_login)
    auth_both = sign_in(case, both, both_login)
    case.mutate("/reports", {"filters": {"placeId": f.b}}, actor=None, headers=auth_a,
                status=404, code="NOT_FOUND")
    set_grants(case, a_reader, [grant("read", f.a), grant("catalog_read")])
    case.mutate("/reports", {"filters": {"placeId": f.a}}, actor=None, headers=auth_a,
                status=403, code="FORBIDDEN")
    case.mutate("/reports", {"filters": {}}, actor=None, headers=auth_a, status=403, code="FORBIDDEN")
    set_grants(case, a_reader, [grant("read", f.temple_a), grant("report", f.temple_a),
                               grant("report", f.c, "deny"), grant("catalog_read")])
    query = {"itemId": item, "asOf": time_at(-15)}
    a3 = csv_record(f.a, item, code, name, "3")
    a6 = csv_record(f.a, item, code, name, "6")
    b7 = csv_record(f.b, item, code, name, "7")
    a_report, a_job = enqueue_report(case, a_reader, auth_a, query, (f.a,))
    case.adapter.worker(a_job, clock=CLOCK)
    ready_report(case, a_report, auth_a, query, query["asOf"], [a3])
    case.mutate("/reports", {"filters": {"placeId": f.c}}, actor=None, headers=auth_a,
                status=403, code="FORBIDDEN")
    before_id, before_job = enqueue_report(case, both, auth_both, query, (f.a, f.b))
    case.adapter.worker(before_job, clock=CLOCK)
    report, saved_snapshot = ready_report(case, before_id, auth_both, query, query["asOf"], [a3, b7])
    case.get(f"/reports/{before_id}", actor=None, headers=auth_a, status=404, code="NOT_FOUND")
    download(case, report["attachmentId"], actor=None, headers=auth_a, status=404, code="NOT_FOUND")
    late = case.mutate("/receipts", receipt(item, f.a, "3", when=time_at(-25)))
    membership = row(case, """SELECT pg_visible_in_snapshot(record_tx,%s::pg_snapshot) AS visible
                         FROM event WHERE id=%s""", saved_snapshot, late["eventId"])
    case.equal(membership["visible"], False, "backdated commit is outside saved recorded snapshot")
    case.mutate("/issues", issue(item, f.a, "6", when=time_at(-10)))
    expect_balance(case, item, f.a, "0")
    expect_balance(case, item, f.a, "6", asOf=query["asOf"])
    expected = [a6, b7]
    new_id, new_job = enqueue_report(case, both, auth_both, query, (f.a, f.b))
    case.adapter.worker(new_job, clock=CLOCK)
    ready_report(case, new_id, auth_both, query, query["asOf"], expected)
    again, _ = ready_report(case, before_id, auth_both, query, query["asOf"], [a3, b7])
    case.equal(again, report, "old artifact remains exactly as recorded")
    set_grants(case, both, a_only)
    case.get(f"/reports/{before_id}", actor=None, headers=auth_both, status=404, code="NOT_FOUND")
    download(case, report["attachmentId"], actor=None, headers=auth_both, status=404, code="NOT_FOUND")
    for when in ("generation", "publication"):
        set_grants(case, both, full)
        rid, job = enqueue_report(case, both, auth_both, query, (f.a, f.b))
        if when == "generation":
            set_grants(case, both, a_only)
            case.adapter.worker(job, clock=CLOCK)
        else:
            with Gates(case.controller_dsn, case) as gates:
                gate = gates.hold("Report-Before-Publish")
                future = gates.parallel(case.adapter.worker, job, clock=CLOCK, before=Gates.number(gate))
                gates.arrived(gate)
                set_grants(case, both, a_only)
                gates.release(gate)
                future.result()
        case.get(f"/reports/{rid}", actor=None, headers=auth_both, status=404, code="NOT_FOUND")
        case.equal(row(case, "SELECT state,snapshot::text,as_of,row_count,result_digest FROM report WHERE id=%s", rid),
                   {"state": "failed", "snapshot": None, "as_of": None, "row_count": None, "result_digest": None},
                   "revoked captured scope ends in failure and discloses no narrower artifact")
        case.equal(rows(case, "SELECT id FROM attachment WHERE report_id=%s", rid), [], "no revoked report attachment")
        set_grants(case, both, full)
        case.equal(case.get(f"/reports/{rid}", actor=None, headers=auth_both),
                   {"id": rid, "status": "failed", "attachmentId": None, "manifest": None}, "terminal report status")

    lot_name, lot_code = "Synthetic expiry history", "SYN-P3B-CSV-LOT"
    lot_item = f.item(1, tracking="lot", name=lot_name, code=lot_code)
    lot = f.lot(lot_item, 0, precision="day", first="2026-10-16", last="2026-10-16")
    case.mutate("/receipts", receipt(lot_item, f.a, "2", lot=lot, when=time_at(-25)))
    lot_query = {"placeId": f.a, "itemId": lot_item, "asOf": query["asOf"]}
    lot_record = csv_record(f.a, lot_item, lot_code, lot_name, "2") | {"lotId": lot, "expiry": "valid"}
    prior, prior_job = enqueue_report(case, a_reader, auth_a, lot_query, (f.a,))
    case.adapter.worker(prior_job, clock=CLOCK)
    ready_report(case, prior, auth_a, lot_query, lot_query["asOf"], [lot_record])
    case.mutate(f"/lots/{lot}", {"expectedVersion": 1, "first": "2026-10-14",
                                "last": "2026-10-14", "precision": "day"}, method="PUT", status=200)
    revised, revised_job = enqueue_report(case, a_reader, auth_a, lot_query, (f.a,))
    case.adapter.worker(revised_job, clock=CLOCK)
    ready_report(case, revised, auth_a, lot_query, lot_query["asOf"], [lot_record | {"expiry": "expired"}])
    ready_report(case, prior, auth_a, lot_query, lot_query["asOf"], [lot_record])
    worker_invariants(case)
    case.reconcile()


def report_filter_replay_visibility(case):
    f = case.fixture(same_room=True)
    identity, login = account(case, "p3b-filter-replay")
    leaf_grants = [grant("read", f.a), grant("read", f.b), grant("report", f.room_a), grant("catalog_read")]
    set_grants(case, identity, [*leaf_grants, grant("read", f.room_a)])
    auth = sign_in(case, identity, login)
    query = {"placeId": f.room_a}
    key = case.request_key()
    rid, _ = enqueue_report(case, identity, auth, query, (f.a, f.b), request_key=key)
    leaf_filter = {"filters": {"placeId": f.a}}
    case.mutate("/reports", leaf_filter, actor=None, headers=auth, request_key=key,
                status=409, code="KEY_CONFLICT")
    set_grants(case, identity, leaf_grants)
    case.get(f"/places/{f.room_a}", actor=None, headers=auth, status=404, code="NOT_FOUND")
    for place in (f.a, f.b):
        case.get(f"/places/{place}", actor=None, headers=auth)
    case.get(f"/reports/{rid}", actor=None, headers=auth)
    for body in ({"filters": query}, leaf_filter):
        case.mutate("/reports", body, actor=None, headers=auth, request_key=key, status=404, code="NOT_FOUND")

    set_grants(case, identity, [*leaf_grants, grant("read", f.room_a)])
    case.equal(case.mutate("/reports", {"filters": query}, actor=None, headers=auth, request_key=key,
                           status=202, replay=True), {"id": rid, "status": "queued"},
               "restored filter visibility replays the original report")
    case.reconcile()


def report_serial_filter_replay_visibility(case):
    f = case.fixture()
    item = f.item(tracking="serial")
    serial = "SYN-P3B-REPORT-FILTER-SERIAL"
    unit = f.unit(item, 0, manufacturer=serial)
    case.posted(case.mutate("/receipts", receipt(item, f.b, unit=unit)), kind="receipt",
                places=(f.b,), effects=effects((f.stock_key(item, place=f.b, unit=unit), "1")))
    identity, login = account(case, "p3b-serial-filter-replay")
    leaf_grants = [grant("read", f.a), grant("report", f.a), grant("catalog_read")]
    serial_grants = [*leaf_grants, grant("read", f.b)]
    set_grants(case, identity, serial_grants)
    auth = sign_in(case, identity, login)
    who = {"actor": None, "headers": auth}
    scan = {"type": "unit", "id": unit, "itemId": item}
    case.equal(case.get("/scan", code_query=serial, **who), scan, "requester initially sees serial custody")
    visible_filter = {"placeId": f.a, "itemId": item}
    query = visible_filter | {"unitId": unit}
    key = case.request_key()
    rid, _ = enqueue_report(case, identity, auth, query, (f.a,), request_key=key)
    case.mutate("/reports", {"filters": visible_filter}, request_key=key, status=409, code="KEY_CONFLICT", **who)

    set_grants(case, identity, leaf_grants)
    case.get("/scan", code_query=serial, status=404, code="NOT_FOUND", **who)
    case.equal(case.get(f"/items/{item}", **who)["id"], item, "catalog item remains visible")
    case.equal(case.get(f"/reports/{rid}", **who),
               {"id": rid, "status": "queued", "attachmentId": None, "manifest": None},
               "report remains visible through its frozen leaf")
    for filters in (query, visible_filter):
        case.mutate("/reports", {"filters": filters}, request_key=key, status=404, code="NOT_FOUND", **who)

    set_grants(case, identity, serial_grants)
    case.equal(case.mutate("/reports", {"filters": query}, request_key=key, status=202, replay=True, **who),
               {"id": rid, "status": "queued"}, "restoring serial visibility permits the original replay")
    case.reconcile()


def verify_durable_original(case, aid, expected):
    meta = row(case, """SELECT a.digest,b.byte_length FROM attachment a
                         JOIN blob b ON a.digest=b.digest WHERE a.id=%s AND required AND NOT detached""", aid)
    case.equal(meta, {"digest": sha256(expected), "byte_length": len(expected)}, "required original manifest")
    data = case.adapter.media("read", meta["digest"])
    case.equal((sha256(data), len(data)), (meta["digest"], meta["byte_length"]), "required original bytes match DB manifest")


def recovery_smoke(case):
    for acknowledged in (False, True):
        f = case.fixture("lost-http" if acknowledged else "precommit")
        item = f.item()
        data = png(605 if acknowledged else 604)
        wanted = sha256(data)
        uid = staged(case, data)
        body = bearing(item, f.a, uid)
        key = case.request_key()
        with Gates(case.controller_dsn, case) as gates:
            control = gates.hold("After-Commit" if acknowledged else "Before-Commit")
            if acknowledged:
                connection = case.client.start("POST", "/receipts", body, headers=control, request_key=key)
                try:
                    gates.arrived(control)
                    saved = case.db.receipt(principal("admin").id, key, "POST /receipts")
                    case.check(saved is not None, "write already committed while HTTP response is still held")
                    case.check(not select.select([connection.sock], [], [], 0)[0], "client has received no HTTP response bytes")
                    expect_balance(case, item, f.a, "3")
                finally:
                    if connection.sock is not None:
                        connection.sock.shutdown(socket.SHUT_RDWR)
                    connection.close()
            else:
                initial = case.db.state_hash()
                future = gates.start("POST", "/receipts", body, request_key=key, headers=control)
                pid = gates.arrived(control)
                case.equal(case.db.state_hash(), initial, "pending stock, attachment, receipt and outbox are invisible")
                case.equal(case.adapter.media("read", wanted), data, "original staged and durable before posting commit")
                gates.terminate_staged_writer(control, pid)
                case.expect(future.result(), 503, code="RETRYABLE")
                case.equal(case.db.state_hash(), initial, "precommit database termination rolled everything back")
            gates.release(control)
        recovered = case.mutate("/receipts", body, request_key=key, replay=acknowledged)
        if acknowledged:
            case.equal(saved["response"], {"data": recovered}, "lost HTTP response and durable receipt agree")
        case.equal(case.mutate("/receipts", body, request_key=key, replay=True), recovered,
                   "second reconnect replay consumes no further effects")
        case.posted(recovered, kind="receipt", effects=effects((f.stock_key(item), "3")), line_count=1)
        expect_balance(case, item, f.a, "3")
        aid, job = attachment(case, recovered, wanted)
        verify_durable_original(case, aid, data)
        case.equal(download(case, aid), data, "restored or replayed evidence remains authorized")
        download(case, aid, actor=None, status=401, code="UNAUTHENTICATED")
        if acknowledged:
            # Force the worker-side response fault after a committed publication. The targeted
            # controller kills only the disposable backend holding our postcommit gate.
            with Gates(case.controller_dsn, case) as gates:
                gate = gates.hold("Worker-After-Commit")
                worker = gates.parallel(case.adapter.worker, job, clock=CLOCK, after=Gates.number(gate))
                pid = gates.arrived(gate)
                case.equal(row(case, "SELECT state FROM outbox WHERE id=%s", job)["state"], "done",
                           "worker effect already committed at acknowledgement checkpoint")
                worker_invariants(case)
                durable = case.db.state_hash()
                gates.terminate_waiter(gate, pid, require_xid=False)
                gates.release(gate)
                try:
                    worker.result()
                except RuntimeError:
                    # The control command may return a failing exit when the test gate connection ends.
                    pass
            case.adapter.worker(job, clock=CLOCK)
            case.equal(case.db.state_hash(), durable, "redelivery after worker acknowledgement loss is a no-op")
        else:
            with Gates(case.controller_dsn, case) as gates:
                gate = gates.hold("Worker-Before-Publish")
                worker = gates.parallel(case.adapter.worker, job, clock=CLOCK, before=Gates.number(gate))
                pid = gates.arrived(gate)
                case.equal(row(case, "SELECT state FROM outbox WHERE id=%s", job)["state"], "leased",
                           "worker has a durable lease at its prepublication checkpoint")
                gates.terminate_waiter(gate, pid, require_xid=False)
                gates.release(gate)
                try:
                    worker.result()
                except RuntimeError:
                    pass
            download(case, aid, variant="thumbnail", status=409, code="FILE_PENDING")
            case.adapter.worker(job, clock=time_at(1, microseconds=1))
            case.result.retries += 1
        thumbnail(case, aid, wanted, (1, 1))
        worker_invariants(case)
        # A paired evidence manifest must detect the intentionally missing private file.
        with case.adapter.missing_media(wanted):
            try:
                verify_durable_original(case, aid, data)
            except RuntimeError:
                case.check(True, "independent manifest verification detects omitted original bytes")
            else:
                raise AssertionError("manifest unexpectedly verified with required bytes missing")
        verify_durable_original(case, aid, data)
        case.equal(download(case, aid), data, "restoring the exact bytes repairs the media manifest")
        case.reconcile()


def seed_unsupported_thumbnail(seed, job):
    # Preserve the full engine-generated intent while giving the disposable
    # fixture an unsupported version at insertion. Canonical triggers stay active.
    with seed.transaction():
        source = seed.execute("""
            DELETE FROM kufang.outbox WHERE id=%s AND topic='thumbnail' AND state='ready'
            RETURNING id,topic,effect_key,event_id,report_id,actor_id,payload::text,run_after
        """, (job,)).fetchone()
        if source is None:
            raise AssertionError("unsupported-version fixture requires a ready thumbnail job")
        seed.execute("""
            INSERT INTO kufang.outbox
                (id,topic,schema_version,effect_key,event_id,report_id,actor_id,payload,state,run_after)
            OVERRIDING SYSTEM VALUE
            VALUES (%s,%s,32767,%s,%s,%s,%s,%s::jsonb,'ready',%s)
        """, source)


def incompatible_worker(case):
    f = case.fixture()
    item = f.item()
    data = png(607)
    uid = staged(case, data)
    posted = case.mutate("/receipts", bearing(item, f.a, uid))
    aid, job = attachment(case, posted, sha256(data))
    seed_unsupported_thumbnail(case.seed, job)
    parked = row(case, "SELECT * FROM outbox WHERE id=%s", job)
    before = case.db.state_hash()
    case.adapter.worker(job, clock=CLOCK)
    case.equal(case.db.state_hash(), before, "unsupported job remains parked without claim, retry or effect")
    download(case, aid, variant="thumbnail", status=409, code="FILE_PENDING")

    supported = png(606)
    supported_id = staged(case, supported)
    supported_post = case.mutate("/receipts", bearing(item, f.a, supported_id))
    supported_aid, supported_job = attachment(case, supported_post, sha256(supported))
    case.adapter.worker(supported_job, clock=CLOCK)
    thumbnail(case, supported_aid, sha256(supported), (1, 1))
    case.equal(row(case, "SELECT * FROM outbox WHERE id=%s", job), parked,
               "compatible work leaves the unsupported job parked")
    download(case, aid, variant="thumbnail", status=409, code="FILE_PENDING")
    worker_invariants(case)


def report_write_overlap(case):
    for transfer_first in (True, False):
        f = case.fixture("transfer-first" if transfer_first else "bulk-first")
        bulk = f.bulk_items(1000)
        item = f.item(len(bulk))
        code = row(case, "SELECT code FROM item_code WHERE item_id=%s AND canonical", item)["code"]
        name = row(case, "SELECT name FROM item WHERE id=%s", item)["name"]
        identity, login = account(case, "p3b-overlap-" + ("transfer" if transfer_first else "bulk"))
        set_grants(case, identity, [grant(name, p) for p in (f.a, f.b, f.c) for name in ("read", "report")]
                   + [grant("catalog_read")])
        auth = sign_in(case, identity, login)
        case.mutate("/receipts", receipt(item, f.a, "5"))
        case.mutate("/receipts", receipt(item, f.b, "3"))
        group = at([line(i, "1", to=f.c) for i in bulk])
        expected_bulk = [csv_record(f.c, i, f"SYN-{f.name.upper()}-{n}", f"Synthetic {f.name} bulk {n}", "1")
                         for n, i in enumerate(bulk)]
        scope = (f.a, f.b, f.c)

        def expected(moved, imported):
            current = [csv_record(f.a, item, code, name, "3" if moved else "5"),
                       csv_record(f.b, item, code, name, "5" if moved else "3")]
            return current + (expected_bulk if imported else [])

        with Gates(case.controller_dsn, case) as gates:
            bulk_barrier, transfer_barrier = gates.hold("Before-Commit"), gates.hold("Before-Commit")
            bulk_key, transfer_key = case.request_key(), case.request_key()
            bulk_future = gates.start("POST", "/receipts", group, request_key=bulk_key, headers=bulk_barrier)
            gates.arrived(bulk_barrier)
            transfer = gates.start("POST", "/transfers", move(item, f.a, f.b, "2"),
                                   request_key=transfer_key, headers=transfer_barrier)
            gates.arrived(transfer_barrier)
            rid, job = enqueue_report(case, identity, auth, {}, scope)
            report_gate = gates.hold("Report-Before-Publish")
            paused_report = gates.parallel(case.adapter.worker, job, clock=CLOCK, before=Gates.number(report_gate))
            gates.arrived(report_gate)

            gates.release(transfer_barrier if transfer_first else bulk_barrier)
            first = case.expect((transfer if transfer_first else bulk_future).result(), 201)
            gates.release(report_gate)
            paused_report.result()
            ready_report(case, rid, auth, {}, CLOCK, expected(False, False))
            mid, mid_job = enqueue_report(case, identity, auth, {}, scope)
            case.adapter.worker(mid_job, clock=CLOCK)
            ready_report(case, mid, auth, {}, CLOCK, expected(transfer_first, not transfer_first))

            gates.release(bulk_barrier if transfer_first else transfer_barrier)
            second = case.expect((bulk_future if transfer_first else transfer).result(), 201)
        bulk_post, transfer_post = (second, first) if transfer_first else (first, second)
        case.posted(bulk_post, kind="receipt", places=(f.c,), line_count=1000,
                    effects=effects(*[(f.stock_key(i, place=f.c), "1") for i in bulk]))
        case.posted(transfer_post, kind="transfer", places=(f.a, f.b), line_count=1,
                    effects=effects((f.stock_key(item), "-2"), (f.stock_key(item, place=f.b), "2")))
        final, final_job = enqueue_report(case, identity, auth, {}, scope)
        case.adapter.worker(final_job, clock=CLOCK)
        ready_report(case, final, auth, {}, CLOCK, expected(True, True))
        worker_invariants(case)
        case.reconcile()


def transient_worker(case):
    for terminal in (False, True):
        f = case.fixture("exhaustion" if terminal else "recovery")
        item = f.item()
        original = png(609 if terminal else 608)
        uid = staged(case, original)
        posted = case.mutate("/receipts", bearing(item, f.b, uid))
        aid, job = attachment(case, posted, sha256(original))
        if terminal:
            viewer = f.actor("viewer", "read")
            case.get(f"/places/{f.a}", actor=viewer)
            case.equal(download(case, aid), original, "visible original before thumbnail failure")
            download(case, aid, variant="thumbnail", status=409, code="FILE_PENDING")
            download(case, aid, actor=viewer, status=404, code="NOT_FOUND")
            download(case, aid, variant="thumbnail", actor=viewer, status=404, code="NOT_FOUND")
        business_before = case.db.state_hash(exclude=("outbox", "outbox_effect"))
        seconds = 0
        for attempt, delay in enumerate((1, 2, 4, 8) if terminal else (1, 2), start=1):
            case.adapter.worker(job, clock=time_at(microseconds=seconds * 10**6), fault="transient-before-publish")
            seconds += delay
            job_state = row(case, "SELECT state,tries,run_after,lease_token,lease_until FROM outbox WHERE id=%s", job)
            case.equal(job_state, {"state": "ready", "tries": attempt,
                                   "run_after": instant(time_at(microseconds=seconds * 10**6)),
                                   "lease_token": None, "lease_until": None}, "exact bounded backoff and cleared lease")
            case.equal(case.db.state_hash(exclude=("outbox", "outbox_effect")), business_before,
                       "transient failure publishes no business state")
            worker_invariants(case)
            early = time_at(microseconds=seconds * 10**6 - 1)
            before = case.db.state_hash()
            case.adapter.worker(job, clock=early)
            case.equal(case.db.state_hash(), before, "work is ineligible one microsecond before retry")
            case.result.retries += 1
        deadline = time_at(microseconds=seconds * 10**6)
        if terminal:
            case.adapter.worker(job, clock=deadline, fault="transient-before-publish")
            state = row(case, "SELECT state,tries,error_code,lease_token,lease_until FROM outbox WHERE id=%s", job)
            case.check(bool(state.pop("error_code")), "exhausted retries publish terminal reason")
            case.equal(state, {"state": "failed", "tries": 5, "lease_token": None, "lease_until": None},
                       "exactly the fifth unsuccessful attempt fails the job and clears the lease")
            download(case, aid, variant="thumbnail", status=404, code="NOT_FOUND")
            download(case, aid, variant="thumbnail", actor=viewer, status=404, code="NOT_FOUND")
            case.equal(download(case, aid), original, "exhausted thumbnail work preserves the original")
            download(case, aid, actor=viewer, status=404, code="NOT_FOUND")
            case.equal(case.db.state_hash(exclude=("outbox", "outbox_effect")), business_before,
                       "exhausted retries publish no derivative or other business state")
        else:
            case.adapter.worker(job, clock=deadline)
            thumbnail(case, aid, sha256(original), (1, 1))
        finished = case.db.state_hash()
        case.adapter.worker(job, clock=time_at(2))
        case.equal(case.db.state_hash(), finished, "terminal work is never run again")
        worker_invariants(case)
    case.reconcile()
