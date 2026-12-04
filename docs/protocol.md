# TempGrid – temperature sample protocol

## Overview

A new temperature sample is sent with a single HTTP request to the server's home page, with parameters `s` (sensor name), `t` (temperature) and `k` (key). The server stores the sample with its own receive time and replies with the short text `OK`.

| Item | Value |
| --- | --- |
| Address | `http://your-domain/` (home page, same address as the charts) |
| Method | `GET` or `POST` |
| Parameter encoding | query string (`?s=<sensor-name>&t=<temperature °C>&k=<api-key>`) or `application/x-www-form-urlencoded` form in the POST body |
| Response | `text/plain; charset=utf-8`, a single line ending with `\n` |
| One sample per request | yes, no batch mode |

Simplest call:

```
http://your-domain/?s=sensor1&t=21.5&k=API_KEY
```

JSON in the request body is not supported. The server reads parameters only from the URL or from the form, never from cookies.

Parameter names follow one rule: short one-letter names (`s`, `t`, `k`) are for collectors sending samples, so that small devices send as little text as possible; longer, descriptive names (e.g. `history`, `latest`, `days`) are for reading data from the portal.

## Request parameters

A request that contains any of `s`, `t` or `k` is a sample request, and then all three are required; if one is missing, the answer is `ERR missing`.

| Parameter | Required | Format | Example |
| --- | --- | --- | --- |
| `s` | yes | sensor name: lowercase letters `a`–`z` and digits, words separated by single hyphens (no hyphen at the start or end); 1–40 characters | `garage`, `home-garage` |
| `t` | yes | temperature in °C: optional minus, digits, optionally a decimal point or comma followed by digits (no spaces, no `+`, no exponent); range −100 to 200 | `21.5`, `-1,1`, `7` |
| `k` | yes | key matching `API_KEY` in the portal configuration: at least 8 letters `A`–`Z`, `a`–`z` and digits; exact, case-sensitive comparison | `SecretKey123` |

Additional rules:

- The sensor name is its identifier. A new name creates a new sensor and a new chart on the page, with no registration.
- Uppercase letters are not allowed in `s`: `Garage` is rejected with `ERR name`, so one sensor cannot appear under two spellings.
- Because of these character sets, no parameter ever needs URL encoding.
- The measurement time is not sent. The server does not accept a timestamp parameter.

## Server responses

The client decides by the HTTP status code alone:

- **2xx** – the sample was accepted (stored or skipped); do nothing.
- **4xx** – the request is wrong (missing parameter, key, name or value); do not retry the same request.
- **5xx**, no response or timeout – a temporary problem on the server side; retry later (see recommendations).

The body (`OK`, `ERR …`) only says what exactly happened; use it for logs and diagnostics, not for deciding what to do.

| HTTP | Body | Meaning | What the client should do |
| --- | --- | --- | --- |
| 200 | `OK` | sample stored | nothing |
| 200 | `OK skipped` | sample dropped, less than `MIN_INTERVAL_MINUTES` (default 9 min) since this sensor's previous stored sample | nothing, do not retry |
| 400 | `ERR missing` | one of `s`, `t`, `k` is missing | fix the collector, do not retry |
| 400 | `ERR name` | invalid sensor name `s` | fix the name, do not retry |
| 400 | `ERR temp` | `t` is not a number in the allowed format | skip the sample |
| 400 | `ERR range` | `t` outside −100 to 200 °C | skip the sample |
| 403 | `ERR key` | wrong key `k` | fix configuration, do not retry |
| 500 | `ERR config` | the portal's `API_KEY` is missing or invalid (required: at least 8 letters and digits) | retry later; the portal owner has to fix the configuration |
| 500 | `ERR db` | database error on the server | retry later |
| 503 | `ERR setup` | the portal is not installed yet (its database does not exist) | retry later; the portal owner has to finish the installation |
| none / timeout | — | server or network unavailable | retry (see recommendations) |

Server check order: configuration, all parameters present, key, name, number, range, installation, minimum interval. A request without any of `s`, `t`, `k` is not a sample request: the server returns the HTML chart page.

## Server behaviour

The server stores at most one sample per `MIN_INTERVAL_MINUTES` (default 9 minutes) per sensor and always timestamps it with its own receive time. Settings live in the portal's `config.php` (template: `portal/config.example.php`).

| Setting | Value | Effect on integration |
| --- | --- | --- |
| Timestamp | server time at receipt, stored as Unix time (UTC); the browser shows it in its local time zone | send the sample right after measuring; a late sample lands in the wrong place on the chart |
| `MIN_INTERVAL_MINUTES` | 9 min | more frequent samples of the same sensor are dropped with `OK skipped`; the counter is per `s` |
| `RETENTION_DAYS` | 90 days | older samples are deleted automatically |
| `HIDE_AFTER_DAYS` | 7 days | a sensor with no samples for 7 days disappears from the page (data stays in the database) |
| `STALE_MINUTES` | 30 min | after 30 min without a sample the sensor is marked "no new data" |
| `MEDIAN_FILTER` | enabled | charts show the median of 3 consecutive samples; raw values stay in the database |

A sample cannot be corrected or deleted through the protocol. This is done manually in the SQLite database (file set by `DB_PATH`, default `data/temps.db` next to `index.php`; table `readings`).

## Client examples

