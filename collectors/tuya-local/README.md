# Collector: tuya-local

Reads temperatures from Tuya devices (e.g. weather stations, thermometers) directly on the local network – without the Tuya cloud – and sends them to the portal.

> **Status:** planned.

## Data source

Tuya devices speak a local protocol on the LAN. To talk to a device you need its:

- `device_id`
- `local_key` (device encryption key, obtained once, e.g. via the Tuya IoT Platform or a tool such as `tinytuya wizard`)
- IP address (preferably a fixed DHCP lease)
- protocol version (3.1 / 3.3 / 3.4 / 3.5)

The temperature is one of the device's data points (DP); which DP number and scale (e.g. value ÷ 10) depends on the model.

## Platform and requirements

- Runs on: any always-on machine in the same LAN as the devices (Debian, Raspberry Pi, …)
- Language / library: to be decided (Python + `tinytuya` is a common choice)

## Configuration

| Setting | Meaning |
| --- | --- |
| portal URL, key `k` | as in every collector |
| devices | `device_id`, `local_key`, IP, protocol version |
| mapping | device + DP (+ scale) → sensor name `n` |
| interval | 10 min (slightly above the portal's minimum interval, 9 min by default) |

`local_key` values are secrets – keep them only in the local config file, never in the repository.

## Testing

Read one device, send the value to `test-tuya-local` and check that the portal answers `OK`.
