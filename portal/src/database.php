<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit();
}

/* DB_PATH in its cleaned form; use this instead of DB_PATH everywhere. */
function database_file_path(): string
{
    return clean_path(DB_PATH);
}

/* The portal counts as installed once its database file exists (created by the installer). */
function is_portal_installed(): bool
{
    return is_file(database_file_path());
}

function open_database_connection(): PDO
{
    $connection = new PDO('sqlite:' . database_file_path());
    $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $connection->exec('PRAGMA busy_timeout=' . DATABASE_BUSY_TIMEOUT_MILLISECONDS);
    return $connection;
}

/*
 * Returns the shared database connection. It never creates the database file:
 * that is the installer's job, so a missing file is reported instead of silently recreated.
 */
function database(): PDO
{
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
 * Creates the tables and indexes. Table and column names are part of the schema contract:
 *   readings       (sensor, ts, temp)  – temperature history, many rows per sensor;
 *   battery_levels (sensor, ts, level) – only the latest battery level, one row per sensor.
 * WAL mode is stored in the database file, so setting it once here is enough.
 */
function create_database_schema(PDO $connection): void
{
    $connection->exec('PRAGMA journal_mode=WAL');
    $connection->exec('PRAGMA user_version=' . DATABASE_SCHEMA_VERSION);
    $connection->exec('CREATE TABLE IF NOT EXISTS readings (
                           sensor TEXT    NOT NULL,
                           ts     INTEGER NOT NULL,
                           temp   REAL    NOT NULL)');
    $connection->exec('CREATE INDEX IF NOT EXISTS idx_sensor_ts ON readings(sensor, ts)');
    $connection->exec('CREATE INDEX IF NOT EXISTS idx_ts ON readings(ts)');
    $connection->exec('CREATE TABLE IF NOT EXISTS battery_levels (
                           sensor TEXT    NOT NULL PRIMARY KEY,
                           ts     INTEGER NOT NULL,
                           level  INTEGER NOT NULL)');
}

/* True when the sensor has sent at least one temperature sample (a battery level alone does not count). */
function sensor_has_samples(string $sensorName): bool
{
    return count(load_latest_samples($sensorName)) > 0;
}

/* True when the database file was created for this version of the schema (DATABASE_SCHEMA_VERSION). */
function is_database_schema_current(): bool
{
    $schemaVersion = (int) database()->query('PRAGMA user_version')->fetchColumn();
    return $schemaVersion === DATABASE_SCHEMA_VERSION;
}

/*
 * True when samples can be stored and read: the database exists and has the current schema.
 * Throws on a database error.
 */
function is_portal_ready(): bool
{
    if (!is_portal_installed()) {
        return false;
    }
    return is_database_schema_current();
}

/* Unix timestamp of the sensor's most recent stored sample, or 0 if it has none. */
function last_stored_timestamp(string $sensorName): int
{
    $query = database()->prepare('SELECT MAX(ts) FROM readings WHERE sensor = ?');
    $query->execute([$sensorName]);
    return (int) $query->fetchColumn();
}

function store_sample(string $sensorName, int $timestamp, float $temperature): void
{
    $query = database()->prepare('INSERT INTO readings (sensor, ts, temp) VALUES (?, ?, ?)');
    $query->execute([$sensorName, $timestamp, $temperature]);
}

/* Replaces the sensor's battery level: only the latest one is kept. */
function store_battery_level(string $sensorName, int $timestamp, int $batteryLevel): void
{
    $query = database()->prepare(
        'INSERT INTO battery_levels (sensor, ts, level) VALUES (?, ?, ?)
         ON CONFLICT(sensor) DO UPDATE SET ts = excluded.ts, level = excluded.level',
    );
    $query->execute([$sensorName, $timestamp, $batteryLevel]);
}

/* Deletes samples, and battery levels not updated, for longer than RETENTION_DAYS. */
function delete_expired_samples(int $now): void
{
    $oldestKeptTimestamp = $now - RETENTION_DAYS * SECONDS_PER_DAY;

    $readingsQuery = database()->prepare('DELETE FROM readings WHERE ts < ?');
    $readingsQuery->execute([$oldestKeptTimestamp]);

    $batteryLevelsQuery = database()->prepare('DELETE FROM battery_levels WHERE ts < ?');
    $batteryLevelsQuery->execute([$oldestKeptTimestamp]);
}

/* Latest battery level of every sensor that reported one: sensor name => ['level' => int, 'ts' => int]. */
function load_battery_levels(): array
{
    $rows = database()
        ->query('SELECT sensor, ts, level FROM battery_levels')
        ->fetchAll(PDO::FETCH_ASSOC);

    $batteryLevels = [];
    foreach ($rows as $row) {
        $batteryLevels[$row['sensor']] = [
            'level' => (int) $row['level'],
            'ts'    => (int) $row['ts'],
        ];
    }
    return $batteryLevels;
}

/* Latest battery level of one sensor (['level' => int, 'ts' => int]), or null if it never reported one. */
function load_battery_level(string $sensorName): ?array
{
    $query = database()->prepare('SELECT ts, level FROM battery_levels WHERE sensor = ?');
    $query->execute([$sensorName]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }
    return [
        'level' => (int) $row['level'],
        'ts'    => (int) $row['ts'],
    ];
}

/* Battery state for a level, by the thresholds BATTERY_LOW_PERCENT and BATTERY_MIDDLE_PERCENT. */
function battery_state(int $batteryLevel): string
{
    if ($batteryLevel < BATTERY_LOW_PERCENT) {
        return BATTERY_STATE_LOW;
    }
    if ($batteryLevel < BATTERY_MIDDLE_PERCENT) {
        return BATTERY_STATE_MIDDLE;
    }
    return BATTERY_STATE_HIGH;
}

/* Converts a database row to a chart point: [time in ms since 1970-01-01 UTC, temperature in °C]. */
function row_to_point(array $row): array
{
    $timestampMilliseconds = (int) $row['ts'] * MILLISECONDS_PER_SECOND;
    $temperature = round((float) $row['temp'], 2);
    return [$timestampMilliseconds, $temperature];
}

/*
 * Chart points of one sensor from $fromTimestamp until now, ascending by time.
 * One extra sample from before the window is loaded so that the first point
 * in the window can be median-filtered too; it is removed before returning.
 */
function load_sensor_points(string $sensorName, int $fromTimestamp, bool $applyMedianFilter): array
{
    $points = [];

    $previousSampleQuery = database()->prepare(
        'SELECT ts, temp FROM readings WHERE sensor = ? AND ts < ? ORDER BY ts DESC LIMIT 1',
    );
    $previousSampleQuery->execute([$sensorName, $fromTimestamp]);
    $previousSample = $previousSampleQuery->fetch(PDO::FETCH_ASSOC);
    if ($previousSample !== false) {
        $points[] = row_to_point($previousSample);
    }

    $windowQuery = database()->prepare(
        'SELECT ts, temp FROM readings WHERE sensor = ? AND ts >= ? ORDER BY ts',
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
        fn(array $point): bool => $point[0] >= $fromMilliseconds,
    );
    return array_values($pointsInWindow);
}

/*
 * Latest sample of every sensor, or of one sensor when $sensorName is given; ordered by name.
 * In SQLite, with MAX(ts) the bare column `temp` comes from the same row as the maximum.
 */
function load_latest_samples(?string $sensorName): array
{
    if ($sensorName === null) {
        return database()
            ->query('SELECT sensor, temp, MAX(ts) AS ts FROM readings GROUP BY sensor ORDER BY sensor')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    $query = database()->prepare(
        'SELECT sensor, temp, MAX(ts) AS ts FROM readings WHERE sensor = ? GROUP BY sensor',
    );
    $query->execute([$sensorName]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/*
 * Current value of a sensor: the last (filtered) point of the last 24 hours,
 * or its raw latest sample if there is nothing in that window.
 */
function current_temperature(array $latestSample, array $lastDayPoints): float
{
    if (count($lastDayPoints) > 0) {
        $lastPoint = end($lastDayPoints);
        return $lastPoint[1];
    }
    return round((float) $latestSample['temp'], 2);
}
