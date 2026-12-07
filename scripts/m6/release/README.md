# M6 S2 release-transition drill

**Verified.** This is the release half of
`decisive-release-transition-and-physical-restore` (INV-18, ADV-17, ADV-02,
ADV-15, ADV-16). S1 owns the physical restore, missing WAL and original faults,
and measured RPO/RTO. The release driver builds the starting app from
`29e16b6` and the supplied M6 revision from Git. It records immutable
production and production-test image IDs and directly checks the shipping
image's test-hook refusal. [M6 §§C/G](../../../docs/project/contracts/M6.md#c--release-transition-and-rollback) · [Release driver](run.py)

**Recommendation.** Use the integration tree with M6 migrations and readiness
and a quiet orchestrator-granted drill slot. Run this command after the load
cases have stopped.

```sh
KUFANG_M6_PORT_BLOCK=8340 python3 scripts/m6/release/run.py \
  --revision "$M6_REVISION" --slot "$M6_SLOT" \
  --output "$M6_OUTPUT/release-transition.json"
```

**Verified.** The V1 app kills receipt handlers at the existing before-
and after-commit gates. The client observes a closed connection and the
control reads the durable outcome independently before retrying the exact
key. The drill captures a V1 logical database archive and private volume
while admissions are closed, checks the archive inventory and hashes
every referenced original. The matched set is private and disposable.
The real V2 candidate checks readiness on the old schema through an
unpublished listener, then uses the normal migration role and gates
activation on readiness. [Release controls](run.py)

**Verified.** The thumbnail job uses the application's native version-one
payload. The process relay kills the worker before sending its first blob
metadata write after derivative durability or after PostgreSQL returns a
successful COMMIT tag while withholding that tag from the worker. It uses the
disposable stack's internal DB connection. The worker clock override lets
V2 prove both rejection before expiry and reclamation of the original V1
lease after expiry. A real stale V1 worker attempts publication while V2
holds the new token. A read-only, test-only source mount disables the fence
in a separate worker and must falsify that same assertion. The forward
repair recreates the V2 app and checks that restarting work cannot repeat
a committed effect. [PostgreSQL acknowledgement relay](pg_fault.py) · [Release assertions](run.py)

**Recommendation.** Exercise the PostgreSQL wire fixtures without a drill
slot. [Relay unit tests](test_pg_fault.py)

```sh
PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s scripts/m6/release -v
```
