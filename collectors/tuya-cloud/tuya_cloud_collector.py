#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
# SPDX-License-Identifier: AGPL-3.0-only
"""TempGrid collector: Tuya cloud -> TempGrid portal.

The collector keeps one persistent connection to the Tuya Message Service
(the push channel of a cloud project on the Tuya IoT Platform). Whenever a
device linked to the project reports new values to the cloud, the Message
Service pushes a "status report" to the collector at once. Each configured
temperature and battery level from that report is forwarded to the TempGrid
portal as one HTTP sample.

It is meant for Tuya devices without a local connection, e.g. battery
powered Wi-Fi thermometers that wake up, report to the cloud and sleep again.

Design rules:
  * push-only: values are forwarded only when the device reports them, so a
    device that stops reporting shows up on the portal as missing data;
  * reports older than max_reading_age_s are dropped - after a reconnect the
    Message Service delivers messages it kept, and the portal timestamps
    samples on arrival, so they would land in the wrong place on the chart;
  * every message is acknowledged, so the cloud does not deliver it again;
  * samples that waited in the queue longer than max_queue_delay_s are
    dropped for the same reason;
  * if a worker thread dies, the whole process exits, so that procd or
    systemd starts it again instead of it running without sending.

Usage:
  tuya_cloud_collector.py [--config FILE] [-v]   run continuously
  tuya_cloud_collector.py --check                test the Message Service login
  tuya_cloud_collector.py --dry-run -v           print readings, send nothing
"""
import argparse
import base64
import dataclasses
import hashlib
import json
import os
import queue
import re
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

try:
    import websocket
except ImportError:
    websocket = None

# pycryptodomex (module Cryptodome): small enough for OpenWrt, where it is
# a regular package, and the same library tuya-local uses there.
try:
    from Cryptodome.Cipher import AES
except ImportError:
    AES = None

# Release of TempGrid (one version for the whole repository, see CHANGELOG.md).
VERSION = "1.0.0"

MINIMUM_PYTHON_VERSION = (3, 13)

SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
DEFAULT_CONFIG_PATHS = [
    "/etc/tempgrid/tuya-cloud.json",
    os.path.join(SCRIPT_DIR, "config.local.json"),
]

# Sensor names accepted by the portal (docs/protocol.md): lowercase letters
# and digits, words separated by single hyphens, 1-40 characters.
SENSOR_NAME_PATTERN = re.compile(r"^[a-z0-9]+(-[a-z0-9]+)*$")
SENSOR_NAME_MAX_LENGTH = 40

# Portal API key (docs/protocol.md): letters and digits only.
API_KEY_PATTERN = re.compile(r"^[A-Za-z0-9]+$")

# Tuya identifiers: Access ID, device ids and data point codes.
ACCESS_ID_PATTERN = re.compile(r"^[A-Za-z0-9]+$")
DEVICE_ID_PATTERN = re.compile(r"^[A-Za-z0-9]+$")
DATA_POINT_CODE_PATTERN = re.compile(r"^[A-Za-z0-9_]+$")

# Placeholders of config.example.json; the collector refuses to start with them.
PLACEHOLDER_VALUES = {"API_KEY", "ACCESS_ID", "ACCESS_SECRET"}

# Message Service address of each Tuya data center. Only "eu" (Central
# Europe) has been tested; tuya.message_url overrides the address.
MESSAGE_SERVICE_URLS = {
    "eu": "wss://mqe.tuyaeu.com:8285/",
    "weu": "wss://mqe.tuyaeu.com:8285/",
    "us": "wss://mqe.tuyaus.com:8285/",
    "use": "wss://mqe.tuyaus.com:8285/",
    "cn": "wss://mqe.tuyacn.com:8285/",
    "in": "wss://mqe.tuyain.com:8285/",
}
DEFAULT_REGION = "eu"

# Message Service topics: "event" = the project's production environment,
# "event-test" = its test environment.
MESSAGE_ENVIRONMENTS = {"event", "event-test"}
DEFAULT_MESSAGE_ENVIRONMENT = "event"

# The Message Service password and the message key are taken from fixed
# parts of the MD5 digest and of the Access Secret (as in Tuya's own SDK).
PASSWORD_DIGEST_START = 8
PASSWORD_DIGEST_END = 24
MESSAGE_KEY_START = 8
MESSAGE_KEY_END = 24

# AES-GCM messages: a 12-byte nonce, the ciphertext, a 16-byte tag.
AES_GCM_NONCE_BYTES = 12
AES_GCM_TAG_BYTES = 16
AES_BLOCK_BYTES = 16

# Tuya message timestamps are in milliseconds; a few devices report seconds.
# Anything below this value cannot be milliseconds of a current date.
SMALLEST_MILLISECOND_TIMESTAMP = 10 ** 11
MILLISECONDS_PER_SECOND = 1000

# Tuya temperature thermometers (category wsdcg) report "va_temperature" as
# an integer in 0.1 degC (scale 1) and "battery_percentage" in percent.
DEFAULT_TEMPERATURE_CODE = "va_temperature"
DEFAULT_BATTERY_CODE = "battery_percentage"
DEFAULT_SCALE = 1
MAX_SCALE = 3

