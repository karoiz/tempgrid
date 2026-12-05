# tuya-local collector - design notes and integration contract

This document is written for maintainers and for tools that integrate the
collector into the wider TempGrid system. It records *why* the collector
behaves as it does and what was observed on real hardware.

## 1. Place in TempGrid

TempGrid = one portal (PHP + SQLite: receives samples, draws charts, serves
data) + several independent **collectors** that push samples to it.
Collectors share only the portal HTTP protocol (docs/protocol.md); they do not
talk to each other.

| Collector | Source | Transport to source |
|---|---|---|
| `tuya-local` (this) | Tuya gateways: Wi-Fi weather stations and their 433 MHz sensors | Tuya local protocol over LAN (TCP 6668) |
| `tuya-cloud` | same kind of stations, through the Tuya cloud | Tuya cloud API |

Rule shared by all collectors: one physical sensor must be sent by exactly
one collector, under a name unique in the whole system. Uniqueness across
collectors is the administrator's responsibility; this collector enforces it
only within its own config.

## 2. Contract

**Input** - Tuya local protocol 3.5 push messages, one persistent connection
per configured gateway (weather station):

```python
{"protocol": 4, "t": 1795953293,
 "data": {"dps": {"1": 230}, "cid": "AC6716"},
 "dps": {"1": 230}}
```

- `data.cid` present -> reading of sub-device (sensor) `cid`;
  absent -> reading of the sensor built into the station.
- Values arrive split into separate messages per data point (`1`, then `2`,
  then `4`).
- The temperature data point (`temperature_dp`, default `"1"`) and `scale`
  (degC = raw value / 10^scale, default 1) are set per gateway in the config,
  and so is the battery data point (`battery_dp`, default `"4"`, `null` =
  off).

**Output** - one HTTP GET per message with a temperature or a battery level
(docs/protocol.md):

```
GET <portal.url>?k=<api_key>&s=<prefix+name>&t=<temp, at most 2 decimals>
GET <portal.url>?k=<api_key>&s=<prefix+name>&b=<battery, whole percent 0-100>
```

Both values go into one request only when one message carries both
(`...&t=...&b=...`); the weather stations never do that.

| Portal answer | Collector action |
|---|---|
| HTTP 2xx (`OK`, `OK skipped`) | done |
| HTTP 400 / 403 (`ERR missing`, `ERR k`, `ERR s`, `ERR t`, `ERR b`) | log `FAILED`, no retry |
| HTTP 5xx (`ERR config`, `ERR db`, `ERR setup`), timeout, connection error | further attempts, up to `attempts` in total, `retry_delay_s` apart |

The HTTP status alone decides, as the protocol requires; the body is only
logged. Temperature and battery level are forwarded; the portal protocol has
no humidity field. Other data points are visible with `-v`.

**Process** - long-running, logs to stdout, exits only on fatal config errors
or when a worker thread has died (exit code 1, message on stderr or in the
log). `--check` returns 0/1. Needs Python 3.13 or newer. Designed to run
under procd (OpenWrt) or systemd, which start it again after an exit.

## 3. Data points (weather station gateway)

| DP | Meaning | Unit / notes |
|---|---|---|
| 1 | temperature | int, 0.1 degC (`-74` = -7.4 degC) |
| 2 | relative humidity | int, % |
| 4 | battery | int, % (0-100). Sent rarely, in a message of its own, mostly when the level changes (seen right after a battery swap: 65, then 100). Forwarded as `b`, clamped to 0-100. |
| 23, 24 | station only, always 0 | unknown (units / calibration?) |

`cid` of a temperature sensor lies in the range `A00000`-`AFFFFF` (the range
the station accepted). The ID survives battery changes, so the `cid -> name`
map is stable.

## 4. Design decisions

1. **Push-only, nothing cached or repeated.** The station keeps the last value
   of every sensor forever, including dead ones. Re-sending cached values
   (periodically, or after a reconnect) would make a dead sensor look alive.
   The `status()` call after connecting is used only to verify the link.
2. **Every reading is sent, duplicates included.** The station sometimes
   delivers one reading twice within a second, and sensors transmit slightly
   more often than the portal's minimum interval (`MIN_INTERVAL_MINUTES`,
   9 min by default). Deduplication is left to the portal (`OK skipped`); the
   collector stays a dumb, transparent pipe. Whoever wants more samples per
   hour lowers the portal setting, with no change to the collector.
3. **Separate sender thread with a bounded queue.** Reading from the stations
   must never stall because of a slow portal (persistent Tuya sockets need
   heartbeats).
