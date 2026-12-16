# TempGrid

Lightweight, generic temperature monitoring. Independent **collectors** gather temperature readings (and battery levels, where the source reports them) from any source and send them to a simple PHP **portal** that stores them and publishes charts on a public page.

![TempGrid portal: charts of two sensors from the last 24 hours, one of them with its battery level](docs/images/portal.png)

## Architecture

```
 Tuya gateway (LAN) ─► collectors/tuya-local ──┐
 Tuya cloud ─────────► collectors/tuya-cloud ──┤
 USB serial sensor ──► collectors/usb-serial ──┼──► HTTP (docs/protocol.md) ──► portal/ ──► public charts
 …future sources ────► collectors/…          ──┘
```

- **Portal** (`portal/`) – PHP + SQLite. Accepts samples, keeps the temperature history and the latest battery level of each sensor, renders charts (all sensors, or one with `?sensor=<sensor-name>`) and serves data to other websites (`?history=<sensor-name>`, `?latest=<sensor-name>`).
- **Collectors** (`collectors/`) – independent, interchangeable modules. Each one gets readings from one kind of source and sends them to the portal. Use one or several at the same time.
- **Protocol** (`docs/protocol.md`) – the only contract between collectors and the portal: one HTTP request per sample (`?k=<api-key>&s=<sensor-name>&t=<temperature °C>&b=<battery %>`, with `t`, `b` or both). It also describes reading data from the portal.

Collectors do not depend on each other or on portal internals – only on the protocol. Adding a new data source means adding a new collector; the portal does not change.

## Collectors

| Collector | Source | Linux (systemd) | OpenWrt (procd) | Language |
| --- | --- | :---: | :---: | --- |
| [tuya-local](collectors/tuya-local/README.md) | Tuya gateways on the local network, e.g. Wi-Fi weather stations with 433 MHz sensors; no cloud | yes | yes | Python |
| [tuya-cloud](collectors/tuya-cloud/README.md) | Tuya devices through the Tuya cloud, e.g. battery-powered Wi-Fi thermometers | yes | yes | Python |
| [usb-serial](collectors/usb-serial/README.md) | temperature sensors sending text frames over a USB serial port (tested: Papouch TMU) | yes | yes | POSIX sh |

- **Linux:** Debian 13, Raspberry Pi OS based on Debian 13, Ubuntu 25.04 or newer; the collector runs as a systemd service.
- **OpenWrt:** 25.x or newer (apk); the collector runs as a procd service.
- **Python** collectors need Python 3.13 or newer.

Each collector has an installer for every platform it supports (`install/`). The installers never enable autostart: starting the service at boot is a deliberate step for the admin.

Tested devices, with photos and the collectors that read them: [docs/devices.md](docs/devices.md).

New collectors start from [`collectors/_template`](collectors/_template/README.md).

## Getting started

1. Deploy the portal – see [portal/README.md](portal/README.md).
2. Pick one or more collectors, configure portal address, key and sensor names, and start them.
3. Open the portal home page – each new sensor name gets its own chart automatically.

## Development

The repository root holds development tools only; they are not deployed with the portal.

```bash
composer install      # installs the tools listed in composer.json into vendor/
composer cs-check     # checks the PHP code style (PER Coding Style 3.0), changes nothing
composer cs-fix       # fixes it
```

## Documentation

- [Protocol: sending samples and reading data](docs/protocol.md)
- [Portal](portal/README.md)
- [Tested devices](docs/devices.md)
- [Changes between versions](CHANGELOG.md)

## License

Copyright (C) 2026 Karol Dudek

[AGPL-3.0](LICENSE). If you run a modified portal as a network service, you must make your changes available to its users.