DEFAULT_MAX_READING_AGE_S = 120

# Temperatures are sent with at most this many decimal places.
TEMPERATURE_DECIMALS = 2

# The portal accepts the battery level as a whole number of percent in this
# range and rejects anything else, so the collector clamps it.
BATTERY_MIN_PERCENT = 0
BATTERY_MAX_PERCENT = 100

# The collector appends the query string itself, so portal.url must not
# have one (or a fragment) of its own.
URL_FORBIDDEN_CHARACTERS = "?#"

HTTP_SUCCESS_MIN = 200
HTTP_SUCCESS_LIMIT = 300
HTTP_REDIRECT_MIN = 300
HTTP_REDIRECT_LIMIT = 400
HTTP_SERVER_ERROR_MIN = 500
RESPONSE_READ_LIMIT_BYTES = 200
RESPONSE_LOG_LIMIT_CHARS = 60

# Portal settings: default value, smallest and largest allowed value.
PORTAL_DEFAULTS = {
    "timeout_s": 15,
    "attempts": 3,
    "retry_delay_s": 5,
    "max_queue_delay_s": 60,
}
PORTAL_MINIMUMS = {
    "timeout_s": 1,
    "attempts": 1,
    "retry_delay_s": 0,
    "max_queue_delay_s": 1,
}
# The protocol allows at most 3 attempts per sample, the first one included.
PORTAL_MAXIMUMS = {
    "attempts": 3,
}
# Settings that must be whole numbers; the others may have a decimal part.
PORTAL_INTEGER_SETTINGS = {"attempts"}

RECONNECT_DELAY_MIN_S = 5
RECONNECT_DELAY_MAX_S = 300
# Limit of one blocking network step: connecting, the TLS and WebSocket
# handshake, sending. Without it a connection whose packets are silently
# dropped waits for the system's own timeout (about 2 minutes) or forever.
# Reading waits for data separately, so a quiet connection is not affected.
CONNECT_TIMEOUT_S = 15
PING_INTERVAL_S = 30
PING_TIMEOUT_S = 10
QUEUE_SIZE = 1000

# How often the main thread checks that the worker threads are still alive.
WATCHDOG_INTERVAL_S = 30

# How many characters of an unexpected message are logged with -v.
MESSAGE_LOG_LIMIT_CHARS = 300

# Field of a message that names its type, e.g. "online" or "nameUpdate".
MESSAGE_TYPE_FIELD = "bizCode"

# Usual causes of a refused Message Service login, by HTTP status.
HTTP_UNAUTHORIZED = 401
HTTP_FORBIDDEN = 403
LOGIN_ERROR_HINTS = {
    HTTP_UNAUTHORIZED: " - wrong tuya.access_id / tuya.access_secret, or wrong region",
    HTTP_FORBIDDEN: " - Message Service not enabled, or the IoT Core plan has expired",
}

READING_KIND_TEMPERATURE = "temperature"
READING_KIND_BATTERY = "battery"


_log_lock = threading.Lock()


def log(message):
    """One log line, without a time of its own: procd (logread) and
    journald add the time to every line."""
    # Several threads log at once; keep every line whole.
    with _log_lock:
        print(message, flush=True)


def format_temperature(temperature_c):
    """Text for the portal's 't' parameter: at most TEMPERATURE_DECIMALS
    decimal places, no trailing zeros (21.5, -7.25, 3)."""
    text = f"{temperature_c:.{TEMPERATURE_DECIMALS}f}"
    if "." in text:
        text = text.rstrip("0").rstrip(".")
    if text == "-0":
        text = "0"
    return text


def clamp_battery_percent(raw_value):
    """Whole percent within BATTERY_MIN_PERCENT..BATTERY_MAX_PERCENT."""
    percent = int(round(raw_value))
    if percent < BATTERY_MIN_PERCENT:
        return BATTERY_MIN_PERCENT
    if percent > BATTERY_MAX_PERCENT:
        return BATTERY_MAX_PERCENT
    return percent


def describe_values(temperature_c, battery_percent):
    """Log text of one sample, e.g. '21.5 C', 'battery 87 %' or both."""
    parts = []
    if temperature_c is not None:
        parts.append(f"{format_temperature(temperature_c):>6} C")
    if battery_percent is not None:
        parts.append(f"battery {battery_percent} %")
    return "  ".join(parts)


def is_number(value):
    # bool is a subclass of int, but a switch state is not a temperature.
    if isinstance(value, bool):
        return False
    return isinstance(value, (int, float))


def is_plain_integer(value):
    if isinstance(value, bool):
        return False
    return isinstance(value, int)


def md5_hex(text):
    return hashlib.md5(text.encode()).hexdigest()


@dataclasses.dataclass(frozen=True)
class Sample:
    """One sample for the portal: a temperature, a battery level or both."""
    queued_at: float
    sensor_name: str
    temperature_c: float | None
    battery_percent: int | None


