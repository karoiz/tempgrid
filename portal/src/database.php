<?php
// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit;
}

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
