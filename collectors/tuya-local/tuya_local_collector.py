#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
# SPDX-License-Identifier: AGPL-3.0-only
"""TempGrid collector: Tuya gateways on the local network -> TempGrid portal.

The collector keeps one persistent TCP connection (Tuya local protocol,
port 6668) to every configured gateway, e.g. a Wi-Fi weather station with
wireless 433 MHz sensors. Each sensor is a sub-device identified by a short
"cid"; every time a sensor transmits, the gateway pushes the new values to
connected clients. Each pushed temperature and battery level is forwarded
to the TempGrid portal as one HTTP sample, immediately and without filtering.
The gateway pushes them in separate messages, so a battery level (rare: the
sensors report it mostly when it changes) goes in a request of its own.

Tuya Wi-Fi devices without a gateway (e.g. battery thermometers) are not
supported: they wake up, report to the Tuya cloud and sleep again, so there
is no local connection to keep. The tuya-cloud collector handles them.

Design rules (see docs/DESIGN.md for the reasoning):
  * push-only: values cached by the gateway are never re-sent, so a sensor
    that stops transmitting shows up on the portal as missing data;
  * every reading is sent, duplicates included (the portal rate-limits);
  * samples that waited in the queue longer than max_queue_delay_s are
    dropped, because the portal timestamps samples on arrival;
  * one connection per gateway - Tuya devices accept very few local
    clients, so nothing else should talk to the gateway at the same time;
  * a connection that brings no message for NO_RESPONSE_LIMIT_S, not even
    the answer to a heartbeat, is taken as dead and opened again;
  * if a worker thread dies, the whole process exits, so that procd or
    systemd starts it again instead of it running without sending.

Usage:
  tuya_local_collector.py [--config FILE] [-v]   run continuously
  tuya_local_collector.py --check                test gateway connections
  tuya_local_collector.py --dry-run -v           print readings, send nothing
"""
import argparse
import contextlib
import dataclasses
import io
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

# tinytuya prints a warning to stdout at import when the 'requests' library
# is missing. requests serves only tinytuya's cloud functions, which this
# collector does not use, and it is deliberately not installed - so that
# warning would only fill the log at every start. Any other output of the
# import is passed on.
TINYTUYA_REQUESTS_WARNING_MARKERS = ("requests", "tinytuya/issues/377")


def import_tinytuya():
    """Imports tinytuya without its harmless warning about 'requests'.
    Returns the module, or None when it is not installed."""
    import_output = io.StringIO()
    try:
        with contextlib.redirect_stdout(import_output):
            import tinytuya as tinytuya_module
    except ImportError:
        tinytuya_module = None

    for line in import_output.getvalue().splitlines():
        is_requests_warning = any(marker in line for marker in TINYTUYA_REQUESTS_WARNING_MARKERS)
        if not is_requests_warning:
            print(line, file=sys.stderr)
    return tinytuya_module


tinytuya = import_tinytuya()

# Release of TempGrid (one version for the whole repository, see CHANGELOG.md).
VERSION = "1.0.0"

MINIMUM_PYTHON_VERSION = (3, 13)

SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
DEFAULT_CONFIG_PATHS = [
    "/etc/tempgrid/tuya-local.json",
    os.path.join(SCRIPT_DIR, "config.local.json"),
]

# Sensor names accepted by the portal (docs/protocol.md): lowercase letters
# and digits, words separated by single hyphens, 1-40 characters.
SENSOR_NAME_PATTERN = re.compile(r"^[a-z0-9]+(-[a-z0-9]+)*$")
SENSOR_NAME_MAX_LENGTH = 40

# Portal API key (docs/protocol.md): letters and digits only.
API_KEY_PATTERN = re.compile(r"^[A-Za-z0-9]+$")

# Tuya data point ids are small integers, written as strings in messages.
DATA_POINT_PATTERN = re.compile(r"^[0-9]+$")

# Key used in the "sensors" map for the sensor built into the gateway itself
# (its messages carry no "cid").
GATEWAY_SELF_KEY = "self"

# Placeholder of config.example.json; the collector refuses to start with it.
LOCAL_KEY_PLACEHOLDER = "REPLACE_WITH_LOCAL_KEY"

# Weather station gateways report temperature in DP 1 as an integer in
# 0.1 degC, i.e. Tuya scale 1 (value / 10^1). Other gateway models can set
# their own data point and scale in the config.
DEFAULT_TEMPERATURE_DP = "1"
# Their sub-device sensors report the battery level in DP 4, already in percent.
DEFAULT_BATTERY_DP = "4"
DEFAULT_SCALE = 1
MAX_SCALE = 3
DEFAULT_PROTOCOL_VERSION = 3.5
# Tuya local protocol versions that tinytuya speaks.
SUPPORTED_PROTOCOL_VERSIONS = (3.1, 3.2, 3.3, 3.4, 3.5)