@dataclasses.dataclass(frozen=True)
class Reading:
    """Where one device data point goes: which sensor, temperature or
    battery level, and the Tuya scale of a temperature."""
    sensor_name: str
    kind: str
    scale: int


# --------------------------------------------------------------------------
# Configuration
# --------------------------------------------------------------------------

class ConfigError(Exception):
    pass


def find_config_path(explicit_path):
    if explicit_path:
        return explicit_path
    for candidate in DEFAULT_CONFIG_PATHS:
        if os.path.exists(candidate):
            return candidate
    raise ConfigError("no config file found, tried: " + ", ".join(DEFAULT_CONFIG_PATHS))


def read_json_file(path):
    try:
        with open(path, encoding="utf-8") as config_file:
            return json.load(config_file)
    except OSError as error:
        raise ConfigError(f"cannot read {path}: {error}")
    except ValueError as error:
        raise ConfigError(f"invalid JSON in {path}: {error}")


def load_config(path):
    config = read_json_file(path)
    if not isinstance(config, dict):
        raise ConfigError("the config file must contain a JSON object")

    validate_portal(config)
    validate_tuya(config)

    name_prefix = config.get("name_prefix", "")
    if not isinstance(name_prefix, str):
        raise ConfigError("'name_prefix' must be a string")

    sensors = config.get("sensors")
    if not isinstance(sensors, list) or not sensors:
        raise ConfigError("'sensors' must be a non-empty list")

    # (device id, data point code) -> Reading
    readings = {}
    # portal name -> label of the config entry that uses it
    used_names = {}
    for index, sensor in enumerate(sensors):
        normalize_sensor(sensor, f"sensors[{index}]", name_prefix, used_names, readings)
    config["readings"] = readings

    return config


def is_ssl_available():
    # On OpenWrt the 'ssl' module comes from the separate python3-openssl package.
    try:
        import ssl  # noqa: F401
    except ImportError:
        return False
    return True


def validate_portal(config):
    portal = config.get("portal")
    if not isinstance(portal, dict) or not portal.get("url"):
        raise ConfigError("'portal.url' is required")

    validate_portal_url(portal["url"])

    api_key = portal.get("api_key")
    is_valid_key = isinstance(api_key, str) and API_KEY_PATTERN.match(api_key)
    if not is_valid_key or api_key in PLACEHOLDER_VALUES:
        raise ConfigError(
            "'portal.api_key' is required: the portal's API_KEY "
            "(letters and digits only)")

    for key, default_value in PORTAL_DEFAULTS.items():
        portal.setdefault(key, default_value)
        validate_portal_number(key, portal[key])


def validate_portal_url(url):
    """The portal address: https:// (http:// only with a warning), without
    a query string of its own."""
    if not isinstance(url, str):
        raise ConfigError("'portal.url' must be a string, e.g. \"https://your-domain/\"")

    lowercase_url = url.lower()
    uses_https = lowercase_url.startswith("https://")
    uses_http = lowercase_url.startswith("http://")
    if not uses_https and not uses_http:
        raise ConfigError(f"'portal.url' must start with https:// (e.g. https://your-domain/), got {url!r}")

    for character in URL_FORBIDDEN_CHARACTERS:
        if character in url:
            raise ConfigError(f"'portal.url' must be the portal address only, without '{character}': {url!r}")

    if uses_http:
        log("warning: portal.url uses http:// - the key travels in clear text, use https://")

    if uses_https and not is_ssl_available():
        raise ConfigError(
            "'portal.url' uses https://, but Python has no 'ssl' module "
            "(OpenWrt: apk add python3-openssl)")


def validate_portal_number(key, value):
    """A portal setting must be a number (a whole number where required)
    within its allowed range."""
    minimum = PORTAL_MINIMUMS[key]
    maximum = PORTAL_MAXIMUMS.get(key)
    if key in PORTAL_INTEGER_SETTINGS:
        is_valid_type = is_plain_integer(value)
        expected = "a whole number"
    else:
        is_valid_type = is_number(value)
        expected = "a number"
    if not is_valid_type or value < minimum:
        raise ConfigError(f"'portal.{key}' must be {expected} of at least {minimum}, got {value!r}")
    if maximum is not None and value > maximum:
        raise ConfigError(f"'portal.{key}' must be at most {maximum}, got {value!r}")


