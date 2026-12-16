# Portal

The central part of TempGrid: a PHP application with an SQLite database. It accepts temperature samples and battery levels from collectors, keeps the temperature history and the latest battery level of each sensor, draws charts on the public home page and serves sensor history as JSON.

## Requirements

- PHP 8.3 or newer with the SQLite (PDO) extension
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
| `assets/vendor/chart.js/` | Chart.js 4.6.3 (`chart.umd.min.js`), MIT License (`LICENSE.md`) |

All files are served by the portal itself: browsers load nothing from other servers, so the charts also work without internet access (e.g. in a local network).

`src/` and `templates/` are not meant to be opened directly: each of their files refuses to run unless loaded by `index.php`, and each folder has a `.htaccess` that blocks HTTP access on Apache 2.4+ and LiteSpeed.

## Installation

1. Copy the contents of the `portal` folder to the web server's document root. Only this folder is deployed: the files in the repository root (`composer.json`, `vendor/` and others) are development tools and do not belong on the server.
2. Copy `config.example.php` to `config.php` in the same folder and set your values (at least `API_KEY`, which is required). Settings missing from `config.php` fall back to the defaults in `src/settings.php`.
3. Open the portal in a browser. Until the database exists, the home page shows the installer instead of charts. It lists what it checked (PHP version, SQLite support, configuration, API key, database directory and whether it is reachable over HTTP) and exactly what it will create:
   - the database directory, with permissions `750`, if it does not exist;
   - optionally a `.htaccess` file that blocks HTTP access to that directory (offered when the database is inside the web root; the file's content is shown before you confirm);
   - the database file with the `readings` and `battery_levels` tables.

   Nothing is created until you click **Install**; existing files are never overwritten. Afterwards the installer reports what it did and shows a link to the database file, which must return 403. If PHP cannot create the directory, the installer shows shell commands to create it by hand.
4. Test: `curl "https://your-domain/?k=API_KEY&s=test-sensor&t=21.5"` should return `OK`, and `test-sensor` should appear on the home page.

Until the installation is done, samples are answered with `503 ERR setup` (see [docs/protocol.md](../docs/protocol.md)). To install again from scratch, delete the database file.

## Configuration

| Setting | Default | Meaning |
| --- | --- | --- |
| `API_KEY` | none (required) | key that every sample must send in `k`; at least 8 letters and digits. Without a valid key the installer stops and samples are rejected with `ERR config` |
| `MIN_INTERVAL_MINUTES` | 9 | at most one stored sample per sensor in this many minutes (fractions allowed); extra ones get `OK skipped` |
| `RETENTION_DAYS` | 90 | older samples, and battery levels not updated for this long, are deleted automatically |
| `HIDE_AFTER_DAYS` | 7 | sensors silent this long disappear from the page (data stays) |
| `STALE_MINUTES` | 30 | sensors silent this long are marked "no new data" |
| `MEDIAN_FILTER` | on | charts show the median of 3 consecutive samples; raw values are kept |
| `BATTERY_LOW_PERCENT` | 20 | a battery level below this is `low`: highlighted on the sensor card with "replace the battery" |
| `BATTERY_MIDDLE_PERCENT` | 50 | a battery level below this (and not low) is `middle`, otherwise `high` |
| `DB_PATH` | `data/tempgrid.db` | SQLite database file |
| `TIMEZONE` | `Europe/Warsaw` | time zone of the date shown in the page header; samples are stored as Unix time and charts use the browser's time zone |
| `PAGE_TITLE` | `TempGrid` | page title |
| `LANGUAGE` | `en` | user interface language: `en` or `pl` |
| `LABELS` | empty | optional display names: sensor name → label |

Full protocol, responses and the JSON endpoint: [docs/protocol.md](../docs/protocol.md).

## Pages

| Address | Shows |
| --- | --- |
| `/` | one chart card per sensor that reported within `HIDE_AFTER_DAYS` |
| `/?sensor=<sensor-name>` | only that sensor, however long ago it reported, e.g. to link to it or embed it; an unknown sensor, or a name in an invalid format, answers 404 |
| `/?history=<sensor-name>` | the sensor's history as JSON |
| `/?latest=<sensor-name>` | the sensor's latest reading as JSON, or just the number with `&format=text`; other websites may read it (see "Reading data" in the protocol) |

A sensor that has sent its battery level shows the latest one on its card (a battery icon filled to the level, coloured by state, and the percentage). Clicking a card opens its history for 24 hours, 7 or 30 days.

## Database

SQLite file (`DB_PATH`):

| Table | Columns | Contents |
| --- | --- | --- |
| `readings` | `sensor`, `ts`, `temp` | temperature samples, many rows per sensor |
| `battery_levels` | `sensor` (primary key), `ts`, `level` | only the latest battery level, one row per sensor |

`ts` is Unix time in seconds. Samples cannot be edited or deleted through the protocol – do it manually in the database, e.g. with the `sqlite3` command-line tool.

The installer stores the version of the database layout in the file (`PRAGMA user_version`). When the portal finds a database of another version, the page says so and samples are answered with `503 ERR setup`. Every change of the layout raises this version and is described in [CHANGELOG.md](../CHANGELOG.md) together with the steps to update an existing database.

The portal's version (`TEMPGRID_VERSION` in `src/settings.php`) is shown on the installer page and in the `generator` meta tag of every page.

Every response of the portal carries `X-Content-Type-Options: nosniff`, so browsers use its declared type and never guess another one.

Database errors are shown on the public page and in responses only as a short message (`ERR db`); the details go to the web server's error log.

## Security

- `API_KEY` is required. Use a long random value, e.g. generated with:

  ```bash
  openssl rand -hex 6
  ```

- Enable HTTPS (e.g. a free Let's Encrypt certificate from your hosting provider) and use the `https://` address everywhere; over plain HTTP the key travels in clear text.
- Protect the database. If `DB_PATH` points inside the web root (the default `data/` folder does), anyone could download the whole database file. Either move it outside the web root, or block HTTP access to its folder. On Apache 2.4+ and LiteSpeed, the installer can create the `.htaccess` file for you; this is its content:

  ```apache
  # TempGrid: block HTTP access to the database directory.
  Require all denied
  ```

  This only blocks access over HTTP – PHP still reads and writes the database directly from disk. Block the whole folder, not just the file: SQLite also creates `tempgrid.db-wal` and `tempgrid.db-shm` next to it. Nginx ignores `.htaccess`; there, deny the location in the server configuration. Check it after deployment: opening `https://your-domain/data/tempgrid.db` must return 403, not download the file.
