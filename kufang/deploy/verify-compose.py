"""Check the staging topology and build the equivalent local Traefik route."""

import json
import sys
from decimal import Decimal
from ipaddress import IPv4Network
from pathlib import Path

host, router, edge, sibling_host, output = sys.argv[1:]
config = json.load(sys.stdin)
services = config["services"]
assert set(services) == {"db", "web", "worker", "scheduler", "migrate", "operator"}
assert all(not service.get("ports") for service in services.values())
assert all(int(service["mem_limit"]) > 0 and service["memswap_limit"] == service["mem_limit"]
           for service in services.values())
assert sum(int(service["mem_limit"]) for service in services.values()) <= 1280 * 1024 * 1024
assert sum(Decimal(str(service["cpus"])) for service in services.values()) <= 2
assert config["networks"]["default"]["internal"]
assert config["networks"]["edge"]["external"] and config["networks"]["edge"]["name"] == edge
assert set(services["web"]["networks"]) == {"default", "edge"}
assert all(set(service["networks"]) == {"default"} for name, service in services.items() if name != "web")
assert services["db"]["image"].startswith("postgres:18.") and "@sha256:" in services["db"]["image"]
assert services["db"]["volumes"][0]["source"] == "postgres"
assert all(service["environment"]["P3B_PROFILE"] == "production"
           for name, service in services.items() if name != "db")
web = services["web"]
assert web["environment"]["KUFANG_PUBLIC_ORIGIN"] == f"https://{host}"
assert not IPv4Network(web["environment"]["KUFANG_TRUSTED_PROXIES"]).overlaps(
    IPv4Network(config["networks"]["default"]["ipam"]["config"][0]["subnet"])
)
labels = web["labels"]
router_key = f"traefik.http.routers.{router}"
service_key = f"traefik.http.services.{router}.loadbalancer.server.port"
assert labels == {
    "traefik.enable": "true",
    "traefik.docker.network": edge,
    f"{router_key}.entrypoints": "websecure",
    f"{router_key}.rule": f"Host(`{host}`)",
    f"{router_key}.tls": "true",
    f"{router_key}.tls.certresolver": "le",
    f"{router_key}.service": router,
    service_key: "8320",
}

# Use the configured router and backend on the isolated edge without granting
# Traefik the host Docker socket. Substitute a local certificate for ACME.
route = {
    "http": {
        "routers": {
            router: {
                "entryPoints": labels[f"{router_key}.entrypoints"].split(","),
                "rule": labels[f"{router_key}.rule"],
                "service": labels[f"{router_key}.service"],
                "tls": {},
            },
            "sibling": {
                "entryPoints": ["websecure"],
                "rule": f"Host(`{sibling_host}`)",
                "service": "sibling",
                "tls": {},
            },
        },
        "services": {
            router: {"loadBalancer": {"servers": [{"url": f"http://web:{labels[service_key]}"}]}},
            "sibling": {"loadBalancer": {"servers": [{"url": "http://sibling"}]}},
        },
    },
    "tls": {"certificates": [{"certFile": "/verify/edge.crt", "keyFile": "/verify/edge.key"}]},
}
Path(output).write_text(json.dumps(route))
