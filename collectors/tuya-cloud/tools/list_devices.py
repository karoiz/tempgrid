#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
# SPDX-License-Identifier: AGPL-3.0-only
"""List the devices of a Tuya cloud project and print a ready 'sensors'
block for the collector config.

Uses the Tuya cloud REST API with the project keys from the collector
config ('tuya' section). For every device linked to the project it prints
its id, the time of its last report, its data point codes with the current
values and the Tuya scale of numeric values. Codes that look like
temperatures are marked; they and the battery codes go into the suggested
'sensors' block.

The codes are the standard ones (e.g. va_temperature), the same that the
Message Service sends to the collector. The newer "shadow" API names the
same data points differently (e.g. temp_current), so it is not used.

Needs only the Python standard library, so it runs on a PC as well as on
the machine with the collector.

Usage:
  list_devices.py --config config.local.json
  list_devices.py --config /etc/tempgrid/tuya-cloud.json --json
"""
import argparse
import hashlib
import hmac
import json
import re
import sys
import time
import unicodedata
import urllib.error
import urllib.parse
import urllib.request
import uuid

MINIMUM_PYTHON_VERSION = (3, 13)

# REST API address of each Tuya data center; tuya.openapi_url overrides it.
OPENAPI_URLS = {
    "eu": "https://openapi.tuyaeu.com",
    "weu": "https://openapi-weaz.tuyaeu.com",
    "us": "https://openapi.tuyaus.com",
    "use": "https://openapi-ueaz.tuyaus.com",
    "cn": "https://openapi.tuyacn.com",
    "in": "https://openapi.tuyain.com",
}
DEFAULT_REGION = "eu"

REQUEST_TIMEOUT_S = 20
DEVICE_PAGE_SIZE = 100
# Tuya error codes of an expired or invalid access token.
TOKEN_ERROR_CODES = {1010, 1011}
# A new token is fetched this long before the old one expires.
TOKEN_RENEW_MARGIN_S = 120
DEFAULT_TOKEN_LIFETIME_S = 3600
MILLISECONDS_PER_SECOND = 1000

# Codes that hold a temperature contain one of these words, unless they are
# settings or alarms, which contain one of the excluded words.
TEMPERATURE_CODE_WORDS = ("temp",)
NOT_TEMPERATURE_CODE_WORDS = ("unit", "alarm", "set", "calibration", "max", "min", "switch")
# Battery level codes in percent, in order of preference.
BATTERY_PERCENT_CODES = ("battery_percentage", "va_battery", "residual_electricity")

SENSOR_NAME_MAX_LENGTH = 40
DEFAULT_SENSOR_NAME = "sensor"
# Two devices with the same name get "-2", "-3", ... appended.
FIRST_DUPLICATE_NUMBER = 2

# Fields of the raw device list hidden in the --json output: local keys,
# public IP address, location and account identifiers.
SENSITIVE_DEVICE_FIELDS = ("local_key", "ip", "lat", "lon", "uid", "owner_id")
HIDDEN_VALUE = "***"

# Letters that Unicode normalization (NFKD) does not split into a base letter
# and a diacritic, so they need an explicit ASCII replacement.
LETTERS_WITHOUT_DECOMPOSITION = str.maketrans({
    "ł": "l",   # l with stroke (Polish)
    "Ł": "L",
    "ø": "o",   # o with stroke (Danish, Norwegian)
    "Ø": "O",
    "đ": "d",   # d with stroke (Croatian, Vietnamese)
    "Đ": "D",
    "ß": "ss",  # sharp s (German)
    "æ": "ae",  # ae ligature
    "Æ": "AE",
})


class TuyaError(Exception):
    def __init__(self, code, message):
        super().__init__(f"Tuya error {code}: {message}")
        self.code = code


