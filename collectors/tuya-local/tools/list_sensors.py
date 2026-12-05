#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
# SPDX-License-Identifier: AGPL-3.0-only
"""List the sensors of a Tuya gateway (weather station) and print a ready
'sensors' block for the collector config.

Meant to be run on a PC, next to the files written by 'tinytuya wizard'.

Where the sensor list (cid) comes from - all sources are merged:
  1. devices.json (from 'tinytuya wizard')          - instant, offline
  2. Tuya cloud via tinytuya.json                   - instant, needs internet
                                                      and the 'requests' module
  3. listening to the station for --listen seconds  - no cloud needed; finds
                                                      only sensors that transmit
Note: these stations answer the local "sub-device list" query with
"lan pro not register", so the list cannot be read from the station itself.

Values (temperature / humidity / battery) are read locally from the station.
With --config the data points and the scale come from that gateway's
settings (temperature_dp, scale, battery_dp), otherwise the weather station
defaults are used.

Usage:
  list_sensors.py --config config.local.json [--gateway NAME] [--listen 600]
  list_sensors.py --address IP --id DEVICE_ID --key LOCAL_KEY [--version 3.5]
"""
import argparse
import json
import os
import re
import sys
import time
import unicodedata
from datetime import datetime

import tinytuya

MINIMUM_PYTHON_VERSION = (3, 13)

# Weather station defaults; the same as in the collector.
DEFAULT_TEMPERATURE_DP = "1"
DEFAULT_HUMIDITY_DP = "2"
DEFAULT_BATTERY_DP = "4"
DEFAULT_SCALE = 1
DEFAULT_PROTOCOL_VERSION = 3.5

GATEWAY_SELF_KEY = "self"
DEFAULT_SELF_NAME = "station"
SENSOR_NAME_MAX_LENGTH = 40

# Letters that Unicode normalization (NFKD) does not split into a base letter
# and a diacritic, so they need an explicit ASCII replacement.
LETTERS_WITHOUT_DECOMPOSITION = str.maketrans({
    "\u0142": "l",   # l with stroke (Polish)
    "\u0141": "L",
    "\u00f8": "o",   # o with stroke (Danish, Norwegian)
    "\u00d8": "O",
    "\u0111": "d",   # d with stroke (Croatian, Vietnamese)
    "\u0110": "D",
    "\u00df": "ss",  # sharp s (German)
    "\u00e6": "ae",  # ae ligature
    "\u00c6": "AE",
})


def parse_arguments():
    parser = argparse.ArgumentParser(description="List sensors paired with a Tuya station.")
    parser.add_argument("--config", help="collector config file to take station settings from")
    parser.add_argument("--gateway", help="station 'name' in the config (default: first)")
    parser.add_argument("--address", help="station IP address")
    parser.add_argument("--id", help="station device id")
    parser.add_argument("--key", help="station local key")
    parser.add_argument("--version", type=float, default=DEFAULT_PROTOCOL_VERSION,
                        help="Tuya protocol version")
    parser.add_argument("--wizard-dir", default=".",
                        help="folder with devices.json / tinytuya.json (default: current)")
    parser.add_argument("--listen", type=int, default=0, metavar="SECONDS",
                        help="also listen this long for transmitting sensors (sensors "
                             "report about every 5 min, so 600 catches all active ones)")
    return parser.parse_args()


def check_python_version():
    if sys.version_info < MINIMUM_PYTHON_VERSION:
        required = ".".join(str(part) for part in MINIMUM_PYTHON_VERSION)
        current = f"{sys.version_info.major}.{sys.version_info.minor}"
        sys.exit(f"Python {required} or newer is required, this is Python {current}.")


# --------------------------------------------------------------------------
# Station settings
# --------------------------------------------------------------------------

def station_settings(arguments):
    """Connection and data point settings, from the config or the command line."""
    if arguments.config:
        return station_settings_from_config(arguments.config, arguments.gateway)

    if not (arguments.address and arguments.id and arguments.key):
        sys.exit("Give --config, or all of --address, --id and --key.")
    return {
        "address": arguments.address,
        "device_id": arguments.id,
        "local_key": arguments.key,
        "version": arguments.version,
        "temperature_dp": DEFAULT_TEMPERATURE_DP,
        "scale": DEFAULT_SCALE,
        "battery_dp": DEFAULT_BATTERY_DP,
        "known_names": {},
    }


