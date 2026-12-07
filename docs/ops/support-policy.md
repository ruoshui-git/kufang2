# Kufang support and dependency policy

**Verified, 2026-12-06.** These are the versions in the app's lockfiles and pinned images. D-013 requires a published framework support policy and permissive dependencies. D-052 names the approved build and test exceptions. [D-013](../project/DECISIONS.md#d-013-production-framework-must-have-a-stable-support-policy-rust-is-still-prototyped-2026-12-04) · [D-052](../project/DECISIONS.md#d-052-buildtest-only-mpl-20-tools-and-one-license-metadata-override--root-decision-under-d-046-2026-12-04) · [Composer lock](../../kufang/composer.lock) · [pnpm lock](../../kufang/pnpm-lock.yaml) · [PHP image](../../kufang/docker/Dockerfile) · [PostgreSQL image](../../kufang/compose.yml)

| Component | Locked release | Published support |
| --- | --- | --- |
| Laravel | 13.45.0 | Laravel 13 bug fixes through Q3 2027 and security fixes through 2028-03-17. [Laravel 13 support policy](https://laravel.com/php/docs/13.x/releases#support-policy) |
| PHP | 8.5.13 | PHP 8.5 active support through 2027-12-31 and critical security support through 2029-12-31. [PHP supported versions](https://www.php.net/supported-versions.php) |
| PostgreSQL | 18.7 | The PostgreSQL 18 final release is scheduled for 2030-11-14. PostgreSQL recommends running the latest minor in the major line. [PostgreSQL versioning policy](https://www.postgresql.org/support/versioning/) |
| Vue | 3.5.47 | Vue publishes patches as needed under a flexible release cycle. Its policy gives no dated Vue 3.5 support end. [Vue release policy](https://vuejs.org/about/releases) · [Vue 3.5.47](https://github.com/vuejs/core/releases/tag/v3.5.47) |
| Inertia Vue and Laravel adapters | 3.11.0 and 3.8.0 | Inertia provides six months of bug fixes and twelve months of security fixes for the previous major after a successor releases. The v3 dates are TBD. [Inertia v3 support policy](https://inertiajs.com/docs/v3/getting-started#support-policy) · [Laravel adapter 3.8.0](https://github.com/inertiajs/inertia-laravel/releases/tag/v3.8.0) |
| Nuxt UI | 4.13.1 | The UI library publishes release notes and a security reporting policy. Those sources give no dated v4 support end. [Nuxt UI 4.13.1](https://github.com/nuxt/ui/releases/tag/v4.13.1) · [Nuxt UI security policy](https://github.com/nuxt/ui/security/policy) |

**Recommendation.** Review upstream security releases and the locked audit results on every release. Plan the Laravel, PHP and PostgreSQL major upgrades against the published security dates. For Vue, Inertia and Nuxt UI, review the current policy when a successor is released and schedule updates using the published compatibility and maintenance guidance.

## License and advisory evidence

**Verified.** The Linux x86-64 scan covered 140 locked Composer packages and 460 exact pnpm package versions, with zero disallowed or unknown licenses. Composer 2.11.3 and pnpm 12.18.0 reported zero advisories. The existing license gate checked 398 installed npm versions. For the remaining 62 versions, including other platforms and the package manager, the npm registry package name, version and distribution integrity matched the lock entry. The 62 additional entries comprised 52 MIT packages and 10 exact-version MPL-2.0 D-052 exceptions. The gate requires the policy override for `vaul-vue@0.4.1` at its pinned integrity. The checked frontend lock contains zero PrimeVue or PrimeUIX entries. [License gate](../../kufang/docker/licenses.py) · [D-052 exception list](../../kufang/docker/build-only-licenses.json) · [Locked npm metadata service](https://registry.npmjs.org/) · [vaul-vue release license at pinned commit](https://github.com/unovue/vaul-vue/blob/1b1f6dfdba6a775410508884097443d35c9a8690/LICENSE)

**Verified.** The uploads client has zero third-party runtime Python dependencies. All six locked development packages have permissive licenses. The colorama package is selected on Windows, and its exact locked files were verified against PyPI alongside the five Linux packages. The locally resolved build backend, setuptools 84.2.1, declares MIT. Its version is selected from the range in `pyproject.toml`. pip-audit 2.10.1 checked those seven exact names and versions via its default advisory service and reported zero known vulnerabilities. [Python lock](../../tools/uploads-v2/uv.lock) · [Build requirements](../../tools/uploads-v2/pyproject.toml) · [setuptools 84.2.1](https://pypi.org/project/setuptools/84.2.1/)

| Locked Python package | License |
| --- | --- |
| colorama 0.4.6 | BSD-3-Clause. [Versioned license](https://github.com/tartley/colorama/blob/0.4.6/LICENSE.txt) |
| iniconfig 2.3.1 | MIT. [Versioned metadata](https://pypi.org/project/iniconfig/2.3.1/) |
| packaging 26.4 | Apache-2.0 OR BSD-2-Clause. [Versioned metadata](https://pypi.org/project/packaging/26.4/) |
| pluggy 1.7.0 | MIT. [Versioned metadata](https://pypi.org/project/pluggy/1.7.0/) |
| Pygments 2.21.0 | BSD-2-Clause. [Versioned metadata](https://pypi.org/project/Pygments/2.21.0/) |
| pytest 9.2.0 | MIT. [Versioned metadata](https://pypi.org/project/pytest/9.2.0/) |

**Verified.** Commands used for the ecosystem reports. For the Python cross-platform audit, the audit-only requirements copy removed colorama's environment marker and added the observed build backend pin. The registry supplement compared `dist.integrity` to each missing pnpm lock entry and applied the same SPDX decision and D-052 exact-version checks.

```sh
composer licenses --locked --format=json > composer-licenses.json
composer audit --locked --format=json
pnpm install --frozen-lockfile --ignore-scripts
pnpm licenses list --json > pnpm-licenses.json
python3 docker/licenses.py composer-licenses.json pnpm-licenses.json pnpm-lock.yaml
pnpm audit --json
uv export --locked --only-dev --no-emit-project --no-hashes > python-dev.txt
sed -E 's/ ; sys_platform == .win32.//' python-dev.txt > python-audit.txt
printf 'setuptools==84.2.1\n' >> python-audit.txt
uvx pip-audit --disable-pip --no-deps --requirement python-audit.txt --format json
```

**Verified.** Lockfile SHA-256 values for this scan.

| File | SHA-256 |
| --- | --- |
| `kufang/composer.lock` | `b0af353d100267ce99ebac39e31f7d21c7bcbcded3d65177403e771835f7739a` |
| `kufang/pnpm-lock.yaml` | `dde7b27e67fa3d316a80b7b49b5e3b4261563ef8514762aec84b5d3fb834fcec` |
| `tools/uploads-v2/uv.lock` | `1400e20b25f0a1346167d26a6f0deed311ce0d0e89534dcf952560350723ccaf` |
