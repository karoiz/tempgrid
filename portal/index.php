<?php
/*
 * TempGrid – simple temperature monitoring portal.
 *
 * Store a sample (GET or POST):
 *   https://your-domain/?n=sensor-name&t=21.5&k=API_KEY
 *
 * Sensor history as JSON:
 *   https://your-domain/?data=sensor-name&days=7       (median-filtered)
 *   https://your-domain/?data=sensor-name&days=7&raw=1 (raw samples)
 *
 * Until the database file exists, the home page shows the installer instead of the charts.
 *
 * Full protocol: docs/protocol.md
 */

// ===================== CONFIGURATION =====================
// Local settings (including the API key) live in config.php, which is never committed.
// Template: config.example.php. The defaults below apply to settings missing from config.php.
if (is_file(__DIR__ . '/config.php')) {
    require __DIR__ . '/config.php';
}
defined('API_KEY')         || define('API_KEY', '');        // required; the portal does not accept samples without a valid key;
                                                             // generate one with: openssl rand -hex 6
defined('DB_PATH')         || define('DB_PATH', __DIR__ . '/data/temps.db');
defined('TIMEZONE')        || define('TIMEZONE', 'Europe/Warsaw');
defined('MIN_INTERVAL_MINUTES') || define('MIN_INTERVAL_MINUTES', 9);  // between stored samples of one sensor; fractions allowed; 0 = store all
defined('RETENTION_DAYS')  || define('RETENTION_DAYS', 90);
defined('HIDE_AFTER_DAYS') || define('HIDE_AFTER_DAYS', 7);
defined('STALE_MINUTES')   || define('STALE_MINUTES', 30);
defined('MEDIAN_FILTER')   || define('MEDIAN_FILTER', true);
defined('PAGE_TITLE')      || define('PAGE_TITLE', 'TempGrid');
defined('LANGUAGE')        || define('LANGUAGE', 'en');     // user interface language: 'en' or 'pl'
defined('LABELS')          || define('LABELS', []);         // optional display names: sensor name => label
// ========================================================

const SECONDS_PER_MINUTE = 60;
const SECONDS_PER_DAY = 86400;
const MILLISECONDS_PER_SECOND = 1000;
const TEMPERATURE_MIN = -100;
const TEMPERATURE_MAX = 200;
// Sensor name: lowercase letters and digits, words separated by single hyphens (e.g. home-garage).
const SENSOR_NAME_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/';
const SENSOR_NAME_MAX_LENGTH = 40;
// API key (required): letters and digits only, so it never needs URL encoding.
const API_KEY_PATTERN = '/^[A-Za-z0-9]+$/';
const API_KEY_MIN_LENGTH = 8;
const DEFAULT_HISTORY_DAYS = 7;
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

// Styles shared by the home page and the installer page.
const BASE_STYLES = <<<'CSS'
:root {
  --background: #f4f5f7;
  --card: #ffffff;
  --text: #1d2330;
  --muted: #6b7385;
  --border: #e2e5ea;
  --accent: #2f6fdb;
  --grid: rgba(0, 0, 0, .07);
  --warning-background: #fff3d6;
  --warning-text: #8a5a00;
  --ok: #1e8a3c;
  --error: #c62828;
}

@media (prefers-color-scheme: dark) {
  :root {
    --background: #14171c;
    --card: #1d2128;
    --text: #e6e9ef;
    --muted: #9098a8;
    --border: #2c323c;
    --accent: #6ea1ff;
    --grid: rgba(255, 255, 255, .08);
    --warning-background: #3a2f14;
    --warning-text: #f0c060;
  --ok: #5fd07f;
  --error: #ff6b6b;
  }
}

* {
  box-sizing: border-box;
}

body {
  margin: 0;
  background: var(--background);
  color: var(--text);
  font: 15px/1.4 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
}

header {
  max-width: 1800px;
  margin: 0 auto;
  padding: 18px 16px 6px;
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: baseline;
  gap: 12px;
}

h1 {
  margin: 0;
  font-size: 22px;
}

.page-info {
  color: var(--muted);
  font-size: 13px;
}

main {
  max-width: 1800px;
  margin: 0 auto;
  padding: 10px 16px 30px;
  display: flex;
  flex-direction: column;
  gap: 18px;
}
CSS;

