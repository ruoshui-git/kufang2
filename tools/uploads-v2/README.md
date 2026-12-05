# Kufang uploads v2 client

**Verified.** This Python 3.13+ client builds commissioning plans from a local reviewed uploads batch and CSV register. It uses the M5 intake basis, preview, evidence, apply and status routes. The client reads source files as data. [M5 intake contract](../../docs/project/contracts/M5.md), [M5 S2/S3 brief](../../docs/project/briefs/M5-orchestrator.md).

## Wrapper CLI

The examples assume `CLIENT` points to this directory. Add `--out FILE` to any command for a private JSON file. By default each command prints one JSON object on stdout. Use a fresh private run directory for each approval and keep the files referenced by the run.

```sh
uv run --locked --project "$CLIENT" kufang-uploads-v2 [--config-file FILE] COMMAND

plan --batch DIR --register CSV --mapping JSON --version N \
     [--part-ref REF] [--photo-store DIR] [--basis-file JSON] [--out FILE]
preview --plan-file FILE [--out FILE]
apply --plan-file FILE --preview-file FILE --approval-file FILE --request-out FILE \
      [--artifact-file FILE] [--stage-evidence] [--out FILE]
apply --request FILE [--replay | --plan-file FILE --stage-evidence] [--out FILE]
status --plan-id UUID --version N [--out FILE]
reconcile --register CSV --mapping JSON [--accepted FILE ...] [--basis-file JSON] [--out FILE]
```

**Verified.** Set `KUFANG_V2_BASE_URL` to an origin such as `http://127.0.0.1:8320` and `KUFANG_V2_TOKEN` to the operator-issued bearer token. The client adds `/api/v1/intake`. HTTP is available on loopback, and remote origins require HTTPS. Global `--config-file FILE` takes precedence per key over the environment. It accepts one `KEY=value` assignment per line with optional matching quotes, blank lines and full-line comments. The file is read as text and never evaluated. Neither the bearer token nor the URL is written to request artifacts. An offline basis file can contain either the route's `{"data": ...}` envelope or the direct basis result. Supplying it to `plan` or `reconcile` uses local reads and requires no credentials. [Credentials and transport](src/uploads_v2/client.py), [CLI flags](src/uploads_v2/cli.py).

| Command | JSON output |
| --- | --- |
| `plan` | `plan`, `reviewDigest`, `roomBasis`, `evidenceFiles` and `inputHashes`. Submit only `plan` to the API. `roomBasis` contains the positive before rows for each covered room. The other fields support private review, local byte resolution and reproduction. |
| `preview` | `data` with the frozen preview, including the digest, findings, skips and room outcomes. Inspect findings before approval. Evidence not yet staged can have a missing-file blocker. |
| `apply` | `data` with the accepted result and `meta` with `replayed` and `recoveredByStatus`. A status recovery uses `replayed: null` because status does not say which POST, if any, completed. `--request-out` creates a private `{idempotencyKey,apply:{plan,approval}}` file before sending. |
| `status` | `data` with the accepted result. A 404 represents the absence of a readable committed result at that instant. |
| `reconcile` | `schemaVersion`, `matched`, `rooms`, `items`, `stockPairs`, `totalsByUnit`, `observations` and aggregate `gaps`. Quantities are exact decimal strings. The report counts equal repeated item/room quantities once and excludes conflicting pairs from register totals. It contains no row identifiers. |

