"""Install X4BNet's VPN-only CIDRs atomically. Run outside the web process.

Source and license notices at https://github.com/X4BNet/lists_vpn
IP address data powered by IPLocate.io. No applicant data is read or sent.
"""
import argparse
import ipaddress
import os
from pathlib import Path
import tempfile
from urllib.request import urlopen

BASE = "https://raw.githubusercontent.com/X4BNet/lists_vpn/main/output/vpn/"
LIMIT = 2 * 1024 * 1024


def load_ranges(version):
    with urlopen(f"{BASE}ipv{version}.txt", timeout=20) as response:
        raw = response.read(LIMIT + 1)
    if not raw or len(raw) > LIMIT:
        raise ValueError("invalid VPN list size")
    ranges = []
    for line in raw.decode("ascii").splitlines():
        value = line.partition("#")[0].strip()
        if not value:
            continue
        network = ipaddress.ip_network(value)
        if network.version != version or network.prefixlen < (8 if version == 4 else 16):
            raise ValueError("unexpected network in VPN list")
        ranges.append(str(network))
        if len(ranges) >= 65536:
            raise ValueError("too many ranges")
    if not ranges:
        raise ValueError("missing VPN address family")
    return ranges


def refresh(target):
    ranges = load_ranges(4) + load_ranges(6)
    data = ("\n".join(ranges) + "\n").encode("ascii")
    if len(data) > LIMIT or len(ranges) >= 65536:
        raise ValueError("combined list exceeds registration reader limits")
    with tempfile.TemporaryDirectory(dir=target.parent) as staging:
        path = Path(staging) / "ranges"
        path.write_bytes(data)
        path.chmod(0o644)
        os.replace(path, target)
    print(f"Installed {len(ranges)} VPN ranges")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("target", type=Path)
    refresh(parser.parse_args().target)