// User interface texts. Protocol responses (OK, ERR …) are not translated.
const UI_TEXT = [
    'en' => [
        'locale'         => 'en-GB',
        'dateFormat'     => 'd.m.Y H:i',
        'asOf'           => 'As of',
        'headerHint'     => 'charts: last 24 h · click a chart to see the week',
        'cardHint'       => 'last 24 h · click to see 7 days',
        'days7'          => '7 days',
        'days30'         => '30 days',
        'rawData'        => 'raw data',
        'close'          => 'Close',
        'lastReading'    => 'last reading: ',
        'noNewData'      => 'no new data',
        'loading'        => 'Loading…',
        'readings'       => 'readings',
        'average'        => 'average',
        'noDataInPeriod' => 'No data in this period.',
        'loadFailed'     => 'Could not load data.',
        'emptyState'     => 'No data yet. Send the first reading, e.g.: ',
        'keyHint'        => 'Replace API_KEY with the key set in config.php.',
        'databaseError'  => 'Database error – check permissions for ',
        'configurationError' => 'Configuration error: API_KEY in config.php is not set correctly, so samples are rejected. How to set it is described in the comment above API_KEY in config.php (template: config.example.php).',

        // Installer (%s = value filled in by ui_format()).
        'installTitle'              => 'installation',
        'installIntro'              => 'The portal is not installed yet: its database does not exist. Review the checks and the planned actions below, then click Install. Nothing is created before you do.',
        'checksHeading'             => 'Checks',
        'actionsHeading'            => 'What the installer will do',
        'installButton'             => 'Install',
        'cannotInstall'             => 'Installation is not possible until the errors above are fixed.',
        'manualSetup'               => 'If PHP cannot create the database directory, create it yourself (e.g. over SSH) and make it writable by PHP:',
        'checkAgain'                => 'Check again',
        'checkPhp'                  => 'PHP version',
        'phpTooOld'                 => '%s – version %s or newer is required',
        'checkSqlite'               => 'SQLite support',
        'sqliteMissing'             => 'the pdo_sqlite extension is not enabled',
        'checkConfig'               => 'Configuration',
        'configLoaded'              => 'config.php loaded',
        'configMissing'             => 'config.php not found – default settings are used (template: config.example.php)',
        'checkApiKey'               => 'API key',
        'apiKeySet'                 => 'set',
        'apiKeyInvalid'             => 'API_KEY in config.php is not set correctly – see the comment above it in config.php (template: config.example.php)',
        'checkDirectory'            => 'Database directory',
        'directoryWritable'         => '%s exists and is writable',
        'directoryNotWritable'      => '%s exists but PHP cannot write to it',
        'directoryWillBeCreated'    => '%s does not exist yet and will be created',
        'directoryCannotBeCreated'  => '%s cannot be created – PHP cannot write to %s',
        'checkLocation'             => 'Database location',
        'locationOutside'           => 'outside the web root – not reachable over HTTP',
        'locationInside'            => 'inside the web root – anyone could download the database unless HTTP access to its directory is blocked',
        'locationUnknown'           => 'the web root is unknown – make sure the database cannot be downloaded over HTTP',
        'checkProtection'           => 'HTTP protection',
        'protectionHtaccessExists'  => '%s already exists; the installer will not change it – check that it denies access',
        'protectionHtaccessMissing' => 'the directory is not protected yet – keep the .htaccess option below selected',
        'protectionNginx'           => 'nginx ignores .htaccess files – add this block to the server configuration:',
        'protectionUnknownServer'   => 'unrecognized web server (%s) – block HTTP access to the directory in its configuration',
        'actionCreateDirectory'     => 'Create the directory %s (permissions %s).',
        'actionCreateHtaccess'      => 'Create %s that blocks HTTP access to the directory:',
        'actionCreateDatabase'      => 'Create the database %s with the table readings.',
        'reportHeading'             => 'Installation result',
        'reportDirectoryCreated'    => 'Directory created: %s',
        'reportDirectoryFailed'     => 'Could not create the directory %s: %s',
        'reportHtaccessCreated'     => 'File created: %s',
        'reportHtaccessFailed'      => 'Could not create %s: %s',
        'reportDatabaseCreated'     => 'Database created: %s',
        'reportDatabaseFailed'      => 'Could not create the database %s: %s',
        'reportSuccess'             => 'The portal is installed.',
        'reportFailure'             => 'Installation did not finish. Fix the problem and try again.',
        'verifyProtection'          => 'Check the protection: this link must return 403 (Forbidden), not download the file:',
        'openPortal'                => 'Open the portal',
    ],
    'pl' => [
        'locale'         => 'pl-PL',
        'dateFormat'     => 'd.m.Y H:i',
        'asOf'           => 'Stan na',
        'headerHint'     => 'wykresy: ostatnie 24 h · kliknij, aby zobaczyć tydzień',
        'cardHint'       => 'ostatnie 24 h · kliknij, aby zobaczyć 7 dni',
        'days7'          => '7 dni',
        'days30'         => '30 dni',
        'rawData'        => 'surowe dane',
        'close'          => 'Zamknij',
        'lastReading'    => 'ostatni pomiar: ',
        'noNewData'      => 'brak nowych danych',
        'loading'        => 'Wczytywanie…',
        'readings'       => 'pomiarów',
        'average'        => 'średnia',
        'noDataInPeriod' => 'Brak danych w tym okresie.',
        'loadFailed'     => 'Nie udało się pobrać danych.',
        'emptyState'     => 'Brak danych. Wyślij pierwszy pomiar, np.: ',
        'keyHint'        => 'Zamień API_KEY na klucz ustawiony w config.php.',
        'databaseError'  => 'Błąd bazy danych – sprawdź uprawnienia do ',
        'configurationError' => 'Błąd konfiguracji: API_KEY w config.php jest ustawiony niepoprawnie, więc próbki są odrzucane. Jak go ustawić, opisuje komentarz przy API_KEY w config.php (wzór: config.example.php).',

        'installTitle'              => 'instalacja',
        'installIntro'              => 'Portal nie jest jeszcze zainstalowany: jego baza danych nie istnieje. Przejrzyj poniższe sprawdzenia i planowane działania, a potem kliknij „Zainstaluj”. Do tego momentu nic nie zostanie utworzone.',
        'checksHeading'             => 'Sprawdzenia',
        'actionsHeading'            => 'Co zrobi instalator',
        'installButton'             => 'Zainstaluj',
        'cannotInstall'             => 'Instalacja nie jest możliwa, dopóki powyższe błędy nie zostaną usunięte.',
        'manualSetup'               => 'Jeśli PHP nie może utworzyć katalogu bazy, utwórz go samodzielnie (np. przez SSH) i nadaj PHP prawo zapisu:',
        'checkAgain'                => 'Sprawdź ponownie',
        'checkPhp'                  => 'Wersja PHP',
        'phpTooOld'                 => '%s – wymagana jest wersja %s lub nowsza',
        'checkSqlite'               => 'Obsługa SQLite',
        'sqliteMissing'             => 'rozszerzenie pdo_sqlite nie jest włączone',
        'checkConfig'               => 'Konfiguracja',
        'configLoaded'              => 'wczytano config.php',
        'configMissing'             => 'nie znaleziono config.php – używane są ustawienia domyślne (wzór: config.example.php)',
        'checkApiKey'               => 'Klucz API',
        'apiKeySet'                 => 'ustawiony',
        'apiKeyInvalid'             => 'API_KEY w config.php jest ustawiony niepoprawnie – zobacz komentarz przy nim w config.php (wzór: config.example.php)',
        'checkDirectory'            => 'Katalog bazy',
        'directoryWritable'         => '%s istnieje i ma prawo zapisu',
        'directoryNotWritable'      => '%s istnieje, ale PHP nie może w nim zapisywać',
        'directoryWillBeCreated'    => '%s jeszcze nie istnieje i zostanie utworzony',
        'directoryCannotBeCreated'  => 'nie można utworzyć %s – PHP nie ma prawa zapisu w %s',
        'checkLocation'             => 'Położenie bazy',
        'locationOutside'           => 'poza katalogiem WWW – niedostępna przez HTTP',
        'locationInside'            => 'w katalogu WWW – każdy mógłby pobrać bazę, jeśli dostęp HTTP do jej katalogu nie zostanie zablokowany',
        'locationUnknown'           => 'nie udało się ustalić katalogu WWW – upewnij się, że bazy nie da się pobrać przez HTTP',
        'checkProtection'           => 'Ochrona HTTP',
        'protectionHtaccessExists'  => '%s już istnieje; instalator go nie zmieni – sprawdź, czy blokuje dostęp',
        'protectionHtaccessMissing' => 'katalog nie jest jeszcze chroniony – zostaw zaznaczoną opcję .htaccess poniżej',
        'protectionNginx'           => 'nginx ignoruje pliki .htaccess – dodaj ten blok do konfiguracji serwera:',
        'protectionUnknownServer'   => 'nierozpoznany serwer WWW (%s) – zablokuj dostęp HTTP do katalogu w jego konfiguracji',
        'actionCreateDirectory'     => 'Utworzenie katalogu %s (uprawnienia %s).',
        'actionCreateHtaccess'      => 'Utworzenie pliku %s, który blokuje dostęp HTTP do katalogu:',
        'actionCreateDatabase'      => 'Utworzenie bazy %s z tabelą readings.',
        'reportHeading'             => 'Wynik instalacji',
        'reportDirectoryCreated'    => 'Utworzono katalog: %s',
        'reportDirectoryFailed'     => 'Nie udało się utworzyć katalogu %s: %s',
        'reportHtaccessCreated'     => 'Utworzono plik: %s',
        'reportHtaccessFailed'      => 'Nie udało się utworzyć %s: %s',
        'reportDatabaseCreated'     => 'Utworzono bazę: %s',
        'reportDatabaseFailed'      => 'Nie udało się utworzyć bazy %s: %s',
        'reportSuccess'             => 'Portal jest zainstalowany.',
        'reportFailure'             => 'Instalacja nie została dokończona. Usuń problem i spróbuj ponownie.',
        'verifyProtection'          => 'Sprawdź ochronę: ten link musi zwrócić błąd 403 (Forbidden), a nie pobrać plik:',
        'openPortal'                => 'Przejdź do portalu',
    ],
];

date_default_timezone_set(TIMEZONE);


// ===================== HELPERS =====================

function current_language(): string {
    if (array_key_exists(LANGUAGE, UI_TEXT)) {
        return LANGUAGE;
    }
    return 'en';
}

function ui_text(string $key): string {
    return UI_TEXT[current_language()][$key];
}

