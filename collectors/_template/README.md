# <name> - TempGrid collector for <source>

<Two or three sentences: where the readings come from (temperatures, and
battery levels if the source has them), on which machine the collector runs
and how the readings reach the portal.>

```
 <source> --<link>--> <collector script> --HTTP--> TempGrid portal
                      (<platform>)          k,s,t,b   (your-domain)
```

## Data source

<Device, service or bus the readings come from; whether the source pushes
them or the collector polls it; how often; the units and how they are
converted to degC and to whole percent 0-100.>

## Features

- <What the collector does, one point per line.>
- Each sample is sent right after it is measured or received; nothing is
  queued for later (the portal timestamps samples on arrival).
- One GET request per sample (`k`, `s`, then the values); at most 3 attempts
  on a timeout, no response or HTTP 5xx; no retry and no redirect following
  after 3xx or 4xx (see the [protocol](../../docs/protocol.md)).
- The key is never passed on the command line of a long-running process.
- Diagnostic modes: <e.g. `--once`, `--dry-run`, `-v`>.

## Platform and requirements

- Runs on: <OpenWrt 25.x or newer / Linux with systemd (Debian, Raspberry Pi OS) / ESP32 / ...>
- Language: <Python 3.13 or newer / POSIX sh / C++ / ...>
- Dependencies: <packages, libraries>
- A TempGrid portal URL and its `API_KEY`.

## Files

| Path | Purpose |
| --- | --- |
| `<collector script>` | the collector |
| `config.example.<ext>` | configuration template |
| `service/openwrt/<name>-collector` | procd init script |
| `service/systemd/<name>-collector.service` | systemd unit |
| `install/install-openwrt.sh` | installer for OpenWrt |
| `install/install-linux.sh` | installer for Linux with systemd |

## Configuration

The collector looks for its config in this order: `--config FILE`,
`/etc/tempgrid/<name>.<ext>`, `config.local.<ext>` next to the script
(git-ignored; copy it from `config.example.<ext>`).

| Setting | Meaning |
| --- | --- |
| portal URL | the portal's exact address with `https://` and the trailing `/`, e.g. `https://your-domain/`; `http://` only with a warning in the log |
| key `k` | the portal's `API_KEY`: letters and digits only |
| sensor mapping | source identifier -> sensor name `s` (naming rules in the [protocol](../../docs/protocol.md)) |
| interval | for polled sources: 10 min (slightly above the portal's minimum interval, 9 min by default); push sources forward every reading |

## Installation - OpenWrt

<Automatic installation (installer steps), manual installation and
uninstall. The installer never enables autostart; that is a deliberate step
for the admin.>

## Installation - Linux (systemd)

<Automatic installation, manual installation and uninstall.>

## Running

As a procd (OpenWrt) or systemd (Linux) service - see the installation
sections above. Logs: `logread -e <script name>` (OpenWrt),
`sudo journalctl -u <name>-collector -f` (Linux). Log lines carry no time of
their own: `logread` and `journalctl` add it.

| Option | Meaning |
| --- | --- |
| `-c`, `--config FILE` | config file |
| `-v`, `--verbose` | log every reading and every sent sample |
| `--version` | print the version and exit |
| <...> | <...> |

## Rejected readings

<Values known to be wrong for this source, which the collector drops instead
of sending.>

## Testing

Send one sample to a test sensor name (e.g. `test-<name>`) and check that the
portal answers `OK`.

## Troubleshooting

| Log / response | Cause |
| --- | --- |
| `ERR k` (HTTP 403) | the key differs from the portal's `API_KEY` |
| `ERR s` (HTTP 400) | the sensor name breaks the naming rules |
| `ERR t` (HTTP 400) | the temperature is not a number or is outside −100 to 200 °C – check the conversion |
| `ERR b` (HTTP 400) | the battery level is not a whole number 0–100 – fix the conversion to percent |
| `ERR missing` (HTTP 400) | the request lacked `k`, `s` or a value – a bug in the collector |
| `ERR config`, `ERR db` (HTTP 500), `ERR setup` (HTTP 503) | a problem on the portal, reported after 3 attempts; the portal owner has to fix it |
| HTTP 3xx (redirect) | wrong portal URL: `http://` instead of `https://`, `www.` added or missing, or a missing trailing `/`; not retried |
| no response after 3 attempts | portal or network unavailable; the sample is dropped |
| `OK skipped` | the temperature was not stored: less than the portal's minimum interval (9 min by default) since the previous sample of this sensor – normal; a battery level sent with it is stored anyway |

## License

AGPL-3.0, see the repository `LICENSE` file.
