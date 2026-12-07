"""Validate staging proxy trust against the local Docker topology."""

import ipaddress
import json
import subprocess
import sys

PRIVATE = tuple(ipaddress.IPv4Network(block) for block in (
    "10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16",
))


def subnet(value, setting):
    try:
        network = ipaddress.IPv4Network(value)
    except ValueError:
        raise ValueError(f"Set {setting} to a canonical private IPv4 CIDR") from None
    if str(network) != value or not any(network.subnet_of(block) for block in PRIVATE):
        raise ValueError(f"Set {setting} to a canonical private IPv4 CIDR")
    return network


def docker(*args):
    return subprocess.run(
        ["docker", *args], check=True, capture_output=True, text=True,
    ).stdout


def pools(network):
    return [row["Subnet"] for row in (network["IPAM"].get("Config") or []) if row.get("Subnet")]


def validate_edge(project, name, traefik, edge, backend):
    ids = docker("network", "ls", "--quiet", "--no-trunc").split()
    networks = json.loads(docker("network", "inspect", *ids))
    matches = [network for network in networks if network["Name"] == name]
    if len(matches) != 1:
        raise ValueError("Create the dedicated Kufang edge network before activation")
    network = matches[0]
    if (
        network["Driver"] != "bridge" or network["Scope"] != "local"
        or not network["Internal"] or network["EnableIPv6"]
        or (network.get("Labels") or {}).get("net.kufang.edge-project") != project
        or pools(network) != [str(edge)]
    ):
        raise ValueError("The dedicated edge network must be an internal local bridge with the configured owner and CIDR")

    for other in networks:
        if other["Id"] == network["Id"]:
            continue
        for value in pools(other):
            pool = ipaddress.ip_network(value)
            if pool.version == 4 and (edge.overlaps(pool) or (
                backend.overlaps(pool) and not (
                    other["Name"] == f"{project}_default"
                    and pool == backend
                    and (other.get("Labels") or {}).get("com.docker.compose.project") == project
                )
            )):
                raise ValueError("The edge or backend CIDR overlaps another Docker network")

    peers = network.get("Containers") or {}
    if not 1 <= len(peers) <= 2:
        raise ValueError("The dedicated edge may contain only the authorized Traefik and Kufang web")
    containers = json.loads(docker("container", "inspect", *peers))
    traefik_count = web_count = 0
    for container in containers:
        endpoint = peers[container["Id"]]
        address = ipaddress.IPv4Interface(endpoint["IPv4Address"])
        if address.network != edge or endpoint["IPv6Address"]:
            raise ValueError("A dedicated edge peer has an address outside the configured trust")
        labels = container["Config"].get("Labels") or {}
        if container["Name"] == f"/{traefik}" and container["State"]["Running"]:
            traefik_count += 1
        elif (
            labels.get("com.docker.compose.project") == project
            and labels.get("com.docker.compose.service") == "web"
            and labels.get("com.docker.compose.oneoff") == "False"
        ):
            web_count += 1
        else:
            raise ValueError("An unauthorized container is attached to the dedicated edge")
    if traefik_count != 1 or web_count != len(peers) - 1:
        raise ValueError("Attach the authorized running Traefik to the dedicated edge before activation")


def main():
    mode, project, network, traefik, edge, backend = sys.argv[1:]
    try:
        trusted = subnet(edge, "KUFANG_EDGE_CIDR")
        private = subnet(backend, "KUFANG_DB_SUBNET")
        if trusted.overlaps(private):
            raise ValueError("The trusted edge CIDR overlaps the private backend subnet")
        if mode == "network":
            validate_edge(project, network, traefik, trusted, private)
    except ValueError as error:
        print(error, file=sys.stderr)
        return 2
    except (subprocess.CalledProcessError, OSError, KeyError, TypeError):
        print("Could not verify the dedicated edge against the local Docker topology", file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    sys.exit(main())