def validate_tuya(config):
    """Checks the cloud project settings and fills in their defaults."""
    tuya = config.get("tuya")
    if not isinstance(tuya, dict):
        raise ConfigError("'tuya' is required: region, access_id and access_secret of the cloud project")

    access_id = tuya.get("access_id")
    is_valid_id = isinstance(access_id, str) and ACCESS_ID_PATTERN.match(access_id)
    if not is_valid_id or access_id in PLACEHOLDER_VALUES:
        raise ConfigError("'tuya.access_id' is required: the Access ID of the cloud project")

    access_secret = tuya.get("access_secret")
    is_valid_secret = isinstance(access_secret, str) and len(access_secret) >= MESSAGE_KEY_END
    if not is_valid_secret or access_secret in PLACEHOLDER_VALUES:
        raise ConfigError("'tuya.access_secret' is required: the Access Secret of the cloud project")

    tuya.setdefault("region", DEFAULT_REGION)
    region = tuya["region"]
    message_url = tuya.get("message_url") or MESSAGE_SERVICE_URLS.get(region)
    if not message_url:
        known = ", ".join(MESSAGE_SERVICE_URLS)
        raise ConfigError(f"unknown 'tuya.region' {region!r} (known: {known}), or set 'tuya.message_url'")
    if not isinstance(message_url, str) or not message_url.startswith("wss://"):
        raise ConfigError(f"'tuya.message_url' must start with wss://, got {message_url!r}")
    if not message_url.endswith("/"):
        message_url += "/"
    tuya["message_url"] = message_url

    tuya.setdefault("environment", DEFAULT_MESSAGE_ENVIRONMENT)
    if tuya["environment"] not in MESSAGE_ENVIRONMENTS:
        allowed = " or ".join(sorted(MESSAGE_ENVIRONMENTS))
        raise ConfigError(f"'tuya.environment' must be {allowed}, got {tuya['environment']!r}")

    tuya.setdefault("max_reading_age_s", DEFAULT_MAX_READING_AGE_S)
    max_age = tuya["max_reading_age_s"]
    if not is_number(max_age) or max_age <= 0:
        raise ConfigError(f"'tuya.max_reading_age_s' must be a positive number, got {max_age!r}")


def normalize_sensor(sensor, default_label, name_prefix, used_names, readings):
    """Checks one 'sensors' entry, fills in its defaults and adds its data
    points to 'readings'."""
    if not isinstance(sensor, dict):
        raise ConfigError(f"{default_label}: must be a JSON object")

    short_name = sensor.get("name")
    if not isinstance(short_name, str) or not short_name:
        raise ConfigError(f"{default_label}: 'name' is required")
    full_name = portal_sensor_name(default_label, name_prefix + short_name, used_names)
    sensor["name"] = full_name

    device_id = sensor.get("device_id")
    if not isinstance(device_id, str) or not DEVICE_ID_PATTERN.match(device_id):
        raise ConfigError(f"{full_name}: 'device_id' is required (letters and digits)")

    sensor.setdefault("temperature_code", DEFAULT_TEMPERATURE_CODE)
    temperature_code = sensor["temperature_code"]
    if not isinstance(temperature_code, str) or not DATA_POINT_CODE_PATTERN.match(temperature_code):
        raise ConfigError(f"{full_name}: 'temperature_code' must be a data point code, e.g. \"va_temperature\"")

    sensor.setdefault("scale", DEFAULT_SCALE)
    scale = sensor["scale"]
    if not is_plain_integer(scale) or scale < 0 or scale > MAX_SCALE:
        raise ConfigError(f"{full_name}: 'scale' must be an integer from 0 to {MAX_SCALE}")

    # null in the config turns battery forwarding off for this sensor.
    sensor.setdefault("battery_code", DEFAULT_BATTERY_CODE)
    battery_code = sensor["battery_code"]
    if battery_code is not None:
        if not isinstance(battery_code, str) or not DATA_POINT_CODE_PATTERN.match(battery_code):
            raise ConfigError(f"{full_name}: 'battery_code' must be a data point code, e.g. "
                              "\"battery_percentage\", or null")

    add_reading(readings, full_name, device_id, temperature_code,
                Reading(full_name, READING_KIND_TEMPERATURE, scale))
    if battery_code is not None:
        add_reading(readings, full_name, device_id, battery_code,
                    Reading(full_name, READING_KIND_BATTERY, 0))


def add_reading(readings, label, device_id, code, reading):
    key = (device_id, code)
    if key in readings:
        other = readings[key].sensor_name
        raise ConfigError(
            f"{label}: data point '{code}' of device {device_id} is already used by '{other}' "
            "(a device shared by several sensors: set \"battery_code\": null on all but one)")
    readings[key] = reading


def portal_sensor_name(label, full_name, used_names):
    """Returns full_name after checking it against the portal's naming
    rules and against names already used in this config."""
    is_too_long = len(full_name) > SENSOR_NAME_MAX_LENGTH
    if is_too_long or not SENSOR_NAME_PATTERN.match(full_name):
        raise ConfigError(
            f"{label}: invalid portal name '{full_name}' (allowed: lowercase letters "
            f"and digits, words separated by single hyphens, 1-{SENSOR_NAME_MAX_LENGTH} chars)")
    if full_name in used_names:
        raise ConfigError(f"{label}: portal name '{full_name}' already used by {used_names[full_name]}")

    used_names[full_name] = label
    return full_name


# --------------------------------------------------------------------------
# TempGrid portal
# --------------------------------------------------------------------------

class NoRedirectHandler(urllib.request.HTTPRedirectHandler):
    """Does not follow redirects: urllib then raises HTTPError with the 3xx
    status. The portal never redirects, so a 3xx means a wrong portal.url
    (e.g. http:// on a host that forces https://) - and following it would
    keep sending the key to the wrong address, silently."""

    def redirect_request(self, request, response_file, code, message, headers, new_url):
        return None