# Temperatures are sent with at most this many decimal places.
TEMPERATURE_DECIMALS = 2

# The portal accepts the battery level as a whole number of percent in this
# range and rejects anything else, so the collector clamps it.
BATTERY_MIN_PERCENT = 0
BATTERY_MAX_PERCENT = 100

# tinytuya error code for a single malformed message ("Invalid JSON").
TINYTUYA_ERR_INVALID_JSON = "900"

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

# Reconnecting after an error of a reachable gateway: the delay doubles
# from MIN to MAX, because rapid reconnects can hang a station.
RECONNECT_DELAY_MIN_S = 30
RECONNECT_DELAY_MAX_S = 300
# A gateway that cannot be reached at all (switched off, out of Wi-Fi range)
# is tried again at this fixed interval: a failed TCP connection costs it
# nothing, and the collector reconnects soon after the gateway is back.
UNREACHABLE_RETRY_DELAY_S = 30
# tinytuya error codes meaning that the gateway could not be reached:
# 901 "Unable to Connect" and 905 "Device Unreachable".
TINYTUYA_UNREACHABLE_ERRORS = {"901", "905"}
# A connection that brings no message at all for this long - not even the
# answer to a heartbeat - is taken as dead. Without this check a gateway
# that was switched off is noticed only when TCP gives up, after ~15 min.
NO_RESPONSE_LIMIT_S = 60
# Durations in the log are given in seconds below this, in minutes above.
DURATION_IN_MINUTES_FROM_S = 120
SECONDS_PER_MINUTE = 60
QUEUE_SIZE = 1000

# How often the main thread checks that the worker threads are still alive.
WATCHDOG_INTERVAL_S = 30


_log_lock = threading.Lock()


def log(message):
    """One log line, without a time of its own: procd (logread) and
    journald add the time to every line."""
    # Several threads log at once; keep every line whole.
    with _log_lock:
        print(message, flush=True)


def format_duration(seconds):
    """A duration for the log: '45 s', or '12 min' from 2 minutes on."""
    if seconds < DURATION_IN_MINUTES_FROM_S:
        return f"{round(seconds)} s"
    return f"{round(seconds / SECONDS_PER_MINUTE)} min"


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


@dataclasses.dataclass(frozen=True)
class Sample:
    """One sample for the portal: a temperature, a battery level or both."""
    queued_at: float
    sensor_name: str
    temperature_c: float | None
    battery_percent: int | None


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

    default_prefix = config.get("name_prefix", "")
    if not isinstance(default_prefix, str):
        raise ConfigError("'name_prefix' must be a string")

    gateways = config.get("gateways")
    if not isinstance(gateways, list) or not gateways:
        raise ConfigError("'gateways' must be a non-empty list")

    # portal name -> label of the gateway that uses it
    used_names = {}
    # gateway labels used in the log, which must tell the gateways apart
    used_labels = set()
    for index, gateway in enumerate(gateways):
        normalize_gateway(gateway, f"gateway[{index}]", default_prefix, used_names)
        label = gateway["name"]
        if label in used_labels:
            raise ConfigError(f"{label}: gateway name already used by another gateway")
        used_labels.add(label)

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
    if not isinstance(api_key, str) or not API_KEY_PATTERN.match(api_key):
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