class TuyaCloud:
    """Minimal client of the Tuya cloud REST API (signed GET requests)."""

    def __init__(self, base_url, access_id, access_secret):
        self.base_url = base_url.rstrip("/")
        self.access_id = access_id
        self.access_secret = access_secret.encode()
        self.token = ""
        self.token_valid_until = 0

    def signed_headers(self, path, token):
        """Request headers with the HMAC-SHA256 signature of Tuya's API."""
        timestamp = str(int(time.time() * MILLISECONDS_PER_SECOND))
        nonce = uuid.uuid4().hex
        empty_body_hash = hashlib.sha256(b"").hexdigest()
        string_to_sign = "\n".join(["GET", empty_body_hash, "", path])
        message = self.access_id + token + timestamp + nonce + string_to_sign
        signature = hmac.new(self.access_secret, message.encode(), hashlib.sha256).hexdigest().upper()
        headers = {
            "client_id": self.access_id,
            "sign": signature,
            "t": timestamp,
            "nonce": nonce,
            "sign_method": "HMAC-SHA256",
        }
        if token:
            headers["access_token"] = token
        return headers

    def raw_get(self, path, token=""):
        request = urllib.request.Request(self.base_url + path, headers=self.signed_headers(path, token))
        with urllib.request.urlopen(request, timeout=REQUEST_TIMEOUT_S) as response:
            return json.loads(response.read().decode())

    def ensure_token(self):
        if self.token and time.time() < self.token_valid_until:
            return
        answer = self.raw_get("/v1.0/token?grant_type=1")
        if not answer.get("success"):
            raise TuyaError(answer.get("code"), answer.get("msg"))
        result = answer["result"]
        self.token = result["access_token"]
        lifetime = int(result.get("expire_time", DEFAULT_TOKEN_LIFETIME_S))
        self.token_valid_until = time.time() + lifetime - TOKEN_RENEW_MARGIN_S

    def get(self, path, parameters=None):
        if parameters:
            path += "?" + urllib.parse.urlencode(sorted(parameters.items()))
        is_first_attempt = True
        while True:
            self.ensure_token()
            answer = self.raw_get(path, self.token)
            if answer.get("success"):
                return answer.get("result")
            if answer.get("code") in TOKEN_ERROR_CODES and is_first_attempt:
                self.token = ""
                is_first_attempt = False
                continue
            raise TuyaError(answer.get("code"), answer.get("msg"))

    def list_devices(self):
        devices = []
        last_row_key = ""
        while True:
            parameters = {"size": DEVICE_PAGE_SIZE}
            if last_row_key:
                parameters["last_row_key"] = last_row_key
            result = self.get("/v1.0/iot-01/associated-users/devices", parameters)
            devices.extend(result.get("devices", []))
            if not result.get("has_more"):
                return devices
            last_row_key = result.get("last_row_key", "")

    def status(self, device):
        """{code: value} with the standard codes: from the device list when
        it carries them, otherwise from the device status API."""
        items = device.get("status")
        if not isinstance(items, list):
            items = self.get(f"/v1.0/devices/{device['id']}/status")
        values = {}
        for item in items:
            if isinstance(item, dict) and "code" in item:
                values[item["code"]] = item.get("value")
        return values

    def scales(self, device_id):
        """{code: scale}: the real value = raw value / 10^scale."""
        scales = {}
        try:
            result = self.get(f"/v1.0/devices/{device_id}/specifications")
        except TuyaError as error:
            print(f"  (no specification for {device_id}: {error})")
            return scales
        for item in result.get("status", []) + result.get("functions", []):
            try:
                value_range = json.loads(item.get("values") or "{}")
            except ValueError:
                continue
            if isinstance(value_range, dict) and "scale" in value_range:
                scales[item["code"]] = int(value_range["scale"])
        return scales


def parse_arguments():
    parser = argparse.ArgumentParser(description="List the devices of a Tuya cloud project.")
    parser.add_argument("-c", "--config", required=True,
                        help="collector config file with the 'tuya' section")
    parser.add_argument("--json", action="store_true",
                        help="also print the raw device data as JSON (local keys, IP addresses, "
                             "location and account ids hidden)")
    return parser.parse_args()


