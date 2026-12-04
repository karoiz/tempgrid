<?php
// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit;
}

// ===================== SETTINGS =====================
// Defaults for settings missing from config.php (loaded by index.php before this file).
defined('API_KEY')         || define('API_KEY', '');        // required; the portal does not accept samples without a valid key;
                                                             // generate one with: openssl rand -hex 6
defined('DB_PATH')         || define('DB_PATH', PORTAL_DIRECTORY . '/data/temps.db');
defined('TIMEZONE')        || define('TIMEZONE', 'Europe/Warsaw');
defined('MIN_INTERVAL_MINUTES') || define('MIN_INTERVAL_MINUTES', 9);  // between stored samples of one sensor; fractions allowed; 0 = store all
defined('RETENTION_DAYS')  || define('RETENTION_DAYS', 90);
defined('HIDE_AFTER_DAYS') || define('HIDE_AFTER_DAYS', 7);
defined('STALE_MINUTES')   || define('STALE_MINUTES', 30);
defined('MEDIAN_FILTER')   || define('MEDIAN_FILTER', true);
defined('PAGE_TITLE')      || define('PAGE_TITLE', 'TempGrid');
defined('LANGUAGE')        || define('LANGUAGE', 'en');     // user interface language: 'en' or 'pl'
defined('LABELS')          || define('LABELS', []);         // optional display names: sensor name => label

// ===================== CONSTANTS =====================
const SECONDS_PER_MINUTE = 60;
const SECONDS_PER_DAY = 86400;
const MILLISECONDS_PER_SECOND = 1000;
const TEMPERATURE_MIN = -100;
const TEMPERATURE_MAX = 200;
// Temperature: optional minus, digits, optionally a decimal point or comma and more digits (e.g. -1,5).
const TEMPERATURE_PATTERN = '/^-?[0-9]+([.,][0-9]+)?$/';
// Sample request parameters: one letter each, so collectors send as little text as possible.
const PARAMETER_SENSOR = 's';
const PARAMETER_TEMPERATURE = 't';
const PARAMETER_KEY = 'k';
const SAMPLE_PARAMETERS = [PARAMETER_SENSOR, PARAMETER_TEMPERATURE, PARAMETER_KEY];
// Sensor name: lowercase letters and digits, words separated by single hyphens (e.g. home-garage).
const SENSOR_NAME_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/';
const SENSOR_NAME_MAX_LENGTH = 40;
// API key (required): letters and digits only, so it never needs URL encoding.
const API_KEY_PATTERN = '/^[A-Za-z0-9]+$/';
const API_KEY_MIN_LENGTH = 8;
const DEFAULT_HISTORY_DAYS = 7;
// Formats of ?latest=<sensor-name>&format=...
const LATEST_FORMAT_JSON = 'json';
const LATEST_FORMAT_TEXT = 'text';
// Expired samples are purged on roughly 1 in this many stored samples.
const CLEANUP_ONE_IN = 300;
const DATABASE_BUSY_TIMEOUT_MILLISECONDS = 5000;

// Installer.
const MINIMUM_PHP_VERSION = '7.4.0';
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
