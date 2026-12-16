# Changelog

All notable changes to TempGrid – the protocol, the portal and the collectors – are documented in this file. One version number covers the whole repository.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - 2026-12-16

First stable release. From this version on, the protocol, the reading API, the database layout and the configuration stay backward compatible within 1.x.

### Added

- Protocol ([docs/protocol.md](docs/protocol.md)): one HTTP request per sample (`k`, `s`, `t`, `b`), reading data with `?history=<sensor-name>` and `?latest=<sensor-name>`.
- Portal: PHP 8.3+ and SQLite, installer on the first run, public page with charts of all sensors or one (`?sensor=<sensor-name>`), median filter, latest battery level with thresholds, retention of old samples, English and Polish interface, Chart.js 4.6.3 served by the portal itself. Database layout version 1.
- Collector tuya-local: Tuya gateways on the local network, e.g. Wi-Fi weather stations with 433 MHz sensors.
- Collector tuya-cloud: Tuya devices through the Tuya cloud (Message Service), e.g. battery-powered Wi-Fi thermometers.
- Collector usb-serial: sensors sending text frames over a USB serial port (Papouch TMU).
- List of tested devices with photos ([docs/devices.md](docs/devices.md)) and a screenshot of the portal in README.
- Installers for every collector: Linux with systemd (Debian 13, Raspberry Pi OS based on Debian 13, Ubuntu 25.04+) and OpenWrt 25.x+ with procd.

[1.0.0]: https://github.com/karoiz/tempgrid/releases/tag/v1.0.0
