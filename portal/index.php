<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

/*
 * TempGrid – simple temperature monitoring portal.
 *
 * Store a sample (GET or POST), with a temperature, a battery level or both:
 *   https://your-domain/?k=<api-key>&s=<sensor-name>&t=<temperature °C>&b=<battery %>
 *
 * Sensor history as JSON:
 *   https://your-domain/?history=<sensor-name>&days=7       (median-filtered)
 *   https://your-domain/?history=<sensor-name>&days=7&raw=1 (raw samples)
 *
 * Latest reading (JSON, or just the number with &format=text):
 *   https://your-domain/?latest=<sensor-name>
 *
 * Until the database file exists, the home page shows the installer instead of the charts.
 *
 * Code layout: src/ (PHP logic), templates/ (HTML), assets/ (CSS, JavaScript).
 * Full protocol: docs/protocol.md
 */

// The portal folder; files in src/ and templates/ refuse to run unless this is defined.
define('PORTAL_DIRECTORY', __DIR__);

// Local settings (including the API key) live in config.php, which is never committed.
// Template: config.example.php. Defaults for missing settings: src/settings.php.
if (is_file(PORTAL_DIRECTORY . '/config.php')) {
    require PORTAL_DIRECTORY . '/config.php';
}

require PORTAL_DIRECTORY . '/src/settings.php';
require PORTAL_DIRECTORY . '/src/texts.php';
require PORTAL_DIRECTORY . '/src/helpers.php';
require PORTAL_DIRECTORY . '/src/paths.php';
require PORTAL_DIRECTORY . '/src/database.php';
require PORTAL_DIRECTORY . '/src/median.php';
require PORTAL_DIRECTORY . '/src/samples.php';
require PORTAL_DIRECTORY . '/src/history.php';
require PORTAL_DIRECTORY . '/src/latest.php';
require PORTAL_DIRECTORY . '/src/installer.php';
require PORTAL_DIRECTORY . '/src/home.php';

date_default_timezone_set(TIMEZONE);

// Every response (page, protocol text, JSON) declares its Content-Type; browsers must use it as is
// and never guess another type from the content.
header('X-Content-Type-Options: nosniff');


// ===================== ROUTING =====================

// 1. Store a sample: ?k=<api-key>&s=<sensor-name>&t=<temperature °C>&b=<battery %>
//    Short one-letter parameters are for collectors; longer names are for reading data.
if (is_sample_request()) {
    handle_store_sample();
}

// 2. Sensor history as JSON: ?history=<sensor-name>
if (isset($_GET['history'])) {
    handle_history_request();
}

// 3. Latest reading as JSON or text: ?latest=<sensor-name>
if (isset($_GET['latest'])) {
    handle_latest_request();
}

// 4. Installer, until the database exists.
if (!is_portal_installed()) {
    handle_installer();
}

// 5. Home page with the charts.
handle_home_page();
