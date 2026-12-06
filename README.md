# TempGrid

Lightweight, generic temperature monitoring. Independent **collectors** gather temperature readings (and battery levels, where the source reports them) from any source and send them to a simple PHP **portal** that stores them and publishes charts on a public page.

> **Status: before 1.0.0, in testing.** The protocol, the database layout and the configuration may still change without backward compatibility. Compatibility will be kept from version 1.0.0 on.

## Architecture

```
 Tuya device (LAN) ──► collectors/tuya-local ──┐
 Tuya cloud ─────────► collectors/tuya-cloud ──┤
 USB serial sensor ──► collectors/usb-serial ──┼──► HTTP (docs/protocol.md) ──► portal/ ──► public charts
 …future sources ────► collectors/…          ──┘
```

- **Portal** (`portal/`) – PHP + SQLite. Accepts samples, keeps the temperature history and the latest battery level of each sensor, renders charts (all sensors, or one with `?sensor=<sensor-name>`) and serves data to other websites (`?history=<sensor-name>`, `?latest=<sensor-name>`).
- **Collectors** (`collectors/`) – independent, interchangeable modules. Each one gets readings from one kind of source and sends them to the portal. Use one or several at the same time.
- **Protocol** (`docs/protocol.md`) – the only contract between collectors and the portal: one HTTP request per sample (`?k=<api-key>&s=<sensor-name>&t=<temperature °C>&b=<battery %>`, with `t`, `b` or both). It also describes reading data from the portal.

Collectors do not depend on each other or on portal internals – only on the protocol. Adding a new data source means adding a new collector; the portal does not change.

## Collectors

| Collector | Source | Runs on |
| --- | --- | --- |
| [tuya-local](collectors/tuya-local/README.md) | Tuya devices on the local network, no cloud | a machine in the same LAN |
| [tuya-cloud](collectors/tuya-cloud/README.md) | Tuya cloud, forwarded to the portal | Debian (systemd service) |
| [usb-serial](collectors/usb-serial/README.md) | temperature sensors sending text frames over a USB serial port (tested: Papouch TMU) | OpenWrt or Linux (procd / systemd service) |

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

## License

Copyright © 2026 Karol Dudek <karoiz@sli.pl>

[AGPL-3.0](LICENSE). If you run a modified portal as a network service, you must make your changes available to its users.
