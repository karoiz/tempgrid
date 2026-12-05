<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// TempGrid portal configuration – EXAMPLE.
// Copy this file to config.php (same folder as index.php) and set your own values.
// config.php is git-ignored and must never be committed.
// Any setting left out of config.php falls back to the default in src/settings.php.

// Required. Key that every sample must send in parameter `k`.
// At least 8 letters and digits. Generate a random key, e.g.:  openssl rand -hex 6
// The placeholder below is deliberately invalid: samples are rejected until you replace it.
define('API_KEY', 'change-me');

// SQLite database file; the directory must be writable by the web server.
// Keep it outside the web root, or block HTTP access to its directory
// (on Apache: a .htaccess file with `Require all denied` in that directory – see README).
define('DB_PATH', __DIR__ . '/data/tempgrid.db');

// Time zone of the date shown in the page header. Samples are stored as Unix time
// and charts use the browser's time zone.
define('TIMEZONE', 'Europe/Warsaw');

// Minimum interval between stored samples of one sensor, in minutes (fractions allowed, e.g. 8.5; 0 = store all).
define('MIN_INTERVAL_MINUTES', 9);

// Samples older than this many days are deleted.
define('RETENTION_DAYS', 90);

// Sensors without samples for this many days are hidden from the page (data stays).
define('HIDE_AFTER_DAYS', 7);

// Sensors without samples for this many minutes are marked "no new data".
define('STALE_MINUTES', 30);

// Charts show the median of 3 consecutive samples (raw values stay in the database).
define('MEDIAN_FILTER', true);

// Page title.
define('PAGE_TITLE', 'TempGrid');

// User interface language: 'en' or 'pl'.
define('LANGUAGE', 'en');

// Battery level thresholds in percent (collectors send the level in parameter `b`, 0-100).
// Below BATTERY_LOW_PERCENT the battery is "low" and should be replaced; below BATTERY_MIDDLE_PERCENT it is "middle";
// otherwise "high".
define('BATTERY_LOW_PERCENT', 20);
define('BATTERY_MIDDLE_PERCENT', 50);

// Optional display names shown instead of technical sensor names.
define('LABELS', [
    // 'living-room' => 'Living room',
]);
