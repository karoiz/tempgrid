# Collector: <name>

<One sentence: where this collector gets temperatures (and battery levels, if the source has them) from.>

## Data source

<Device / service / bus the readings come from, and how they are obtained (polling, push, …).>

## Platform and requirements

- Runs on: <ESP32 / Debian / OpenWrt / …>
- Language: <C++ / Python / sh / …>
- Dependencies: <libraries, packages>

## Installation

<Steps to install or flash.>

## Configuration

Configuration file: `<config.local.…>` (git-ignored; copy from `<config.example.…>`).

| Setting | Meaning |
| --- | --- |
| portal URL | e.g. `https://your-domain/` |
| key `k` | must match `API_KEY` on the portal |
| sensor mapping | source identifier → sensor name `s` (see naming rules in [protocol](../../docs/protocol.md)) |
| interval | for polled sources: 10 min (slightly above the portal's minimum interval, 9 min by default); push sources forward every reading |

## Sending samples

Each sample goes to the portal as one GET request with the parameters in the query string (`k`, `s`, then the values, see the [protocol](../../docs/protocol.md)), like in the other collectors. Redirects are not followed: a 3xx answer means a wrong portal URL and is logged, without retrying. The key is never passed on the command line of a long-running process.

## Running

<cron / systemd unit / firmware loop>. Send each sample right after it is measured – never queue samples for later.

## Rejected readings

<Values known to be wrong for this source, which the collector drops instead of sending.>

## Testing

Send one sample to a test sensor name (e.g. `test-<collector>`) and check that the portal answers `OK`.

## Troubleshooting

| Response | Cause |
| --- | --- |
| `ERR k` | wrong key |
| `ERR s` | sensor name breaks the naming rules |
| `ERR t` | temperature not a number or outside −100 to 200 °C – check the conversion |
| `ERR b` | battery level `b` is not a whole number 0–100 – fix the conversion to percent |
| `OK skipped` | the temperature was not stored: less than the portal's minimum interval (9 min by default) since the previous sample of this sensor – normal; a battery level sent with it is stored anyway |