**Verified.** Exit codes are 0 for a successful command, 1 for an input/API/output failure, 2 for invalid CLI syntax, 3 for a reconciliation report with gaps, 4 for a status 404 with `NOT_FOUND`, and 5 when an apply outcome remains unknown. Tool failures return `{"error":{"code":...,"field":...}}`, with a local `message` or an HTTP `status` when available. CLI usage and an output-write failure appear on stderr. On 5, preserve the saved request. Recover with `apply --request FILE`, which starts with status and can resend the original key and canonical body. If needed, add `--plan-file FILE --stage-evidence` to restage the original approved bytes after status. For a deliberate zero-write replay check, add `--replay` to send the saved POST even if the version already exists. It skips staging; an already accepted version returns `meta.replayed: true`. A stale basis requires a new version, fresh preview and fresh approval. [CLI exit handling](src/uploads_v2/cli.py), [Exact recovery](src/uploads_v2/client.py), [M5 routes](../../docs/project/contracts/M5.md#routes-and-transactional-publication).

### Approval and private run files

**Verified.** `--approval-file` is UTF-8 JSON with the preview's `reviewDigest`, a nonblank external review `reference` and a nonfuture offset-bearing `approvedAt`. The client matches it to the preview and plan and hashes the exact file bytes, including whitespace. `--artifact-file` instead hashes the exact separate reviewed artifact bytes. For the D-064 local rehearsal, pass the same private preview file to `--preview-file` and `--artifact-file`, with `local rehearsal, root authorization D-064` in the separate attestation's `reference`. `--stage-evidence` posts the approved original bytes separately with their approved hashes. Replay or status does not require a new approval. Keep the mapping, reviewed source inputs, plan, preview, artifact and exact request privately alongside the run. [Approval client](src/uploads_v2/client.py), [M5 review and recovery rules](../../docs/project/contracts/M5.md#wire-format-and-review).

```json
{
  "reviewDigest": "<digest from preview.data.reviewDigest>",
  "reference": "Synthetic review reference",
  "approvedAt": "2026-11-12T17:00:00-05:00"
}
```

## Reviewed input mapping

**Verified.** The JSON mapping supplements the existing uploads package and register. It supplies information the legacy format does not encode, such as native UUIDs, stable source keys, reviewed canonical codes, the selected site offset and exact photo links. A change to the mapping, source package, register or selected batch inputs changes the plan digest. New place/category UUIDs use the reviewed `sourceKey`; items use the package seed key. The plan UUID uses the batch reference and optional part reference. Increment `--version` for reviewed changes to an existing plan identity. [Stable IDs and mapping](../../docs/project/contracts/M5.md#mapping-the-uploads-inputs), [Plan builder](src/uploads_v2/planner.py).

```json
{
  "schemaVersion": 1,
  "batchRef": "synthetic-batch",
  "siteOffset": "-05:00",
  "unitScales": {"ea": 0, "lb": 6},
  "places": {
    "T": {"kind": "temple", "id": "00000000-0000-4000-8000-000000000001"},
    "T/A": {"kind": "room", "id": "00000000-0000-4000-8000-000000000002"},
    "T/B": {"kind": "room", "sourceKey": "room-b", "parent": "T", "label": "示例库房"}
  },
  "locations": {"A": "T/A", "B": "T/B"},
  "items": {
    "NEW-SEED": {"code": "SYNTH-NEW-BATCH-01"},
    "EARLIER-SEED": {"id": "00000000-0000-4000-8000-000000000003", "code": "SYNTH-EARLIER"}
  },
  "categories": {"示例类别": {"sourceKey": "example-category"}},
  "collections": {"CAPTURE-COLLECTION": {"name": "示例分组", "location": "A"}},
  "entries": {
    "CAPTURE-ENTRY": {"collection": "CAPTURE-COLLECTION", "location": "A"}
  }
}
```

**Verified.** Mapping fields are scoped to the reviewed input. [Mapping implementation](src/uploads_v2/basis.py), [Stock mapping](src/uploads_v2/planner.py), [Observation mapping](src/uploads_v2/observations.py), [Evidence mapping](src/uploads_v2/evidence.py).

| Field | Meaning |
| --- | --- |
| `batchRef`, `batchInputs`, `siteOffset` | Optional stable batch reference, defaulting to the batch directory name. `batchInputs` lists additional batch-relative files to hash. `siteOffset` selects the actual America/New_York offset at the reviewed posting date/time, including which occurrence of a repeated autumn time. |
| `places`, `locations`, `sourcePaths` | Full case-sensitive native code paths. Existing places use `id` and `kind`. New places use `sourceKey`, `kind`, `label`, a `parent` path except for temples, and optional `storable`. A shelf also names its `room` path. Map source room aliases with `locations` and full ERPNext paths with `sourcePaths`. For a rename, both old and new aliases resolve to the final path and existing UUID. Optional `previousCode` pins a different native old code. |
| `items`, `categories` | Maps by exact source reference. New item `code` must be explicitly selected. Optional `aliases`, `barcodes`, `category`, `variant`, `isSet` and `compositionNote` carry reviewed catalog metadata. Existing items bind by UUID and optional canonical/alias code, or by exact code where no UUID is available. For a package new-item row that actually reuses a native item by code, supply `existing: true`. Map categories by label to existing `id` or reviewed new `sourceKey`. |
| `unitScales`, `lots`, `units` | Record the configured native scales, with `ea: 0` and `lb` at 0–6 as applicable. `lots` maps a legacy lot ref to an existing `id` or an explicit new `sourceKey`, optional `code` and a reviewed `expiry` override. An unknown expiry requires explicit `precision: "unknown"` and can retain ambiguous source text. The serial supplement uses `stock_targets[].units[]` with `source_ref`, `asset_tag`, optional `manufacturer_serial` and `condition`. To relocate an exact serial in one room, add its source location alias as `from`. Existing units use a reviewed `units[ref].id`. |
| `legacyProjection`, `verifyRooms`, `emptyRooms` | Set `legacyProjection: true` only for reviewed reconstruction of a legacy batch, including missing `stock_mode`. Projection order is transfers and recount/issue movements, opening corrections, targets, and disabled-item removals. `verifyRooms` lists whole-room assertions. `emptyRooms` explicitly replaces whole rooms with zero holdings. A referenced room alone does not authorize emptying it. |
| `roomScope`, `completeRoomScope`, `serialEvidence` | `roomScope` is the list of reviewed rooms for disable and reconciliation. Set `completeRoomScope: true` after confirming authoritative coverage. `serialEvidence` is an optional reviewed array of `{item,room,units:[UUID,...]}` for exact serial reconciliation. |
| `collections`, `collectionLocations`, `entries` | Map by stable collection or entry source ID. Collection overrides include `name`, `location`, `sourceRevision`, `deferredReason` and `existing`. Entry overrides include `collection`, `location`, `item`, `status`, `reason`, `sourceRevision`, `observedAt`, `sourceText`, `followUp` and `contributesStock`. Use `wholeRoomStock: true` for a stock-contributing observation mapped to a whole room when its reviewed stock includes shelf holdings. Set `existing: true` for prior native source heads so their revisions are pinned. Use `metadataOnly: true` for follow-up evidence without a new stock mapping. A reviewed `resolveReview: true` needs an existing entry, explicit reviewed status and item as applicable, and a matching verify or replace in the same plan. The server validates that the guarded observation was flagged and is eligible. Omitted resolves to false in the digest. |
| `mediaEvidence`, `priorCoverDigests`, `retainedLegacyMedia` | `mediaEvidence` maps a media ID to a list of reviewed parent objects, each with one `observation`, `collection` or `room` source reference. Resolve external originals locally by digest from `--photo-store`. For existing cover changes, record the reviewed prior hash or explicit null in `priorCoverDigests`. For unsupported legacy file removals, require a per-item reviewed retention reason in `retainedLegacyMedia`. |
| `reviewedSkips` | Explicit, inert `{rowId,reason}` entries for reviewed source gaps without an authoritative observation or media parent, such as a register row with no current room. Use stable UUIDs and distinct row IDs. The entries are part of the approved plan and are returned by preview and apply. |

**Verified.** Directory packages use the upstream digest-first package tree hash, including indexed external media. Direct ZIPs must match `batch.json` and contain a single package root. For a missing ZIP the client finds one matching `package/*.conversion.json` by original archive name and SHA-256 and checks every converted member and its tree hash. The plan pins the tree hash and includes the conversion record among the retained input hashes. Photo-store rendition paths are `media/<sha[:2]>/<sha>.<ext>`, and original Capture paths are `originals/<sha[:2]>/<sha>.<ext>`. [Source reader](src/uploads_v2/source.py), [Synthetic archive and media tests](tests/test_planner.py).

## Rehearsal and limits

**Verified.** Compare quantities and observations independently from the same privately kept CSV register. Supply accepted `apply` or `status` results with `--accepted`. Each observation status is usable only when its revision still matches the intake basis. The report includes missing/stale status evidence, conflicting register rows, unexplained v2-only quantities, unknown units and exact serial gaps. Run in an isolated rehearsal with no concurrent inventory writes, especially when the read spans several bounded requests. [Reconciliation implementation](src/uploads_v2/reconcile.py), [M5 basis and reconciliation](../../docs/project/contracts/M5.md#mapping-the-uploads-inputs).

## Current-state seed

**Verified.** The offline `snapshot` command prepares the D-065 seed from the master register, its matching reconciliation and catalog export, a verified initial-count projection, the local Capture mirror, ledger, and media store. It reads the projection's sibling `verify.json` and cross-checks the room totals and stock before writing packages. Supply the current local paths explicitly.

```sh
uv run --locked --project "$CLIENT" kufang-uploads-v2 snapshot \
  --uploads-root "$uploads" --catalog "$catalog" --reconciliation "$reconciliation" \
  --projection "$initial_count_snapshot" --photo-store "$media_store" \
  --out "$private_seed_directory"
```

**Verified.** Use `--register FILE` to select a pinned register copy, `--media-archive DIR` for each local attachment archive, and `--history-review FILE` for a private JSON map of historical batch references to reviewed file paths relative to their batch directory. The output directory must be new, under an existing private parent, outside the uploads checkout and media inputs. It contains the pinned register, per-part packages and mappings, aggregate counts, expected stock, source digests, and explained dispositions. Missing or ambiguous evidence is recorded with a reason. When an original has no authoritative native parent, the package records its private reference and retains the exact bytes it can locate. [Snapshot inputs](src/uploads_v2/snapshot_inputs.py), [Media resolution](src/uploads_v2/snapshot_media.py), [Synthetic coverage](tests/test_snapshot.py).

**Verified.** The builder compares current item covers supplied as `image` URLs or `cover` descriptors. It checks per-item `attachments` or top-level `files` using the available `name` (ERPNext File ID), `file_name`, `file_url`, `content_hash`, `md5`, `sha256` and `is_cover` fields. Top-level Files identify their item in `attached_to_name`. Any known mismatch blocks the build. When a count-only export or an incomplete identity leaves an item's media unverified, inspect the projection before rerunning with `--accept-projected-media`. The manifest records one explained gap per affected item. ZIP scanning accepts stored and deflated media and checks encryption, sizes and cumulative work before publishing output. [Media checks](src/uploads_v2/snapshot_media.py), [Synthetic coverage](tests/test_snapshot.py).

**Verified.** Shelf holdings keep their native places inside their parent room's complete target. Register reconciliation compares the sum of direct and shelf holdings per item and room. The manifest records which bounds or native operation ordering required each additional part. [Stock checks](src/uploads_v2/snapshot_inputs.py), [Part packing](src/uploads_v2/snapshot.py), [Synthetic coverage](tests/test_snapshot.py).

**Recommendation.** Cross-check the manifest and item-room stock against the master register privately. Review each explained disposition, including supplemental balances for items the register identifies as having no Capture source. Follow `snapshot-manifest.private.json` in order. Run `plan` and `preview` against the current basis for each part and obtain approval of the exact live preview before applying it to the fresh instance. The saved offline basis and plan support package checks. Once the seed is accepted and reconciled, use the normal per-batch workflow for new uploads. [D-065](../../docs/project/DECISIONS.md#d-065-repopulation-uses-a-current-state-snapshot-not-a-replay-of-history--root-decision-under-d-046-2026-12-05), [M5 mapping and bounds](../../docs/project/contracts/M5.md#mapping-the-uploads-inputs).

## Contract notes

**CONTRACT ISSUE.** The basis has explicit selections and returns source revision metadata. It provides neither observation discovery/status nor a native unit-scale snapshot. Reconciliation therefore needs a reviewed room and source inventory, accepted observation results and the reviewed configured scales. Any stock or observations outside that supplied inventory need an authoritative supplement. [M5 basis shape](../../docs/project/contracts/M5.md#routes-and-transactional-publication).

**CONTRACT ISSUE.** The server evidence route accepts JPEG, PNG, still WebP and PDF. Legacy movement/correction JSON and posting data are bound through `batchDigest` and `inputHashes`, with exact source bytes retained privately in the reviewed inputs. A requirement to retain the raw JSON bytes within v2 itself needs an evidence-type or structured source-lineage ruling. [M5 media and source mapping](../../docs/project/contracts/M5.md#mapping-the-uploads-inputs).

## Verification

```sh
uv run --locked --project tools/uploads-v2 pytest -q tools/uploads-v2/tests
uv run --locked --project tools/uploads-v2 kufang-uploads-v2 --help
uv run --locked --project tools/uploads-v2 kufang-uploads-v2 apply --help
```

**Verified.** Tests construct synthetic inputs and include a loopback HTTP protocol fixture on port 8320. The actual M5 service and historical data replay are covered by the separate integration and rehearsal slices. [Synthetic fixture helpers](tests/conftest.py), [HTTP fixture](tests/test_client.py), [M5 slice brief](../../docs/project/briefs/M5-orchestrator.md#suggested-slices-after-the-freeze).

## Live transaction plans

M3 live intake uses explicit schema version 2. Create a private basis selection
with `schemaVersion: 2`, the exact `roomIds` and `placeIds`, and the existing
`catalog`, `collectionIds`, `observationIds` and `covers` selector arrays.
Specify both a room and its place ID if a command directly touches the room's
stock. Include the items and latest lot versions needed to review the operations.

Create a separate private input file with a `plan` object and an
`evidenceFiles` object. The plan uses `schemaVersion: 2`,
`mode: "transaction"`, its own `planId` and `source.partRef`, and the normal
M5 source, catalog, collection, observation, skip, evidence and media arrays.
Supply ordered `operations` with `id`, `kind` and native `input`. The client
copies `roomBasis` and `placeBasis` from the fetched basis and binds the
operation digests from the first preview.

The supported kinds are `recount` with untracked observations,
`transfer` with untracked allocations and `lot_issue` for distribution from
fit stock. Recount uses the operation ID as its count session ID. Use
`operationId` as the sole parent of evidence that pertains to an operation.
Direct native grants are required for apply. Use native review when a recount
requires a second approver.

```sh
kufang-uploads-v2 transaction-basis --selection-file selection.json --out basis.json
kufang-uploads-v2 plan-transaction --input-file live-input.json --basis-file basis.json --out live-plan.json
kufang-uploads-v2 preview --plan-file live-plan.json --out live-preview.json
```

Review the second preview and create the normal approval attestation for that
digest. Submit it with `apply` and retain the exact saved request for recovery.
Verify an accepted apply or status result against the reviewed plan with:

```sh
kufang-uploads-v2 reconcile-transaction --plan-file live-plan.json --accepted accepted.json
```

This checks the ordered operation IDs, native event and count identities, basis
digests, touched places, source observation revisions and approved media
associations. Commissioning batches continue to use `plan`, `snapshot` and
`reconcile`.
