"""Enforce the permissive dependency license rule on Composer and pnpm reports."""

import json
import re
import sys

PERMISSIVE = {
    "0BSD", "Apache-2.0", "BlueOak-1.0.0", "BSD-2-Clause", "BSD-3-Clause",
    "CC0-1.0", "ISC", "MIT", "MIT-0", "PostgreSQL", "Python-2.0", "Unicode-3.0",
    "Unlicense", "Zlib",
}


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


def check(composer_path, pnpm_path):
    composer = [(name, dependency["license"])
                for name, dependency in load(composer_path)["dependencies"].items()]
    pnpm = [(f"{dependency['name']}@{','.join(dependency['versions'])}", [license_])
            for license_, dependencies in load(pnpm_path).items() for dependency in dependencies]
    rejected = [(name, licenses) for name, licenses in composer + pnpm if not any(map(accepts, licenses))]
    for name, licenses in rejected:
        print(f"Disallowed or unknown license: {name}: {', '.join(licenses) or '(missing)'}", file=sys.stderr)
    print(f"License check: {len(composer)} Composer, {len(pnpm)} pnpm, {len(rejected)} disallowed or unknown")
    return bool(rejected)


if __name__ == "__main__":
    sys.exit(check(*sys.argv[1:]))
