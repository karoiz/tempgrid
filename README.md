# TempGrid

Lightweight, generic temperature monitoring. Independent **collectors** gather temperature readings from any source and send them to a simple PHP **portal** that stores them and publishes charts on a public page.

## Architecture

```
 Tuya device (LAN) ──► collectors/tuya-local ──┐
 Tuya cloud ─────────► collectors/tuya-cloud ──┼──► HTTP (docs/protocol.md) ──► portal/ ──► public charts
 …future sources ────► collectors/…          ──┘
```

- **Portal** (`portal/`) – PHP + SQLite. Accepts samples, keeps history, renders charts, exposes a JSON read endpoint.
- **Collectors** (`collectors/`) – independent, interchangeable modules. Each one gets temperatures from one kind of source and sends them to the portal. Use one or several at the same time.
- **Protocol** (`docs/protocol.md`) – the only contract between collectors and the portal: one HTTP request per sample (`?s=<sensor-name>&t=<temperature °C>&k=<api-key>`).

Collectors do not depend on each other or on portal internals – only on the protocol. Adding a new data source means adding a new collector; the portal does not change.

## Collectors

| Collector | Source | Runs on |
| --- | --- | --- |
| [tuya-local](collectors/tuya-local/README.md) | Tuya devices on the local network, no cloud | a machine in the same LAN |
| [tuya-cloud](collectors/tuya-cloud/README.md) | Tuya cloud, forwarded to the portal | Debian (systemd service) |

New collectors start from [`collectors/_template`](collectors/_template/README.md).

## Getting started

1. Deploy the portal – see [portal/README.md](portal/README.md).
2. Pick one or more collectors, configure portal address, key and sensor names, and start them.
3. Open the portal home page – each new sensor name gets its own chart automatically.

## Documentation

- [Sample protocol](docs/protocol.md)

## License

Copyright © 2026 Karol Dudek <karoiz@sli.pl>

[AGPL-3.0](LICENSE). If you run a modified portal as a network service, you must make your changes available to its users.