def check_python_version():
    if sys.version_info < MINIMUM_PYTHON_VERSION:
        required = ".".join(str(part) for part in MINIMUM_PYTHON_VERSION)
        current = f"{sys.version_info.major}.{sys.version_info.minor}"
        sys.exit(f"Python {required} or newer is required, this is Python {current}.")


def read_config(config_path):
    try:
        with open(config_path, encoding="utf-8") as config_file:
            config = json.load(config_file)
    except (OSError, ValueError) as error:
        sys.exit(f"Cannot read {config_path}: {error}")
    if not isinstance(config, dict):
        sys.exit(f"{config_path} must contain a JSON object.")
    return config


def cloud_from_config(config):
    tuya = config.get("tuya")
    if not isinstance(tuya, dict) or not tuya.get("access_id") or not tuya.get("access_secret"):
        sys.exit("The config needs 'tuya.access_id' and 'tuya.access_secret'.")

    region = tuya.get("region", DEFAULT_REGION)
    base_url = tuya.get("openapi_url") or OPENAPI_URLS.get(region)
    if not base_url:
        sys.exit(f"Unknown 'tuya.region' {region!r}; set 'tuya.openapi_url'.")
    return TuyaCloud(base_url, tuya["access_id"], tuya["access_secret"])


def is_number(value):
    if isinstance(value, bool):
        return False
    return isinstance(value, (int, float))


def is_temperature_code(code, value):
    if not is_number(value):
        return False
    lowercase_code = code.lower()
    has_temperature_word = any(word in lowercase_code for word in TEMPERATURE_CODE_WORDS)
    has_excluded_word = any(word in lowercase_code for word in NOT_TEMPERATURE_CODE_WORDS)
    return has_temperature_word and not has_excluded_word


def battery_code_of(values):
    for code in BATTERY_PERCENT_CODES:
        if code in values and is_number(values[code]):
            return code
    return None


def to_ascii(text):
    replaced = text.translate(LETTERS_WITHOUT_DECOMPOSITION)
    decomposed = unicodedata.normalize("NFKD", replaced)
    return decomposed.encode("ascii", "ignore").decode()


def name_prefix_of(config):
    name_prefix = config.get("name_prefix", "")
    if not isinstance(name_prefix, str):
        return ""
    return name_prefix


def to_name_words(text):
    """Text as lowercase ASCII words joined with hyphens."""
    words = re.findall(r"[a-z0-9]+", to_ascii(text).lower())
    return "-".join(words)


def suggested_name(device_name, code, is_only_temperature, max_length):
    """A sensor name made of the device name, and of the code when a device
    has several temperatures: lowercase, words joined with hyphens, at most
    max_length characters. A name that is too long loses the end of the
    device name, never the code, so the sensors of one device stay apart."""
    device_part = to_name_words(device_name)
    if is_only_temperature:
        name = device_part[:max_length].strip("-")
        return name or DEFAULT_SENSOR_NAME

    code_part = to_name_words(code)[:max_length].strip("-")
    device_length = max_length - len(code_part) - len("-")
    device_part = device_part[:max(device_length, 0)].strip("-")
    if not device_part:
        return code_part or DEFAULT_SENSOR_NAME
    return f"{device_part}-{code_part}"


def make_names_unique(entries, max_length):
    """Appends -2, -3, ... to repeated names (e.g. two devices called
    'Thermometer'), shortening the name so that it still fits; the
    collector refuses to start with two sensors of the same name."""
    used_names = set()
    for entry in entries:
        base_name = entry["name"]
        name = base_name
        number = FIRST_DUPLICATE_NUMBER
        while name in used_names:
            suffix = f"-{number}"
            kept_length = max(max_length - len(suffix), 1)
            name = base_name[:kept_length].strip("-") + suffix
            number += 1
        used_names.add(name)
        entry["name"] = name