function html(string $text): string {
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function is_valid_sensor_name($value): bool {
    if (!is_string($value)) {
        return false;
    }
    if (strlen($value) > SENSOR_NAME_MAX_LENGTH) {
        return false;
    }
    return preg_match(SENSOR_NAME_PATTERN, $value) === 1;
}

/* API_KEY is required: at least API_KEY_MIN_LENGTH characters, letters and digits only. */
function is_api_key_valid(): bool {
    if (!is_string(API_KEY)) {
        return false;
    }
    if (strlen(API_KEY) < API_KEY_MIN_LENGTH) {
        return false;
    }
    return preg_match(API_KEY_PATTERN, API_KEY) === 1;
}

/* Sends one line of plain text with the given HTTP status and ends the request. */
function respond_plain_text(int $statusCode, string $line): void {
    http_response_code($statusCode);
    echo $line . "\n";
    exit;
}

/* Sends {"error":"<code>"} with the given HTTP status and ends the request. */
function respond_json_error(int $statusCode, string $errorCode): void {
    http_response_code($statusCode);
    echo json_encode(['error' => $errorCode]);
    exit;
}


// ===================== DATABASE =====================

/*
 * Path with backslashes turned into slashes, repeated slashes collapsed and "." / ".." segments
 * resolved, e.g. "//data/./temps.db" becomes "/data/temps.db". Works for paths that do not exist yet.
 * Needed because __DIR__ is "/" on some hostings, so __DIR__ . '/data/temps.db' gives "//data/temps.db".
 */
function clean_path(string $path): string {
    $pathWithSlashes = str_replace('\\', '/', $path);
    $isAbsolute = strpos($pathWithSlashes, '/') === 0;

    $segments = [];
    foreach (explode('/', $pathWithSlashes) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        $canGoUp = count($segments) > 0 && end($segments) !== '..';
        if ($segment === '..' && $canGoUp) {
            array_pop($segments);
            continue;
        }
        if ($segment === '..' && $isAbsolute) {
            // Above the root there is nothing to go up to.
            continue;
        }
        $segments[] = $segment;
    }

    $cleanedPath = implode('/', $segments);
    if ($isAbsolute) {
        $cleanedPath = '/' . $cleanedPath;
    }
    if ($cleanedPath === '') {
        $cleanedPath = '.';
    }
    return $cleanedPath;
}

/* DB_PATH in its cleaned form; use this instead of DB_PATH everywhere. */
function database_file_path(): string {
    return clean_path(DB_PATH);
}

/* The portal counts as installed once its database file exists (created by the installer). */
function is_portal_installed(): bool {
    return is_file(database_file_path());
}

function open_database_connection(): PDO {
    $connection = new PDO('sqlite:' . database_file_path());
    $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $connection->exec('PRAGMA journal_mode=WAL');
    $connection->exec('PRAGMA busy_timeout=' . DATABASE_BUSY_TIMEOUT_MILLISECONDS);
    return $connection;
}

/*
 * Returns the shared database connection. It never creates the database file:
 * that is the installer's job, so a missing file is reported instead of silently recreated.
 */
function database(): PDO {
    static $connection = null;
    if ($connection !== null) {
        return $connection;
    }

    if (!is_portal_installed()) {
        throw new RuntimeException('Database file does not exist: ' . database_file_path());
    }

    $connection = open_database_connection();
    return $connection;
}

/* Creates the table and indexes. Table and column names (readings: sensor, ts, temp) are part of the schema contract. */
function create_database_schema(PDO $connection): void {
    $connection->exec('CREATE TABLE IF NOT EXISTS readings (
                           sensor TEXT    NOT NULL,
                           ts     INTEGER NOT NULL,
                           temp   REAL    NOT NULL)');
    $connection->exec('CREATE INDEX IF NOT EXISTS idx_sensor_ts ON readings(sensor, ts)');
    $connection->exec('CREATE INDEX IF NOT EXISTS idx_ts ON readings(ts)');
}

/* Unix timestamp of the sensor's most recent stored sample, or 0 if it has none. */
function last_stored_timestamp(string $sensorName): int {
    $query = database()->prepare('SELECT MAX(ts) FROM readings WHERE sensor = ?');
    $query->execute([$sensorName]);
    return (int)$query->fetchColumn();
}

function store_sample(string $sensorName, int $timestamp, float $temperature): void {
    $query = database()->prepare('INSERT INTO readings (sensor, ts, temp) VALUES (?, ?, ?)');
    $query->execute([$sensorName, $timestamp, $temperature]);
}

function delete_expired_samples(int $now): void {
    $oldestKeptTimestamp = $now - RETENTION_DAYS * SECONDS_PER_DAY;
    $query = database()->prepare('DELETE FROM readings WHERE ts < ?');
    $query->execute([$oldestKeptTimestamp]);
}

/* Converts a database row to a chart point: [time in ms since 1970-01-01 UTC, temperature in °C]. */
function row_to_point(array $row): array {
    $timestampMilliseconds = (int)$row['ts'] * MILLISECONDS_PER_SECOND;
    $temperature = round((float)$row['temp'], 2);
    return [$timestampMilliseconds, $temperature];
}

/*
 * Chart points of one sensor from $fromTimestamp until now, ascending by time.
 * One extra sample from before the window is loaded so that the first point
 * in the window can be median-filtered too; it is removed before returning.
 */
function load_sensor_points(string $sensorName, int $fromTimestamp, bool $applyMedianFilter): array {
    $points = [];

    $previousSampleQuery = database()->prepare(
        'SELECT ts, temp FROM readings WHERE sensor = ? AND ts < ? ORDER BY ts DESC LIMIT 1'
    );
    $previousSampleQuery->execute([$sensorName, $fromTimestamp]);
    $previousSample = $previousSampleQuery->fetch(PDO::FETCH_ASSOC);
    if ($previousSample !== false) {
        $points[] = row_to_point($previousSample);
    }

    $windowQuery = database()->prepare(
        'SELECT ts, temp FROM readings WHERE sensor = ? AND ts >= ? ORDER BY ts'
    );
    $windowQuery->execute([$sensorName, $fromTimestamp]);
    foreach ($windowQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $points[] = row_to_point($row);
    }

    if ($applyMedianFilter) {
        $points = median_filter($points);
    }

    $fromMilliseconds = $fromTimestamp * MILLISECONDS_PER_SECOND;
    $pointsInWindow = array_filter(
        $points,
        fn(array $point): bool => $point[0] >= $fromMilliseconds
    );
    return array_values($pointsInWindow);
}


// ===================== MEDIAN FILTER =====================

function median_of_three(float $first, float $second, float $third): float {
    return max(min($first, $second), min(max($first, $second), $third));
}

/*
 * Median filter with a window of 3: each point becomes the median of
 * (previous, current, next). A single spike disappears completely, while a real
 * temperature change (2+ consecutive readings) is preserved. The first and last
 * points have no neighbour on one side, so they use the median of the 3 edge points
 * (the last point does not wait for the next reading).
 * $points = [[timestamp, temperature], ...] sorted ascending by time.
 */
function median_filter(array $points): array {
    $count = count($points);
    if ($count < 3) {
        return $points;
    }

    $temperatures = array_column($points, 1);
    $filtered = $points;

    for ($index = 1; $index < $count - 1; $index++) {
        $filtered[$index][1] = median_of_three(
            $temperatures[$index - 1],
            $temperatures[$index],
            $temperatures[$index + 1]
        );
    }

    $filtered[0][1] = median_of_three(
        $temperatures[0],
        $temperatures[1],
        $temperatures[2]
    );
    $lastIndex = $count - 1;
    $filtered[$lastIndex][1] = median_of_three(
        $temperatures[$lastIndex - 2],
        $temperatures[$lastIndex - 1],
        $temperatures[$lastIndex]
    );

    return $filtered;
}


// ===================== REQUEST HANDLERS =====================

/* 1. Store a sample: ?n=<sensor>&t=<temperature>[&k=<key>]. Order of checks follows the protocol. */
function handle_store_sample(): void {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');

    // A misconfigured key is a server-side problem: reject everything until it is fixed.
    if (!is_api_key_valid()) {
        respond_plain_text(500, 'ERR config');
    }

    $providedKey = (string)($_REQUEST['k'] ?? '');
    if (!hash_equals(API_KEY, $providedKey)) {
        respond_plain_text(403, 'ERR key');
    }

    $sensorName = $_REQUEST['n'];
    if (!is_valid_sensor_name($sensorName)) {
        respond_plain_text(400, 'ERR name');
    }

    // Accept both a decimal point and a decimal comma ("21.5" and "21,5").
    $temperatureText = str_replace(',', '.', (string)$_REQUEST['t']);
    if (!is_numeric($temperatureText)) {
        respond_plain_text(400, 'ERR temp');
    }

    $temperature = (float)$temperatureText;
    if ($temperature < TEMPERATURE_MIN || $temperature > TEMPERATURE_MAX) {
        respond_plain_text(400, 'ERR range');
    }

    if (!is_portal_installed()) {
        respond_plain_text(503, 'ERR setup');
    }

    try {
        $now = time();

        $minimumIntervalSeconds = MIN_INTERVAL_MINUTES * SECONDS_PER_MINUTE;
        if ($minimumIntervalSeconds > 0) {
            $lastStoredTimestamp = last_stored_timestamp($sensorName);
            $hasPreviousSample = $lastStoredTimestamp > 0;
            $secondsSinceLastSample = $now - $lastStoredTimestamp;
            if ($hasPreviousSample && $secondsSinceLastSample < $minimumIntervalSeconds) {
                // Too soon after the previous stored sample of this sensor.
                respond_plain_text(200, 'OK skipped');
            }
        }

        store_sample($sensorName, $now, $temperature);

        if (mt_rand(1, CLEANUP_ONE_IN) === 1) {
            delete_expired_samples($now);
        }
    } catch (Throwable $error) {
        respond_plain_text(500, 'ERR db');
    }

    respond_plain_text(200, 'OK');
}

/* 2. Sensor history as JSON: ?data=<sensor>&days=<1..RETENTION_DAYS>[&raw=1]. */
function handle_history_request(): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $sensorName = $_GET['data'];
    if (!is_valid_sensor_name($sensorName)) {
        respond_json_error(400, 'name');
    }

    if (!is_portal_installed()) {
        respond_json_error(503, 'setup');
    }

    $requestedDays = (int)($_GET['days'] ?? DEFAULT_HISTORY_DAYS);
    $days = max(1, min(RETENTION_DAYS, $requestedDays));

    $rawRequested = !empty($_GET['raw']);
    $applyMedianFilter = MEDIAN_FILTER && !$rawRequested;

    $fromTimestamp = time() - $days * SECONDS_PER_DAY;
    try {
        $points = load_sensor_points($sensorName, $fromTimestamp, $applyMedianFilter);
    } catch (Throwable $error) {
        respond_json_error(500, 'db');
    }

    // Field names are part of the protocol (docs/protocol.md).
    echo json_encode([
        'sensor'   => $sensorName,
        'days'     => $days,
        'filtered' => $applyMedianFilter,
        'points'   => $points,
    ]);
    exit;
}

