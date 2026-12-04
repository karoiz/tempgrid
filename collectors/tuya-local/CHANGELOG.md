# Changelog

## 0.1.0 - 2026-12-04

First release.

- Configuration moved from the script into a JSON file
  (`/etc/tempgrid/tuya-local.json`).
- Several gateways at once (one listener thread per gateway); temperature
  data point and scale configurable per gateway (`temperature_dp`, `scale`).
- Every temperature reading received is forwarded immediately; values cached
  by a gateway are never re-sent.
- Sender thread with bounded queue; samples older than `max_queue_delay_s`
  are dropped.
- Samples sent as `?s=&t=&k=` per docs/protocol.md; the portal key is
  required; the HTTP status decides (2xx accepted, 5xx / timeouts retried,
  4xx not).
- Reconnect back-off 30 s -> 300 s; Err 900 messages ignored.
- Config validation: required keys, portal key format, portal name rules
  (lowercase letters, digits, single hyphens), unique names.
- `--check`, `--dry-run`, `-v` modes.
- Tools: `list_sensors.py`, `log_interval_stats.py`.
- Services: procd (OpenWrt), systemd (Linux / Raspberry Pi); installers.
  The OpenWrt installer (OpenWrt 25.x+, apk) installs `python3-openssl` and
  `python3-codecs`, removes pip after installing tinytuya (`--keep-pip` keeps
  it) and checks at the end that every module the collector needs imports.
- Installers never start the collector or enable its autostart; running one
  again restarts the collector only if it was running.
