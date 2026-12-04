# P3a S3 results

**Verified.** Source implementation and host verification are complete in this report. PostgreSQL execution and build measurements are pending the heavy-worker slot. No Docker build, stack or PostgreSQL container was started for the initial report.

## Versions and surface

| Evidence | Result |
| --- | --- |
| **Verified.** Host `uname -sr`, `python3 --version`, `uv --version` | WSL2 Linux 6.18.33.1, Python 3.12.3, uv 0.13.7 |
| **Verified.** [Runtime lockfile](uv.lock) | Django 5.2.20, psycopg and psycopg-binary 3.3.9, Gunicorn 26.2.0, rfc8785 0.1.4 |
| **Verified.** [Compose image configuration](compose.yaml) | PostgreSQL 18.7 Bookworm requested. Runtime server version pending. |
| **Verified.** `wc -l p3a_django/*.py tests/*.py` | 3,420 app lines and 722 test lines, including blanks and comments. Scripts, SQL and lockfile are excluded. |
| **Verified.** [Stack coverage source](tests/test_http.py) | 12 HTTP test methods covering allowed and denied paths, including ADV-01, ADV-03/06/07/13/14/18/22/23/25/26/28/31/32 controls and the D-021/D-022 cases. Case coverage and counts against PostgreSQL are pending. |

## Executed host checks

| Command from this directory | Verified result |
| --- | --- |
| `uv sync --locked` and `uv lock --check` | 47 packages resolved in the lockfile. |
| `uv run --locked ruff check p3a_django scripts tests` | Passed. |
| `uv run --locked ruff format --check p3a_django scripts tests` | 17 files already formatted. |
| `uv run --locked mypy p3a_django scripts tests` | 17 source files checked, zero issues. |
| `uv run --locked python -m unittest -v tests.test_wire` | 6 passed, 0 failed. The suite exercises 25 frozen request hash vectors, the cursor golden and alternate count input spellings. |
| `for script in scripts/*.sh; do bash -n "$script" \|\| exit; done` | 4 shell scripts parsed successfully. |
| `./scripts/audit.sh` | Locked Linux runtime packages audited with pip-audit 2.10.1 and hashes. No known vulnerabilities found. |

## Pending evidence

| Measurement or gate | Status |
| --- | --- |
| **Verified.** [Cold and warm build scripts](scripts/build.sh) | Wall seconds and sampled peak RSS pending slot. |
| **Verified.** [Cold and warm test measurement](scripts/measure.py) | Wall seconds and sampled peak RSS pending slot. |
| **Verified.** [Stack tests](tests/test_http.py), [canonical probes](../../docs/project/contract/probes.sql), [read-only reconciliation](scripts/reconcile.sql) | 0 stack tests, 0 probes and 0 reconciliation runs executed in this slice so far. Includes pending actual HTTP count golden and case-sensitive database behavior. |
| **Verified.** [Shared runner invocation](scripts/stack.sh), [P3a harness](../P3A-HARNESS.md) | 0 shared cases run. Integration checkout and heavy-worker slot required. Query plans at scenario scale and independent oracle reconciliation also pending. |

## Questions for root

- **Verified. CONTRACT ISSUE.** The contract accepts `0001-01-01T00:00:00.000000Z` and restricts wire dates to Gregorian years 0001–9999. Its generated New York business date falls before year 0001. On the host, `datetime.fromisoformat("0001-01-01T00:00:00+00:00").astimezone(ZoneInfo("America/New_York"))` raises `OverflowError`. The affected posting and expiry paths are held with rollback and a temporary `RETRYABLE`. The representable-site-date rule or response mapping needs a root decision. [Contract date rules](../../docs/project/CONTRACTS.md#3-http-interface), [generated date](../../docs/project/contract/schema.sql#L133), [affected code](p3a_django/ledger.py).
- **Verified. DECISION NEEDED.** The P3a brief specifies psycopg 3, and locked psycopg and psycopg-binary 3.3.9 both declare LGPL-3.0-only. Confirm the intended production eligibility under D-019's permissive-license policy. [P3a brief](../../docs/project/briefs/P3a-orchestrator.md#scope), [D-019](../../docs/project/DECISIONS.md#d-019-django-joins-p3a-permissive-licenses-allowed-2026-12-04), [psycopg metadata](https://pypi.org/project/psycopg/3.3.9/), [psycopg-binary metadata](https://pypi.org/project/psycopg-binary/3.3.9/).