/*
 * 3. Home page data: one card per sensor that reported within HIDE_AFTER_DAYS,
 * with its current value and the points of the last 24 hours.
 */
function load_sensor_cards(int $now): array {
    // In SQLite, with MAX(ts) the bare column `temp` comes from the same row as the maximum.
    $latestSamples = database()
        ->query('SELECT sensor, temp, MAX(ts) AS ts FROM readings GROUP BY sensor ORDER BY sensor')
        ->fetchAll(PDO::FETCH_ASSOC);

    $hideIfLastSampleBefore = $now - HIDE_AFTER_DAYS * SECONDS_PER_DAY;
    $lastDayStart = $now - SECONDS_PER_DAY;
    $cards = [];

    foreach ($latestSamples as $latestSample) {
        $sensorName = $latestSample['sensor'];
        $lastReadingTimestamp = (int)$latestSample['ts'];

        if ($lastReadingTimestamp < $hideIfLastSampleBefore) {
            continue;
        }

        $lastDayPoints = load_sensor_points($sensorName, $lastDayStart, MEDIAN_FILTER);

        // Current value = last (filtered) point of the last 24 h,
        // or the raw latest sample if there is nothing in that window.
        if (count($lastDayPoints) > 0) {
            $lastPoint = end($lastDayPoints);
            $currentTemperature = $lastPoint[1];
        } else {
            $currentTemperature = round((float)$latestSample['temp'], 2);
        }

        $cards[] = [
            'name'               => $sensorName,
            'label'              => LABELS[$sensorName] ?? $sensorName,
            'currentTemperature' => $currentTemperature,
            'lastReadingMs'      => $lastReadingTimestamp * MILLISECONDS_PER_SECOND,
            'lastDayPoints'      => $lastDayPoints,
        ];
    }

    return $cards;
}


// ===================== INSTALLER =====================
// Shown instead of the home page until the database file exists. It first only reports
// what it found and what it would do; files are created only after the user clicks Install.

const CHECK_OK = 'ok';
const CHECK_WARNING = 'warning';
const CHECK_ERROR = 'error';

const WEB_SERVER_APACHE = 'apache';   // Apache and LiteSpeed: both read .htaccess
const WEB_SERVER_NGINX = 'nginx';
const WEB_SERVER_OTHER = 'other';

/* Translated UI text with %s placeholders filled in. */
function ui_format(string $key, string ...$values): string {
    return sprintf(ui_text($key), ...$values);
}

function database_directory(): string {
    return dirname(database_file_path());
}

function htaccess_path(): string {
    return database_directory() . '/' . HTACCESS_FILE_NAME;
}

function normalize_path_separators(string $path): string {
    return rtrim(str_replace('\\', '/', $path), '/');
}

/* The closest directory on the way up from $path (itself included) that already exists. */
function nearest_existing_directory(string $path): string {
    $directory = $path;
    while (!is_dir($directory)) {
        $parentDirectory = dirname($directory);
        if ($parentDirectory === $directory) {
            break;
        }
        $directory = $parentDirectory;
    }
    return $directory;
}

/* Absolute path with symbolic links resolved, also for paths that do not exist yet. */
function resolve_path(string $path): string {
    $existingDirectory = nearest_existing_directory($path);
    $missingPart = substr(normalize_path_separators($path), strlen(normalize_path_separators($existingDirectory)));
    $resolvedExistingDirectory = realpath($existingDirectory);
    if ($resolvedExistingDirectory === false) {
        $resolvedExistingDirectory = $existingDirectory;
    }
    return normalize_path_separators($resolvedExistingDirectory) . $missingPart;
}

/* Resolved document root of the web server, or null when the server does not report it. */
function web_root(): ?string {
    $documentRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($documentRoot === '') {
        return null;
    }
    $resolvedDocumentRoot = realpath($documentRoot);
    if ($resolvedDocumentRoot === false) {
        return null;
    }
    return normalize_path_separators($resolvedDocumentRoot);
}

function is_database_inside_web_root(): ?bool {
    $webRoot = web_root();
    if ($webRoot === null) {
        return null;
    }
    $databasePath = resolve_path(database_file_path());
    return strpos($databasePath, $webRoot . '/') === 0;
}

/* URL path of the database file (e.g. /data/temps.db), or null when it is outside the web root. */
function database_url_path(): ?string {
    if (is_database_inside_web_root() !== true) {
        return null;
    }
    $relativePath = substr(resolve_path(database_file_path()), strlen(web_root()));
    return $relativePath;
}