class PortalClient:
    """Sends single samples using the portal protocol (docs/protocol.md)."""

    def __init__(self, portal_config):
        self.opener = urllib.request.build_opener(NoRedirectHandler())
        self.url = portal_config["url"]
        self.api_key = portal_config["api_key"]
        self.timeout = portal_config["timeout_s"]
        self.attempts = portal_config["attempts"]
        self.retry_delay = portal_config["retry_delay_s"]

    def build_url(self, sample):
        """Parameters in the order of docs/protocol.md: k, s, then the values."""
        parameters = {
            "k": self.api_key,
            "s": sample.sensor_name,
        }
        if sample.temperature_c is not None:
            parameters["t"] = format_temperature(sample.temperature_c)
        if sample.battery_percent is not None:
            parameters["b"] = str(sample.battery_percent)
        return self.url + "?" + urllib.parse.urlencode(parameters)

    def send_sample(self, sample):
        """Returns (accepted, detail). The HTTP status decides: 2xx (OK or
        OK skipped) = accepted, 5xx = retried, 3xx and 4xx = rejected at once."""
        request_url = self.build_url(sample)

        for attempt in range(1, self.attempts + 1):
            is_last_attempt = attempt == self.attempts
            try:
                with self.opener.open(request_url, timeout=self.timeout) as response:
                    status = response.status
                    body = response.read(RESPONSE_READ_LIMIT_BYTES)
            except urllib.error.HTTPError as error:
                status = error.code
                body = error.read(RESPONSE_READ_LIMIT_BYTES)
            except Exception as error:
                # Timeout, refused connection, DNS failure: retry, and report
                # it if it does not go away.
                if is_last_attempt:
                    return False, f"no connection ({error})"
                time.sleep(self.retry_delay)
                continue

            first_line = first_line_of(body)

            if HTTP_SUCCESS_MIN <= status < HTTP_SUCCESS_LIMIT:
                return True, first_line

            # HTTP 5xx ("ERR db", "ERR setup", ...) is temporary: retry.
            if status >= HTTP_SERVER_ERROR_MIN and not is_last_attempt:
                time.sleep(self.retry_delay)
                continue

            # HTTP 3xx: wrong portal.url; retrying cannot help.
            if HTTP_REDIRECT_MIN <= status < HTTP_REDIRECT_LIMIT:
                return False, f"HTTP {status} - the portal redirects, check portal.url (https://, trailing /)"

            # HTTP 400/403 ("ERR k", "ERR s", ...): retrying cannot help.
            return False, f"HTTP {status} {first_line!r}"

        # Not reached: the loop runs at least once (attempts >= 1) and its
        # last attempt always returns.
        return False, "no attempt made"


def first_line_of(body):
    """First line of a response body, shortened for the log."""
    body_text = body.decode("utf-8", "replace").strip()
    if not body_text:
        return ""
    return body_text.splitlines()[0][:RESPONSE_LOG_LIMIT_CHARS]


class SampleSender(threading.Thread):
    """Single worker that delivers queued samples, so a slow portal
    never blocks receiving from the cloud."""

    def __init__(self, portal_client, max_queue_delay, name_width, verbose, dry_run):
        super().__init__(name="sender", daemon=True)
        self.portal = portal_client
        self.max_queue_delay = max_queue_delay
        self.name_width = name_width
        self.verbose = verbose
        self.dry_run = dry_run
        self.samples = queue.Queue(maxsize=QUEUE_SIZE)
        self.failing_sensors = set()
        # Samples refused because the queue was full. Only submit() changes
        # it, and submit() is called from the cloud thread alone.
        self.overflow_count = 0

    def submit(self, sensor_name, temperature_c, battery_percent):
        """Queues one sample. When the queue is full (the portal has been
        unreachable for a long time), the sample is dropped: it would be
        too old to send anyway. The first dropped sample is logged at once,
        the total when the queue accepts samples again."""
        sample = Sample(time.monotonic(), sensor_name, temperature_c, battery_percent)
        try:
            self.samples.put_nowait(sample)
        except queue.Full:
            if self.overflow_count == 0:
                log(f"queue full ({QUEUE_SIZE} samples, portal unreachable) - dropping new samples")
            self.overflow_count += 1
            return

        if self.overflow_count:
            log(f"queue accepts samples again, {self.overflow_count} dropped while it was full")
            self.overflow_count = 0

    def describe(self, sample):
        values = describe_values(sample.temperature_c, sample.battery_percent)
        return f"{sample.sensor_name:<{self.name_width}} {values}"

    def run(self):
        dropped_count = 0
        while True:
            sample = self.samples.get()

            waited = time.monotonic() - sample.queued_at
            if waited > self.max_queue_delay:
                dropped_count += 1
                continue
            if dropped_count:
                log(f"dropped {dropped_count} late samples (portal was unreachable)")
                dropped_count = 0

            if self.dry_run:
                log(f"dry-run {self.describe(sample)}")
                continue

            accepted, detail = self.portal.send_sample(sample)
            if accepted:
                recovered = sample.sensor_name in self.failing_sensors
                if self.verbose or recovered:
                    log(f"sent    {self.describe(sample)}  {detail}")
                self.failing_sensors.discard(sample.sensor_name)
            else:
                log(f"FAILED  {self.describe(sample)}  {detail}")
                self.failing_sensors.add(sample.sensor_name)


