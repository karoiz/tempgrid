# tuya-cloud - TempGrid collector for devices in the Tuya cloud

Receives temperatures and battery levels of Tuya devices **from the Tuya
cloud** and forwards every reading to the TempGrid portal. It runs as a
service on an OpenWrt router or on Linux (Debian, Raspberry Pi OS) and is
meant for devices without a local connection, such as battery-powered Wi-Fi thermometers that wake up,
report to the cloud and sleep again.

```
 Tuya devices --Wi-Fi--> Tuya cloud --WebSocket--> tuya_cloud_collector.py --HTTP--> TempGrid portal
                         (Message     (push msgs)  (OpenWrt / RPi / Linux)   k,s,t,b   (your-domain)
                          Service)
```

Tuya gateways reachable on the local network (e.g. Wi-Fi weather stations
with 433 MHz sensors) are better served by the `tuya-local` collector: it
needs no cloud account and keeps working when the internet connection fails.

Devices tested with this collector are listed in [tested devices](../../docs/devices.md).

## Data source

The collector uses a cloud project on the **Tuya IoT Platform** with your
Smart Life / Tuya app account linked to it, and keeps one persistent
WebSocket connection to the project's **Message Service**. Whenever a device
reports new values to the cloud (thermometers typically every few minutes or
when the temperature changes), the Message Service pushes a status report to
the collector at once. Nothing is polled.

A status report lists data points by **code** with raw integer values.
Typical codes:

| Code | Value | Sent to the portal as |
|---|---|---|
| `va_temperature` (thermometers), `temp_current` (stations) | temperature, integer in 0.1 degC with scale 1 (`215` = 21.5 degC) | `t` = value / 10^`scale` |
| `battery_percentage` | battery level in percent | `b`, whole percent limited to 0-100 |
| others (e.g. `va_humidity`, `battery_state`) | - | not sent |

`tools/list_devices.py` shows the codes and scales of your devices.

## Features

- One persistent connection to the Tuya Message Service for all devices of
  the cloud project; reconnects with growing back-off (5 s ... 300 s).
- Sensors identified by device id and data point code; each mapped to a
  portal sensor name. Several sensors of one device (e.g. a station with
  external probes) are supported.
- Temperature code and scale per sensor in the config.
- Battery level (percent) forwarded as well; a temperature and a battery
  level from the same report go in one request.
- **Every reading is forwarded immediately**; nothing is cached or re-sent,
  so a device that stops reporting is visible on the portal right away.
- Reports older than `max_reading_age_s` (kept by the cloud during an outage
  and delivered after a reconnect) and repeated deliveries are dropped,
  because the portal timestamps samples on arrival.
- Every message is acknowledged, so the cloud does not deliver it again.
- Sending runs in a separate thread - a slow portal never blocks receiving.
- One GET request per sample (`k`, `s`, then the values); at most 3 attempts
  on a timeout, no response or HTTP 5xx; no retry and no redirect following
  after 3xx or 4xx (see the [protocol](../../docs/protocol.md)).
- The key is never passed on the command line.
- Diagnostic modes: `--check`, `--dry-run`, `-v`.
- Watchdog: if an internal thread stops on an unexpected error, the process
  exits, so that procd or systemd starts it again.

## Platform and requirements

- Runs on: OpenWrt 25.x or newer; Linux with systemd - Debian 13,
  Raspberry Pi OS based on Debian 13, Ubuntu 25.04 or newer.
- Language: Python 3.13 or newer.
- Dependencies: `websocket-client` and `pycryptodomex` (installed by the
  installers: on Linux into a virtual environment, on OpenWrt from the
  `python3-cryptodomex` package and with `pip --no-deps`);
  `tools/list_devices.py` needs only the standard library.
- Outbound internet access to the Tuya cloud (HTTPS and WebSocket on port
  8285) and to the portal.
- A Tuya IoT Platform cloud project with the Message Service enabled (see
  *Setting up the Tuya cloud project*).
- A TempGrid portal URL and its `API_KEY`.

## Files

