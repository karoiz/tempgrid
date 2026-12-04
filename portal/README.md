# Portal

The central part of TempGrid: a PHP application with an SQLite database. It accepts temperature samples from collectors, keeps their history, draws charts on the public home page and serves sensor history as JSON.

## Requirements

- PHP 7.4 or newer with the SQLite (PDO) extension
- A web server serving `index.php` as the home page
- PHP must be able to create the database directory (default `data/` next to `index.php`), or the directory must already exist and be writable by PHP

## Files

Copy the whole folder; `index.php` loads the rest.

| Path | Contents |
| --- | --- |
| `index.php` | entry point: loads `config.php` and the code, routes each request |
| `config.example.php` | template for the local `config.php` |
| `src/` | PHP logic: settings and constants, texts, helpers, paths, database, samples, history and latest reading, installer, home page |
| `templates/` | HTML of the home page and the installer |
| `assets/` | CSS and JavaScript loaded by the browser |
| `assets/vendor/chart.js/` | Chart.js 4.6.2 (`chart.umd.min.js`), MIT License (`LICENSE.md`) |

All files are served by the portal itself: browsers load nothing from other servers, so the charts also work without internet access (e.g. in a local network).

`src/` and `templates/` are not meant to be opened directly: each of their files refuses to run unless loaded by `index.php`, and each folder has a `.htaccess` that blocks HTTP access on Apache 2.4+ and LiteSpeed.

## Installation

1. Copy the contents of the `portal` folder to the web server's document root.
2. Copy `config.example.php` to `config.php` in the same folder and set your values (at least `API_KEY`, which is required). Settings missing from `config.php` fall back to the defaults in `src/settings.php`.
3. Open the portal in a browser. Until the database exists, the home page shows the installer instead of charts. It lists what it checked (PHP version, SQLite support, configuration, API key, database directory and whether it is reachable over HTTP) and exactly what it will create:
   - the database directory, with permissions `750`, if it does not exist;
   - optionally a `.htaccess` file that blocks HTTP access to that directory (offered when the database is inside the web root; the file's content is shown before you confirm);
   - the database file with the `readings` table.

   Nothing is created until you click **Install**; existing files are never overwritten. Afterwards the installer reports what it did and shows a link to the database file, which must return 403. If PHP cannot create the directory, the installer shows shell commands to create it by hand.
4. Test: `curl "http://your-domain/?s=test-sensor&t=21.5&k=API_KEY"` should return `OK`, and `test-sensor` should appear on the home page.

Until the installation is done, samples are answered with `503 ERR setup` (see [docs/protocol.md](../docs/protocol.md)). To install again from scratch, delete the database file.

## Configuration

| Setting | Default | Meaning |
| --- | --- | --- |
| `API_KEY` | none (required) | key that every sample must send in `k`; at least 8 letters and digits. Without a valid key the installer stops and samples are rejected with `ERR config` |
| `MIN_INTERVAL_MINUTES` | 9 | at most one stored sample per sensor in this many minutes (fractions allowed); extra ones get `OK skipped` |
| `RETENTION_DAYS` | 90 | older samples are deleted automatically |
| `HIDE_AFTER_DAYS` | 7 | sensors silent this long disappear from the page (data stays) |
| `STALE_MINUTES` | 30 | sensors silent this long are marked "no new data" |
| `MEDIAN_FILTER` | on | charts show the median of 3 consecutive samples; raw values are kept |
| `DB_PATH` | `data/temps.db` | SQLite database file |
| `TIMEZONE` | `Europe/Warsaw` | time zone of the date shown in the page header; samples are stored as Unix time and charts use the browser's time zone |
| `PAGE_TITLE` | `TempGrid` | page title |
| `LANGUAGE` | `en` | user interface language: `en` or `pl` |
| `LABELS` | empty | optional display names: sensor name → label |

Full protocol, responses and the JSON endpoint: [docs/protocol.md](../docs/protocol.md).

## Pages

| Address | Shows |
| --- | --- |
| `/` | one chart card per sensor that reported within `HIDE_AFTER_DAYS` |
| `/?sensor=<sensor-name>` | only that sensor, however long ago it reported, e.g. to link to it or embed it; an invalid name answers 400, a sensor without data 404 |
| `/?history=<sensor-name>` | the sensor's history as JSON |
| `/?latest=<sensor-name>` | the sensor's latest reading as JSON, or just the number with `&format=text`; other websites may read it (see "Reading data" in the protocol) |

Clicking a card opens its history for 24 hours, 7 or 30 days.

## Database

SQLite file (`DB_PATH`), table `readings`. Samples cannot be edited or deleted through the protocol – do it manually in the database, e.g. with the `sqlite3` command-line tool.

## Security

- `API_KEY` is required. Use a long random value, e.g. generated with:

  ```bash
  openssl rand -hex 6
  ```

- Enable HTTPS; over plain HTTP the key travels in clear text.
- Protect the database. If `DB_PATH` points inside the web root (the default `data/` folder does), anyone could download the whole database file. Either move it outside the web root, or block HTTP access to its folder. On Apache 2.4+ and LiteSpeed, the installer can create the `.htaccess` file for you; this is its content:

  ```apache
  # TempGrid: block HTTP access to the database directory.
  Require all denied
  ```

  This only blocks access over HTTP – PHP still reads and writes the database directly from disk. Block the whole folder, not just the file: SQLite also creates `temps.db-wal` and `temps.db-shm` next to it. Nginx ignores `.htaccess`; there, deny the location in the server configuration. Check it after deployment: opening `https://your-domain/data/temps.db` must return 403, not download the file.
