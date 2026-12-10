# M7 thumbnail benchmark

Run from a clean committed checkout after the marked stock, movement and loan routes render the
operator browse. Use the assigned loopback port block, two available logical CPUs for the stack,
and an otherwise idle machine. Browser runs acquire the same lock as `kufang/run browser`.
It clones the selected commit locally and uses a disposable production-test stack. Output must be
an empty directory outside the checkout.

```bash
scripts/m7/thumbnail-bench --profile production-test --stack kufang2-m7-thumb \
  --http-port 8330 --cpuset 0,1 --seed 7 --warmups 5 --samples 30 --repeats 3 \
  --output /tmp/kufang2-m7-thumb-results
```

Use `--repeats 1` for the Phase 1 smoke or `--fixture-only` to verify the fixture, bounded SQL counts
and HTTP controls before the UI is integrated. Replace the example port and CPU arguments with
the assigned values. The browser uses the repository's locked Playwright Chromium.

The loader creates two synthetic sites, 48 live storable rooms and eight categories. Native
postings yield 660 positive holdings, including 112 damaged holdings, plus 60 outstanding
checkouts. The 1,300 synthetic JPEGs use the production-test image's GD JPEG encoder at quality
80 and go through native upload validation, association and derivation. The output fixture
manifest records SHA-256 and byte counts for each original and its verified thumbnail. It contains
no account credentials or cookies.

The browser expects `data-m7-view-ready` with `data-m7-row-count` (whole-query count) and
`data-m7-as-of`, `data-m7-result-row` on mounted results, `data-m7-thumbnail` on the image or its
placeholder wrapper, and `data-m7-search` and `data-m7-load-more` on the controls. It measures the
initial Inertia browse response and subsequent browse API or Inertia requests with Resource Timing.
Every sample uses a fresh context with the preloaded valid session, cache disabled, no service
worker, and the fixed production-test request clock. The loader measures SQL in a read-only
snapshot against the same browse entry point with and without cover projection.

`summary.json` records environment and fixture evidence, the SQL comparison, negative controls,
and the browser summary. `samples.csv` retains warmups, measured samples and errors. A failed sample
fails the run. Browser artifacts and reports stay in the caller's outside-repo directory.