| Path | Purpose |
|---|---|
| `tuya_cloud_collector.py` | the collector |
| `config.example.json` | configuration template |
| `requirements.txt` | Python dependencies |
| `tools/list_devices.py` | lists the project's devices with their codes, values and scales; prints a `sensors` block |
| `service/openwrt/tuya-cloud-collector` | procd init script |
| `service/systemd/tuya-cloud-collector.service` | systemd unit |
| `install/install-openwrt.sh` | installer for OpenWrt |
| `install/install-linux.sh` | installer for Linux with systemd |

## Configuration

The collector looks for its config in this order: `--config FILE`,
`/etc/tempgrid/tuya-cloud.json`, `config.local.json` next to the script
(git-ignored; copy it from `config.example.json`).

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
  "tuya": {
    "region": "eu",
    "access_id": "ACCESS_ID",
    "access_secret": "ACCESS_SECRET",
    "environment": "event",
    "max_reading_age_s": 120
  },
  "name_prefix": "home-",
  "sensors": [
    {
      "name": "garage",
      "device_id": "bfxxxxxxxxxxxxxxxxxxxx",
      "temperature_code": "va_temperature",
      "scale": 1,
      "battery_code": "battery_percentage"
    },
    {
      "name": "cellar",
      "device_id": "bfyyyyyyyyyyyyyyyyyyyy"
    }
  ]
}
```

| Key | Default | Meaning |
|---|---|---|
| `portal.url` | required | the portal's exact address with `https://` and the trailing `/`, without `?`; samples are sent as `GET url?k=API_KEY&s=NAME&t=TEMP&b=BATTERY`. `http://` works, but logs a warning: the key would travel in clear text |
| `portal.api_key` | required | the portal's `API_KEY` (letters and digits); until the placeholder is replaced the collector does not start |
| `portal.timeout_s` | 15 | HTTP timeout per request |
| `portal.attempts` | 3 | attempts per sample, the first one included (1 to 3); another attempt follows only a timeout, network error or HTTP 5xx |
| `portal.retry_delay_s` | 5 | pause between attempts |
| `portal.max_queue_delay_s` | 60 | samples waiting longer than this are dropped (portal timestamps on arrival) |
| `tuya.region` | `eu` | data center of the cloud project: `eu` (Central Europe), `weu`, `us`, `use`, `cn`, `in`; only `eu` has been tested |
| `tuya.access_id` | required | Access ID of the cloud project |
| `tuya.access_secret` | required | Access Secret of the cloud project - a secret |
| `tuya.environment` | `event` | Message Service topic: `event` = production environment of the project, `event-test` = its test environment |
| `tuya.max_reading_age_s` | 120 | reports older than this are dropped (see *Rejected readings*) |
| `tuya.message_url` | by region | Message Service address, only to override the region's default (`wss://...:8285/`) |
| `tuya.openapi_url` | by region | REST API address used by `tools/list_devices.py` only, to override the region's default (`https://openapi...`) |
| `name_prefix` | `""` | prepended to every sensor name |
| `sensors[].name` | required | portal sensor name (without the prefix) |
| `sensors[].device_id` | required | Tuya device id |
| `sensors[].temperature_code` | `va_temperature` | data point code holding the temperature |
| `sensors[].scale` | 1 | Tuya scale of the temperature: degC = raw value / 10^scale (scale 1: `215` = 21.5 degC) |
| `sensors[].battery_code` | `battery_percentage` | data point code holding the battery level in percent; `null` = do not forward battery levels |

Rules:
- Final portal name = prefix + name. Portal naming rules (see
  [protocol](../../docs/protocol.md)): lowercase letters `a-z` and digits,
  words separated by single hyphens, 1-40 characters (`home-garage`).
  Names must be unique; the collector refuses to start otherwise.
- A device with several temperatures (e.g. a station with external probes)
  gets one `sensors` entry per temperature code, all with the same
  `device_id`. Its battery level can go to only one of them: set
  `"battery_code": null` on the others, or the collector refuses to start.
- Devices not listed in `sensors` are ignored; the first report of each such
  device is logged once (`unknown device ...`), which is how new devices
  are found.
