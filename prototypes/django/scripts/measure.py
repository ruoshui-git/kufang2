"""Record wall time and sampled aggregate process RSS for named containers."""

import json
import subprocess
import sys
import time
from pathlib import Path


def measure(output: Path, containers: list[str], command: list[str]) -> int:
    start = time.monotonic()
    peak_rss = dict.fromkeys(containers, 0)
    samples = dict.fromkeys(containers, 0)
    process = subprocess.Popen(command)
    try:
        while process.poll() is None:
            for name in containers:
                sample = subprocess.run(
                    ["docker", "top", name, "-eo", "rss"], capture_output=True, text=True, check=False
                )
                if sample.returncode == 0:
                    rss = sum(
                        int(line.strip()) for line in sample.stdout.splitlines()[1:] if line.strip().isdigit()
                    )
                    peak_rss[name] = max(peak_rss[name], rss)
                    samples[name] += 1
            time.sleep(0.2)
    finally:
        if process.poll() is None:
            process.terminate()
            process.wait(timeout=15)
    report = {
        "command": command,
        "wallSeconds": round(time.monotonic() - start, 3),
        "exitCode": process.returncode,
        "rssMethod": "maximum sampled sum of docker top RSS in KiB, including any shared pages counted per process",
        "samples": samples,
        "peakRssKiBByContainer": {name: rss if samples[name] else None for name, rss in peak_rss.items()},
    }
    output.write_text(json.dumps(report, indent=2) + "\n")
    print(json.dumps(report))
    return process.returncode


if __name__ == "__main__":
    split = sys.argv.index("--")
    sys.exit(measure(Path(sys.argv[1]), sys.argv[2:split], sys.argv[split + 1 :]))