# --------------------------------------------------------------------------
# Tuya Message Service
# --------------------------------------------------------------------------

class MessageError(Exception):
    pass


def message_service_password(access_id, access_secret):
    """The Message Service login password, derived from the project keys
    the same way as in Tuya's own SDK; the secret itself is never sent."""
    digest = md5_hex(access_id + md5_hex(access_secret))
    return digest[PASSWORD_DIGEST_START:PASSWORD_DIGEST_END]


def message_service_topic_url(tuya_config):
    """WebSocket address of the project's message topic (failover
    subscription: when two clients connect, only one gets the messages)."""
    access_id = tuya_config["access_id"]
    environment = tuya_config["environment"]
    return (f"{tuya_config['message_url']}ws/v2/consumer/persistent/"
            f"{access_id}/out/{environment}/{access_id}-sub"
            "?ackTimeoutMillis=3000&subscriptionType=Failover")


def message_service_headers(tuya_config):
    password = message_service_password(tuya_config["access_id"], tuya_config["access_secret"])
    return [
        f"username: {tuya_config['access_id']}",
        f"password: {password}",
    ]


def decrypt_message_data(encrypted_base64, access_secret, uses_gcm):
    """Decrypts the 'data' field of a message with the key derived from the
    Access Secret: AES-GCM (current format) or AES-ECB (older format)."""
    key = access_secret[MESSAGE_KEY_START:MESSAGE_KEY_END].encode()
    encrypted = base64.b64decode(encrypted_base64)
    if uses_gcm:
        nonce = encrypted[:AES_GCM_NONCE_BYTES]
        ciphertext = encrypted[AES_GCM_NONCE_BYTES:-AES_GCM_TAG_BYTES]
        tag = encrypted[-AES_GCM_TAG_BYTES:]
        cipher = AES.new(key, AES.MODE_GCM, nonce=nonce)
        # Raises ValueError when the tag does not match (wrong key, damage).
        return cipher.decrypt_and_verify(ciphertext, tag).decode()

    padded = AES.new(key, AES.MODE_ECB).decrypt(encrypted)
    padding_length = padded[-1]
    if 1 <= padding_length <= AES_BLOCK_BYTES:
        padded = padded[:-padding_length]
    return padded.decode()


def is_gcm_message(message, payload):
    """Whether a message uses AES-GCM, by its encryption model or version."""
    properties = message.get("properties") or {}
    encryption_model = properties.get("em") or payload.get("encryptModel") or ""
    if "gcm" in encryption_model.lower():
        return True
    return payload.get("encryptVersion") == "v2"


def decode_message(message, access_secret):
    """Returns the decrypted content of one Message Service message as a dict."""
    try:
        payload = json.loads(base64.b64decode(message["payload"]).decode())
        encrypted_data = payload["data"]
    except (KeyError, ValueError, TypeError) as error:
        raise MessageError(f"unexpected message format ({error})")

    uses_gcm = is_gcm_message(message, payload)
    try:
        text = decrypt_message_data(encrypted_data, access_secret, uses_gcm)
    except Exception:
        # An unannounced format change: try the other algorithm once.
        try:
            text = decrypt_message_data(encrypted_data, access_secret, not uses_gcm)
        except Exception as error:
            raise MessageError(f"cannot decrypt the message ({type(error).__name__})")

    try:
        content = json.loads(text)
    except ValueError as error:
        raise MessageError(f"decrypted message is not JSON ({error})")
    if not isinstance(content, dict):
        raise MessageError("decrypted message is not a JSON object")
    return content


def timestamp_in_milliseconds(value):
    """Tuya timestamp in milliseconds, or None when the item has none."""
    if not is_number(value) or value <= 0:
        return None
    if value < SMALLEST_MILLISECOND_TIMESTAMP:
        return int(value * MILLISECONDS_PER_SECOND)
    return int(value)


