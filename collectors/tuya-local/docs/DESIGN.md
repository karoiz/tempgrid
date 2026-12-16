# tuya-local collector - design notes

Why the collector behaves as it does, and what was observed on real
hardware. How to install, configure and run it is in the
[README](../README.md); the contract with the portal is
[docs/protocol.md](../../../docs/protocol.md). Facts stated there are not
repeated here.

## Design decisions

1. **Push only, nothing cached or repeated.** A gateway keeps the last value
   of every sensor forever, including dead ones. Re-sending cached values
   (periodically, or after a reconnect) would make a dead sensor look alive.
   The `status()` call after connecting only verifies the link.
2. **Every reading is sent, duplicates included.** The station sometimes
   delivers one reading twice within a second, and sensors transmit slightly
   more often than the portal's minimum interval. Thinning out is left to
   the portal (`OK skipped`); the collector stays a transparent pipe.
   Whoever wants more samples per hour lowers the portal setting, with no
   change to the collector.
3. **A separate sender thread with a bounded queue.** Reading from the
   gateways must never stall because of a slow portal: the persistent Tuya
   connections need heartbeats.
4. **Late samples are dropped.** The portal stamps samples with its own
   arrival time, so a delayed sample would be drawn at the wrong time.
   A backlog after an outage is lost on purpose.
5. **One listener thread per gateway**, each with its own persistent
   connection and reconnect loop.
6. **Reconnecting with a growing back-off - but not to an unreachable
   gateway.** Repeated rapid reconnects were followed by a station hang
   (see *Observed device behaviour*); slower retries are gentler. A gateway
   that cannot be reached at all (tinytuya Err 901 / 905: switched off, out
   of Wi-Fi range) is tried every 30 s instead: a failed TCP connection
   costs it nothing, and with the full back-off the collector came back up
   to 5 min after the station did.
7. **The old connection is closed before a new one is opened.** A gateway
   accepts very few local clients, so a connection left open until garbage
   collection could block the next one.
8. **Err 900 ("Invalid JSON") is not fatal**: a single malformed message
   used to tear down a healthy connection.
9. **The config is checked at start.** It is better to stop at once with a
   clear message than to send samples the portal will reject, or to fail
   only at the first sample or the first connection (the README lists the
   messages under *Troubleshooting*).
10. **No sensor discovery in the collector.** The stations answer the local
    sub-device list query (`subdev_query`) with `lan pro not register`.
    Sensor lists are prepared on a PC (`tools/list_sensors.py`) and only the
    final map goes into the config.
11. **Minimal dependencies**: the standard library, `tinytuya` without its
    default dependencies (the collector uses neither `requests` nor
    `cryptography`) and `pycryptodomex` for AES-GCM. HTTP goes through
    `urllib`, so the collector fits on OpenWrt with `python3-light`, and
    Linux installs the same set.
12. **Gateways only.** Tuya Wi-Fi devices without a gateway, such as
    battery-powered thermometers, wake up, report to the Tuya cloud and
    sleep again; there is no local connection to keep. They belong to the
    `tuya-cloud` collector.
13. **Data point and scale live in the config**, per gateway, because they
    may differ between gateway models (e.g. a Zigbee gateway).
14. **The battery level goes in a request of its own** as soon as it
    arrives. The station pushes it rarely and in a separate message, so the
    extra requests cost nothing, and the collector stays stateless: no
    waiting for the next temperature, no remembered values.
15. **Installers never start the collector or enable its autostart.** An
    automatic autostart could leave two collectors (e.g. on an old and a new
    router) fighting for a station's single local connection after a
    reboot, and a service with an unfinished config would be restarted over
    and over.
16. **A watchdog in the main thread.** The work runs in background threads
    that never end by themselves. If one dies on an unexpected error, the
    process would go on reading without sending, and the service manager
    would not notice. So the main thread checks them regularly and exits
    with code 1 when one has stopped; procd / systemd then start a fresh
    process.
17. **A connection silent for 60 s is dead.** The heartbeat is sent without
    waiting for its answer, so a station that was switched off went
    unnoticed until TCP gave up, about 15 min later. The collector now
    watches every message from the gateway, the empty answer to a heartbeat
    included (tinytuya's `raw_recv`, since `receive()` returns `None` for it
    as for a timeout), and reconnects after 60 s without any. tinytuya also
    opens a new socket by itself after a network error; the collector
    treats that as a lost connection, so that every drop is logged.
18. **Connection errors are logged once.** A gateway that stays unreachable
    would add a line every 30 s; the same error repeated is logged only with
    `-v`, and the next `connected` line says how long the gateway was gone.
    A lost connection (`disconnected`) and a failed attempt to open one
    (`cannot connect`) are told apart.

## Observed device behaviour