function detect_web_server(): string {
    $serverSoftware = strtolower((string)($_SERVER['SERVER_SOFTWARE'] ?? ''));
    if (strpos($serverSoftware, 'apache') !== false) {
        return WEB_SERVER_APACHE;
    }
    if (strpos($serverSoftware, 'litespeed') !== false) {
        return WEB_SERVER_APACHE;
    }
    if (strpos($serverSoftware, 'nginx') !== false) {
        return WEB_SERVER_NGINX;
    }
    return WEB_SERVER_OTHER;
}

/* Name of the system user PHP runs as, or null when it cannot be determined. */
function php_process_user(): ?string {
    if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
        return null;
    }
    $userInfo = posix_getpwuid(posix_geteuid());
    if ($userInfo === false) {
        return null;
    }
    return $userInfo['name'];
}

/*
 * The .htaccess option is offered when the database may be reachable over HTTP
 * (inside the web root, or the web root is unknown), the server may read .htaccess
 * and no such file exists yet.
 */
function is_htaccess_option_offered(): bool {
    if (is_database_inside_web_root() === false) {
        return false;
    }
    if (detect_web_server() === WEB_SERVER_NGINX) {
        return false;
    }
    return !file_exists(htaccess_path());
}

function make_check(string $status, string $titleKey, string $detail): array {
    return [
        'status' => $status,
        'title'  => ui_text($titleKey),
        'detail' => $detail,
    ];
}

function check_php_version(): array {
    if (version_compare(PHP_VERSION, MINIMUM_PHP_VERSION, '>=')) {
        return make_check(CHECK_OK, 'checkPhp', PHP_VERSION);
    }
    return make_check(CHECK_ERROR, 'checkPhp', ui_format('phpTooOld', PHP_VERSION, MINIMUM_PHP_VERSION));
}

function check_sqlite_support(): array {
    if (extension_loaded('pdo_sqlite')) {
        return make_check(CHECK_OK, 'checkSqlite', 'pdo_sqlite');
    }
    return make_check(CHECK_ERROR, 'checkSqlite', ui_text('sqliteMissing'));
}

function check_configuration_file(): array {
    if (is_file(__DIR__ . '/config.php')) {
        return make_check(CHECK_OK, 'checkConfig', ui_text('configLoaded'));
    }
    return make_check(CHECK_WARNING, 'checkConfig', ui_text('configMissing'));
}

function check_api_key(): array {
    if (!is_api_key_valid()) {
        return make_check(CHECK_ERROR, 'checkApiKey', ui_text('apiKeyInvalid'));
    }
    return make_check(CHECK_OK, 'checkApiKey', ui_text('apiKeySet'));
}

function check_database_directory(): array {
    $directory = database_directory();

    if (is_dir($directory)) {
        if (is_writable($directory)) {
            return make_check(CHECK_OK, 'checkDirectory', ui_format('directoryWritable', $directory));
        }
        return make_check(CHECK_ERROR, 'checkDirectory', ui_format('directoryNotWritable', $directory));
    }

    $existingParentDirectory = nearest_existing_directory($directory);
    if (is_writable($existingParentDirectory)) {
        return make_check(CHECK_OK, 'checkDirectory', ui_format('directoryWillBeCreated', $directory));
    }
    return make_check(CHECK_ERROR, 'checkDirectory', ui_format('directoryCannotBeCreated', $directory, $existingParentDirectory));
}

function check_database_location(): array {
    $isInsideWebRoot = is_database_inside_web_root();
    if ($isInsideWebRoot === null) {
        return make_check(CHECK_WARNING, 'checkLocation', ui_text('locationUnknown'));
    }
    if ($isInsideWebRoot) {
        return make_check(CHECK_WARNING, 'checkLocation', ui_text('locationInside'));
    }
    return make_check(CHECK_OK, 'checkLocation', ui_text('locationOutside'));
}

/* Only relevant when the database is inside the web root. */
function check_http_protection(): array {
    $webServer = detect_web_server();

    if ($webServer === WEB_SERVER_NGINX) {
        return make_check(CHECK_WARNING, 'checkProtection', ui_text('protectionNginx'));
    }
    if (file_exists(htaccess_path())) {
        return make_check(CHECK_OK, 'checkProtection', ui_format('protectionHtaccessExists', htaccess_path()));
    }
    if ($webServer === WEB_SERVER_APACHE) {
        return make_check(CHECK_WARNING, 'checkProtection', ui_text('protectionHtaccessMissing'));
    }
    $serverSoftware = (string)($_SERVER['SERVER_SOFTWARE'] ?? '?');
    return make_check(CHECK_WARNING, 'checkProtection', ui_format('protectionUnknownServer', $serverSoftware));
}

function run_installation_checks(): array {
    $checks = [
        check_php_version(),
        check_sqlite_support(),
        check_configuration_file(),
        check_api_key(),
        check_database_directory(),
        check_database_location(),
    ];
    if (is_database_inside_web_root() === true) {
        $checks[] = check_http_protection();
    }
    return $checks;
}

function has_failed_check(array $checks): bool {
    foreach ($checks as $check) {
        if ($check['status'] === CHECK_ERROR) {
            return true;
        }
    }
    return false;
}

/* nginx has no .htaccess; this block goes into the server configuration instead. */
function nginx_protection_snippet(): string {
    $databaseUrlPath = database_url_path();
    $directoryUrlPath = dirname($databaseUrlPath);
    // Block the whole directory; if the database sits directly in the web root, block the file
    // prefix instead (it also covers SQLite's -wal and -shm files).
    $blockedUrlPrefix = $directoryUrlPath . '/';
    if ($directoryUrlPath === '/') {
        $blockedUrlPrefix = $databaseUrlPath;
    }
    return 'location ^~ ' . $blockedUrlPrefix . ' {' . "\n"
         . '    deny all;' . "\n"
         . '}';
}

/* Shell commands for creating the database directory by hand when PHP cannot do it. */
function manual_setup_commands(): string {
    $quotedDirectory = escapeshellarg(database_directory());
    $commands = 'mkdir -p ' . $quotedDirectory . "\n";
    $phpUser = php_process_user();
    if ($phpUser !== null) {
        $commands .= 'chown ' . escapeshellarg($phpUser) . ' ' . $quotedDirectory . "\n";
    }
    $commands .= 'chmod ' . decoct(DATABASE_DIRECTORY_PERMISSIONS) . ' ' . $quotedDirectory;
    return $commands;
}

/* Text of the last PHP warning, used to explain why a file operation failed. */
function last_php_error_message(): string {
    $lastError = error_get_last();
    if ($lastError === null) {
        return '?';
    }
    return $lastError['message'];
}

function make_report_entry(string $status, string $text): array {
    return [
        'status' => $status,
        'text'   => $text,
    ];
}

/*
 * Creates the directory, the optional .htaccess and the database, in this order, so the database
 * never exists unprotected. Stops at the first failure. Never overwrites an existing file.
 */
function run_installation(bool $createHtaccess): array {
    $report = [];
    $directory = database_directory();

    if (!is_dir($directory)) {
        $directoryCreated = @mkdir($directory, DATABASE_DIRECTORY_PERMISSIONS, true);
        if (!$directoryCreated) {
            $report[] = make_report_entry(CHECK_ERROR, ui_format('reportDirectoryFailed', $directory, last_php_error_message()));
            return $report;
        }
        // mkdir() applies the umask; set the intended permissions explicitly.
        @chmod($directory, DATABASE_DIRECTORY_PERMISSIONS);
        $report[] = make_report_entry(CHECK_OK, ui_format('reportDirectoryCreated', $directory));
    }

    if ($createHtaccess) {
        $htaccessPath = htaccess_path();
        // Mode 'x' fails if the file already exists, so nothing is ever overwritten.
        $htaccessFile = @fopen($htaccessPath, 'x');
        if ($htaccessFile === false) {
            $report[] = make_report_entry(CHECK_ERROR, ui_format('reportHtaccessFailed', $htaccessPath, last_php_error_message()));
            return $report;
        }
        fwrite($htaccessFile, HTACCESS_CONTENT);
        fclose($htaccessFile);
        $report[] = make_report_entry(CHECK_OK, ui_format('reportHtaccessCreated', $htaccessPath));
    }

    try {
        $connection = open_database_connection();
        create_database_schema($connection);
    } catch (Throwable $error) {
        $report[] = make_report_entry(CHECK_ERROR, ui_format('reportDatabaseFailed', database_file_path(), $error->getMessage()));
        return $report;
    }
    $report[] = make_report_entry(CHECK_OK, ui_format('reportDatabaseCreated', database_file_path()));

    return $report;
}

