# Laravel 13.46 milestone gate latency investigation

**Verified.** The two releases completed the eight selected cases within 1.2 seconds of each other. The gate incident remains unexplained. The `f4be538..0474e60` diff changes the Laravel framework version and references in `kufang/composer.lock:1229`.

## Worker launch and release diff

**Verified.** The production service launches `kufang:worker-once --loop`, and the disposable profiles stop that service. The contract and browser fixtures pass an explicit job ID to `kufang/run worker-once`. That path invokes the app's PostgreSQL outbox directly. The one-second polling interval applies to the `--loop` path. The contract backoff test advances its explicit worker clock to each scheduled eligibility time. [Worker service and command](../../../kufang/docker/worker) · [Launcher, lines 282 and 668](../../../kufang/run) · [Artisan command, lines 27–38 and 63–69](../../../kufang/app/Console/Commands/WorkerOnceCommand.php) · [Contract adapter, line 107](../../../prototypes/shared/src/p3a/p3b_support.py) · [Backoff case, line 783](../../../prototypes/shared/src/p3a/p3b_delivery.py) · [Browser fixture, line 148](../../../kufang/tests/browser/fixtures.ts)

**Verified.** The release diff preserves Laravel's queue sleep and backoff defaults and adds a callback for reporting job exceptions. The database diff adds `usingReadPdo()` and corrects short-form predicates. The session lock wait still selects the route's wait or the manager default. The HTTP proxy change parses the forwarded prefix when supplied. [Release diff](https://github.com/laravel/framework/compare/v13.45.0...v13.46.0) · [Queue worker option defaults, line 23](https://github.com/laravel/framework/blob/v13.46.0/src/Illuminate/Queue/WorkerOptions.php#L23-L37) · [Exception callback, line 569](https://github.com/laravel/framework/blob/v13.46.0/src/Illuminate/Queue/Worker.php#L569-L584) · [Database connection, line 1373](https://github.com/laravel/framework/blob/v13.46.0/src/Illuminate/Database/Connection.php#L1373-L1387) · [Query builder, line 970](https://github.com/laravel/framework/blob/v13.46.0/src/Illuminate/Database/Query/Builder.php#L970-L990) · [Session wait, line 78](https://github.com/laravel/framework/blob/v13.46.0/src/Illuminate/Session/Middleware/StartSession.php#L78-L90) · [Proxy prefix, line 56](https://github.com/laravel/framework/blob/v13.46.0/src/Illuminate/Http/Middleware/TrustProxies.php#L56-L91)

## Measurements

**Verified.** The production-test comparison used PHP 8.5.13 and PostgreSQL 18.7 on one disposable WSL2 stack. I built the 13.46 image from `0474e60` and created the 13.45 control by installing the parent lock in a temporary derived image. I reset the stack between runs and enabled `KUFANG_GATE_SHARE_JOB_NETWORK=1` in both. For the two selected runs, a temporary Python wrapper supplied the same eight cases to the standard contract runner in the table order. Both runs passed all eight cases with 1,935 assertions and zero reconciliation failures. [Case registry and timing](../../../prototypes/shared/src/p3a/__main__.py)

| Contract case | Selected 13.45.0 (s) | Selected 13.46.0 (s) | Full contract 13.46.0 (s) |
| --- | ---: | ---: | ---: |
| `unsupported-worker-payload` | 3.460 | 3.392 | 3.605 |
| `shared-digest-private-media-and-worker-fence` | 3.953 | 3.988 | 4.122 |
| `duplicate-evidence-digests` | 5.035 | 5.051 | 7.381 |
| `worker-bounded-transient-backoff` | 19.602 | 19.649 | 24.424 |
| `saved-csv-snapshots-and-revocation` | 12.947 | 12.821 | 17.405 |
| `report-replay-serial-filter-visibility` | 0.799 | 0.803 | 2.941 |
| `csv-and-concurrent-bulk-posting` | 13.705 | 13.915 | 16.880 |
| `queued-draft-current-grants-version-session` | 13.184 | 14.219 | 16.650 |
| Total for these cases | 72.685 | 73.838 | 93.408 |

**Verified.** The 43 `worker-once` calls in each selected run had median wall times of 1.207 s on 13.45 and 1.214 s on 13.46. Five separate invocations against an absent job measured 0.98–1.05 s on 13.45 and 1.04–1.14 s on 13.46. The latter samples ran while building the control image. Docker recorded 0.439–0.457 s from start to exit for their PHP container processes, including the preflight. [Disposable preflight, line 20](../../../kufang/docker/start) · [Worker invocation, line 677](../../../kufang/run)

**Verified.** The profiled full independent contract run on 13.46 finished in 523.96 s with 84 passes, 3 existing deferrals, 39,747 assertions, and zero reconciliation failures. It started from a clean database and used the gate's 512 MiB runner scope and CLI network overlay. The dev image build and `check` overlapped the early part of this run. The queued-draft case passed with eight worker invocations totaling 8.332 s. The serial-filter replay passed and used HTTP and database observations exclusively. Its ten PostgreSQL state checks took 2.130 s combined. [Queued draft case, line 605](../../../prototypes/shared/src/p3a/p3b_workflows.py) · [Serial-filter case, line 524](../../../prototypes/shared/src/p3a/p3b_delivery.py) · [State hash, line 93](../../../prototypes/shared/src/p3a/db.py)

## Verification and remaining scope

**Verified.** `kufang/run check` passed Pint (280 files), PHPStan, Vue type checking, and ESLint on the 13.46 dev image.

**Verified.** Targeted `kufang/run test` passed 81 tests and 2,240 assertions in 186.36 s. The suite covered the native worker loop, M4 media, reports and exports, M3 draft and print publishing, and M7 operator exports. The launcher also passed its PostgreSQL log check.

**Verified.** The measurements cover the standalone independent contract runner and use the standard job and HTTP paths. The milestone's parallel browser and service workload was outside the measurement. The controlled runs provide a baseline for the incident. A repeatable failure is still needed to identify a root cause and design an app fix with a regression test.