def station_settings_from_config(config_path, gateway_name):
    with open(config_path, encoding="utf-8") as config_file:
        config = json.load(config_file)

    gateways = config.get("gateways") or []
    if gateway_name:
        gateways = [gateway for gateway in gateways if gateway.get("name") == gateway_name]
    if not gateways:
        sys.exit("Station not found in the config.")

    gateway = gateways[0]
    battery_dp = gateway.get("battery_dp", DEFAULT_BATTERY_DP)
    return {
        "address": gateway["address"],
        "device_id": gateway["device_id"],
        "local_key": gateway["local_key"],
        "version": gateway.get("version", DEFAULT_PROTOCOL_VERSION),
        "temperature_dp": str(gateway.get("temperature_dp", DEFAULT_TEMPERATURE_DP)),
        "scale": gateway.get("scale", DEFAULT_SCALE),
        "battery_dp": None if battery_dp is None else str(battery_dp),
        "known_names": gateway.get("sensors", {}),
    }


# --------------------------------------------------------------------------
# Sensor list from the Tuya files / cloud
# --------------------------------------------------------------------------

def sub_devices_of(device_list, gateway_id):
    """Picks this station's sub-devices from a Tuya device list: {cid: name}."""
    found = {}
    for device in device_list or []:
        node_id = device.get("node_id") or device.get("cid")
        parent = device.get("parent") or device.get("gateway_id")
        is_gateway_itself = device.get("id") == gateway_id
        if node_id and parent in (None, "", gateway_id) and not is_gateway_itself:
            found[str(node_id).upper()] = device.get("name", "")
    return found


def cids_from_devices_json(folder, gateway_id):
    path = os.path.join(folder, "devices.json")
    if not os.path.exists(path):
        return {}
    with open(path, encoding="utf-8") as devices_file:
        return sub_devices_of(json.load(devices_file), gateway_id)


def cids_from_cloud(folder, gateway_id):
    if not os.path.exists(os.path.join(folder, "tinytuya.json")):
        return {}
    previous_dir = os.getcwd()
    try:
        # tinytuya.Cloud() reads tinytuya.json from the current directory.
        os.chdir(folder)
        device_list = tinytuya.Cloud().getdevices(verbose=False)
    except Exception as error:
        print(f"Tuya cloud: {error}", file=sys.stderr)
        return {}
    finally:
        os.chdir(previous_dir)
    if not isinstance(device_list, list):
        return {}
    return sub_devices_of(device_list, gateway_id)


# --------------------------------------------------------------------------
# Values read from the station
# --------------------------------------------------------------------------

class SensorTable:
    """What is known about each sensor: Tuya name, last values, when heard."""

    def __init__(self, station):
        self.temperature_dp = station["temperature_dp"]
        self.divisor = 10 ** station["scale"]
        self.battery_dp = station["battery_dp"]
        # cid -> {"tuya_name", "temperature", "humidity", "battery", "heard"}
        self.sensors = {}

    def entry(self, cid):
        empty = {"tuya_name": "", "temperature": None, "humidity": None,
                 "battery": None, "heard": None}
        return self.sensors.setdefault(cid, empty)

    def add_name(self, cid, tuya_name):
        item = self.entry(cid)
        if tuya_name:
            item["tuya_name"] = tuya_name

    def temperature_from(self, data_points):
        if self.temperature_dp not in data_points:
            return None
        return data_points[self.temperature_dp] / self.divisor

    def store_values(self, cid, data_points, heard_now):
        item = self.entry(cid)
        temperature = self.temperature_from(data_points)
        if temperature is not None:
            item["temperature"] = temperature
        if DEFAULT_HUMIDITY_DP in data_points:
            item["humidity"] = data_points[DEFAULT_HUMIDITY_DP]
        if self.battery_dp is not None and self.battery_dp in data_points:
            item["battery"] = data_points[self.battery_dp]
        if heard_now:
            if item["heard"] is None:
                print(f"  heard: {cid}", file=sys.stderr, flush=True)
            item["heard"] = datetime.now().strftime("%H:%M:%S")


def read_cached_values(table, device):
    """Last values the station remembers for every known cid."""
    for cid in list(table.sensors):
        try:
            child_status = tinytuya.Device(cid, cid=cid, parent=device).status()
        except Exception:
            continue
        if child_status and "dps" in child_status:
            table.store_values(cid, child_status["dps"], heard_now=False)


def listen_for_sensors(table, device, seconds, station_values):
    """Collects pushed readings for the given time; Ctrl+C stops early."""
    print(f"Listening {seconds} s (Ctrl+C to stop early)...", file=sys.stderr)
    deadline = time.monotonic() + seconds
    try:
        while time.monotonic() < deadline:
            message = device.receive()
            if not message:
                device.heartbeat()
                continue
            if "Error" in message:
                continue
            data = message.get("data") or {}
            data_points = data.get("dps") or message.get("dps")
            cid = data.get("cid")
            if data_points and cid:
                table.store_values(cid.upper(), data_points, heard_now=True)
            elif data_points:
                station_values.update(data_points)
    except KeyboardInterrupt:
        pass