Each example sends one sample and checks whether the HTTP status is 2xx (curl with `-f`, `uclient-fetch`, `wget` and `Invoke-RestMethod` fail on 4xx and 5xx by themselves).

**curl (GET)**

```bash
curl -fsS "http://your-domain/?s=sensor1&t=21.5&k=API_KEY"
```

**curl (POST, form)**

```bash
curl -fsS -X POST http://your-domain/ \
  --data-urlencode "s=sensor1" --data-urlencode "t=21.5" --data-urlencode "k=API_KEY"
```

**OpenWrt / BusyBox (sh)**

```sh
uclient-fetch -q -T 15 -O - "http://your-domain/?s=sensor1&t=21.5&k=API_KEY"
# or: wget -q -O - "http://your-domain/?s=sensor1&t=21.5&k=API_KEY"
```

**Python 3 (standard library)**

```python
import urllib.error, urllib.parse, urllib.request

def send(name, temp, key):
    q = {"s": name, "t": f"{temp:.2f}", "k": key}
    url = "http://your-domain/?" + urllib.parse.urlencode(q)
    try:
        with urllib.request.urlopen(url, timeout=15) as r:
            return 200 <= r.status < 300
    except urllib.error.HTTPError:   # 4xx or 5xx
        return False

send("sensor1", 21.5, "API_KEY")
```

**ESP32 / ESP8266 (Arduino)**

```cpp
#include <HTTPClient.h>   // ESP8266: <ESP8266HTTPClient.h>

bool sendTemp(const char* name, float temp) {
  WiFiClient client;
  HTTPClient http;
  String url = String("http://your-domain/?s=") + name + "&t=" + String(temp, 2) + "&k=API_KEY";
  http.begin(client, url);
  int code = http.GET();
  bool ok = (code >= 200 && code < 300);
  http.end();
  return ok;
}
```

**PowerShell (Windows)**

```powershell
Invoke-RestMethod "http://your-domain/?s=sensor1&t=21.5&k=API_KEY"
```

## Reading data

Two addresses return data from the portal. They do not require a key, and any website may read them from its own scripts: the responses carry `Access-Control-Allow-Origin: *` (CORS). Without that header the browser would not let a script on another website read the response.

### History of a sensor

`GET http://your-domain/?history=<sensor-name>&days=<days>`

| Parameter | Format | Default |
| --- | --- | --- |
| `history` | sensor name (same rules as `s`) | required |
| `days` | number of days back, 1 to `RETENTION_DAYS` (default 90); values outside this range are clamped to it | 7 |
| `raw` | `1` = raw samples without the median filter | filtered |

Example response (`points` = pairs \[time in ms since 1970-01-01 UTC, temperature in °C\], ascending by time):

```json
{"sensor":"sensor1","days":7,"filtered":true,
 "points":[[1793990243000,21.5],[1793990843000,21.4]]}
```

An unknown sensor is not an error here: it returns an empty `points` list.

### Latest reading of a sensor

`GET http://your-domain/?latest=<sensor-name>`

| Parameter | Format | Default |
| --- | --- | --- |
| `latest` | sensor name (same rules as `s`) | required |
| `raw` | `1` = the raw latest sample instead of the median-filtered value | filtered |
| `format` | `json` or `text` | `json` |

Example response:

```json
{"sensor":"sensor1","label":"Garage","time":1793990843000,"temperature":21.4,"filtered":true,"stale":false}
```

| Field | Meaning |
| --- | --- |
| `sensor`, `label` | sensor name and its display name (`LABELS` in the portal configuration, otherwise the name) |
| `time` | time of the latest sample in ms since 1970-01-01 UTC |
| `temperature` | the value shown on the sensor's card: the last median-filtered point of the last 24 hours, or the latest sample if there is none (with `raw=1`: always the latest sample) |
| `filtered` | whether `temperature` is median-filtered |
| `stale` | `true` when the latest sample is older than `STALE_MINUTES` |

With `format=text` the body is just the temperature with a decimal point, e.g. `21.4`, and errors are `ERR <code>` (`text/plain`).

### Errors

Errors are returned as `{"error":"<code>"}` (or `ERR <code>` with `format=text`):

| HTTP | Code | Meaning |
| --- | --- | --- |
| 400 | `name` | invalid sensor name |
| 400 | `format` | unknown `format` (always answered as JSON) |
| 404 | `sensor` | `?latest=` only: the sensor has no samples |
| 500 | `db` | database error on the server |
| 503 | `setup` | the portal is not installed yet |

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
- **Retries:** on no response, timeout, HTTP 500 or HTTP 503, retry at most 3 times about 5 s apart. Do not retry after 400 or 403. Do not send backlogged samples after a longer outage, they would get the wrong time.
- **Timeout:** 10–15 s per request.
- **Naming:** use stable, descriptive names, e.g. `garage`. When one portal collects sensors from several places, prefix the name with the place (`place-room`, e.g. `home-garage`). Each name must be unique across the whole system, because two sources with the same name write to one chart.
- **One source per sensor:** do not send the same sensor from two systems at once.
- **Rounding:** 1–2 decimal places are enough.
- **Bad readings:** drop values known to be wrong on the client side, e.g. 85 °C from a DS18B20 after reset. The median filter also hides single spikes.
- **Security:** keep the key in the collector's local configuration, never in a repository. Over HTTP the key travels in plain text; with HTTPS enabled use the `https://` address.