def normalize_gateway(gateway, default_label, default_prefix, used_names):
    """Checks one gateway entry and fills in its defaults."""
    if not isinstance(gateway, dict):
        raise ConfigError(f"{default_label}: must be a JSON object")

    label = gateway.get("name", default_label)
    if not isinstance(label, str) or not label.strip():
        raise ConfigError(f"{default_label}: 'name' must be a non-empty string")
    label = label.strip()
    gateway["name"] = label
    for required_key in ("device_id", "address", "local_key"):
        if not gateway.get(required_key):
            raise ConfigError(f"{label}: '{required_key}' is required")
    if gateway["local_key"] == LOCAL_KEY_PLACEHOLDER:
        raise ConfigError(f"{label}: 'local_key' is required (see README.md, Getting the gateway keys)")
    gateway.setdefault("version", DEFAULT_PROTOCOL_VERSION)
    version = gateway["version"]
    if not is_number(version) or version not in SUPPORTED_PROTOCOL_VERSIONS:
        supported = ", ".join(str(number) for number in SUPPORTED_PROTOCOL_VERSIONS)
        raise ConfigError(f"{label}: 'version' must be one of {supported} (see 'tinytuya scan'), got {version!r}")

    gateway.setdefault("name_prefix", default_prefix)
    if not isinstance(gateway["name_prefix"], str):
        raise ConfigError(f"{label}: 'name_prefix' must be a string")

    gateway.setdefault("temperature_dp", DEFAULT_TEMPERATURE_DP)
    temperature_dp = str(gateway["temperature_dp"])
    if not DATA_POINT_PATTERN.match(temperature_dp):
        raise ConfigError(f"{label}: 'temperature_dp' must be a number, e.g. \"1\"")
    gateway["temperature_dp"] = temperature_dp

    # null in the config turns battery forwarding off for this gateway.
    gateway.setdefault("battery_dp", DEFAULT_BATTERY_DP)
    if gateway["battery_dp"] is not None:
        battery_dp = str(gateway["battery_dp"])
        if not DATA_POINT_PATTERN.match(battery_dp):
            raise ConfigError(f"{label}: 'battery_dp' must be a number, e.g. \"4\", or null")
        gateway["battery_dp"] = battery_dp

    gateway.setdefault("scale", DEFAULT_SCALE)
    scale = gateway["scale"]
    if not is_plain_integer(scale) or scale < 0 or scale > MAX_SCALE:
        raise ConfigError(f"{label}: 'scale' must be an integer from 0 to {MAX_SCALE}")

    sensors = gateway.get("sensors")
    if not isinstance(sensors, dict) or not sensors:
        raise ConfigError(f"{label}: 'sensors' must be a non-empty object (cid -> name)")

    # cid (None = the gateway's own sensor) -> portal name
    normalized_sensors = {}
    for cid, short_name in sensors.items():
        full_name = portal_sensor_name(gateway, short_name, used_names)
        if cid == GATEWAY_SELF_KEY:
            normalized_sensors[None] = full_name
        else:
            normalized_sensors[cid.upper()] = full_name
    gateway["sensors"] = normalized_sensors


