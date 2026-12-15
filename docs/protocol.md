# TempGrid – sample protocol

> Before version 1.0.0 this protocol may change without backward compatibility.

## Overview

A new sample is sent with a single HTTP request to the server's home page, with parameters `k` (key), `s` (sensor name) and the values: `t` (temperature), `b` (battery level) or both. The server stores the sample with its own receive time and replies with the short text `OK`.

| Item | Value |
| --- | --- |
| Address | `https://your-domain/` (home page, same address as the charts) |
| Method | `GET` or `POST` |
| Parameter encoding | query string (`?k=<api-key>&s=<sensor-name>&t=<temperature °C>&b=<battery %>`) or `application/x-www-form-urlencoded` form in the POST body |
| Response | `text/plain; charset=utf-8`, a single line ending with `\n` |
| One sample per request | yes, no batch mode |

Simplest call:

```
https://your-domain/?k=API_KEY&s=sensor1&t=21.5
```

With the battery level, or the battery level alone:

```
https://your-domain/?k=API_KEY&s=sensor1&t=21.5&b=87
https://your-domain/?k=API_KEY&s=sensor1&b=87
```

The order of parameters does not matter; the documentation writes them as `k`, `s`, then the values.

### Redirects

Use the portal's exact address, with `https://` and the trailing `/`, and do not follow redirects. The portal does not answer a sample with a redirect, so a 3xx answer means a wrong address in the collector's configuration (e.g. `http://` instead of `https://`, `www.` added or missing, or a missing trailing `/`): log it and do not retry. Following the redirect would send the key on to another address; a redirected POST is even repeated by most clients as a GET without the form, which the portal answers with its HTML page and status 200 – the sample is lost without any error.

JSON in the request body is not supported. The server reads parameters only from the URL or from the form, never from cookies.

Parameter names follow one rule: short one-letter names (`k`, `s`, `t`, `b`) are for collectors sending samples, so that small devices send as little text as possible; longer, descriptive names (e.g. `history`, `latest`, `days`) are for reading data from the portal.

## Request parameters

A request that contains any of `k`, `s`, `t` or `b` is a sample request. Then `k` and `s` are required, together with at least one value: `t`, `b` or both. Otherwise the answer is `ERR missing`.

| Parameter | Required | Format | Example |
| --- | --- | --- | --- |
| `k` | yes | key matching `API_KEY` in the portal configuration: at least 8 letters `A`–`Z`, `a`–`z` and digits; exact, case-sensitive comparison | `SecretKey123` |
| `s` | yes | sensor name: lowercase letters `a`–`z` and digits, words separated by single hyphens (no hyphen at the start or end); 1–40 characters | `garage`, `home-garage` |
| `t` | `t` or `b` | temperature in °C: optional minus, digits, optionally a decimal point or comma followed by digits (no spaces, no `+`, no exponent); range −100 to 200 | `21.5`, `-1,1`, `7` |
| `b` | `t` or `b` | battery level in percent: a whole number from 0 to 100, digits only (no sign, no decimal part) | `87`, `100`, `5` |

Additional rules:

- The sensor name is its identifier. A new name creates a new sensor and a new chart on the page, with no registration.
- Uppercase letters are not allowed in `s`: `Garage` is rejected with `ERR s`, so one sensor cannot appear under two spellings.
- Because of these character sets, no parameter ever needs URL encoding.
- The measurement time is not sent. The server does not accept a timestamp parameter.
- A request is accepted or rejected as a whole: when one value is invalid (e.g. `t` is fine but `b` is not), nothing is stored.
- The collector converts the source's battery reading to percent and limits it to 0–100 before sending (e.g. a raw radio value above 100). The portal does not correct out-of-range values: it rejects them.

## Server responses

The client decides by the HTTP status code alone:

- **2xx** – the sample was accepted (stored or skipped); do nothing.
- **3xx** – wrong portal address (see "Redirects"); do not follow the redirect and do not retry.
- **4xx** – the request is wrong (missing parameter, key, name or value); do not retry the same request.
- **5xx**, no response or timeout – a temporary problem on the server side; retry later (see recommendations).

