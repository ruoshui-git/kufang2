"""Summarize exact licenses from cargo metadata for the resolved build graph."""

import json
import sys
from collections import Counter

metadata = json.load(sys.stdin)
packages = {package["id"]: package for package in metadata["packages"]}
graph = {node["id"]: node["deps"] for node in metadata["resolve"]["nodes"]}
root = metadata["resolve"]["root"]
pending = [root]
seen = {root}
while pending:
    for edge in graph[pending.pop()]:
        if (
            any(kind["kind"] != "dev" for kind in edge["dep_kinds"])
            and edge["pkg"] not in seen
        ):
            seen.add(edge["pkg"])
            pending.append(edge["pkg"])

resolved = [packages[pkg] for pkg in seen if pkg != root]
licenses = Counter(
    package["license"] or "See crate license-file" for package in resolved
)
print(f"Locked x86_64 Linux normal/build dependencies: {len(resolved)}")
for license_id, count in sorted(licenses.items()):
    print(f"{count:3} {license_id}")
print("Direct dependencies:")
for key in sorted(
    (edge["pkg"] for edge in graph[root]), key=lambda pkg: packages[pkg]["name"]
):
    package = packages[key]
    print(
        f"{package['name']} {package['version']} {package['license'] or package['license_file']}"
    )
