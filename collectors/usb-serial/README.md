# usb-serial - TempGrid collector for USB serial temperature sensors

Reads temperatures from sensors that send text frames over a USB serial port
(e.g. `*B1E1+000.7` every 10 seconds) and sends them to the TempGrid portal.
Runs on an OpenWrt router or any Linux machine (Debian, Raspberry Pi OS) with
the sensor plugged into its USB port.

```
 sensor --USB serial (9600 8N1)--> usb_serial_collector.sh --HTTP--> TempGrid portal
         "*B1E1+000.7\r"           (OpenWrt / RPi / Linux)   k,s,t    (your-domain)
```

## Supported sensors

| Sensor | USB ID | Line | Frame | Settings |
| --- | --- | --- | --- | --- |
| [Papouch TMU](https://en.papouch.com/tmu-usb-thermometer-p4604/) (USB thermometer, −55 to +125 °C) | `0403:6015` (FTDI FT232EX) | 9600 8N1 | `*B1E1+000.7` + CR, about every 10 s | `BAUD_RATE=9600`, `FRAME_PREFIX="*B1E1"` |

This is the only sensor tested so far. Other sensors that send one
temperature per text line on their own (a fixed prefix and a number, 8N1)
may work with `BAUD_RATE` and `FRAME_PREFIX` set for them, but have not been
tested. Sensors that must be polled, send several values per line, or use a
binary protocol are not supported.

## Data source

The sensor sends a frame by itself, about every 10 seconds: a fixed prefix,
a sign and the temperature in °C, ending with CR (`\r`). Frames ending
with LF or CR LF are read the same way.

| Frame | Temperature sent |
| --- | --- |
| `*B1E1-001.2` | `-1.2` |
| `*B1E1+000.7` | `0.7` |
| `*B1E1+021.5` | `21.5` |

The collector keeps the port open and checks every frame. Once per
`SEND_INTERVAL_SECONDS` (10 min) it sends the frame that has just arrived, so
every sample reaches the portal a moment after it was measured. The
temperature is sent without `+` and leading zeros, with at most 2 decimal
places.

## Features

- One or more sensors, each on its own port; one background process per port.
- Ports chosen by **USB port path** (the socket the sensor is plugged into,
  e.g. `1-1.3.4`), so they stay the same after replugging even when the
  adapters have no serial number and `/dev/ttyUSBn` numbers change. Device
  paths (`/dev/ttyUSB0`, `/dev/serial/by-id/...`) work as well.
- Discards whatever is waiting in the port after opening it (old frames, a
  frame cut in half).
- Reopens the port after 60 s without a valid frame; waits for an unplugged
  sensor and continues when it is back.
- Sends the first sample right after start, then once per interval, timed by
  the time since boot: a clock corrected by NTP after boot does not disturb it.
- One GET request per sample, like the other collectors; at most 3 attempts
  on a timeout, no response or HTTP 5xx; no retry and no redirect following
  after 3xx or 4xx (see the [protocol](../../docs/protocol.md)).
- Plain POSIX sh - no Python, nothing to compile.
- Diagnostic modes: `--list-ports`, `--once`, `--dry-run`, `-v`.

## Platform and requirements

- Runs on: OpenWrt 25.x or newer; Linux with systemd (Debian 13, Raspberry Pi OS,
  Ubuntu).
- Language: POSIX sh (tested with BusyBox ash and dash).
- Dependencies: `curl` (and `ca-bundle` on OpenWrt for an `https://` portal),
  `stty`, `awk`, `readlink` (part of BusyBox / coreutils).
- The kernel driver of the USB serial adapter, e.g. for FTDI chips
  `kmod-usb-serial-ftdi` on OpenWrt (included in Debian kernels).
- A TempGrid portal URL and its `API_KEY`.

## Files

| File | Purpose |
| --- | --- |
| `usb_serial_collector.sh` | the collector |
| `config.example.conf` | configuration template |
| `service/openwrt/usb-serial-collector` | procd init script |
| `service/systemd/usb-serial-collector.service` | systemd unit |
| `install/install-openwrt.sh` | installer for OpenWrt |
| `install/install-linux.sh` | installer for Linux with systemd |

## Finding the port

```sh
./usb_serial_collector.sh --list-ports
```

```
/dev/ttyUSB4   0403:6015  port 1-1.3.1      FTDI FT232EX
/dev/ttyUSB5   0403:6015  port 1-1.3.2      FTDI FT232EX
/dev/ttyUSB6   0403:6015  port 1-1.3.4      FTDI FT232EX
```

Unplug the sensor and run it again: the line that disappears is the sensor.
Use its `port` value (`1-1.3.4`) in the config. The path names the physical
socket (and hub socket), so plug the sensor back into the same one.

To see the frames themselves (stop the collector first):

```sh
stty -F /dev/ttyUSB6 9600 raw -echo
head -c 24 /dev/ttyUSB6 | hexdump -C
```

`0d` at the end of a frame is CR, `0a` is LF; the collector accepts both.

## Configuration

The collector looks for its config in this order: `--config FILE`,
`/etc/tempgrid/usb-serial.conf`, `config.local.conf` next to the script.
The file uses shell syntax (it is read with `.`), so keep it owned by root.

```sh
PORTAL_URL="https://your-domain/"
API_KEY="API_KEY"
SEND_INTERVAL_SECONDS=600
BAUD_RATE=9600
FRAME_PREFIX="*B1E1"
SENSORS="
1-1.3.4 sensor1
"
```

| Setting | Meaning |
| --- | --- |
| `PORTAL_URL` | the portal's exact address with `https://` and the trailing `/`, e.g. `https://your-domain/`; without `?` or `#` (`http://` works, with a warning in the log: the key would travel in clear text) |
| `API_KEY` | the portal's `API_KEY`: letters and digits only |
| `SEND_INTERVAL_SECONDS` | seconds between samples of one sensor; default 600 (10 min), slightly above the portal's minimum interval (9 min by default) |
| `BAUD_RATE` | serial speed; 8 data bits, no parity, 1 stop bit; default 9600 |
| `FRAME_PREFIX` | text before the temperature in every frame; empty when the line is only the number |
| `SENSORS` | one line per sensor: `<port> <sensor-name>`; port = USB port path from `--list-ports` or a `/dev/...` path; sensor name `s` per the [protocol](../../docs/protocol.md) rules; lines starting with `#` are ignored; each port and each name may appear only once |

## Installation - OpenWrt

Requires OpenWrt 25.x or newer (apk).

### Automatic installation

Copy the folder to the router (e.g.
`scp -O -r usb-serial root@router:/tmp/`) and run:

```sh
cd /tmp/usb-serial
sh install/install-openwrt.sh
```

The installer adds `curl` and `ca-bundle`, copies the collector to
`/opt/tempgrid/usb-serial/`, creates `/etc/tempgrid/usb-serial.conf` from the
example (never overwrites it), adds `/etc/tempgrid/` to
`/etc/sysupgrade.conf` and installs the procd service without enabling it.

```sh
vi /etc/tempgrid/usb-serial.conf
/opt/tempgrid/usb-serial/usb_serial_collector.sh --once --dry-run -v   # reads one frame, sends nothing
/opt/tempgrid/usb-serial/usb_serial_collector.sh --once              # sends one sample
/etc/init.d/usb-serial-collector start
/etc/init.d/usb-serial-collector enable     # start automatically at boot
logread -e usb_serial_collector             # logs
```

### Manual installation

```sh
apk add curl ca-bundle
mkdir -p /opt/tempgrid/usb-serial /etc/tempgrid
cp usb_serial_collector.sh /opt/tempgrid/usb-serial/
chmod 755 /opt/tempgrid/usb-serial/usb_serial_collector.sh
cp config.example.conf /etc/tempgrid/usb-serial.conf && chmod 600 /etc/tempgrid/usb-serial.conf
echo "/etc/tempgrid/" >> /etc/sysupgrade.conf
cp service/openwrt/usb-serial-collector /etc/init.d/ && chmod 755 /etc/init.d/usb-serial-collector
/etc/init.d/usb-serial-collector enable   # start automatically at boot
```

### Uninstall

```sh
/etc/init.d/usb-serial-collector disable
/etc/init.d/usb-serial-collector stop
rm /etc/init.d/usb-serial-collector
rm -r /opt/tempgrid/usb-serial /etc/tempgrid/usb-serial.conf
sed -i '\|^/etc/tempgrid/$|d' /etc/sysupgrade.conf   # only if no other TempGrid collector is installed
rmdir /opt/tempgrid /etc/tempgrid 2>/dev/null   # removes them only when empty
```

## Installation - Linux (systemd)

### Automatic installation

```sh
sudo sh install/install-linux.sh
```

The installer installs `curl` if needed, creates the system user `tempgrid`
in the group `dialout` (access to serial ports), copies the collector to
`/opt/tempgrid/usb-serial/`, creates `/etc/tempgrid/usb-serial.conf` (owner
root, group tempgrid, mode 640) and installs the systemd unit without
enabling it.

```sh
sudo nano /etc/tempgrid/usb-serial.conf
sudo -u tempgrid /opt/tempgrid/usb-serial/usb_serial_collector.sh \
    --config /etc/tempgrid/usb-serial.conf --once --dry-run -v   # reads one frame, sends nothing
sudo -u tempgrid /opt/tempgrid/usb-serial/usb_serial_collector.sh \
    --config /etc/tempgrid/usb-serial.conf --once              # sends one sample
sudo systemctl start usb-serial-collector
sudo systemctl enable usb-serial-collector  # start automatically at boot
sudo journalctl -u usb-serial-collector -f       # logs
```

### Manual installation

```sh
sudo apt-get install -y curl
sudo useradd --system --no-create-home --shell /usr/sbin/nologin tempgrid
sudo usermod --append --groups dialout tempgrid
sudo mkdir -p /opt/tempgrid/usb-serial /etc/tempgrid
sudo cp usb_serial_collector.sh /opt/tempgrid/usb-serial/
sudo chmod 755 /opt/tempgrid/usb-serial/usb_serial_collector.sh
sudo cp config.example.conf /etc/tempgrid/usb-serial.conf
sudo chown root:tempgrid /etc/tempgrid /etc/tempgrid/usb-serial.conf
sudo chmod 750 /etc/tempgrid
sudo chmod 640 /etc/tempgrid/usb-serial.conf
sudo cp service/systemd/usb-serial-collector.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable usb-serial-collector   # start automatically at boot
```

### Uninstall

```sh
sudo systemctl disable --now usb-serial-collector
sudo rm /etc/systemd/system/usb-serial-collector.service
sudo systemctl daemon-reload
sudo rm -r /opt/tempgrid/usb-serial /etc/tempgrid/usb-serial.conf
sudo userdel tempgrid      # only if no other TempGrid collector uses it
sudo rmdir /opt/tempgrid /etc/tempgrid 2>/dev/null   # removes them only when empty
```

## Running

As a procd (OpenWrt) or systemd (Linux) service - see above. One process
reads all sensors from the config. Each sample is sent right after its frame
arrives; nothing is queued for later.

Command line:

| Option | Meaning |
| --- | --- |
| `-c`, `--config FILE` | config file |
| `--list-ports` | list USB serial ports with their USB IDs and port paths |
| `--once` | read one fresh frame per sensor, send it and exit (exit status 1 when not sent) |
| `--dry-run` | print what would be sent instead of sending |
| `-v`, `--verbose` | log every frame, discarded line and sent sample |
| `--version` | print the version and exit |

Stop the service before using `--once`: two processes must not read one port.

## Rejected readings

- lines without `FRAME_PREFIX` or with anything other than a signed decimal
  number after it (cut frames, noise on the line);
- incomplete lines: a line not ended within the read timeout (5 s) is never
  parsed, because what is left of it could look like a valid number;
- temperatures outside −100 to 200 °C (the portal's range).

A rejected line is logged once, until the next valid frame (every one with `-v`).

## Testing

```sh
usb_serial_collector.sh --config FILE --once --dry-run -v      # frames are read and parsed
usb_serial_collector.sh --config FILE --once                   # one sample reaches the portal
```

The first command checks the port, speed and frame format without touching
the portal. The second sends one real sample under the configured sensor name
and exits with status 0 when the portal accepted it (`OK`): this checks
`PORTAL_URL`, the key and HTTPS. The service logs only problems, so this is
the easiest way to see that sending works.

## Troubleshooting

| Log / response | Cause |
| --- | --- |
| `port 1-1.3.4 not found` | sensor unplugged, plugged into another socket, or the adapter driver missing (`--list-ports`) |
| `cannot open /dev/ttyUSB6` | no permission (Linux: user not in `dialout`) or the port is used by another program |
| `cannot set ... baud` | the port does not accept `BAUD_RATE` - check the value |
| `rejected line '...'` | wrong `FRAME_PREFIX` or `BAUD_RATE`, or noise on the line |
| `no valid frame for 60 s` | the sensor stopped sending, or every frame is rejected |
| `ERR k` | wrong key |
| `ERR s` | sensor name breaks the naming rules |
| `ERR t` | temperature not a number or outside −100 to 200 °C – check the conversion |
| `ERR missing` | the request lacked `k`, `s` or `t` – a bug in the collector |
| `ERR config`, `ERR db` (HTTP 500), `ERR setup` (HTTP 503) | a problem on the portal, reported after 3 attempts; the portal owner has to fix it |
| `OK skipped` | the temperature was not stored: less than the portal's minimum interval (9 min by default) since the previous sample of this sensor – normal |
| `the portal redirects, check PORTAL_URL` | HTTP 3xx: e.g. `http://` instead of `https://` or a missing trailing `/`; not retried |
| `not sent after 3 attempts` | portal unreachable (`no response`) or answering 5xx; curl's message is in the log lines before it |
| `warning: PORTAL_URL uses http://` | the key travels in clear text - use `https://` |
| `listed twice in SENSORS` | a port or a sensor name appears in two lines |
| `API_KEY must be the portal's API_KEY` | the key in the config contains a character other than a letter or digit |
| `PORTAL_URL must be the portal address only` | remove `?…` or `#…` from `PORTAL_URL` |

## License

AGPL-3.0, see the repository `LICENSE` file.