def portal_sensor_name(gateway, short_name, used_names):
    """Returns prefix + short_name after checking it against the portal's
    naming rules and against names already used in this config."""
    label = gateway["name"]
    if not isinstance(short_name, str):
        raise ConfigError(f"{label}: sensor names must be strings, got {short_name!r}")

    full_name = gateway["name_prefix"] + short_name
    is_too_long = len(full_name) > SENSOR_NAME_MAX_LENGTH
    if is_too_long or not SENSOR_NAME_PATTERN.match(full_name):
        raise ConfigError(
            f"{label}: invalid portal name '{full_name}' (allowed: lowercase letters "
            f"and digits, words separated by single hyphens, 1-{SENSOR_NAME_MAX_LENGTH} chars)")
    if full_name in used_names:
        raise ConfigError(
            f"{label}: portal name '{full_name}' already used by {used_names[full_name]}")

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
                # Timeout, refused connection, DNS failure, missing codec on a
                # minimal Python: retry, and report it if it does not go away.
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
    never blocks reading from the gateways."""

    def __init__(self, portal_client, max_queue_delay, name_width, verbose, dry_run):
        super().__init__(name="sender", daemon=True)
        self.portal = portal_client
        self.max_queue_delay = max_queue_delay
        self.name_width = name_width
        self.verbose = verbose
        self.dry_run = dry_run
        self.samples = queue.Queue(maxsize=QUEUE_SIZE)
        self.failing_sensors = set()

    def submit(self, sensor_name, temperature_c, battery_percent):
        sample = Sample(time.monotonic(), sensor_name, temperature_c, battery_percent)
        try:
            self.samples.put_nowait(sample)
        except queue.Full:
            # The portal has been unreachable for a long time; these samples
            # would be too old to send anyway.
            pass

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
# Tuya gateway
# --------------------------------------------------------------------------

class GatewayUnreachable(Exception):
    """The gateway could not be reached: switched off, out of Wi-Fi range
    or at another address."""


def raise_tinytuya_error(response):
    """Raises the error of a tinytuya error response ({'Err': ..., 'Error': ...}):
    GatewayUnreachable when the gateway could not be reached, otherwise
    ConnectionError."""
    error_code = str(response.get("Err"))
    error_text = response.get("Error") or f"tinytuya error {error_code}"
    if error_code in TINYTUYA_UNREACHABLE_ERRORS:
        raise GatewayUnreachable(error_text)
    raise ConnectionError(error_text)


def received_any_message(device):
    """Whether the last receive() got any message from the gateway.

    receive() returns None both after a timeout and after the empty answer
    to a heartbeat; only tinytuya's raw_recv (the raw messages of its last
    exchange) tells them apart. If a tinytuya version lacks it, the check is
    skipped (True), so that a working connection is never dropped."""
    raw_messages = getattr(device, "raw_recv", None)
    if raw_messages is None:
        return True
    return len(raw_messages) > 0


def open_gateway(gateway_config):
    return tinytuya.Device(
        gateway_config["device_id"],
        gateway_config["address"],
        gateway_config["local_key"],
        version=gateway_config["version"],
        persist=True,
    )


class GatewayListener(threading.Thread):
    """Keeps a persistent connection to one gateway and turns its push
    messages into samples."""

    def __init__(self, gateway_config, sender, verbose):
        super().__init__(name=gateway_config["name"], daemon=True)
        self.config = gateway_config
        self.label = gateway_config["name"]
        self.sensors = gateway_config["sensors"]
        self.temperature_dp = gateway_config["temperature_dp"]
        self.battery_dp = gateway_config["battery_dp"]
        self.divisor = 10 ** gateway_config["scale"]
        self.sender = sender
        self.verbose = verbose
        self.reported_unknown = set()
        self.reconnect_delay = RECONNECT_DELAY_MIN_S
        # Connection state, so that only its changes are logged.
        self.connected = False
        # Since when the gateway has had no connection (monotonic time);
        # None while connected and before the first connection attempt.
        self.disconnected_since = None
        # Failed connection attempts since the connection was lost.
        self.failed_attempts = 0
        # The last logged connection error: the same error repeated is
        # logged again only with -v.
        self.last_logged_error = None

    def run(self):
        while True:
            try:
                self.listen()
            except GatewayUnreachable as error:
                delay = UNREACHABLE_RETRY_DELAY_S
                self.report_connection_error(error, delay)
            except Exception as error:
                delay = self.reconnect_delay
                self.report_connection_error(error, delay)
                # Back off: a struggling gateway recovers better when it is
                # not hammered with new connection attempts.
                self.reconnect_delay = min(delay * 2, RECONNECT_DELAY_MAX_S)
            time.sleep(delay)

    def report_connection_error(self, error, delay):
        """Logs a lost connection always, a failed connection attempt only
        when its error differs from the previous one (every one with -v)."""
        error_text = str(error)
        if self.connected:
            self.connected = False
            self.disconnected_since = time.monotonic()
            self.last_logged_error = error_text
            log(f"{self.label}: disconnected ({error_text}), retry in {delay} s")
            return
        if self.disconnected_since is None:
            self.disconnected_since = time.monotonic()
        self.failed_attempts += 1
        if error_text == self.last_logged_error and not self.verbose:
            return
        self.last_logged_error = error_text
        log(f"{self.label}: cannot connect ({error_text}), retry in {delay} s")

    def report_connected(self):
        message = f"{self.label}: connected to {self.config['address']}"
        # The time without a connection is worth a mention only when the
        # gateway could not be reached for a while, not after a reconnect
        # that succeeded at once.
        if self.failed_attempts > 0:
            downtime_s = time.monotonic() - self.disconnected_since
            message += f" (after {format_duration(downtime_s)} without a connection)"
        log(message)
        self.connected = True
        self.disconnected_since = None
        self.failed_attempts = 0
        self.last_logged_error = None
        self.reconnect_delay = RECONNECT_DELAY_MIN_S

    def listen(self):
        device = open_gateway(self.config)
        try:
            self.receive_messages(device)
        finally:
            # The gateway accepts very few local clients: free the old
            # connection before a new one is opened.
            device.close()

    def receive_messages(self, device):
        # The status call only verifies the connection. Its values are cached
        # by the gateway and are intentionally NOT forwarded as samples.
        status = device.status()
        if status and "Error" in status:
            raise_tinytuya_error(status)
        if not status or "dps" not in status:
            raise ConnectionError(f"no valid status: {status}")
        self.report_connected()

        # After a network error tinytuya silently opens a new socket. The
        # collector notices that and reconnects itself, so that every lost
        # connection shows in the log.
        connection_socket = getattr(device, "socket", None)
        last_message_time = time.monotonic()
        while True:
            message = device.receive()
            if message:
                self.handle_message(message)
            if getattr(device, "socket", None) is not connection_socket:
                raise ConnectionError("connection lost")
            now = time.monotonic()
            if received_any_message(device):
                last_message_time = now
            elif now - last_message_time >= NO_RESPONSE_LIMIT_S:
                raise ConnectionError(f"no response for {NO_RESPONSE_LIMIT_S} s")
            if not message:
                device.heartbeat()

    def handle_message(self, message):
        if "Error" in message:
            if str(message.get("Err")) == TINYTUYA_ERR_INVALID_JSON:
                # A single malformed message is not a broken connection.
                return
            raise_tinytuya_error(message)

        data = message.get("data") or {}
        data_points = data.get("dps") or message.get("dps")
        if data_points:
            self.handle_data_points(data.get("cid"), data_points)

    def handle_data_points(self, cid, data_points):
        if cid is not None:
            cid = cid.upper()
        shown_cid = cid or GATEWAY_SELF_KEY

        if self.verbose:
            log(f"{self.label}: reading {shown_cid} {data_points}")

        temperature_c = self.read_temperature(data_points)
        battery_percent = self.read_battery(data_points)
        if temperature_c is None and battery_percent is None:
            # Humidity only - the portal does not accept it.
            return

        sensor_name = self.sensors.get(cid)
        if sensor_name is None:
            if cid not in self.reported_unknown:
                self.reported_unknown.add(cid)
                values = describe_values(temperature_c, battery_percent)
                log(f"{self.label}: unknown sensor cid={shown_cid} ({values}) "
                    "- add it to 'sensors' to forward it")
            return

        self.sender.submit(sensor_name, temperature_c, battery_percent)

    def read_temperature(self, data_points):
        """Temperature in degC from the configured data point, or None."""
        if self.temperature_dp not in data_points:
            return None
        raw_value = data_points[self.temperature_dp]
        if not is_number(raw_value):
            return None
        return raw_value / self.divisor

    def read_battery(self, data_points):
        """Battery level in whole percent, clamped to 0-100, or None."""
        if self.battery_dp is None or self.battery_dp not in data_points:
            return None
        raw_value = data_points[self.battery_dp]
        if not is_number(raw_value):
            return None
        return clamp_battery_percent(raw_value)


def check_gateways(config):
    """Connects to every gateway once and prints its status. Exit code 0
    only if all gateways answered."""
    all_ok = True
    for gateway in config["gateways"]:
        label = f"{gateway['name']} ({gateway['address']})"
        try:
            device = open_gateway(gateway)
            try:
                status = device.status()
            finally:
                device.close()
        except Exception as error:
            status = {"Error": str(error)}
        if status and "dps" in status:
            print(f"OK    {label}: {status['dps']}")
        else:
            all_ok = False
            print(f"FAIL  {label}: {status}")
    return 0 if all_ok else 1


# --------------------------------------------------------------------------
# Entry point
# --------------------------------------------------------------------------

def parse_arguments():
    parser = argparse.ArgumentParser(
        description="TempGrid collector for Tuya gateways (local LAN API).")
    parser.add_argument("-c", "--config",
                        help="config file (default: /etc/tempgrid/tuya-local.json, "
                             "then config.local.json next to this script)")
    parser.add_argument("-v", "--verbose", action="store_true",
                        help="log every reading and every sent sample")
    parser.add_argument("--dry-run", action="store_true",
                        help="read the gateways but do not send anything to the portal")
    parser.add_argument("--check", action="store_true",
                        help="connect to every gateway once, print status and exit")
    parser.add_argument("--version", action="version", version=VERSION)
    return parser.parse_args()


def check_python_version():
    if sys.version_info < MINIMUM_PYTHON_VERSION:
        required = ".".join(str(part) for part in MINIMUM_PYTHON_VERSION)
        current = f"{sys.version_info.major}.{sys.version_info.minor}"
        sys.exit(f"Python {required} or newer is required, this is Python {current}.")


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

    if tinytuya is None:
        sys.exit("Python module 'tinytuya' is not installed (see README.md).")

    try:
        config_path = find_config_path(arguments.config)
        config = load_config(config_path)
    except ConfigError as error:
        sys.exit(f"Configuration error: {error}")

    if arguments.check:
        sys.exit(check_gateways(config))

    all_names = []
    for gateway in config["gateways"]:
        all_names.extend(gateway["sensors"].values())

    portal_config = config["portal"]
    sender = SampleSender(
        PortalClient(portal_config),
        portal_config["max_queue_delay_s"],
        max(len(name) for name in all_names),
        arguments.verbose,
        arguments.dry_run,
    )

    gateway_count = len(config["gateways"])
    mode = ", dry-run" if arguments.dry_run else ""
    log(f"start ({VERSION}{mode}): config {config_path}, {gateway_count} gateway(s), "
        f"{len(all_names)} sensor(s), portal {portal_config['url']}")

    threads = [sender]
    for gateway in config["gateways"]:
        threads.append(GatewayListener(gateway, sender, arguments.verbose))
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
