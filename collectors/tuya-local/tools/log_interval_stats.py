#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
# SPDX-License-Identifier: AGPL-3.0-only
"""Reporting-interval statistics per sensor, computed from a collector log.

Needs a log written in verbose mode (-v), where every delivered sample is a
"sent" line. Example:
  logread -e tuya_local_collector > collector.log   (OpenWrt)
  journalctl -u tuya-local-collector > collector.log   (systemd)
  log_interval_stats.py collector.log

Columns:
  samples     number of samples of the sensor
  min/max/avg all gaps between consecutive samples, in seconds
  period      mean of the regular gaps (within +-20 % of the median) =
              the sensor's own transmit cycle
  missed      gaps of about 1.5x the period or more = radio frames the
              station did not receive
  extra       gaps shorter than 0.8x the period = extra transmissions
              (e.g. on fast temperature change)
  dupes       zero-second gaps = the station delivered one reading twice
"""
import re
import statistics
import sys
from collections import defaultdict
from datetime import datetime

# "2026-12-04 14:00:00 sent    site-1-garage   -3.5 C  OK"
# Also accepts the older "->" format of the first script version.
LINE_PATTERN = re.compile(
    r"(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\s+(?:sent|->)\s+(\S+)\s+(-?\d+(?:\.\d+)?) C")


def read_timestamps(path):
    timestamps = defaultdict(list)
    with open(path, encoding="utf-8", errors="replace") as log_file:
        for line in log_file:
            # journalctl / logread prepend their own prefix - search, not match.
            found = LINE_PATTERN.search(line)
            if not found:
                continue
            moment = datetime.strptime(found.group(1), "%Y-%m-%d %H:%M:%S")
            timestamps[found.group(2)].append(moment)
    return timestamps


def sensor_statistics(moments):
    gaps = []
    for earlier, later in zip(moments, moments[1:]):
        gaps.append((later - earlier).total_seconds())
    if not gaps:
        return None

    nonzero_gaps = [gap for gap in gaps if gap > 0]
    median_gap = statistics.median(nonzero_gaps) if nonzero_gaps else 0
    regular_gaps = [gap for gap in nonzero_gaps if 0.8 * median_gap <= gap <= 1.2 * median_gap]
    period = statistics.mean(regular_gaps) if regular_gaps else median_gap

    return {
        "samples": len(moments),
        "min": min(gaps),
        "max": max(gaps),
        "avg": statistics.mean(gaps),
        "period": period,
        "missed": sum(1 for gap in nonzero_gaps if gap >= 1.5 * period),
        "extra": sum(1 for gap in nonzero_gaps if gap < 0.8 * period),
        "dupes": len(gaps) - len(nonzero_gaps),
    }


def main():
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    timestamps = read_timestamps(sys.argv[1])
    if not timestamps:
        sys.exit("No 'sent' lines found - was the collector running with -v?")

    first = min(min(moments) for moments in timestamps.values())
    last = max(max(moments) for moments in timestamps.values())
    print(f"log span: {first} .. {last}\n")

    header = ["sensor", "samples", "min", "max", "avg", "period", "missed", "extra", "dupes"]
    rows = []
    for sensor_name in sorted(timestamps):
        stats = sensor_statistics(sorted(timestamps[sensor_name]))
        if stats is None:
            continue
        rows.append([
            sensor_name,
            str(stats["samples"]),
            f"{stats['min']:.0f}",
            f"{stats['max']:.0f}",
            f"{stats['avg']:.1f}",
            f"{stats['period']:.0f}",
            str(stats["missed"]),
            str(stats["extra"]),
            str(stats["dupes"]),
        ])

    widths = [max(len(row[i]) for row in rows + [header]) for i in range(len(header))]
    print("  ".join(title.ljust(widths[i]) for i, title in enumerate(header)))
    print("  ".join("-" * width for width in widths))
    for row in rows:
        print("  ".join(value.ljust(widths[i]) for i, value in enumerate(row)))


if __name__ == "__main__":
    main()