- Every reading received is forwarded. The portal stores at most one sample
  per sensor per `MIN_INTERVAL_MINUTES` (9 min by default) and answers the
  rest with `OK skipped`.
- The config holds the Tuya keys and the portal key: keep it readable by
  root / the service user only.

## Setting up the Tuya cloud project

Done once, at <https://iot.tuya.com>:

1. Register as an *Individual Developer*.
2. *Cloud -> Development -> Create Cloud Project*: Industry *Smart Home*,
   Development Method *Smart Home*, **Data Center** matching the region of
   your Smart Life / Tuya app account (for Poland: *Central Europe Data
   Center*, `"region": "eu"`). Keep the default API services (*IoT Core*
   among them) and authorize them.
3. *Overview* tab: copy the **Access ID** and **Access Secret** into the
   config.
4. *Devices -> Link App Account -> Add App Account*: scan the QR code in the
   app (*Me -> scan icon*), choose *Automatic Link* and *Read, Write and
   Manage* permissions. The devices then appear in *All Devices*.
5. *Message Service* tab: switch it on, choose the type **Message Queue**
   and encryption **AES-GCM**. Under *Messaging Rules -> Production
   Environment* enable the rule and make sure its *BizCode* includes
   **statusReport**. Production corresponds to `"environment": "event"`.
6. The free *IoT Core* trial plan has to be extended from time to time:
   *Cloud -> Cloud Services -> IoT Core -> Extend*.

In *Message Service -> Subscription Management* the status is *Offline*
until the collector connects, then *Good*.

## Finding the device ids and codes

```sh
python3 tools/list_devices.py --config config.local.json
```

The tool uses the cloud REST API with the keys from the config. For every
device of the project it prints the device id, all data point codes with
their current values and scales, marks codes that look like temperatures, and ends with a ready `"sensors": [...]` block
(names derived from the device names - check them). The codes are the
standard ones (e.g. `va_temperature`), the same that the Message Service
sends to the collector. The names are given without `name_prefix` and are
short enough to stay within 40 characters with it; devices with the same
name get `-2`, `-3`, ... appended. `--json` also prints the raw device list
as the cloud returns it, including the devices' local keys and location -
do not paste it anywhere public.

Alternatively run the collector with `-v --dry-run` and read the
`unknown device ...` and `reading ...` lines.

## Installation - OpenWrt

Requires OpenWrt 25.x or newer (apk package manager) with Python 3.13.
Measured on a fresh OpenWrt 25.12 router: the installation takes about
10 MB of flash (`df -h /overlay`), and the running collector about 30 MB of
RAM. Plan for about 20 MB of free flash: pip and the full Python are
installed for a moment and removed again. The collector needs the same
Python packages as `tuya-local`, so on a router that already runs it the
installation adds only `websocket-client` (about 0.4 MB).

### Automatic installation

```sh
# on the PC: copy the folder to the router (dropbear needs -O)
scp -O -r tuya-cloud root@ROUTER:/tmp/

# on the router
cd /tmp/tuya-cloud
sh install/install-openwrt.sh            # add --keep-pip to keep pip
vi /etc/tempgrid/tuya-cloud.json
python3 /opt/tempgrid/tuya-cloud/tools/list_devices.py --config /etc/tempgrid/tuya-cloud.json
python3 /opt/tempgrid/tuya-cloud/tuya_cloud_collector.py --check
/etc/init.d/tuya-cloud-collector start
sleep 5; logread -e tuya_cloud_collector   # should end with 'connected to ...'
/etc/init.d/tuya-cloud-collector enable    # start automatically at boot
```

The installer installs `python3-light python3-logging python3-urllib
python3-openssl python3-codecs python3-cryptodomex python3-pip`, then
`websocket-client` via `pip --no-deps`, copies the collector and
`tools/list_devices.py` to `/opt/tempgrid/tuya-cloud/`, creates the config
(if missing, mode 600), adds `/etc/tempgrid/` to `/etc/sysupgrade.conf`,
installs the procd service and finally removes pip again (with `--keep-pip`
it stays).