class CloudListener(threading.Thread):
    """Keeps a persistent connection to the Tuya Message Service and turns
    the devices' status reports into samples."""

    def __init__(self, config, sender, verbose):
        super().__init__(name="cloud", daemon=True)
        self.tuya = config["tuya"]
        self.readings = config["readings"]
        self.configured_devices = {device_id for device_id, _ in self.readings}
        self.max_reading_age_ms = self.tuya["max_reading_age_s"] * MILLISECONDS_PER_SECOND
        self.sender = sender
        self.verbose = verbose
        # (device id, code) -> timestamp of the last forwarded value
        self.last_timestamps = {}
        self.reported_unknown = set()
        self.reported_message_types = set()
        self.reconnect_delay = RECONNECT_DELAY_MIN_S

    def run(self):
        # WebSocketApp has no timeout setting of its own; it uses this default.
        websocket.setdefaulttimeout(CONNECT_TIMEOUT_S)
        while True:
            connection = websocket.WebSocketApp(
                message_service_topic_url(self.tuya),
                header=message_service_headers(self.tuya),
                on_open=self.on_open,
                on_message=self.on_message,
                on_error=self.on_error,
                on_close=self.on_close,
            )
            connection.run_forever(ping_interval=PING_INTERVAL_S, ping_timeout=PING_TIMEOUT_S)

            delay = self.reconnect_delay
            log(f"cloud: reconnecting in {delay} s")
            time.sleep(delay)
            # Back off, so that wrong keys or an expired plan do not make the
            # collector hammer the cloud with login attempts.
            self.reconnect_delay = min(delay * 2, RECONNECT_DELAY_MAX_S)

    def on_open(self, connection):
        log(f"cloud: connected to {self.tuya['message_url']} (topic {self.tuya['environment']})")
        self.reconnect_delay = RECONNECT_DELAY_MIN_S

    def on_error(self, connection, error):
        log(f"cloud: connection error: {describe_connection_error(error)}")

    def on_close(self, connection, status_code, reason):
        details = " ".join(str(part) for part in (status_code, reason) if part)
        log(f"cloud: disconnected {details}".rstrip())

    def on_message(self, connection, text):
        try:
            message = json.loads(text)
        except ValueError:
            log("cloud: received a frame that is not JSON - ignored")
            return

        message_id = message.get("messageId")
        try:
            content = decode_message(message, self.tuya["access_secret"])
            self.handle_content(content)
        except MessageError as error:
            log(f"cloud: message not processed: {error}")
        finally:
            # Acknowledge every message, processed or not: an unacknowledged
            # message is delivered again and again.
            if message_id:
                connection.send(json.dumps({"messageId": message_id}))

    def handle_content(self, content):
        device_id = content.get("devId")
        status_items = content.get("status")
        if not device_id or not isinstance(status_items, list):
            self.report_other_message(content)
            return

        if self.verbose:
            values = {item.get("code"): item.get("value") for item in status_items if isinstance(item, dict)}
            log(f"cloud: reading {device_id} {values}")

        if device_id not in self.configured_devices:
            self.report_unknown_device(device_id, status_items)
            return

        self.handle_status_items(device_id, status_items)

    def handle_status_items(self, device_id, status_items):
        # sensor name -> {"temperature": value, "battery": value}
        values_by_sensor = {}
        now_ms = int(time.time() * MILLISECONDS_PER_SECOND)

        for item in status_items:
            if not isinstance(item, dict):
                continue
            code = item.get("code")
            reading = self.readings.get((device_id, code))
            if reading is None:
                # A data point that is not forwarded, e.g. humidity.
                continue

            raw_value = item.get("value")
            if not is_number(raw_value):
                continue

            if not self.is_fresh(device_id, code, reading, item.get("t"), now_ms):
                continue

            if reading.kind == READING_KIND_TEMPERATURE:
                value = raw_value / 10 ** reading.scale
            else:
                value = clamp_battery_percent(raw_value)
            values_by_sensor.setdefault(reading.sensor_name, {})[reading.kind] = value

        # A temperature and a battery level of one report go in one sample.
        for sensor_name, values in values_by_sensor.items():
            self.sender.submit(
                sensor_name,
                values.get(READING_KIND_TEMPERATURE),
                values.get(READING_KIND_BATTERY),
            )

    def is_fresh(self, device_id, code, reading, raw_timestamp, now_ms):
        """False for a value already forwarded (a repeated delivery) and for
        a value older than max_reading_age_s (kept by the cloud during an
        outage); the portal would store it with a wrong time."""
        timestamp_ms = timestamp_in_milliseconds(raw_timestamp)
        if timestamp_ms is None:
            return True

        key = (device_id, code)
        if timestamp_ms <= self.last_timestamps.get(key, 0):
            return False
        self.last_timestamps[key] = timestamp_ms

        age_ms = now_ms - timestamp_ms
        if age_ms > self.max_reading_age_ms:
            age_s = age_ms // MILLISECONDS_PER_SECOND
            log(f"{reading.sensor_name}: dropped a {reading.kind} reported {age_s} s ago (too old)")
            return False
        return True

    def report_other_message(self, content):
        """A message that is not a status report: online/offline notices,
        device renames and similar events. Each type is logged once, so a
        message format that the collector does not read is noticed even
        without -v; with -v every such message is logged."""
        if self.verbose:
            text = json.dumps(content, ensure_ascii=False)[:MESSAGE_LOG_LIMIT_CHARS]
            log(f"cloud: other message {text}")

        message_type = describe_message_type(content)
        if message_type in self.reported_message_types:
            return
        self.reported_message_types.add(message_type)
        log(f"cloud: messages of type {message_type} carry no readings - ignored (logged once per type)")

    def report_unknown_device(self, device_id, status_items):
        """Logs the first report of each device that is not in the config;
        this is how its id and data point codes are found."""
        if device_id in self.reported_unknown:
            return
        self.reported_unknown.add(device_id)
        codes = []
        for item in status_items:
            if isinstance(item, dict):
                codes.append(f"{item.get('code')}={item.get('value')!r}")
        log(f"cloud: unknown device {device_id} ({', '.join(codes)}) - add it to 'sensors' to forward it")