function report_has_failure(array $report): bool {
    foreach ($report as $entry) {
        if ($entry['status'] === CHECK_ERROR) {
            return true;
        }
    }
    return false;
}

function check_status_symbol(string $status): string {
    if ($status === CHECK_OK) {
        return '✔';
    }
    if ($status === CHECK_WARNING) {
        return '⚠';
    }
    return '✖';
}

/* Installer page: checks and planned actions, or (after Install) the report of what was done. */
function handle_installer(): void {
    header('Cache-Control: no-store');

    $installRequested = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['install']);
    $checksBeforeInstallation = run_installation_checks();
    $report = null;
    if ($installRequested && !has_failed_check($checksBeforeInstallation)) {
        $createHtaccess = is_htaccess_option_offered() && isset($_POST['create_htaccess']);
        $report = run_installation($createHtaccess);
    }

    $checks = run_installation_checks();
    $canInstall = !has_failed_check($checks);
    // Shell commands help only when the problem is the database directory itself.
    $showManualSetup = check_database_directory()['status'] === CHECK_ERROR;
    $isInsideWebRoot = is_database_inside_web_root() === true;
    $showNginxSnippet = $isInsideWebRoot && detect_web_server() === WEB_SERVER_NGINX;
    $htaccessCheckedByDefault = $isInsideWebRoot;
    $databaseUrlPath = database_url_path();

    render_installer_page($checks, $canInstall, $showManualSetup, $showNginxSnippet, $htaccessCheckedByDefault, $databaseUrlPath, $report);
    exit;
}

function render_installer_page(
    array $checks,
    bool $canInstall,
    bool $showManualSetup,
    bool $showNginxSnippet,
    bool $htaccessCheckedByDefault,
    ?string $databaseUrlPath,
    ?array $report
): void {
    $installationSucceeded = $report !== null && !report_has_failure($report);
?><!doctype html>
<html lang="<?= html(current_language()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= html(PAGE_TITLE) ?> – <?= html(ui_text('installTitle')) ?></title>
<style>
<?= BASE_STYLES ?>

header,
main {
  max-width: 900px;
}

section {
  background: var(--card);
  border: 1px solid var(--border);
  border-radius: 12px;
  padding: 14px 18px 16px;
}

h2 {
  margin: 0 0 10px;
  font-size: 17px;
}

ul {
  margin: 0;
  padding: 0;
  list-style: none;
}

li {
  margin: 6px 0;
  display: flex;
  gap: 10px;
}

.status {
  flex: none;
  width: 1.2em;
  text-align: center;
}

.status-ok {
  color: var(--ok);
}

.status-warning {
  color: var(--warning-text);
}

.status-error {
  color: var(--error);
}

.detail {
  color: var(--muted);
}

pre {
  margin: 6px 0 0;
  padding: 8px 10px;
  overflow-x: auto;
  background: var(--background);
  border: 1px solid var(--border);
  border-radius: 8px;
  font-size: 13px;
}

label {
  cursor: pointer;
}

.install-button {
  margin-top: 12px;
  padding: 8px 22px;
  font: inherit;
  border: 1px solid;
  border-radius: 8px;
  cursor: pointer;
  background: var(--accent);
  border-color: var(--accent);
  /* Card colour on the accent keeps the text readable in both light and dark mode. */
  color: var(--card);
  font-weight: 600;
}

a {
  color: var(--accent);
}
</style>
</head>
<body>
<header>
  <h1><?= html(PAGE_TITLE) ?> – <?= html(ui_text('installTitle')) ?></h1>
</header>
<main>

<?php if ($report !== null): ?>
  <section>
    <h2><?= html(ui_text('reportHeading')) ?></h2>
    <ul>
      <?php foreach ($report as $entry): ?>
      <li>
        <span class="status status-<?= html($entry['status']) ?>"><?= check_status_symbol($entry['status']) ?></span>
        <span><?= html($entry['text']) ?></span>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($installationSucceeded): ?>
      <p><strong><?= html(ui_text('reportSuccess')) ?></strong></p>
      <?php if ($databaseUrlPath !== null): ?>
        <p><?= html(ui_text('verifyProtection')) ?> <a href="<?= html($databaseUrlPath) ?>" target="_blank" rel="noopener"><?= html($databaseUrlPath) ?></a></p>
      <?php endif; ?>
      <?php if ($showNginxSnippet): ?>
        <p><?= html(ui_text('protectionNginx')) ?></p>
        <pre><?= html(nginx_protection_snippet()) ?></pre>
      <?php endif; ?>
      <p><a href="?"><?= html(ui_text('openPortal')) ?></a></p>
    <?php else: ?>
      <p><strong><?= html(ui_text('reportFailure')) ?></strong></p>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php if (!$installationSucceeded): ?>
  <?php if ($report === null): ?>
  <section>
    <p><?= html(ui_text('installIntro')) ?></p>
  </section>
  <?php endif; ?>

  <section>
    <h2><?= html(ui_text('checksHeading')) ?></h2>
    <ul>
      <?php foreach ($checks as $check): ?>
      <li>
        <span class="status status-<?= html($check['status']) ?>"><?= check_status_symbol($check['status']) ?></span>
        <span><?= html($check['title']) ?>: <span class="detail"><?= html($check['detail']) ?></span></span>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($showNginxSnippet): ?>
      <pre><?= html(nginx_protection_snippet()) ?></pre>
    <?php endif; ?>
  </section>

  <?php if ($canInstall): ?>
  <section>
    <h2><?= html(ui_text('actionsHeading')) ?></h2>
    <form method="post">
      <ul>
        <?php if (!is_dir(database_directory())): ?>
        <li>
          <span class="status">•</span>
          <span><?= html(ui_format('actionCreateDirectory', database_directory(), decoct(DATABASE_DIRECTORY_PERMISSIONS))) ?></span>
        </li>
        <?php endif; ?>
        <?php if (is_htaccess_option_offered()): ?>
        <li>
          <span class="status"><input type="checkbox" id="create-htaccess" name="create_htaccess" value="1"<?= $htaccessCheckedByDefault ? ' checked' : '' ?>></span>
          <span>
            <label for="create-htaccess"><?= html(ui_format('actionCreateHtaccess', htaccess_path())) ?></label>
            <pre><?= html(HTACCESS_CONTENT) ?></pre>
          </span>
        </li>
        <?php endif; ?>
        <li>
          <span class="status">•</span>
          <span><?= html(ui_format('actionCreateDatabase', database_file_path())) ?></span>
        </li>
      </ul>
      <button type="submit" name="install" value="1" class="install-button"><?= html(ui_text('installButton')) ?></button>
    </form>
  </section>
  <?php else: ?>
  <section>
    <p><?= html(ui_text('cannotInstall')) ?></p>
    <?php if ($showManualSetup): ?>
    <p><?= html(ui_text('manualSetup')) ?></p>
    <pre><?= html(manual_setup_commands()) ?></pre>
    <?php endif; ?>
    <p><a href="?"><?= html(ui_text('checkAgain')) ?></a></p>
  </section>
  <?php endif; ?>
<?php endif; ?>

</main>
</body>
</html>
<?php
}


