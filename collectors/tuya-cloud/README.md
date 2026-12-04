# Collector: tuya-cloud

A bridge running as a service on Debian: it receives temperature data from the Tuya cloud and forwards it to the portal.

> **Status:** planned.

## Data source

Devices (e.g. a weather station) report to the Tuya cloud. The collector uses a cloud project on the **Tuya IoT Platform** with the devices linked to it. How data is obtained – listening to the cloud's message service (push) or polling the device status API – is to be decided.

## Platform and requirements

- Runs on: Debian, as a systemd service
- Needs outbound internet access to the Tuya cloud and to the portal
- Language / library: to be decided

## Configuration

| Setting | Meaning |
| --- | --- |
| portal URL, key `k` | as in every collector |
| Tuya Access ID / Access Secret | cloud project credentials – secrets |
| data center / region | e.g. Central Europe |
| mapping | device + data point (+ scale) → sensor name `n` |

Credentials are secrets – keep them only in the local config file, never in the repository.

## Behaviour

- Forward each reading as soon as it arrives from the cloud; never send backlogged data after an outage (the portal timestamps on receipt).
- If the cloud pushes more often than the portal's minimum interval (9 min by default), the portal answers `OK skipped` – that is normal.

## Testing

Forward one reading to `test-tuya-cloud` and check that the portal answers `OK`.
