"""Enforce the permissive dependency license rule on Composer and pnpm reports."""

import json
import re
import sys
from pathlib import Path

PERMISSIVE = {
    "0BSD", "Apache-2.0", "BlueOak-1.0.0", "BSD-2-Clause", "BSD-3-Clause",
    "CC0-1.0", "ISC", "MIT", "MIT-0", "PostgreSQL", "Python-2.0", "Unicode-3.0",
    "Unlicense", "Zlib",
}

# npm omits the license field for this tarball. Its gitHead and release tag
# point to the same MIT-licensed source revision.
# https://registry.npmjs.org/vaul-vue/0.4.1
# https://raw.githubusercontent.com/unovue/vaul-vue/1b1f6dfdba6a775410508884097443d35c9a8690/LICENSE
VAUL_INTEGRITY = "sha512-A6jOWOZX5yvyo1qMn7IveoWN91mJI5L3BUKsIwkg6qrTGgHs1Sb1JF/vyLJgnbN1rH4OOOxFbtqL9A46bOyGUQ=="


def accepts(expression):
    # Parse parenthesized expressions and retain the ability to select a
    # permissible branch of a dual license.
    terms = iter(re.findall(r"[\w.+-]+|[()]|[^\s]", expression))
    token = next(terms, None)

    def consume():
        nonlocal token
        previous, token = token, next(terms, None)
        return previous

    def factor():
        term = consume()
        if term == "(":
            result = alternatives()
            if consume() != ")":
                raise ValueError("unclosed license expression")
            return result
        return term in PERMISSIVE

    def conjunction():
        result = factor()
        while token == "AND":
            consume()
            result = factor() and result
        return result

    def alternatives():
        result = conjunction()
        while token == "OR":
            consume()
            result = conjunction() or result
        return result

    try:
        return alternatives() and token is None
    except ValueError:
        return False


def load(path):
    with open(path, encoding="utf-8") as file:
        return json.load(file)


def check(composer_path, pnpm_path, lock_path):
    lock = Path(lock_path).read_text(encoding="utf-8")
    build_only = load(Path(__file__).with_name("build-only-licenses.json"))
    # pnpm may write a separate YAML document for package manager dependencies.
    locked = {
        package
        for section in lock.split("\npackages:\n")[1:]
        for package in re.findall(r"^  '?([^'\s]+)'?:[ \t]*$", section.split("\nsnapshots:", 1)[0], re.MULTILINE)
    }
    vaul_resolution = f"  vaul-vue@0.4.1:\n    resolution: {{integrity: {VAUL_INTEGRITY}}}\n"
    composer = [(name, dependency["license"])
                for name, dependency in load(composer_path)["dependencies"].items()]
    pnpm = []
    accepted_mpl = set()
    rejected = []
    for license_, dependencies in load(pnpm_path).items():
        for dependency in dependencies:
            for version in dependency["versions"]:
                name = dependency["name"]
                package = f"{name}@{version}"
                pnpm.append((package, [license_]))
                if package == "vaul-vue@0.4.1" and license_ == "Unknown" and vaul_resolution in lock:
                    print("Verified license from locked upstream source: vaul-vue@0.4.1 MIT")
                elif name in build_only:
                    if license_ != "MPL-2.0" or version != build_only[name]["version"] or package not in locked:
                        rejected.append((package, [license_]))
                    else:
                        accepted_mpl.add(package)
                elif not accepts(license_):
                    rejected.append((package, [license_]))
    for name, rule in build_only.items():
        package = f"{name}@{rule['version']}"
        if any(entry.startswith(f"{name}@") and entry != package for entry in locked):
            rejected.append((name, ["unpinned version of a build/test exception"]))
        if package in locked:
            scope = "installed on this platform" if package in accepted_mpl else "locked for another platform"
            print(f"D-052 MPL-2.0 build/test only: {package}, {rule['purpose']} ({scope})")
    rejected.extend((name, licenses) for name, licenses in composer if not any(map(accepts, licenses)))
    for name, licenses in rejected:
        print(f"Disallowed or unknown license: {name}: {', '.join(licenses) or '(missing)'}", file=sys.stderr)
    print(f"License check: {len(composer)} Composer, {len(pnpm)} pnpm, {len(rejected)} disallowed or unknown")
    return bool(rejected)


if __name__ == "__main__":
    sys.exit(check(*sys.argv[1:]))