// ===================== ROUTING =====================

if (isset($_REQUEST['n'], $_REQUEST['t'])) {
    handle_store_sample();
}

if (isset($_GET['data'])) {
    handle_history_request();
}

if (!is_portal_installed()) {
    handle_installer();
}

$configurationErrorMessage = null;
if (!is_api_key_valid()) {
    $configurationErrorMessage = ui_text('configurationError');
}

$sensorCards = [];
$databaseErrorMessage = null;
try {
    $sensorCards = load_sensor_cards(time());
} catch (Throwable $error) {
    $databaseErrorMessage = ui_text('databaseError') . database_file_path();
}

// Flags that make json_encode output safe to embed inside a <script> element.
$jsonForScriptFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;

?><!doctype html>
<html lang="<?= html(current_language()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= html(PAGE_TITLE) ?></title>
<style>
<?= BASE_STYLES ?>

.card {
  background: var(--card);
  border: 1px solid var(--border);
  border-radius: 12px;
  padding: 14px 18px 16px;
  cursor: pointer;
  transition: border-color .15s, transform .15s;
}

.card:hover {
  border-color: var(--accent);
}

.card:focus-visible {
  outline: 2px solid var(--accent);
  outline-offset: 2px;
}

.card-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: baseline;
  gap: 12px;
}

.sensor-name {
  font-size: 22px;
  font-weight: 600;
  word-break: break-word;
}