The installer neither starts the collector nor enables its autostart: the
Message Service delivers a project's messages to one connected client only,
so the collector must run on one machine only - the router or a Linux
machine, never both. Running the installer again updates the collector: if
it was running, it is restarted with the new code; the autostart setting
stays as it was.

Service control: `/etc/init.d/tuya-cloud-collector start|stop|restart|reload`.
To log every report, set `EXTRA_ARGS="-v"` in the init script.

### Manual installation

```sh
apk add python3-light python3-logging python3-urllib python3-openssl python3-codecs python3-cryptodomex python3-pip
pip3 install --no-deps websocket-client  # add --break-system-packages if pip asks
mkdir -p /opt/tempgrid/tuya-cloud/tools /etc/tempgrid
cp tuya_cloud_collector.py /opt/tempgrid/tuya-cloud/
cp tools/list_devices.py /opt/tempgrid/tuya-cloud/tools/
chmod 755 /opt/tempgrid/tuya-cloud/tuya_cloud_collector.py /opt/tempgrid/tuya-cloud/tools/list_devices.py
cp config.example.json /etc/tempgrid/tuya-cloud.json && chmod 600 /etc/tempgrid/tuya-cloud.json
echo "/etc/tempgrid/" >> /etc/sysupgrade.conf
cp service/openwrt/tuya-cloud-collector /etc/init.d/ && chmod 755 /etc/init.d/tuya-cloud-collector
/etc/init.d/tuya-cloud-collector enable   # start automatically at boot
apk del python3-pip                      # optional
```

### Uninstall

```sh
/etc/init.d/tuya-cloud-collector disable
/etc/init.d/tuya-cloud-collector stop
rm /etc/init.d/tuya-cloud-collector
rm -r /opt/tempgrid/tuya-cloud /etc/tempgrid/tuya-cloud.json
pip3 uninstall websocket-client          # only if pip is installed and nothing else uses it
sed -i '\|^/etc/tempgrid/$|d' /etc/sysupgrade.conf   # only if no other TempGrid collector is installed
rmdir /opt/tempgrid /etc/tempgrid 2>/dev/null   # removes them only when empty
```

## Installation - Linux (systemd)

### Automatic installation

```sh
# on the PC: copy the folder to the machine
scp -r tuya-cloud USER@HOST:/tmp/
ssh USER@HOST

# on the machine
cd /tmp/tuya-cloud
sudo sh install/install-linux.sh
sudo nano /etc/tempgrid/tuya-cloud.json
sudo -u tempgrid python3 /opt/tempgrid/tuya-cloud/tools/list_devices.py \
    --config /etc/tempgrid/tuya-cloud.json
sudo -u tempgrid /opt/tempgrid/tuya-cloud/venv/bin/python \
    /opt/tempgrid/tuya-cloud/tuya_cloud_collector.py --config /etc/tempgrid/tuya-cloud.json --check
sudo systemctl start tuya-cloud-collector
sudo journalctl -u tuya-cloud-collector -f      # Ctrl+C when connected
sudo systemctl enable tuya-cloud-collector # start automatically at boot
```

The installer:

- installs `python3-venv` if it is missing,
- creates the system user `tempgrid`,
- copies the collector and `tools/list_devices.py` to
  `/opt/tempgrid/tuya-cloud/` and creates a virtual environment in `venv/`
  with the requirements,
- creates `/etc/tempgrid/tuya-cloud.json` from the example (if missing),
  owned `root:tempgrid`, mode 640,
- installs `tuya-cloud-collector.service` (runs as `tempgrid`, restarts
  after failures, basic systemd hardening), but neither starts nor enables
  it: the Message Service delivers a project's messages to one connected
  client only, so a second collector on the same project receives nothing.
  Running it again updates the collector and restarts it if it was running.

### Manual installation