def describe_message_type(content):
    """Short name of a message type for the log: its bizCode, e.g. 'online',
    or the list of its fields when it has none."""
    message_type = content.get(MESSAGE_TYPE_FIELD)
    if isinstance(message_type, str) and message_type:
        return f"'{message_type}'"
    field_names = ",".join(sorted(str(name) for name in content))
    return f"without {MESSAGE_TYPE_FIELD} (fields: {field_names})"


def describe_connection_error(error):
    """Log text of a WebSocket error, with a hint for the usual causes. A
    refused login is shortened to its HTTP status (the library's own text
    holds all response headers). Other errors, e.g. a connection closed by
    the cloud, keep their own text: websocket-client also puts the WebSocket
    close code (1000, 1006, ...) into 'status_code' of those."""
    is_refused_login = isinstance(error, websocket.WebSocketBadStatusException)
    if not is_refused_login:
        text = str(error) or type(error).__name__
        return text.splitlines()[0]
    status_code = error.status_code
    hint = LOGIN_ERROR_HINTS.get(status_code, "")
    return f"login refused, HTTP {status_code}{hint}"


def check_message_service(config):
    """Logs in to the Message Service once. Exit code 0 when it worked."""
    tuya = config["tuya"]
    try:
        connection = websocket.create_connection(
            message_service_topic_url(tuya),
            header=message_service_headers(tuya),
            timeout=CONNECT_TIMEOUT_S,
        )
    except Exception as error:
        print(f"FAIL  {tuya['message_url']} (topic {tuya['environment']}): "
              f"{describe_connection_error(error)}")
        return 1
    connection.close()
    print(f"OK    {tuya['message_url']} (topic {tuya['environment']}): logged in")
    return 0


# --------------------------------------------------------------------------
# Entry point
# --------------------------------------------------------------------------

def parse_arguments():
    parser = argparse.ArgumentParser(
        description="TempGrid collector for Tuya devices (Tuya cloud Message Service).")
    parser.add_argument("-c", "--config",
                        help="config file (default: /etc/tempgrid/tuya-cloud.json, "
                             "then config.local.json next to this script)")
    parser.add_argument("-v", "--verbose", action="store_true",
                        help="log every report received and every sent sample")
    parser.add_argument("--dry-run", action="store_true",
                        help="receive reports but do not send anything to the portal")
    parser.add_argument("--check", action="store_true",
                        help="log in to the Message Service once and exit")
    parser.add_argument("--version", action="version", version=VERSION)
    return parser.parse_args()


def check_python_version():
    if sys.version_info < MINIMUM_PYTHON_VERSION:
        required = ".".join(str(part) for part in MINIMUM_PYTHON_VERSION)
        current = f"{sys.version_info.major}.{sys.version_info.minor}"
        sys.exit(f"Python {required} or newer is required, this is Python {current}.")


def check_modules():
    missing = []
    if websocket is None or not hasattr(websocket, "WebSocketApp"):
        missing.append("websocket-client")
    if AES is None:
        missing.append("pycryptodomex")
    if missing:
        sys.exit(f"Python modules missing: {', '.join(missing)} (see README.md).")


def watch_threads(threads):
    """Returns only when one of the threads has stopped. They never stop by
    themselves, so that means an unexpected error (its traceback is already
    in the log)."""
    while True:
        time.sleep(WATCHDOG_INTERVAL_S)
        for thread in threads:
            if not thread.is_alive():
                return thread


def main():
    arguments = parse_arguments()
    check_python_version()
    check_modules()

    try:
        config_path = find_config_path(arguments.config)
        config = load_config(config_path)
    except ConfigError as error:
        sys.exit(f"Configuration error: {error}")

    if arguments.check:
        sys.exit(check_message_service(config))

    all_names = [sensor["name"] for sensor in config["sensors"]]
    device_count = len({sensor["device_id"] for sensor in config["sensors"]})

    portal_config = config["portal"]
    sender = SampleSender(
        PortalClient(portal_config),
        portal_config["max_queue_delay_s"],
        max(len(name) for name in all_names),
        arguments.verbose,
        arguments.dry_run,
    )

    mode = ", dry-run" if arguments.dry_run else ""
    log(f"start ({VERSION}{mode}): config {config_path}, {device_count} device(s), "
        f"{len(all_names)} sensor(s), portal {portal_config['url']}")

    threads = [sender, CloudListener(config, sender, arguments.verbose)]
    for thread in threads:
        thread.start()

    try:
        stopped_thread = watch_threads(threads)
    except KeyboardInterrupt:
        log("stopped")
        return

    # Exit with an error, so that procd / systemd starts the collector again.
    log(f"thread '{stopped_thread.name}' stopped unexpectedly - exiting")
    sys.exit(1)


if __name__ == "__main__":
    main()