.sensor-value {
  font-size: 30px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.card-meta {
  margin: 2px 0 8px;
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  color: var(--muted);
  font-size: 13.5px;
}

.stale {
  background: var(--warning-background);
  color: var(--warning-text);
  border-radius: 6px;
  padding: 1px 7px;
}

.card-chart {
  position: relative;
  height: clamp(220px, 32vh, 360px);
}

.card-hint {
  margin-top: 6px;
  color: var(--muted);
  font-size: 12.5px;
  text-align: right;
}

.empty-state {
  background: var(--card);
  border: 1px dashed var(--border);
  border-radius: 12px;
  padding: 24px;
  color: var(--muted);
}

.empty-state code {
  color: var(--text);
}

.configuration-error {
  background: var(--warning-background);
  color: var(--warning-text);
  border-radius: 12px;
  padding: 14px 18px;
  font-weight: 600;
}

dialog {
  width: min(1800px, calc(100vw - 24px));
  max-width: none;
  background: var(--card);
  color: var(--text);
  border: 1px solid var(--border);
  border-radius: 14px;
  padding: 14px 16px 18px;
}

dialog::backdrop {
  background: rgba(0, 0, 0, .55);
}

.dialog-header {
  margin-bottom: 8px;
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
}

.dialog-title {
  font-size: 18px;
  font-weight: 600;
}

.dialog-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.raw-data-toggle {
  margin: 0 6px;
  display: flex;
  align-items: center;
  gap: 4px;
  color: var(--muted);
  font-size: 13px;
  cursor: pointer;
}

button {
  font: inherit;
  background: transparent;
  color: var(--text);
  border: 1px solid var(--border);
  border-radius: 8px;
  padding: 5px 11px;
  cursor: pointer;
}

button.active {
  background: var(--accent);
  border-color: var(--accent);
  color: #fff;
}

.detail-chart {
  position: relative;
  height: min(75vh, 800px);
}

.detail-stats {
  margin-top: 8px;
  color: var(--muted);
  font-size: 13px;
}
</style>
</head>
<body>
<header>
  <h1><?= html(PAGE_TITLE) ?></h1>
  <span class="page-info">
    <?= html(ui_text('asOf')) ?> <?= html(date(ui_text('dateFormat'))) ?> · <?= html(ui_text('headerHint')) ?>
  </span>
</header>

<main id="sensor-cards">
<?php if ($configurationErrorMessage !== null): ?>
  <div class="configuration-error"><?= html($configurationErrorMessage) ?></div>
<?php endif; ?>
<?php if ($databaseErrorMessage !== null): ?>
  <div class="empty-state"><?= html($databaseErrorMessage) ?></div>
<?php endif; ?>
</main>

<dialog id="details-dialog">
  <div class="dialog-header">
    <span class="dialog-title" id="details-title"></span>
    <div class="dialog-controls">
      <button data-days="1">24 h</button>
      <button data-days="7"><?= html(ui_text('days7')) ?></button>
      <button data-days="30"><?= html(ui_text('days30')) ?></button>
      <?php if (MEDIAN_FILTER): ?>
      <label class="raw-data-toggle">
        <input type="checkbox" id="raw-data-checkbox"> <?= html(ui_text('rawData')) ?>
      </label>
      <?php endif; ?>
      <button id="details-close" aria-label="<?= html(ui_text('close')) ?>">✕</button>
    </div>
  </div>
  <div class="detail-chart"><canvas id="details-chart"></canvas></div>
  <div class="detail-stats" id="details-stats"></div>
</dialog>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-adapter-date-fns@3.0.0/dist/chartjs-adapter-date-fns.bundle.min.js"></script>
<script>
// ===================== DATA FROM THE SERVER =====================
const SENSOR_CARDS = <?= json_encode($sensorCards, $jsonForScriptFlags) ?>;
const TEXT = <?= json_encode(UI_TEXT[current_language()], $jsonForScriptFlags) ?>;
const STALE_AFTER_MS = <?= STALE_MINUTES * 60 * MILLISECONDS_PER_SECOND ?>;
const HAS_DATABASE_ERROR = <?= $databaseErrorMessage !== null ? 'true' : 'false' ?>;

// ===================== CONSTANTS =====================
const MINUTE_MS = 60 * 1000;
const DAY_MS = 24 * 60 * MINUTE_MS;
const MAX_JOINED_GAP_MS = 30 * MINUTE_MS;   // gaps longer than this are not joined with a line
const AUTO_REFRESH_MS = 5 * MINUTE_MS;
const DEFAULT_DETAIL_DAYS = 7;
// Shown in examples instead of the real key; the same in every language.
const KEY_PLACEHOLDER = 'API_KEY';

// ===================== FORMATTING =====================
function cssVariable(name) {
  const styles = getComputedStyle(document.documentElement);
  return styles.getPropertyValue(name).trim();
}

function formatTemperature(value) {
  const number = value.toLocaleString(TEXT.locale, {
    minimumFractionDigits: 1,
    maximumFractionDigits: 1,
  });
  return number + ' °C';
}

function formatAxisTemperature(value) {
  const rounded = Number(value.toFixed(2));
  return rounded.toLocaleString(TEXT.locale) + '°';
}

function formatDateTime(milliseconds) {
  return new Date(milliseconds).toLocaleString(TEXT.locale, {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  });
}

// ===================== STATISTICS =====================
// points = [[timestampMs, temperature], ...]

function temperatureRange(points) {
  if (points.length === 0) {
    return null;
  }
  let minimum = Infinity;
  let maximum = -Infinity;
  for (const [, temperature] of points) {
    if (temperature < minimum) {
      minimum = temperature;
    }
    if (temperature > maximum) {
      maximum = temperature;
    }
  }
  return { minimum, maximum };
}

function averageTemperature(points) {
  let sum = 0;
  for (const [, temperature] of points) {
    sum += temperature;
  }
  return sum / points.length;
}

// ===================== CHARTS =====================
function createChart(canvas, points, isLarge, visibleRangeMs) {
  const accentColor = cssVariable('--accent');
  const mutedColor = cssVariable('--muted');
  const gridColor = cssVariable('--grid');
  const now = Date.now();

  const dataset = {
    data: points.map(([timestampMs, temperature]) => ({ x: timestampMs, y: temperature })),
    borderColor: accentColor,
    backgroundColor: accentColor,
    borderWidth: isLarge ? 1.5 : 1.2,
    pointRadius: 2,
    pointHoverRadius: 5,
    tension: 0,
    spanGaps: MAX_JOINED_GAP_MS,
  };

  const timeAxis = {
    type: 'time',
    min: now - visibleRangeMs,
    max: now,
    time: {
      displayFormats: { minute: 'HH:mm', hour: 'HH:mm', day: 'dd.MM' },
    },
    ticks: { color: mutedColor, maxTicksLimit: 16, maxRotation: 0 },
    grid: { color: gridColor },
  };

  const temperatureAxis = {
    ticks: { color: mutedColor, callback: formatAxisTemperature },
    grid: { color: gridColor },
    grace: '5%',
  };

  const tooltipCallbacks = {
    title: items => formatDateTime(items[0].parsed.x),
    label: item => formatTemperature(item.parsed.y),
  };

  return new Chart(canvas, {
    type: 'line',
    data: { datasets: [dataset] },
    options: {
      animation: false,
      parsing: false,
      responsive: true,
      maintainAspectRatio: false,
      interaction: { mode: 'nearest', axis: 'x', intersect: false },
      plugins: {
        legend: { display: false },
        tooltip: { callbacks: tooltipCallbacks },
      },
      scales: { x: timeAxis, y: temperatureAxis },
    },
  });
}

// ===================== SENSOR CARDS (LAST 24 H) =====================
const cardsContainer = document.getElementById('sensor-cards');

function showEmptyState() {
  const exampleUrl = location.origin + location.pathname + '?n=test&t=21.5&k=' + KEY_PLACEHOLDER;

  const emptyState = document.createElement('div');
  emptyState.className = 'empty-state';
  emptyState.append(TEXT.emptyState);
  const exampleCode = document.createElement('code');
  exampleCode.textContent = exampleUrl;
  emptyState.append(exampleCode);

  const keyHint = document.createElement('div');
  keyHint.textContent = TEXT.keyHint;
  emptyState.append(keyHint);

  cardsContainer.append(emptyState);
}

function appendMetaItem(metaElement, text, className) {
  const item = document.createElement('span');
  if (className) {
    item.className = className;
  }
  item.textContent = text;
  metaElement.append(item);
}

function fillCardMeta(metaElement, sensor) {
  appendMetaItem(metaElement, TEXT.lastReading + formatDateTime(sensor.lastReadingMs));

  const ageMs = Date.now() - sensor.lastReadingMs;
  if (ageMs > STALE_AFTER_MS) {
    appendMetaItem(metaElement, TEXT.noNewData, 'stale');
  }

  const range = temperatureRange(sensor.lastDayPoints);
  if (range) {
    const minimumText = formatTemperature(range.minimum);
    const maximumText = formatTemperature(range.maximum);
    appendMetaItem(metaElement, `24 h: min ${minimumText} / max ${maximumText}`);
  }
}

function createSensorCard(sensor) {
  const card = document.createElement('div');
  card.className = 'card';
  card.tabIndex = 0;
  card.innerHTML =
    '<div class="card-header"><span class="sensor-name"></span><span class="sensor-value"></span></div>' +
    '<div class="card-meta"></div>' +
    '<div class="card-chart"><canvas></canvas></div>' +
    '<div class="card-hint"></div>';

  card.querySelector('.sensor-name').textContent = sensor.label;
  card.querySelector('.sensor-value').textContent = formatTemperature(sensor.currentTemperature);
  card.querySelector('.card-hint').textContent = TEXT.cardHint;
  fillCardMeta(card.querySelector('.card-meta'), sensor);

  const openDetails = () => openDetailsDialog(sensor);
  card.addEventListener('click', openDetails);
  card.addEventListener('keydown', event => {
    const isActivationKey = event.key === 'Enter' || event.key === ' ';
    if (isActivationKey) {
      event.preventDefault();
      openDetails();
    }
  });

  return card;
}

// ===================== DETAILS DIALOG =====================
const detailsDialog = document.getElementById('details-dialog');
const detailsTitle = document.getElementById('details-title');
const detailsStats = document.getElementById('details-stats');
const detailsCanvas = document.getElementById('details-chart');
const rawDataCheckbox = document.getElementById('raw-data-checkbox');   // absent when the median filter is off
const periodButtons = detailsDialog.querySelectorAll('button[data-days]');

let detailsChart = null;
let selectedSensor = null;
let selectedDays = DEFAULT_DETAIL_DAYS;

function highlightPeriodButton(days) {
  for (const button of periodButtons) {
    const isSelected = Number(button.dataset.days) === days;
    button.classList.toggle('active', isSelected);
  }
}

async function fetchSensorHistory(sensorName, days, raw) {
  const parameters = new URLSearchParams({ data: sensorName, days: String(days) });
  if (raw) {
    parameters.set('raw', '1');
  }
  const response = await fetch('?' + parameters.toString(), { cache: 'no-store' });
  const history = await response.json();
  return history.points;
}

function describePoints(points) {
  const range = temperatureRange(points);
  if (!range) {
    return TEXT.noDataInPeriod;
  }
  const parts = [
    `${points.length} ${TEXT.readings}`,
    `min ${formatTemperature(range.minimum)}`,
    `max ${formatTemperature(range.maximum)}`,
    `${TEXT.average} ${formatTemperature(averageTemperature(points))}`,
  ];
  return parts.join(' · ');
}

async function loadDetailsChart(days) {
  selectedDays = days;
  highlightPeriodButton(days);
  detailsStats.textContent = TEXT.loading;

  try {
    const showRawData = rawDataCheckbox !== null && rawDataCheckbox.checked;
    const points = await fetchSensorHistory(selectedSensor.name, days, showRawData);

    if (detailsChart) {
      detailsChart.destroy();
    }
    detailsChart = createChart(detailsCanvas, points, true, days * DAY_MS);
    detailsStats.textContent = describePoints(points);
  } catch (error) {
    detailsStats.textContent = TEXT.loadFailed;
  }
}

function openDetailsDialog(sensor) {
  selectedSensor = sensor;
  detailsTitle.textContent = sensor.label;
  detailsDialog.showModal();
  loadDetailsChart(DEFAULT_DETAIL_DAYS);
}

for (const button of periodButtons) {
  button.addEventListener('click', () => loadDetailsChart(Number(button.dataset.days)));
}

if (rawDataCheckbox) {
  rawDataCheckbox.addEventListener('change', () => loadDetailsChart(selectedDays));
}

document.getElementById('details-close').addEventListener('click', () => detailsDialog.close());

// Clicking the dark backdrop around the dialog closes it.
detailsDialog.addEventListener('click', event => {
  if (event.target === detailsDialog) {
    detailsDialog.close();
  }
});

// ===================== START =====================
// Runs last, after every function and variable above has been defined.
function renderSensorCards() {
  if (SENSOR_CARDS.length === 0 && !HAS_DATABASE_ERROR) {
    showEmptyState();
  }
  for (const sensor of SENSOR_CARDS) {
    const card = createSensorCard(sensor);
    // The card must be in the document before its chart is created, so the chart can size itself.
    cardsContainer.append(card);
    createChart(card.querySelector('canvas'), sensor.lastDayPoints, false, DAY_MS);
  }
}

renderSensorCards();

// ===================== AUTO REFRESH =====================
// Reload the page every 5 minutes, but not while the details dialog is open.
setInterval(() => {
  if (!detailsDialog.open) {
    location.reload();
  }
}, AUTO_REFRESH_MS);
</script>
</body>
</html>