```sh
sudo apt-get install -y python3 python3-venv
sudo useradd --system --no-create-home --shell /usr/sbin/nologin tempgrid
sudo mkdir -p /opt/tempgrid/tuya-cloud/tools /etc/tempgrid
sudo cp tuya_cloud_collector.py requirements.txt /opt/tempgrid/tuya-cloud/
sudo cp tools/list_devices.py /opt/tempgrid/tuya-cloud/tools/
sudo python3 -m venv /opt/tempgrid/tuya-cloud/venv
sudo /opt/tempgrid/tuya-cloud/venv/bin/pip install --no-deps -r /opt/tempgrid/tuya-cloud/requirements.txt
sudo cp config.example.json /etc/tempgrid/tuya-cloud.json
sudo chown root:tempgrid /etc/tempgrid /etc/tempgrid/tuya-cloud.json
sudo chmod 750 /etc/tempgrid
sudo chmod 640 /etc/tempgrid/tuya-cloud.json
sudo cp service/systemd/tuya-cloud-collector.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable tuya-cloud-collector   # start automatically at boot
```

### Uninstall

```sh
sudo systemctl disable --now tuya-cloud-collector
sudo rm /etc/systemd/system/tuya-cloud-collector.service
sudo systemctl daemon-reload
sudo rm -r /opt/tempgrid/tuya-cloud /etc/tempgrid/tuya-cloud.json
sudo userdel tempgrid      # only if no other TempGrid collector uses it
sudo rmdir /opt/tempgrid /etc/tempgrid 2>/dev/null   # removes them only when empty
```

## Running

As a procd (OpenWrt) or systemd (Linux) service - see the installation
sections above. One process serves all devices of the cloud project.

### Command line

```
tuya_cloud_collector.py [-c FILE] [-v] [--dry-run] [--check] [--version]
```

| Option | Effect |
|---|---|
| `-c`, `--config FILE` | config file |
| `-v`, `--verbose` | log every report received and every sample sent |
| `--dry-run` | receive reports, log what would be sent, send nothing |
| `--check` | log in to the Message Service once, print the result, exit 0 if it worked |

**Stop the service before running `--dry-run`**: the Message Service
delivers the messages of a project to one connected client only, so the
second one receives nothing.

### Logs

```
start (1.0.0): config /etc/tempgrid/tuya-cloud.json, 2 device(s), 2 sensor(s), portal https://your-domain/
cloud: connected to wss://mqe.tuyaeu.com:8285/ (topic event)
sent    home-garage   21.5 C  battery 87 %  OK   (only with -v, or after a failure)
FAILED  home-cellar    7.2 C  HTTP 403 'ERR k'
cloud: unknown device bfzzzzzzzzzzzzzzzzzzzz (va_temperature=215, va_humidity=55) - add it to 'sensors' to forward it
cloud: messages of type 'online' carry no readings - ignored (logged once per type)
cloud: disconnected
cloud: reconnecting in 5 s
```

Log lines carry no time of their own: `logread` (OpenWrt) and `journalctl`
(Linux) add it.

Without `-v` only state changes and errors are logged, so a quiet log is
normal. Messages that are not status reports (devices going online or
offline, renames and similar) are ignored; the first message of each type
is logged once, with `-v` every one. `OK skipped` means the portal accepted
the request but did not store the temperature, because the sensor already has a sample from the last
`MIN_INTERVAL_MINUTES` (9 min by default).

## Rejected readings

- reports older than `tuya.max_reading_age_s` (120 s by default): the cloud
  keeps unacknowledged messages during an outage and delivers them after a
  reconnect, but the portal would store them with the time of arrival
  (logged as `dropped a temperature reported ... s ago`);
- a value already forwarded (same or older report time) - a repeated
  delivery;
- data point values that are not numbers (e.g. `battery_state` = `low`);
- data points not configured (e.g. humidity), devices not listed in
  `sensors` (logged once per device);
- messages that cannot be decrypted or parsed (logged, still acknowledged);
- messages that are not status reports (logged once per type);
- samples that do not fit into the send queue (1000 samples) while the
  portal is unreachable (`queue full ...`, then the number dropped).

A battery level outside 0-100 is not rejected but limited to that range.

## Testing

```sh
tuya_cloud_collector.py --config FILE --check           # the Tuya keys work
tuya_cloud_collector.py --config FILE --dry-run -v      # reports arrive, nothing is sent
```

