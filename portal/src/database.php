<?php
// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit;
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

/*
 * Creates the table and indexes. Table and column names (readings: sensor, ts, temp) are part of
 * the schema contract. WAL mode is stored in the database file, so setting it once here is enough.
 */
function create_database_schema(PDO $connection): void {
    $connection->exec('PRAGMA journal_mode=WAL');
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

/*
 * Latest sample of every sensor, or of one sensor when $sensorName is given; ordered by name.
 * In SQLite, with MAX(ts) the bare column `temp` comes from the same row as the maximum.
 */
function load_latest_samples(?string $sensorName): array {
    if ($sensorName === null) {
        return database()
            ->query('SELECT sensor, temp, MAX(ts) AS ts FROM readings GROUP BY sensor ORDER BY sensor')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    $query = database()->prepare(
        'SELECT sensor, temp, MAX(ts) AS ts FROM readings WHERE sensor = ? GROUP BY sensor'
    );
    $query->execute([$sensorName]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/*
 * Current value of a sensor: the last (filtered) point of the last 24 hours,
 * or its raw latest sample if there is nothing in that window.
 */
function current_temperature(array $latestSample, array $lastDayPoints): float {
    if (count($lastDayPoints) > 0) {
        $lastPoint = end($lastDayPoints);
        return $lastPoint[1];
    }
    return round((float)$latestSample['temp'], 2);
}