**Single local client.** With two clients connected at the same time, new
connections fail with tinytuya Err 914 ("Check device key or version") and
the existing one gets "Unexpected Payload" and drops. Keep exactly one
client per station; stop the service before running tests.

**Station hang.** After a period of several concurrent clients, repeated
reconnects and unsupported queries, one station stopped sending data both
locally and to the cloud while still answering ping and accepting TCP 6668.
It recovered after all clients were stopped for a while (no power cycle was
possible on site). Remote recovery: stop the clients; if needed, force a
Wi-Fi reconnect from the OpenWrt access point (`ubus ... del_client` with
`ban_time`), or power the station from a switchable outlet.

**A faulty sensor floods the station.** A sensor with water inside
(16 Dec 2026, a WL-TH6R damaged during a teardown) transmitted without a
pause, with a nonsense humidity of 6 %. The station pushed that one report
every 2-3 s, the other sensors no longer got through, and after 15-30 s the
local connection broke with "Unexpected Payload from Device" - again and
again, also after power-cycling the station and the router. Taking the
batteries out of the sensor ended it at once.

**A switched-off station** (same day): with the earlier receive logic the
collector noticed it only after about 15 min, when TCP gave up, and with the
growing back-off it reconnected up to 5 min after the station was back
(design decisions 6 and 17).

**Data points of the weather station.** Besides temperature (DP 1) and
battery level (DP 4), the station reports humidity (DP 2) and, for its own
sensor only, DP 23 and 24, always 0 (meaning unknown). The battery level
arrives mostly when it changes (seen right after a battery swap: 65, then
100). Sensor `cid` values lie in the range `A00000`-`AFFFFF` and survive
battery changes, so the `cid -> name` map stays valid.

**Long-term run** (4 days, 30 Nov - 4 Dec 2026, one station, 8 sensors,
about 10 400 readings, the first collector version with the same receive
logic): the collector connected once and stayed connected for the whole
period, without a single disconnect or reconnect.

**Transmit intervals** (same run, computed from the verbose log):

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
  15-26 min and two of them (3 and 7) for about 70 min. Construction
  machines were working next to the station at the time and probably jammed
  the 433 MHz band. Outside that event the longest gap was 19 min.
- The station rarely delivers one reading twice within a second (0-18 times
  per sensor in 4 days).
- Isolated single-sample spikes occur, almost always upward: 9 in 4 days,
  the largest 0.9 -> 52.1 -> 0.9 degC. The portal's median filter hides them
  on charts; the raw values stay in the database.
- Readings of exactly 0.0 degC are real (sensors near freezing), not errors.

Consequence for the portal: with ~5-minute sensor periods and the default
`MIN_INTERVAL_MINUTES` of 9 min, about every second reading is `OK skipped`;
4 min would store every reading. Normal gaps stay well below `STALE_MINUTES`
(30 min); only interference like on 2 Dec exceeds it.

## Resource usage

Flash, measured on a freshly installed OpenWrt 25.12.5 (aarch64, UBIFS
overlay), `df` of `/overlay`:

| Stage | Used on `/overlay` |
|---|---|
| fresh router | 48 KB |
| after the installer, pip still installed | 16.3 MB (+16.7 MB) |
| after removing pip | 9.4 MB (+9.6 MB) |

- `python3-pip` depends on the full `python3` package, which pulls in many
  modules the collector does not use (`asyncio`, `email`, `sqlite3`, `xml`,
  `unittest`, `ncurses`, ...). Removing pip removes them again, about 7 MB;
  that is why the installer removes it by default.
- `python3-codecs` (the `idna` codec for resolving the portal host name)
  must be installed explicitly: otherwise it leaves together with pip, and
  every sample then fails with `unknown encoding: idna`.
- `python3-cryptodomex` brings `python3-cffi`, `python3-pycparser` and
  `python3-ply` along.
- UBIFS compresses the data: `du` reports about twice the size that `df`
  shows as used. Only `df` tells the real flash usage. The README asks for
  20 MB of free flash as a margin for future OpenWrt releases.
- RAM: one Python process, about 10-15 MB.

## Testing without hardware

The logic can be tested without a gateway: replace `tinytuya.Device` with a
stub (`status()`, `receive()`, `heartbeat()`, `close()`, and the `socket`
and `raw_recv` attributes) that returns messages like a real station, and point `portal.url` at a local HTTP server
that answers like the portal (200 `OK` / `OK skipped`, 301, 400 `ERR t`,
403 `ERR k`, 500 `ERR db`, 503 `ERR setup`). This covers the config checks,
forwarding, unknown `cid`s, retries and their absence, dropping of late
samples, several gateways at once, the watchdog, a silent or unreachable
gateway and `--check` / `--dry-run`.
Only the real protocol, the keys and the station's own behaviour need the
hardware.