Then map one device to a test name (e.g. `test-tuya-cloud`), run the
collector with `-v` and wait for the line `sent    test-tuya-cloud ... OK`;
this checks `portal.url`, the key and HTTPS. Thermometers report every few
minutes or on a change, so the first reading can take a while. Stop the
service first (see *Command line*).

## Troubleshooting

| Symptom | Cause / fix |
|---|---|
| `Configuration error: 'portal.api_key' is required` | enter the portal's `API_KEY` in the config |
| `Configuration error: ... invalid portal name` | use lowercase letters, digits and single hyphens only (prefix included) |
| `Configuration error: ... is already used by ...` | two sensors of one device forward the same code - set `"battery_code": null` on all but one |
| `warning: portal.url uses http://` | the key travels in clear text - use `https://` |
| `login refused, HTTP 401` | wrong `access_id` / `access_secret`, or `region` differs from the project's data center |
| `login refused, HTTP 403` | Message Service not enabled in the project, or the IoT Core plan has expired (*Extend* it) |
| `connected`, then nothing for a long time | wrong `environment` for the enabled messaging rule, rule without `statusReport`, or the devices have not reported yet; run with `-v` |
| `messages of type '...' carry no readings` | normal for `online`, `offline`, `nameUpdate` and similar. If readings never arrive and only such lines appear, the messaging rule does not send status reports - check that its *BizCode* includes `statusReport` |
| `unknown device ...` | add the device to `sensors` (see `tools/list_devices.py`) |
| `dropped a temperature reported ... s ago (too old)` right after a reconnect | normal: messages kept by the cloud during the outage |
| `message not processed: cannot decrypt the message` | the encryption in the Message Service settings is not AES-GCM, or a wrong `access_secret` |
| connected, but no readings while another collector (or `--dry-run`) runs | the Message Service delivers to one client only - run one collector per project |
| `FAILED ... HTTP 301 - the portal redirects` | `portal.url` is not the portal's exact address, e.g. `http://` instead of `https://`, `www.` added or missing, or a missing trailing `/`. Redirects are not followed and the sample is not retried |
| `FAILED ... HTTP 403 'ERR k'` | `portal.api_key` differs from the portal's `API_KEY` |
| `FAILED ... HTTP 400 'ERR s'` | the sensor name breaks the naming rules |
| `FAILED ... HTTP 400 'ERR t'` | the value is outside -100 to 200 degC - check `scale` and `temperature_code` |
| `FAILED ... HTTP 400 'ERR b'` | the battery level is not a whole number 0-100 - check `battery_code` |
| `FAILED ... HTTP 400 'ERR missing'` | the request lacked `k`, `s` or a value - a bug in the collector |
| `FAILED ... HTTP 500 'ERR config'` or `'ERR db'` | a problem on the portal, reported after 3 attempts; the portal owner has to fix it |
| `FAILED ... HTTP 503 'ERR setup'` | the portal is not installed yet, or its database is from another portal version |
| `FAILED ... no connection` | portal unreachable after 3 attempts; samples older than `max_queue_delay_s` are dropped |
| `queue full (1000 samples, portal unreachable)` | the portal has not answered for a long time; new samples are dropped until the queue empties, then `queue accepts samples again, N dropped ...` |
| `tools/list_devices.py`: `Tuya error 1106` (permission deny) | wrong region, or the app account is not linked to the project |
| `tools/list_devices.py`: `Tuya error 1004` (sign invalid) | wrong `access_id` / `access_secret` |
| `tools/list_devices.py`: `Tuya error 28841002` (IoT Core service subscription has expired) | the free IoT Core trial has run out (it lasts a few months); extend it in *Cloud -> Cloud Services -> IoT Core -> View Details -> Extend Trial Period*. Until then the collector gets `login refused, HTTP 403` |
| `thread '...' stopped unexpectedly - exiting` | an unexpected error, its traceback is just above in the log; procd / systemd starts the collector again |

## License

AGPL-3.0, see the repository `LICENSE` file.