4. **Late samples are dropped** (`max_queue_delay_s`, default 60 s). The portal
   stamps samples with its own arrival time, so a delayed sample would be
   drawn at the wrong time. Backlog after an outage is intentionally lost.
5. **One listener thread per station**, each with its own persistent
   connection and reconnect loop.
6. **Reconnect back-off 30 s -> 300 s.** Repeated rapid reconnects were
   followed by a station hang (section 5); slower retries are gentler.
7. **Err 900 ("Invalid JSON") is not fatal** - a single malformed message used
   to tear down a healthy connection.
8. **Config validated at start**: required keys, the portal key format, the
   portal name rules (lowercase letters, digits, single hyphens), unique
   names and the numeric portal settings (e.g. `attempts` at least 1). Fail
   fast instead of sending samples the portal will reject, or failing only
   at the first sample.
9. **No local sensor discovery in the collector.** The stations answer the
   local sub-device list query (`subdev_query`) with `lan pro not register`.
   Sensor lists are prepared on a PC (`tools/list_sensors.py`, from
   `devices.json` / the cloud / listening) and only the final map goes to the
   router config.
10. **Minimal dependencies**: standard library + `tinytuya`. HTTP via `urllib`
    (no `requests`), so it fits on OpenWrt with `python3-light`.
11. **Gateways only.** Tuya Wi-Fi devices without a gateway, such as
    battery-powered Wi-Fi thermometers, wake up, send a measurement to the
    Tuya cloud and sleep again; there is no persistent local connection to
    keep. They belong to the `tuya-cloud` collector.
12. **Data point and scale live in the config**, per gateway, because they may
    differ between gateway models (e.g. a Zigbee gateway). Defaults match the
    weather stations (DP 1, scale 1).
13. **Installers never start the collector or enable its autostart.** Both
    are deliberate steps for the admin: an automatic autostart could leave
    two collectors (e.g. an old and a new router) fighting for one station's
    single local connection after a reboot, and a service with an unfinished
    config would be restarted every 30 s. Running an installer again only
    restarts a collector that was already running.
14. **The battery level goes in a request of its own** (`b` without `t`),
    right when DP 4 arrives. The station pushes it in a separate message and
    rarely, so the extra requests cost nothing, and the collector stays a
    stateless pipe: no waiting for the next temperature, no remembered values.
15. **Watchdog in the main thread.** The work runs in daemon threads (one
    sender, one listener per gateway) that never end by themselves. If one
    dies on an unexpected error, the process would go on reading without
    sending - and the service manager would not notice. So the main thread
    checks them every 30 s and exits with code 1 when one has stopped;
    procd / systemd then start a fresh process.

## 5. Observed device behaviour

**Single local client.** With two clients connected at the same time, new
connections fail with tinytuya Err 914 ("Check device key or version") and the
existing one gets "Unexpected Payload" and drops. Keep exactly one client per
station; stop the service before running tests.

**Station hang.** After a period of several concurrent clients, repeated
reconnects and unsupported queries, one station stopped sending data both
locally and to the cloud while still answering ping and accepting TCP 6668.
It recovered after all clients were stopped for a while (no power cycle
was possible on site). Recommended remote recovery: stop clients; if needed,
force a Wi-Fi reconnect from the OpenWrt AP (`ubus ... del_client` with
`ban_time`), or power it from a switchable outlet.

**Long-term run** (4 days, 30 Nov - 4 Dec 2026, one station, 8 sensors,
about 10 400 readings, the first collector version with the same receive
logic): the collector connected once and stayed connected for the whole
period, without a single disconnect or reconnect.

**Transmit intervals** (same run, computed with `tools/log_interval_stats.py`):

| Sensor | Samples | Period [s] | Longest gap [min] | Missed frames | Extra | Dupes |
|---|---|---|---|---|---|---|
| 0 (built into the station) | 1961 | ~290 | 5 | - | 869 | 0 |
| 1 | 1071 | 314 | 13 | 55 (~5 %) | 43 | 0 |
| 2 | 1076 | 320 | 16 | 43 (~4 %) | 34 | 18 |
| 3 | 1045 | 324 | 70 | 34 (~3 %) | 27 | 3 |
| 4 | 1092 | 320 | 16 | 80 (~7 %) | 134 | 9 |
| 5 | 1125 | 314 | 26 | 57 (~5 %) | 125 | 7 |
| 6 | 1062 | 308 | 15 | 141 (~13 %) | 124 | 4 |
| 7 | 998 | 321 | 68 | 141 (~14 %) | 117 | 7 |