def format_report_time(unix_time):
    """Local time of a Unix time in seconds, or '?' when there is none."""
    if not is_number(unix_time) or unix_time <= 0:
        return "?"
    return time.strftime("%Y-%m-%d %H:%M", time.localtime(unix_time))


def without_sensitive_fields(devices):
    """A copy of the device list with local keys, IP addresses, location
    and account identifiers hidden, safe to paste somewhere."""
    safe_devices = []
    for device in devices:
        safe_device = dict(device)
        for field in SENSITIVE_DEVICE_FIELDS:
            if field in safe_device:
                safe_device[field] = HIDDEN_VALUE
        safe_devices.append(safe_device)
    return safe_devices


def describe_device(cloud, device, max_name_length):
    """Prints one device and returns its suggested 'sensors' entries."""
    device_id = device["id"]
    device_name = device.get("name") or device_id
    online = "online" if device.get("online") else "OFFLINE"
    print("=" * 78)
    print(f"{device_name}  [{device.get('product_name', '')}]  {online}")
    print(f"  device_id: {device_id}")
    print(f"  last report: {format_report_time(device.get('update_time'))}")

    try:
        values = cloud.status(device)
        scales = cloud.scales(device_id)
    except (TuyaError, urllib.error.URLError, OSError, ValueError) as error:
        print(f"  (cannot read the device: {error})")
        return []

    temperature_codes = []
    for code, value in sorted(values.items()):
        scale = scales.get(code)
        real_value = ""
        if is_number(value) and scale:
            real_value = f" = {value / 10 ** scale:g}"
        scale_text = "" if scale is None else f"  scale {scale}"
        mark = ""
        if is_temperature_code(code, value):
            temperature_codes.append(code)
            mark = "  <-- temperature?"
        print(f"    {code:<32} {value!r}{real_value}{scale_text}{mark}")

    battery_code = battery_code_of(values)
    entries = []
    is_only_temperature = len(temperature_codes) == 1
    for code in temperature_codes:
        entries.append({
            "name": suggested_name(device_name, code, is_only_temperature, max_name_length),
            "device_id": device_id,
            "temperature_code": code,
            "scale": scales.get(code, 1),
            # Only the first sensor of a device forwards its battery level.
            "battery_code": battery_code if not entries else None,
        })
    return entries


def print_sensors_block(entries, name_prefix):
    print("=" * 78)
    if not entries:
        print("No temperature data points found.")
        return
    print("Suggested 'sensors' block - check the names and scales, remove what you do not need:")
    if name_prefix:
        print(f"(names without the name_prefix '{name_prefix}', which the collector adds)")
    print()
    lines = [f"    {json.dumps(entry, ensure_ascii=False)}" for entry in entries]
    print('  "sensors": [')
    print(",\n".join(lines))
    print("  ]")


def main():
    arguments = parse_arguments()
    check_python_version()
    config = read_config(arguments.config)
    cloud = cloud_from_config(config)
    name_prefix = name_prefix_of(config)
    # The portal name is name_prefix + name; keep it within the portal's limit.
    max_name_length = max(SENSOR_NAME_MAX_LENGTH - len(name_prefix), 1)

    try:
        devices = cloud.list_devices()
    except (TuyaError, urllib.error.URLError, OSError, ValueError) as error:
        sys.exit(f"Cannot list the devices: {error}")

    if not devices:
        print("No devices. Is the Smart Life / Tuya app account linked to the project "
              "(Devices -> Link App Account)?")
        return

    if arguments.json:
        print(json.dumps(without_sensitive_fields(devices), ensure_ascii=False, indent=2))

    entries = []
    for device in devices:
        entries.extend(describe_device(cloud, device, max_name_length))
    make_names_unique(entries, max_name_length)
    print_sensors_block(entries, name_prefix)


if __name__ == "__main__":
    main()
