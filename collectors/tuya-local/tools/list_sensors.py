#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
# SPDX-License-Identifier: AGPL-3.0-only
"""List the sensors of a Tuya weather station and print a ready 'sensors' block.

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

Usage:
  list_sensors.py --config ../config.json [--gateway NAME] [--listen 600]
  list_sensors.py --id DEVICE_ID --address IP --key LOCAL_KEY [--version 3.5]
"""
import argparse
import json
import os
import re
import sys
import time
from datetime import datetime

import tinytuya

DP_TEMPERATURE = "1"
DP_HUMIDITY = "2"
DP_BATTERY = "4"
SENSOR_NAME_MAX_LENGTH = 40


def parse_arguments():
    parser = argparse.ArgumentParser(description="List sensors paired with a Tuya station.")
    parser.add_argument("--config", help="collector config file to take station settings from")
    parser.add_argument("--gateway", help="station 'name' in the config (default: first)")
    parser.add_argument("--id", help="station device id")
    parser.add_argument("--address", help="station IP address")
    parser.add_argument("--key", help="station local key")
    parser.add_argument("--version", type=float, default=3.5, help="Tuya protocol version")
    parser.add_argument("--wizard-dir", default=".",
                        help="folder with devices.json / tinytuya.json (default: current)")
    parser.add_argument("--listen", type=int, default=0, metavar="SECONDS",
                        help="also listen this long for transmitting sensors (sensors "
                             "report about every 5 min, so 600 catches all active ones)")
    parser.add_argument("--prefix", default="", help="name prefix used in the suggested block")
    return parser.parse_args()


def station_settings(arguments):
    if arguments.config:
        with open(arguments.config, encoding="utf-8") as config_file:
            config = json.load(config_file)
        gateways = config.get("gateways") or []
        if arguments.gateway:
            gateways = [gw for gw in gateways if gw.get("name") == arguments.gateway]
        if not gateways:
            sys.exit("Station not found in the config.")
        gateway = gateways[0]
        return {
            "device_id": gateway["device_id"],
            "address": gateway["address"],
            "local_key": gateway["local_key"],
            "version": gateway.get("version", 3.5),
            "known_names": gateway.get("sensors", {}),
        }
    if not (arguments.id and arguments.address and arguments.key):
        sys.exit("Give --config, or all of --id, --address and --key.")
    return {
        "device_id": arguments.id,
        "address": arguments.address,
        "local_key": arguments.key,
        "version": arguments.version,
        "known_names": {},
    }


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
        os.chdir(folder)  # tinytuya.Cloud() reads tinytuya.json from the current dir
        device_list = tinytuya.Cloud().getdevices(verbose=False)
    except Exception as error:
        print(f"Tuya cloud: {error}", file=sys.stderr)
        return {}
    finally:
        os.chdir(previous_dir)
    if not isinstance(device_list, list):
        return {}
    return sub_devices_of(device_list, gateway_id)


def suggested_name(cid, tuya_name):
    polish_to_ascii = str.maketrans(
        "\u0105\u0107\u0119\u0142\u0144\u00f3\u015b\u017a\u017c"
        "\u0104\u0106\u0118\u0141\u0143\u00d3\u015a\u0179\u017b",
        "acelnoszzACELNOSZZ")
    text = (tuya_name or "").translate(polish_to_ascii)
    # Portal naming rules: lowercase letters and digits, words separated by
    # single hyphens, at most SENSOR_NAME_MAX_LENGTH characters.
    slug = re.sub(r"[^a-z0-9]+", "-", text.lower()).strip("-")
    slug = slug[:SENSOR_NAME_MAX_LENGTH].strip("-")
    return slug or f"sensor-{cid.lower()}"


def main():
    arguments = parse_arguments()
    station = station_settings(arguments)
    gateway_id = station["device_id"]

    sensors = {}        # cid -> {"tuya_name", "temp", "hum", "bat", "heard"}

    def entry(cid):
        return sensors.setdefault(cid, {"tuya_name": "", "temp": None, "hum": None,
                                        "bat": None, "heard": None})

    for cid, name in cids_from_devices_json(arguments.wizard_dir, gateway_id).items():
        entry(cid)["tuya_name"] = name
    for cid, name in cids_from_cloud(arguments.wizard_dir, gateway_id).items():
        entry(cid)["tuya_name"] = name or entry(cid)["tuya_name"]
    for cid in station["known_names"]:
        if cid != "self":
            entry(cid.upper())

    device = tinytuya.Device(gateway_id, station["address"], station["local_key"],
                             version=station["version"], persist=True)
    status = device.status()
    if not status or "dps" not in status:
        sys.exit(f"Station did not answer: {status}")
    station_values = status["dps"]

    def store_values(cid, data_points, heard_now):
        item = entry(cid)
        if DP_TEMPERATURE in data_points:
            item["temp"] = data_points[DP_TEMPERATURE] / 10
        if DP_HUMIDITY in data_points:
            item["hum"] = data_points[DP_HUMIDITY]
        if DP_BATTERY in data_points:
            item["bat"] = data_points[DP_BATTERY]
        if heard_now:
            if item["heard"] is None:
                print(f"  heard: {cid}", file=sys.stderr, flush=True)
            item["heard"] = datetime.now().strftime("%H:%M:%S")

    # Last values the station remembers for every known cid.
    for cid in list(sensors):
        try:
            child_status = tinytuya.Device(cid, cid=cid, parent=device).status()
        except Exception:
            continue
        if child_status and "dps" in child_status:
            store_values(cid, child_status["dps"], heard_now=False)

    if arguments.listen > 0:
        print(f"Listening {arguments.listen} s (Ctrl+C to stop early)...", file=sys.stderr)
        deadline = time.monotonic() + arguments.listen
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
                    store_values(cid.upper(), data_points, heard_now=True)
                elif data_points:
                    station_values.update(data_points)
        except KeyboardInterrupt:
            pass

    if not sensors:
        sys.exit("No sensors found. Put devices.json next to this tool or use --listen 600.")

    def show(value, pattern):
        return pattern.format(value) if value is not None else "-"

    station_temperature = None
    if DP_TEMPERATURE in station_values:
        station_temperature = station_values[DP_TEMPERATURE] / 10
    rows = [["(station)", "-", show(station_temperature, "{:.1f} C"),
             show(station_values.get(DP_HUMIDITY), "{} %"), "-", "-"]]
    for cid in sorted(sensors):
        item = sensors[cid]
        rows.append([cid, item["tuya_name"] or "-", show(item["temp"], "{:.1f} C"),
                     show(item["hum"], "{} %"), show(item["bat"], "{}"),
                     item["heard"] or "-"])

    header = ["cid", "Tuya name", "temp", "hum", "battery", "heard"]
    widths = [max(len(str(row[i])) for row in rows + [header]) for i in range(len(header))]
    print("  ".join(title.ljust(widths[i]) for i, title in enumerate(header)))
    print("  ".join("-" * width for width in widths))
    for row in rows:
        print("  ".join(str(value).ljust(widths[i]) for i, value in enumerate(row)))
    print("\nvalues = last values the station remembers; 'heard' = transmitted "
          "while listening")

    known = {cid.upper(): name for cid, name in station["known_names"].items() if cid != "self"}
    block = {"self": station["known_names"].get("self", "station")}
    for cid in sorted(sensors):
        block[cid] = known.get(cid) or suggested_name(cid, sensors[cid]["tuya_name"])
    print('\nSuggested "sensors" block for the collector config:')
    print('"sensors": ' + json.dumps(block, indent=2))


if __name__ == "__main__":
    main()