The body (`OK`, `ERR …`) only says what exactly happened; use it for logs and diagnostics, not for deciding what to do. An invalid parameter is answered with `ERR` and the parameter's name (`ERR k`, `ERR s`, `ERR t`, `ERR b`); other errors with a word (`ERR missing`, `ERR config`, `ERR db`, `ERR setup`).

| HTTP | Body | Meaning | What the client should do |
| --- | --- | --- | --- |
| 200 | `OK` | sample stored | nothing |
| 200 | `OK skipped` | temperature dropped, less than `MIN_INTERVAL_MINUTES` (default 9 min) since this sensor's previous stored sample; a battery level sent with it is stored anyway | nothing, do not retry |
| 3xx | — | the address in the collector's configuration is not the portal's exact address | fix the address, do not follow, do not retry |
| 400 | `ERR missing` | `k` or `s` is missing, or both `t` and `b` are | fix the collector, do not retry |
| 400 | `ERR s` | invalid sensor name `s` | fix the name, do not retry |
| 400 | `ERR t` | `t` is not a number in the allowed format, or is outside −100 to 200 °C | skip the sample |
| 400 | `ERR b` | `b` is not a whole number from 0 to 100 | skip the sample; fix the conversion in the collector |
| 403 | `ERR k` | wrong key `k` | fix configuration, do not retry |
| 500 | `ERR config` | the portal's `API_KEY` is missing or invalid (required: at least 8 letters and digits) | retry later; the portal owner has to fix the configuration |
| 500 | `ERR db` | database error on the server | retry later |
| 503 | `ERR setup` | the portal is not installed yet, or its database was created by another version of the portal | retry later; the portal owner has to install the portal |
| none / timeout | — | server or network unavailable | retry (see recommendations) |

Server check order: configuration, required parameters present, key `k`, name `s`, temperature `t`, battery level `b`, installation, minimum interval. A request without any of `k`, `s`, `t`, `b` is not a sample request: the server returns the HTML chart page.

## Server behaviour

The server stores at most one temperature sample per `MIN_INTERVAL_MINUTES` (default 9 minutes) per sensor and always timestamps it with its own receive time. Of the battery level it keeps only the latest value of each sensor, with its receive time; every valid `b` replaces it, regardless of `MIN_INTERVAL_MINUTES`. Settings live in the portal's `config.php` (template: `portal/config.example.php`).

| Setting | Value | Effect on integration |
| --- | --- | --- |
| Timestamp | server time at receipt, stored as Unix time (UTC); the browser shows it in its local time zone | send the sample right after measuring; a late sample lands in the wrong place on the chart |
| `MIN_INTERVAL_MINUTES` | 9 min | more frequent samples of the same sensor are dropped with `OK skipped`; the counter is per `s` |
| `RETENTION_DAYS` | 90 days | older samples, and battery levels not updated for this long, are deleted automatically |
| `HIDE_AFTER_DAYS` | 7 days | a sensor with no samples for 7 days disappears from the page (data stays in the database) |
| `STALE_MINUTES` | 30 min | after 30 min without a sample the sensor is marked "no new data" |
| `MEDIAN_FILTER` | enabled | charts show the median of 3 consecutive samples; raw values stay in the database |
| `BATTERY_LOW_PERCENT`, `BATTERY_MIDDLE_PERCENT` | 20 %, 50 % | battery state: below 20 % `low` (replace the battery, highlighted on the page), below 50 % `middle`, otherwise `high` |

A sample cannot be corrected or deleted through the protocol. This is done manually in the SQLite database (file set by `DB_PATH`, default `data/tempgrid.db` next to `index.php`; tables `readings` and `battery_levels`).

## Client examples

Each example sends one sample with GET, does not follow redirects and treats only HTTP 2xx as success. To send the battery level as well, add `b` (e.g. `&b=87`). Retries (see recommendations) are left out to keep the examples short.

**curl (Linux, macOS, Windows, OpenWrt)**

```sh
status=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 "https://your-domain/?k=API_KEY&s=sensor1&t=21.5")
case $status in
    2??)
        echo "accepted"
        ;;
    *)
        echo "not accepted: HTTP $status"
        ;;
esac
```

curl follows redirects only when asked to (`-L`). `-w '%{http_code}'` prints the status code, so a 3xx is noticed as well (`-f` alone fails only on 4xx and 5xx).

