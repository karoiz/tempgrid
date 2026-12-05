<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit();
}

// ===================== SETTINGS =====================
// Defaults for settings missing from config.php (loaded by index.php before this file).
// Required: the portal does not accept samples without a valid key. Generate one with: openssl rand -hex 6
defined('API_KEY')         || define('API_KEY', '');
defined('DB_PATH')         || define('DB_PATH', PORTAL_DIRECTORY . '/data/tempgrid.db');
defined('TIMEZONE')        || define('TIMEZONE', 'Europe/Warsaw');
// Minimum interval between stored samples of one sensor, in minutes; fractions allowed; 0 = store all.
defined('MIN_INTERVAL_MINUTES') || define('MIN_INTERVAL_MINUTES', 9);
defined('RETENTION_DAYS')  || define('RETENTION_DAYS', 90);
defined('HIDE_AFTER_DAYS') || define('HIDE_AFTER_DAYS', 7);
defined('STALE_MINUTES')   || define('STALE_MINUTES', 30);
defined('MEDIAN_FILTER')   || define('MEDIAN_FILTER', true);
defined('PAGE_TITLE')      || define('PAGE_TITLE', 'TempGrid');
defined('LANGUAGE')        || define('LANGUAGE', 'en');     // user interface language: 'en' or 'pl'
defined('LABELS')          || define('LABELS', []);         // optional display names: sensor name => label
// Battery level thresholds in percent: below LOW = low (replace the battery), below MIDDLE = middle, otherwise high.
defined('BATTERY_LOW_PERCENT')    || define('BATTERY_LOW_PERCENT', 20);
defined('BATTERY_MIDDLE_PERCENT') || define('BATTERY_MIDDLE_PERCENT', 50);

// ===================== CONSTANTS =====================
const SECONDS_PER_MINUTE = 60;
const SECONDS_PER_DAY = 86400;
const MILLISECONDS_PER_SECOND = 1000;
const TEMPERATURE_MIN = -100;
const TEMPERATURE_MAX = 200;
// Temperature: optional minus, digits, optionally a decimal point or comma and more digits (e.g. -1,5).
const TEMPERATURE_PATTERN = '/^-?[0-9]+([.,][0-9]+)?$/';
// Battery level: a whole number of percent, 0 to 100 (no sign, no decimal part).
const BATTERY_LEVEL_MIN = 0;
const BATTERY_LEVEL_MAX = 100;
const BATTERY_LEVEL_PATTERN = '/^[0-9]{1,3}$/';
// Battery states derived from BATTERY_LOW_PERCENT and BATTERY_MIDDLE_PERCENT.
const BATTERY_STATE_LOW = 'low';
const BATTERY_STATE_MIDDLE = 'middle';
const BATTERY_STATE_HIGH = 'high';
// Sample request parameters: one letter each, so collectors send as little text as possible.
const PARAMETER_KEY = 'k';
const PARAMETER_SENSOR = 's';
const PARAMETER_TEMPERATURE = 't';
const PARAMETER_BATTERY = 'b';
// Any of these makes a request a sample request.
const SAMPLE_PARAMETERS = [PARAMETER_KEY, PARAMETER_SENSOR, PARAMETER_TEMPERATURE, PARAMETER_BATTERY];
// Required in every sample request.
const REQUIRED_SAMPLE_PARAMETERS = [PARAMETER_KEY, PARAMETER_SENSOR];
// At least one of these is required: the values a sample carries.
const MEASUREMENT_PARAMETERS = [PARAMETER_TEMPERATURE, PARAMETER_BATTERY];
// Sensor name: lowercase letters and digits, words separated by single hyphens (e.g. home-garage).
const SENSOR_NAME_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/';
const SENSOR_NAME_MAX_LENGTH = 40;
// API key (required): letters and digits only, so it never needs URL encoding.
const API_KEY_PATTERN = '/^[A-Za-z0-9]+$/';
const API_KEY_MIN_LENGTH = 8;
const DEFAULT_HISTORY_DAYS = 7;
// Error code of the reading endpoints for a sensor that does not exist: its name is not valid,
// or it has never sent a temperature sample.
const ERROR_UNKNOWN_SENSOR = 'unknown-sensor';
// Formats of ?latest=<sensor-name>&format=...
const LATEST_FORMAT_JSON = 'json';
const LATEST_FORMAT_TEXT = 'text';
// Expired samples are purged on roughly 1 in this many stored samples.
const CLEANUP_ONE_IN = 300;
const DATABASE_BUSY_TIMEOUT_MILLISECONDS = 5000;
// Version of the database layout, stored in the database file (PRAGMA user_version) by the installer;
// a database of another version is reported instead of being used.
// Before 1.0.0 it stays 0 and the layout may change freely: delete the database and install anew.
// It becomes 1 with release 1.0.0 and is raised on every later change of create_database_schema().
const DATABASE_SCHEMA_VERSION = 0;

// Installer.
const MINIMUM_PHP_VERSION = '8.3.0';
// Owner (the PHP user) can read and write; the web server group can only list; others nothing.
const DATABASE_DIRECTORY_PERMISSIONS = 0750;
const HTACCESS_FILE_NAME = '.htaccess';
// Blocks HTTP access to the database directory on Apache 2.4+ and LiteSpeed.
const HTACCESS_CONTENT = <<<'HTACCESS'
# TempGrid: block HTTP access to the database directory.
Require all denied

HTACCESS;

// Installer: check results and recognized web servers.
const CHECK_OK = 'ok';
const CHECK_WARNING = 'warning';
const CHECK_ERROR = 'error';

const WEB_SERVER_APACHE = 'apache';   // Apache and LiteSpeed: both read .htaccess
const WEB_SERVER_NGINX = 'nginx';
const WEB_SERVER_OTHER = 'other';