# --------------------------------------------------------------------------
# Output
# --------------------------------------------------------------------------

def shown(value, pattern):
    if value is None:
        return "-"
    return pattern.format(value)


def print_table(table, station_values):
    station_temperature = table.temperature_from(station_values)
    station_humidity = station_values.get(DEFAULT_HUMIDITY_DP)
    rows = [["(station)", "-", shown(station_temperature, "{:.1f} C"),
             shown(station_humidity, "{} %"), "-", "-"]]
    for cid in sorted(table.sensors):
        item = table.sensors[cid]
        rows.append([
            cid,
            item["tuya_name"] or "-",
            shown(item["temperature"], "{:.1f} C"),
            shown(item["humidity"], "{} %"),
            shown(item["battery"], "{} %"),
            item["heard"] or "-",
        ])

    header = ["cid", "Tuya name", "temp", "hum", "battery", "heard"]
    widths = []
    for column in range(len(header)):
        widths.append(max(len(str(row[column])) for row in rows + [header]))

    print("  ".join(title.ljust(widths[column]) for column, title in enumerate(header)))
    print("  ".join("-" * width for width in widths))
    for row in rows:
        print("  ".join(str(value).ljust(widths[column]) for column, value in enumerate(row)))
    print("\nvalues = last values the station remembers; 'heard' = transmitted "
          "while listening")


def to_ascii(text):
    """Latin letters without diacritics: 'Kot\u0142ownia G\u0142\u00f3wna' -> 'Kotlownia Glowna'.
    NFKD splits a letter like '\u00f3' into 'o' and the combining accent, which
    is then dropped by the ASCII encoding."""
    text = text.translate(LETTERS_WITHOUT_DECOMPOSITION)
    decomposed = unicodedata.normalize("NFKD", text)
    return decomposed.encode("ascii", "ignore").decode("ascii")


def suggested_name(cid, tuya_name):
    """Sensor name from the Tuya name, following the portal naming rules:
    lowercase letters and digits, words separated by single hyphens."""
    text = to_ascii(tuya_name or "")
    slug = re.sub(r"[^a-z0-9]+", "-", text.lower()).strip("-")
    slug = slug[:SENSOR_NAME_MAX_LENGTH].strip("-")
    return slug or f"sensor-{cid.lower()}"


def print_sensors_block(table, known_names):
    """The "sensors" block for the config: names already in the config are
    kept, new sensors get a name suggested from their Tuya name."""
    known = {}
    for cid, name in known_names.items():
        if cid != GATEWAY_SELF_KEY:
            known[cid.upper()] = name

    block = {GATEWAY_SELF_KEY: known_names.get(GATEWAY_SELF_KEY, DEFAULT_SELF_NAME)}
    for cid in sorted(table.sensors):
        block[cid] = known.get(cid) or suggested_name(cid, table.sensors[cid]["tuya_name"])

    print('\nSuggested "sensors" block for the collector config:')
    print('"sensors": ' + json.dumps(block, indent=2))


# --------------------------------------------------------------------------
# Entry point
# --------------------------------------------------------------------------

def main():
    arguments = parse_arguments()
    check_python_version()
    station = station_settings(arguments)
    gateway_id = station["device_id"]

    table = SensorTable(station)
    for cid, name in cids_from_devices_json(arguments.wizard_dir, gateway_id).items():
        table.add_name(cid, name)
    for cid, name in cids_from_cloud(arguments.wizard_dir, gateway_id).items():
        table.add_name(cid, name)
    for cid in station["known_names"]:
        if cid != GATEWAY_SELF_KEY:
            table.entry(cid.upper())

    device = tinytuya.Device(gateway_id, station["address"], station["local_key"],
                             version=station["version"], persist=True)
    status = device.status()
    if not status or "dps" not in status:
        sys.exit(f"Station did not answer: {status}")
    station_values = status["dps"]

    read_cached_values(table, device)
    if arguments.listen > 0:
        listen_for_sensors(table, device, arguments.listen, station_values)

    if not table.sensors:
        sys.exit("No sensors found. Put devices.json next to this tool or use --listen 600.")

    print_table(table, station_values)
    print_sensors_block(table, station["known_names"])


if __name__ == "__main__":
    main()