On OpenWrt install curl with `apk add curl`. Standard OpenWrt images already include the CA certificates needed for `https://`; if a minimal image lacks them: `apk add ca-bundle`.

**Python 3 (standard library)**

```python
import urllib.error
import urllib.parse
import urllib.request

PORTAL_URL = "https://your-domain/"
REQUEST_TIMEOUT_SECONDS = 15


class NoRedirectHandler(urllib.request.HTTPRedirectHandler):
    """Turns a redirect into an HTTPError instead of following it."""

    def redirect_request(self, request, response_file, code, message, headers, new_url):
        return None


opener = urllib.request.build_opener(NoRedirectHandler())


def send_temperature(sensor_name, temperature_c, api_key):
    """Returns True when the portal accepted the sample (HTTP 2xx)."""
    parameters = {"k": api_key, "s": sensor_name, "t": f"{temperature_c:.2f}"}
    url = PORTAL_URL + "?" + urllib.parse.urlencode(parameters)
    try:
        with opener.open(url, timeout=REQUEST_TIMEOUT_SECONDS) as response:
            return 200 <= response.status < 300
    except urllib.error.HTTPError:
        # HTTP 3xx, 4xx or 5xx
        return False
    except OSError:
        # no connection, DNS error or timeout
        return False


send_temperature("sensor1", 21.5, "API_KEY")
```

**ESP32 / ESP8266 (Arduino)**

```cpp
#include <WiFiClientSecure.h>
#include <HTTPClient.h>

bool sendTemp(const char* name, float temp) {
  WiFiClientSecure client;
  client.setCACert(ROOT_CA_PEM);   // the root certificate of the portal's HTTPS certificate
  HTTPClient http;                 // does not follow redirects by default
  String url = String("https://your-domain/?k=API_KEY&s=") + name + "&t=" + String(temp, 2);
  http.begin(client, url);
  int code = http.GET();
  bool ok = (code >= 200 && code < 300);
  http.end();
  return ok;
}
```

`ROOT_CA_PEM` is the root certificate of the portal's certificate as text, e.g. ISRG Root X1 for Let's Encrypt. `client.setInsecure()` instead of `setCACert()` also encrypts the connection, but does not check that it really talks to your portal. On ESP8266 use `BearSSL::WiFiClientSecure` from `<WiFiClientSecureBearSSL.h>` and `<ESP8266HTTPClient.h>`.

**PowerShell (Windows)**

```powershell
Invoke-RestMethod -MaximumRedirection 0 "https://your-domain/?k=API_KEY&s=sensor1&t=21.5"
```

`Invoke-RestMethod` fails on 4xx and 5xx by itself; `-MaximumRedirection 0` turns a redirect into an error as well.

## Reading data

Two addresses return data from the portal. They do not require a key, and any website may read them from its own scripts: the responses carry `Access-Control-Allow-Origin: *` (CORS). Without that header the browser would not let a script on another website read the response.

All times are Unix time in seconds (UTC), e.g. `1793990843`. In JavaScript use `new Date(time * 1000)`.

### History of a sensor

`GET https://your-domain/?history=<sensor-name>&days=<days>`

| Parameter | Format | Default |
| --- | --- | --- |
| `history` | sensor name (same rules as `s`) | required |
| `days` | number of days back, 1 to `RETENTION_DAYS` (default 90); values outside this range are clamped to it | 7 |
| `raw` | `1` = raw samples without the median filter | filtered |

Example response (`points` = pairs \[Unix time in seconds, temperature in °C\], ascending by time):

```json
{"sensor":"sensor1","days":7,"filtered":true,
 "points":[[1793990243,21.5],[1793990843,21.4]]}
```

A known sensor with no samples in the period returns an empty `points` list; a sensor that does not exist answers `404 unknown-sensor`.

### Latest reading of a sensor

`GET https://your-domain/?latest=<sensor-name>`

| Parameter | Format | Default |
| --- | --- | --- |
| `latest` | sensor name (same rules as `s`) | required |
| `raw` | `1` = the raw latest sample instead of the median-filtered value | filtered |
| `format` | `json` or `text` | `json` |

