# tuya-local - TempGrid collector for Tuya gateways on the local network

Reads temperatures and sensor battery levels from Tuya gateways **directly
over the local network** (Tuya local protocol through
[tinytuya](https://github.com/jasonacox/tinytuya), no cloud) and forwards
every reading to the TempGrid portal. Preferred host: an OpenWrt router, so
no extra hardware is needed; any Linux machine in the same LAN (mini PC,
Raspberry Pi) works too.

A typical gateway is a Wi-Fi weather station with several wireless 433 MHz
temperature/humidity sensors. Each sensor is a sub-device identified by a
short `cid` (e.g. `A28816`). Whenever a sensor transmits (about every
5 minutes), the station pushes the new values to connected local clients -
this collector is such a client.

```
 433 MHz sensors ))) Tuya station  --TCP 6668-->  tuya_local_collector.py  --HTTP-->  TempGrid portal
                     (gateway)      (push msgs)   (OpenWrt / RPi / Linux)   k,s,t,b   (your-domain)
```

Tuya Wi-Fi devices without a gateway, such as battery-powered Wi-Fi
thermometers, are **not supported**: they wake up, send a measurement to the
Tuya cloud and sleep again, so there is no local connection to keep. Use the
`tuya-cloud` collector for them.

## Data source

Each sensor transmits about every 5 minutes; the gateway then pushes a
message with the sensor's `cid` and its data points (DPs) to every connected
local client. Weather station gateways use these data points:

| DP | Value | Sent to the portal as |
|---|---|---|
| 1 | temperature, integer in 0.1 degC (`215` = 21.5 degC) | `t` |
| 4 | battery level in percent, sent mostly when it changes | `b` |
| others (e.g. 2 = humidity) | - | not sent |

Temperature and battery level arrive in separate messages, so a battery level
goes to the portal in a request of its own. The values the gateway reports
right after a connection is made are cached ones and are never sent (see
[docs/DESIGN.md](docs/DESIGN.md)).

## Features

- Persistent local connection to one or **many gateways** at once.
- Sensors identified by `cid`; each mapped to a portal sensor name.
- Temperature data point and scale can be set per gateway in the config.
- Battery level of each sensor (percent) forwarded as well, when the sensor
  reports it.
- **Every reading is forwarded immediately**; nothing is cached or re-sent,
  so a sensor that stops transmitting is visible on the portal right away.
- Sending runs in a separate thread - a slow portal never blocks reading.
- One GET request per sample; at most 3 attempts on a timeout, no response
  or HTTP 5xx; no retry and no redirect following after 3xx or 4xx (see the
  [protocol](../../docs/protocol.md)). Late samples are dropped instead of
  being stored with a wrong timestamp.
- Notices a gateway that stops answering within 60 s, tries an unreachable
  gateway again every 30 s and reconnects with growing back-off
  (30 s ... 300 s) after other errors.
- Small footprint: runs on an OpenWrt router (Python + tinytuya take about 10 MB of flash).
- Diagnostic modes: `--check`, `--dry-run`, `-v`.
- Watchdog: if an internal thread stops on an unexpected error, the process
  exits, so that procd / systemd starts it again.

## Platform and requirements

- Python 3.13 or newer (OpenWrt 25.x; Debian 13, Raspberry Pi OS based on
  Debian 13, Ubuntu 25.04 or newer) with `tinytuya` (installed without its
  default dependencies) and `pycryptodomex` for AES-GCM; protocol 3.5 does
  not work with `pyaes`.
- Every gateway reachable over TCP port 6668 from the machine running the
  collector (same LAN, or routed with that port allowed).
- The **device id** and **local key** of every gateway (see *Getting the
  gateway keys*).
- A TempGrid portal URL and its `API_KEY`.

Tested with Wi-Fi weather stations (see [tested devices](../../docs/devices.md)). A Tuya Zigbee gateway should work the
same way with `temperature_dp` and `scale` set for its sensors, but this has
not been tested yet.

## Files

| Path | Purpose |
|---|---|
| `tuya_local_collector.py` | the collector |
| `config.example.json` | configuration template |
| `requirements.txt` | Python dependencies (Linux / Raspberry Pi) |
| `tools/list_sensors.py` | PC tool: lists the sensors of a gateway (cid, values, Tuya names), prints a `sensors` block |
| `service/openwrt/tuya-local-collector` | procd init script |
| `service/systemd/tuya-local-collector.service` | systemd unit |
| `install/install-openwrt.sh` | installer for OpenWrt |
| `install/install-linux.sh` | installer for Debian / Ubuntu / Raspberry Pi OS |
| `docs/DESIGN.md` | design decisions, observed device behaviour, resource usage |

## Configuration

The collector looks for its config in this order: `--config FILE`,
`/etc/tempgrid/tuya-local.json`, `config.local.json` next to the script.

```json
{
  "portal": {
    "url": "https://your-domain/",
    "api_key": "API_KEY",
    "timeout_s": 15,
    "attempts": 3,
    "retry_delay_s": 5,
    "max_queue_delay_s": 60
  },
  "name_prefix": "home-",
  "gateways": [
    {
      "name": "weather-station",
      "address": "192.168.1.50",
      "device_id": "bfxxxxxxxxxxxxxxxxxxxx",
      "local_key": "REPLACE_WITH_LOCAL_KEY",
      "version": 3.5,
      "sensors": {
        "self": "station",
        "A28816": "garage",
        "A3D815": "boiler-room",
        "AB3316": "cellar"
      }
    }
  ]
}
```

| Key | Default | Meaning |
|---|---|---|
| `portal.url` | required | the portal's exact address with `https://` and the trailing `/`, without `?`; samples are sent as `GET url?k=API_KEY&s=NAME&t=TEMP` or `...&b=BATTERY`. `http://` works, but logs a warning: the key would travel in clear text |
| `portal.api_key` | required | the portal's `API_KEY` (letters and digits); until the placeholder is replaced the collector does not start |
| `portal.timeout_s` | 15 | HTTP timeout per request |
| `portal.attempts` | 3 | attempts per sample, the first one included (1 to 3); another attempt follows only a timeout, network error or HTTP 5xx |
| `portal.retry_delay_s` | 5 | pause between attempts |
| `portal.max_queue_delay_s` | 60 | samples waiting longer than this are dropped (portal timestamps on arrival) |
| `name_prefix` | `""` | prepended to every sensor name; can be overridden per gateway |
| `gateways[].name` | `gateway[i]` | label used in logs; unique among the gateways |
| `gateways[].address` | required | gateway IP address (use a static DHCP lease) |
| `gateways[].device_id` | required | Tuya device id of the gateway |
| `gateways[].local_key` | required | Tuya local key of the gateway |
| `gateways[].version` | 3.5 | Tuya protocol version: 3.1, 3.2, 3.3, 3.4 or 3.5 (from `tinytuya scan`) |
| `gateways[].name_prefix` | global | prefix for this gateway's sensors |
| `gateways[].sensors` | required | map `cid -> name`; key `self` = sensor built into the gateway |
| `gateways[].temperature_dp` | `"1"` | data point holding the temperature in the sensor messages |
| `gateways[].scale` | 1 | Tuya scale of the temperature: degC = raw value / 10^scale (scale 1: `215` = 21.5 degC) |
| `gateways[].battery_dp` | `"4"` | data point holding the sensor battery level in percent; `null` = do not forward battery levels |

The defaults of `temperature_dp`, `scale` and `battery_dp` fit the weather
stations; change them only for other gateway models.

Rules:
- Final portal name = prefix + name. Portal naming rules (see
  [protocol](../../docs/protocol.md)): lowercase letters `a-z` and digits,
  words separated by single hyphens, 1-40 characters (`home-garage`).
  Names must be unique across all gateways; the collector refuses to start
  otherwise.
- Sensors not listed in `sensors` are ignored; the first reading of each such
  `cid` is logged once (`unknown sensor cid=...`), which is how new sensors
  are discovered.
- Every reading received is forwarded. The portal stores at most one sample
  per sensor per `MIN_INTERVAL_MINUTES` (9 min by default) and answers the
  rest with `OK skipped`. To keep more samples, lower that portal setting;
  the collector needs no change.
- The station pushes the temperature and the battery level in separate
  messages, so a battery level goes to the portal in a request of its own
  (`b` without `t`). Sensors report it rarely, mostly when it changes. The
  value is sent as whole percent, limited to 0-100.
- The config holds the local keys and the portal key: keep it readable by
  root / the service user only.

## Getting the gateway keys

Done once, on a PC:

1. `pip install tinytuya`
2. Create a free Cloud project on <https://iot.tuya.com>, link your Smart Life /
   Tuya app account to it (Devices -> Link App Account, scan the QR code).
3. `python -m tinytuya wizard` - writes `devices.json` with the device id and
   local key of every device, including the gateway's sensors (`node_id`).
4. `python -m tinytuya scan` - shows the gateway IP and protocol version.

The local key changes **only** when the gateway is paired again in the app
(e.g. after moving it to a different Wi-Fi network). The sensor `cid` values
never change, not even after a battery change.

## Finding the sensor cids

The stations do not report their sensor list over the local API, so use one of:

- `tools/list_sensors.py` on the PC, in the folder with `devices.json`:
  ```sh
  python tools/list_sensors.py --config config.local.json --listen 600
  ```
  Prints a table (cid, Tuya name, last temperature/humidity/battery) and a
  ready `"sensors": {...}` block. `--listen 600` additionally waits 10 minutes
  for sensors to transmit, which works without any cloud files.

  The tool connects to the station, so it needs its `address`, `device_id`,
  `local_key` and `version`: from the config (the first gateway, or
  `--gateway NAME`), or given directly without a config:
  ```sh
  python tools/list_sensors.py --address 192.168.1.50 --id DEVICE_ID --key LOCAL_KEY --listen 600
  ```
  Stop the running collector first - the station accepts only one local
  connection at a time.
- Run the collector with `-v --dry-run` and read the `unknown sensor cid=...`
  and `reading ...` lines.

## Installation - OpenWrt

Requires OpenWrt 25.x or newer (apk package manager); developed on 25.x with
Python 3.13. Plan for about 20 MB of free flash (`df -h /overlay`): the
installation needs about 17 MB while it runs and leaves about 10 MB.

### Automatic installation

```sh
# on the PC: copy the folder to the router (dropbear needs -O)
scp -O -r tuya-local root@ROUTER:/tmp/

# on the router
cd /tmp/tuya-local
sh install/install-openwrt.sh            # add --keep-pip to keep pip (~7 MB more)
vi /etc/tempgrid/tuya-local.json
python3 /opt/tempgrid/tuya-local/tuya_local_collector.py --check
/etc/init.d/tuya-local-collector start
sleep 5; logread -e tuya_local_collector   # should end with 'connected to ...'
/etc/init.d/tuya-local-collector enable    # start automatically at boot
```

The installer installs `python3-light python3-logging python3-urllib
python3-openssl python3-codecs python3-cryptodomex python3-pip`, then `tinytuya` via `pip --no-deps` (its
default `cryptography` dependency is too heavy for a router), copies the
collector to `/opt/tempgrid/tuya-local/`, creates the config (if missing),
adds `/etc/tempgrid/` to `/etc/sysupgrade.conf`, installs the procd service and
finally removes pip again (with `--keep-pip` it stays).

The installer neither starts the collector nor enables its autostart - both
are deliberate steps, so that two collectors never end up fighting for one
station's single local connection. Running the installer again updates the
collector: if it was running, it is restarted with the new code; the
autostart setting stays as it was.

Service control: `/etc/init.d/tuya-local-collector start|stop|restart|reload`.
To log every reading, set `EXTRA_ARGS="-v"` in the init script.

### Manual installation

```sh
apk add python3-light python3-logging python3-urllib python3-openssl python3-codecs python3-cryptodomex python3-pip
pip3 install --no-deps tinytuya          # add --break-system-packages if pip asks
mkdir -p /opt/tempgrid/tuya-local /etc/tempgrid
cp tuya_local_collector.py /opt/tempgrid/tuya-local/
chmod 755 /opt/tempgrid/tuya-local/tuya_local_collector.py
cp config.example.json /etc/tempgrid/tuya-local.json && chmod 600 /etc/tempgrid/tuya-local.json
echo "/etc/tempgrid/" >> /etc/sysupgrade.conf
cp service/openwrt/tuya-local-collector /etc/init.d/ && chmod 755 /etc/init.d/tuya-local-collector
/etc/init.d/tuya-local-collector enable   # start automatically at boot
apk del python3-pip                      # optional: frees ~7 MB
```

### Uninstall

```sh
/etc/init.d/tuya-local-collector disable
/etc/init.d/tuya-local-collector stop
rm /etc/init.d/tuya-local-collector
rm -r /opt/tempgrid/tuya-local /etc/tempgrid/tuya-local.json
sed -i '\|^/etc/tempgrid/$|d' /etc/sysupgrade.conf   # only if no other TempGrid collector is installed
rmdir /opt/tempgrid /etc/tempgrid 2>/dev/null   # removes them only when empty
```

## Installation - Linux (systemd)

For Linux with systemd and Python 3.13 or newer: Debian 13, Raspberry Pi OS
based on Debian 13, Ubuntu 25.04 or newer.
Nothing Pi-specific is needed; on 32-bit boards `pip` takes prebuilt wheels
from piwheels.

### Automatic installation

```sh
# on the PC: copy the folder to the machine
scp -r tuya-local USER@HOST:/tmp/
ssh USER@HOST

# on the machine
cd /tmp/tuya-local
sudo sh install/install-linux.sh
sudo nano /etc/tempgrid/tuya-local.json
sudo -u tempgrid /opt/tempgrid/tuya-local/venv/bin/python \
    /opt/tempgrid/tuya-local/tuya_local_collector.py --config /etc/tempgrid/tuya-local.json --check
sudo systemctl start tuya-local-collector
sudo journalctl -u tuya-local-collector -f      # Ctrl+C when the station is connected
sudo systemctl enable tuya-local-collector # start automatically at boot
```

The installer:

- installs `python3-venv` if it is missing,
- creates the system user `tempgrid`,
- copies the collector to `/opt/tempgrid/tuya-local/` and creates a virtual
  environment in `venv/` with `tinytuya` (installed with `--no-deps`, as on
  OpenWrt: the collector does not use its default dependencies) and
  `pycryptodomex`,
- creates `/etc/tempgrid/tuya-local.json` from the example (if missing),
  owned `root:tempgrid`, mode 640,
- installs `tuya-local-collector.service` (runs as `tempgrid`, restarts
  after failures, basic systemd hardening), but neither starts nor enables
  it - see the OpenWrt section for why. Running it again updates the
  collector and restarts it if it was running.

### Manual installation

```sh
sudo apt-get install -y python3 python3-venv
sudo useradd --system --no-create-home --shell /usr/sbin/nologin tempgrid
sudo mkdir -p /opt/tempgrid/tuya-local /etc/tempgrid
sudo cp tuya_local_collector.py requirements.txt /opt/tempgrid/tuya-local/
sudo python3 -m venv /opt/tempgrid/tuya-local/venv
sudo /opt/tempgrid/tuya-local/venv/bin/pip install --no-deps -r /opt/tempgrid/tuya-local/requirements.txt
sudo cp config.example.json /etc/tempgrid/tuya-local.json
sudo chown root:tempgrid /etc/tempgrid /etc/tempgrid/tuya-local.json
sudo chmod 750 /etc/tempgrid
sudo chmod 640 /etc/tempgrid/tuya-local.json
sudo cp service/systemd/tuya-local-collector.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable tuya-local-collector   # start automatically at boot
```

Other init systems: run
`python3 -u tuya_local_collector.py --config /path/config.json` under any
supervisor that restarts it on exit; it logs to stdout.

### Uninstall

```sh
sudo systemctl disable --now tuya-local-collector
sudo rm /etc/systemd/system/tuya-local-collector.service
sudo systemctl daemon-reload
sudo rm -r /opt/tempgrid/tuya-local /etc/tempgrid/tuya-local.json
sudo userdel tempgrid      # only if no other TempGrid collector uses it
sudo rmdir /opt/tempgrid /etc/tempgrid 2>/dev/null   # removes them only when empty
```

## Running

As a procd (OpenWrt) or systemd (Linux) service - see the installation
sections above. One process serves all gateways from the config.

### Command line

```
tuya_local_collector.py [-c FILE] [-v] [--dry-run] [--check] [--version]
```

| Option | Effect |
|---|---|
| `-c`, `--config FILE` | config file |
| `-v`, `--verbose` | log every reading received and every sample sent |
| `--dry-run` | read the gateways, log what would be sent, send nothing |
| `--check` | connect to each gateway once, print its status, exit 0 if all answered |

**Stop the service before running `--check` or `--dry-run`** - Tuya devices
accept very few local connections, and a second client breaks the first one's
connection (see *Observed device behaviour* in [docs/DESIGN.md](docs/DESIGN.md)).

### Logs

```
start (1.0.0): config /etc/tempgrid/tuya-local.json, 1 gateway(s), 4 sensor(s), portal https://your-domain/
weather-station: connected to 192.168.1.50
sent    home-garage        -0.4 C  OK              (only with -v, or after a failure)
sent    home-garage      battery 64 %  OK         (only with -v, or after a failure)
FAILED  home-cellar           1 C  HTTP 403 'ERR k'
weather-station: unknown sensor cid=AB9917 (2.1 C) - add it to 'sensors' to forward it
weather-station: disconnected (no response for 60 s), retry in 30 s
weather-station: cannot connect (Network Error: Unable to Connect), retry in 30 s
weather-station: connected to 192.168.1.50 (after 25 min without a connection)
```

Log lines carry no time of their own: `logread` (OpenWrt) and `journalctl`
(Linux) add it.

Without `-v` only state changes and errors are logged, so a quiet log is
normal. A failed connection attempt is logged once; while the same error repeats
it is not logged again (with `-v` every attempt is), and the next
`connected` line says how long the gateway was unreachable. `OK skipped` means the portal accepted the request but did not store
the temperature, because the sensor already has a sample from the last
`MIN_INTERVAL_MINUTES` (9 min by default).

## Rejected readings

- data point values that are not numbers (e.g. a switch state);
- messages without the temperature or battery data point (e.g. humidity only);
- readings of sensors that are not listed in `sensors` (logged once per cid);
- single malformed messages from the gateway (tinytuya "Invalid JSON").

A battery level outside 0-100 is not rejected but limited to that range.

## Testing

```sh
tuya_local_collector.py --config FILE --check           # every gateway answers
tuya_local_collector.py --config FILE --dry-run -v      # readings arrive, nothing is sent
```

Then map one `cid` to a test name (e.g. `test-tuya-local`), run the collector
with `-v` and wait for the line `sent    test-tuya-local ... OK`; this checks
`portal.url`, the key and HTTPS. Stop the service first (see *Command line*).

## Troubleshooting

| Symptom | Cause / fix |
|---|---|
| `Configuration error: 'portal.api_key' is required` | enter the portal's `API_KEY` in the config |
| `Configuration error: ... invalid portal name` | use lowercase letters, digits and single hyphens only (prefix included) |
| `Configuration error: ... 'local_key' is required` | the config still has the example `REPLACE_WITH_LOCAL_KEY` - enter the gateway's local key (see *Getting the gateway keys*) |
| `Configuration error: ... 'version' must be one of ...` | use the protocol version shown by `tinytuya scan`, as a number (`3.5`, not `"3.5"`) |
| `Configuration error: ... gateway name already used` | give every gateway its own `name` |
| `Configuration error: 'name_prefix' must be a string` | write the prefix in quotes, e.g. `"home-"` |
| `warning: portal.url uses http://` | the key travels in clear text - use `https://` |
| `connected`, then nothing for minutes | normal: sensors transmit about every 5 min and only fresh pushes are forwarded. Use `-v` to see readings. |
| `unknown sensor cid=...` | add the cid to `sensors` |
| `cannot connect (Network Error: Unable to Connect)` or `(... Device Unreachable)` | the gateway is switched off, out of Wi-Fi range or at another address; the collector tries again every 30 s and logs `connected ... (after ...)` when it is back. A fixed DHCP lease keeps the address stable |
| `disconnected (no response for 60 s)` | the gateway stopped answering, e.g. it was switched off or lost Wi-Fi; see the row above |
| `disconnected (Unexpected Payload from Device)` repeatedly; with `-v` the same reading of one sensor every few seconds | a faulty sensor transmits without a pause (seen with water inside a sensor): the station repeats its report, the other sensors no longer get through and the local connection breaks. Take the batteries out of that sensor. The same error without the repeated readings: a second local client (see *Observed device behaviour* in [docs/DESIGN.md](docs/DESIGN.md)) |
| a station stops answering locally **and** in the cloud, ping still works | the station's Wi-Fi module hung (seen after many concurrent / repeated connection attempts). Stop all clients and wait 10-15 min; if it does not recover, power-cycle it, or force a Wi-Fi reconnect from an OpenWrt AP: `ubus call hostapd.<iface> del_client '{"addr":"<mac>","reason":1,"deauth":true,"ban_time":120000}'` |
| `FAILED ... HTTP 301 - the portal redirects` | `portal.url` is not the portal's exact address, e.g. `http://` instead of `https://`, `www.` added or missing, or a missing trailing `/`. Redirects are not followed and the sample is not retried |
| `FAILED ... HTTP 403 'ERR k'` | `portal.api_key` differs from the portal's `API_KEY` |
| `FAILED ... HTTP 400 'ERR t'` | the value is outside -100 to 200 degC - check `scale` and `temperature_dp` |
| `FAILED ... HTTP 400 'ERR b'` | the battery level is not a whole number 0-100 - check `battery_dp` |
| `FAILED ... HTTP 400 'ERR missing'` | the request lacked `k`, `s` or a value - a bug in the collector |
| `FAILED ... HTTP 500 'ERR config'` or `'ERR db'` | a problem on the portal, reported after 3 attempts; the portal owner has to fix it |
| `FAILED ... HTTP 503 'ERR setup'` | the portal is not installed yet, or its database is from another portal version; the portal owner has to install it |
| `FAILED ... no connection` | portal unreachable after 3 attempts; samples older than `max_queue_delay_s` are dropped |
| `thread '...' stopped unexpectedly - exiting` | an unexpected error, its traceback is just above in the log; procd / systemd starts the collector again |

## License

AGPL-3.0, see the repository `LICENSE` file.