- Sensor 0 is the station's own sensor (mains powered). Besides its base
  cycle of about 4-5 min it reported many extra readings, almost only
  between 8:00 and 16:00 (100-140 per hour, about 10 per hour at night),
  while its temperature varied widely (-11.3 to 19.0 degC). It apparently
  also reports on temperature change, which is fastest during the day.
- Sensors 1-7 are battery-powered 433 MHz sensors, each with its own fixed
  period of about 305-325 s (often +-1 s), plus occasional extra frames.
- A gap of ~2x period = one radio frame the station did not receive. The
  station stands about 25 m from the house. Most frames are missed by the
  sensors farthest from it, 7 (upper floor) and 6 (attic): ~13-14 %.
  Sensor 3 (cellar) is closer, but below ground level and surrounded by
  concrete and steel: it misses few frames normally (~3 %), but during the
  interference on 2 Dec (below) it was silent the longest.
- On 2 Dec 2026 between 14:00 and 15:00 several sensors were silent for
  15-26 min and two of them (3 and 7) for about 70 min. Construction machines were
  working next to the station at the time and probably jammed the 433 MHz
  band. Outside that event the longest gap was 19 min.
- The station rarely delivers one reading twice within a second (0-18 times
  per sensor in 4 days).
- Isolated single-sample spikes occur, almost always upward: 9 in 4 days,
  the largest 0.9 -> 52.1 -> 0.9 degC. The portal's median filter hides them
  on charts; the raw values stay in the database.
- Readings of exactly 0.0 degC are real (sensors near freezing), not errors.

Consequence for the portal: with ~5-minute sensor periods and the default
`MIN_INTERVAL_MINUTES` of 9 min, about every second reading is `OK skipped`;
setting it to 4 min would store every reading. Normal gaps stay well below
`STALE_MINUTES` (30 min); only interference like on 2 Dec exceeds it.

## 6. Resource usage

Flash, measured on a freshly installed OpenWrt 25.12.5 (aarch64, UBIFS
overlay), `df` of `/overlay`:

| Stage | Used on `/overlay` |
|---|---|
| fresh router | 48 KB |
| after the installer, pip still installed | 16.3 MB (+16.7 MB) |
| after removing pip | 9.4 MB (+9.6 MB) |

- `python3-pip` depends on the full `python3` package, which pulls in many
  modules the collector does not use (`asyncio`, `email`, `sqlite3`, `xml`,
  `unittest`, `ncurses`, ...). `apk del python3-pip` removes them again, so
  the installer removes pip by default (`--keep-pip` keeps it); about 7 MB.
- What stays: `python3-light`, `python3-logging`, `python3-urllib` (sending
  to the portal), `python3-openssl` (`ssl` module for an `https://` portal,
  installed always), `python3-codecs` (`idna` codec for resolving the portal
  host name; without it every sample fails with `unknown encoding: idna` -
  it must be installed explicitly, otherwise it leaves together with pip), `python3-cryptodomex` (AES-GCM for Tuya protocol 3.5,
  with `python3-cffi`, `python3-pycparser`, `python3-ply`) and `tinytuya`
  installed by pip into `site-packages`.
- The pip cache was empty after the installation.
- UBIFS compresses the data: `du` reports about twice the size that `df`
  shows as used. Only `df` tells the real flash usage.
- The documentation asks for 20 MB of free flash as a margin for future
  OpenWrt releases.
- RAM: one Python process, about 10-15 MB.

## 7. Testing

No hardware needed for logic tests: replace `tinytuya` with a stub module
(class `Device` with `status()`, `receive()`, `heartbeat()`) and point
`portal.url` at a local HTTP server that answers like the portal (`OK`,
`OK skipped`, `ERR k` with 403, `ERR db` with 500). Verified this way:
config validation, forwarding of every reading, unknown cid handling, retry
on 5xx, no retry on 4xx, dropping of late samples, multi-station operation.
Also: validation of the numeric portal settings, the watchdog exit after a
simulated sender crash, the Python version check,
`k`/`s`/`t`/`b` request format (temperature only, battery only, both),
battery clamping to 0-100, `battery_dp` (including `null`), portal name and
key rules, 2xx/400/403/500/503 handling, `temperature_dp` / `scale`, and
`--check` / `--dry-run` on a stubbed gateway that sends messages like the
real station.

## 8. Possible extensions

- Humidity forwarding once the portal protocol has a field for it.
- HTTPS certificate pinning or a client certificate for internet-facing portals.
- Optional local buffering with explicit timestamps, if the portal ever
  accepts a timestamp parameter.