Example response:

```json
{"sensor":"sensor1","label":"Garage","time":1793990843,"temperature":21.4,"filtered":true,"stale":false,
 "battery":87,"battery_state":"high","battery_time":1793988143}
```

| Field | Meaning |
| --- | --- |
| `sensor`, `label` | sensor name and its display name (`LABELS` in the portal configuration, otherwise the name) |
| `time` | time of the latest sample (Unix time in seconds) |
| `temperature` | the value shown on the sensor's card: the last median-filtered point of the last 24 hours, or the latest sample if there is none (with `raw=1`: always the latest sample) |
| `filtered` | whether `temperature` is median-filtered |
| `stale` | `true` when the latest sample is older than `STALE_MINUTES` |
| `battery` | latest battery level in percent, or `null` when the sensor never sent `b` |
| `battery_state` | `low`, `middle` or `high` by the thresholds `BATTERY_LOW_PERCENT` and `BATTERY_MIDDLE_PERCENT`, or `null` |
| `battery_time` | when the latest battery level was received (Unix time in seconds), or `null` |

With `format=text` the body is just the temperature with a decimal point, e.g. `21.4`, and errors are `ERR <code>` (`text/plain`).

### Errors

Errors are returned as `{"error":"<code>"}` (or `ERR <code>` with `format=text`):

| HTTP | Code | Meaning |
| --- | --- | --- |
| 400 | `format` | unknown `format` (always answered as JSON) |
| 404 | `unknown-sensor` | no such sensor: its name is not valid, or it has never sent a temperature sample (a battery level alone does not count) |
| 500 | `db` | database error on the server (details only in the server's error log) |
| 503 | `setup` | the portal is not installed yet, or its database was created by another version |

### Example: temperature on another website

```html
<p>Garage: <strong id="garage-temperature">…</strong></p>
<script>
  async function showGarageTemperature() {
    const element = document.getElementById('garage-temperature');
    try {
      const response = await fetch('https://your-domain/?latest=garage');
      if (!response.ok) {
        throw new Error('HTTP ' + response.status);
      }
      const latest = await response.json();
      element.textContent = latest.temperature.toFixed(1) + ' °C' + (latest.stale ? ' (no new data)' : '');
    } catch (error) {
      element.textContent = 'unavailable';
    }
  }
  showGarageTemperature();
  setInterval(showGarageTemperature, 5 * 60 * 1000);
</script>
```

A page served over `https://` can only fetch from an `https://` address, so the portal needs HTTPS for this. Another way to show a sensor on a website is to embed its page: `<iframe src="https://your-domain/?sensor=garage" width="600" height="420"></iframe>`.

## Recommendations for integrators

- **Frequency:** send every 10 minutes per sensor. The server stores at most one sample per 9 minutes (default), so sending more often only produces `OK skipped`. Keep the interval slightly above the server's minimum, so that small timing differences do not make every other sample skipped.
- **Retries:** at most 3 attempts per sample, the first one included, about 5 s apart, and only after no response, a timeout or HTTP 5xx. Do not retry after 3xx or 4xx. Do not send backlogged samples after a longer outage, they would get the wrong time.
- **Redirects:** do not follow them; a 3xx means a wrong portal address (see "Redirects").
- **Timeout:** 10–15 s per request.
- **Naming:** use stable, descriptive names, e.g. `garage`. When one portal collects sensors from several places, prefix the name with the place (`place-room`, e.g. `home-garage`). Each name must be unique across the whole system, because two sources with the same name write to one chart.
- **One source per sensor:** do not send the same sensor from two systems at once.
- **Rounding:** 1–2 decimal places are enough; send at most 2.
- **Visibility:** a sensor appears on the page and in `?latest=` only after its first temperature sample `t`; a battery level alone does not make it visible.
- **Battery:** send `b` when the source reports it, as whole percent 0–100; sending it with every temperature sample is fine, only the latest value is kept.
- **Bad readings:** drop values known to be wrong on the client side, e.g. 85 °C from a DS18B20 after reset. The median filter also hides single spikes.
- **Security:** keep the key in the collector's local configuration, never in a repository. Always use the `https://` address: over plain `http://` the key travels in clear text.
