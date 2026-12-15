# tuya-cloud - TempGrid collector for devices in the Tuya cloud

> **Status:** planned. The sections below describe the intended design.

A bridge running as a service on Linux (Debian, Raspberry Pi OS): it receives
temperatures (and battery levels) of Tuya devices from the Tuya cloud and
forwards them to the TempGrid portal. It is meant for devices without a local
connection, e.g. battery-powered Wi-Fi thermometers that wake up, report to
the cloud and sleep again.

```
 Tuya devices --Wi-Fi--> Tuya cloud --HTTPS--> tuya-cloud collector --HTTP--> TempGrid portal
                                               (Linux, systemd)       k,s,t,b   (your-domain)
```

## Data source

Devices report to the Tuya cloud. The collector uses a cloud project on the
**Tuya IoT Platform** with the devices linked to it. How data is obtained -
listening to the cloud's message service (push) or polling the device status
API - is to be decided.

## Features

- Each reading is forwarded as soon as it arrives from the cloud; no backlog
  is sent after an outage or a reconnect (the portal timestamps samples on
  arrival).
- One GET request per sample (`k`, `s`, then the values); at most 3 attempts
  on a timeout, no response or HTTP 5xx; no retry and no redirect following
  after 3xx or 4xx (see the [protocol](../../docs/protocol.md)).
- Resilient to cloud disconnects; runs as a systemd service.

## Platform and requirements

- Runs on: Linux with systemd (Debian, Raspberry Pi OS)
- Language / library: to be decided
- Outbound internet access to the Tuya cloud and to the portal
- A TempGrid portal URL and its `API_KEY`

## Configuration

| Setting | Meaning |
| --- | --- |
| portal URL, key `k` | as in every collector |
| Tuya Access ID / Access Secret | cloud project credentials – secrets |
| data center / region | e.g. Central Europe |
| sensor mapping | device + data point (+ scale) -> sensor name `s` |

Credentials are secrets – keep them only in the git-ignored local config
file, never in the repository.

## Testing

Forward one reading to `test-tuya-cloud` and check that the portal answers
`OK`. If the cloud pushes more often than the portal's minimum interval
(9 min by default), the portal answers `OK skipped` – that is normal.

## License

AGPL-3.0, see the repository `LICENSE` file.
