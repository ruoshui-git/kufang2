# P3a S3 results

**Verified.** The stack-level suite and canonical probes passed on disposable PostgreSQL 18.7. The shared gate is tracked independently from these results.

## Versions and surface

| Evidence | Result |
| --- | --- |
| **Verified.** Host `uname -sr`, `python3 --version`, `uv --version` | WSL2 Linux 6.18.33.1, Python 3.12.3, uv 0.13.7 |
| **Verified.** [Runtime lockfile](uv.lock) | Django 5.2.20, psycopg and psycopg-binary 3.3.9, Gunicorn 26.2.0, rfc8785 0.1.4 |
| **Verified.** `./scripts/stack.sh versions` | Python 3.12.16, Django 5.2.20, psycopg 3.3.9 and Gunicorn 26.2.0. PostgreSQL `18.7 (Debian 18.7-1.pgdg12+5)`. |
| **Verified.** `wc -l p3a_django/*.py tests/*.py` | 3,586 app lines and 916 test lines, including blanks and comments. Scripts, SQL and lockfile are excluded. |
| **Verified.** [Stack coverage source](tests/test_http.py) | 17 HTTP test methods covering allowed and denied paths, including ADV-01, ADV-03/06/07/13/14/18/22/23/25/26/28/31/32 controls and contract amendments through D-031. |

## Executed host checks

| Command from this directory | Verified result |
| --- | --- |
| `uv sync --locked` and `uv lock --check` | 47 packages resolved in the lockfile. |
| `uv run --locked ruff check p3a_django scripts tests` | Passed. |
| `uv run --locked ruff format --check p3a_django scripts tests` | 17 files already formatted. |
| `uv run --locked mypy p3a_django scripts tests` | 17 source files checked, zero issues. |
| `uv run --locked python -m unittest -v tests.test_wire` | 7 passed, 0 failed. The suite exercises 26 frozen request hash vectors, the cursor golden, alternate count input spellings and D-023 error ordering. |
| `for script in scripts/*.sh; do bash -n "$script" \|\| exit; done` | 4 shell scripts parsed successfully. |
| `./scripts/audit.sh` | Locked Linux runtime packages audited with pip-audit 2.10.1 and hashes. No known vulnerabilities found. |

## PostgreSQL and dev-loop evidence

**Verified.** `./scripts/stack.sh measure` passed the canonical SQL probes 87/87 (24 allowed, 56 expected denials and 7 assertions), then ran the 17 HTTP tests twice (17/17 both times). Read-only reconciliation returned zero stock, loan, serial-prefix, interval, damage and audit mismatches. Python's stack-test output reports methods. The launcher removed the builder, app, database and volume. [Stack launcher](scripts/stack.sh), [canonical probes](../../docs/project/contract/probes.sql), [read-only reconciliation](scripts/reconcile.sql).

| Verified run | Cold seconds | Warm seconds | Cold peak RSS (KiB) | Warm peak RSS (KiB) |
| --- | ---: | ---: | --- | --- |
| Build | 19.597 | 2.845 | Builder 146,680 | Builder 100,936 |
| HTTP tests | 5.112 | 5.201 | App 224,796, DB 186,980 | App 220,964, DB 267,968 |

**Verified.** Peak RSS is the maximum sampled sum of process RSS per container. It can count shared pages multiple times. The first measurement attempt produced no RSS samples because Docker rejected `top -eo rss` without a PID column. The table uses the rerun with `top -eo pid,rss`. [Measurement script](scripts/measure.py).

**Verified.** D-023 resolves P3A-04 with an explicit normalized instant range and stage-3 `INVALID_TIME`. D-024 allows the LGPL-3.0-only psycopg and psycopg-binary 3.3.9 dependencies for the disposable P3a comparator. The production eligibility decision remains with the owner. [Decision log](../../docs/project/DECISIONS.md), [psycopg metadata](https://pypi.org/project/psycopg/3.3.9/), [psycopg-binary metadata](https://pypi.org/project/psycopg-binary/3.3.9/).

## Shared contract gate

**Verified.** `./scripts/stack.sh contract --engine 'Django 5.2.20' --report-dir prototypes/django/results/contract-final` ran on a new stack after the measured tests. The report records 40 passed, zero failed and three phase deferrals, with 1,201 allowed outcomes, 735 denied outcomes, 15,965 assertions, one retry and zero independent reconciliation failures. The post-run SQL reconciliation also returned zero mismatches in all six categories. The two commissioning scenarios verified five pairs of evidence digests. [Shared case registry](../shared/src/p3a/__main__.py), [D-025 check](../shared/src/p3a/counts.py), [comparison report](../P3A-RESULTS.md).
