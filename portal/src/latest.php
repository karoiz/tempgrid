<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit();
}

/*
 * Latest reading of one sensor, for other websites and scripts:
 * ?latest=<sensor-name>[&raw=1][&format=text]
 * JSON by default; with format=text just the temperature, e.g. "21.4".
 */
function handle_latest_request(): void
{
    allow_cross_origin_reading();

    $format = $_GET['format'] ?? LATEST_FORMAT_JSON;
    $isKnownFormat = $format === LATEST_FORMAT_JSON || $format === LATEST_FORMAT_TEXT;
    if (!$isKnownFormat) {
        respond_json_error(400, 'format');
    }

    $sensorName = $_GET['latest'];
    if (!is_valid_sensor_name($sensorName)) {
        respond_latest_error($format, 404, ERROR_UNKNOWN_SENSOR);
    }

    $rawRequested = !empty($_GET['raw']);
    $applyMedianFilter = MEDIAN_FILTER && !$rawRequested;

    try {
        if (!is_portal_ready()) {
            respond_latest_error($format, 503, 'setup');
        }
        $reading = load_latest_reading($sensorName, $applyMedianFilter, time());
    } catch (Throwable $error) {
        log_error('reading the latest reading', $error);
        respond_latest_error($format, 500, 'db');
    }

    if ($reading === null) {
        respond_latest_error($format, 404, ERROR_UNKNOWN_SENSOR);
    }

    if ($format === LATEST_FORMAT_TEXT) {
        respond_plain_text(200, (string) $reading['temperature']);
    }

    // Field names are part of the protocol (docs/protocol.md).
    respond_json(200, $reading);
}

/* Errors in the requested format: "ERR <code>" as text, or {"error":"<code>"} as JSON. */
function respond_latest_error(string $format, int $statusCode, string $errorCode): void
{
    if ($format === LATEST_FORMAT_TEXT) {
        respond_plain_text($statusCode, 'ERR ' . $errorCode);
    }
    respond_json_error($statusCode, $errorCode);
}

/* Latest reading of a sensor, or null when it has no samples. Same value as on its home page card. */
function load_latest_reading(string $sensorName, bool $applyMedianFilter, int $now): ?array
{
    $latestSamples = load_latest_samples($sensorName);
    if (count($latestSamples) === 0) {
        return null;
    }

    $latestSample = $latestSamples[0];
    $lastReadingTimestamp = (int) $latestSample['ts'];
    $lastDayPoints = load_sensor_points($sensorName, $now - SECONDS_PER_DAY, $applyMedianFilter);
    $secondsSinceLastReading = $now - $lastReadingTimestamp;

    $reading = [
        'sensor'      => $sensorName,
        'label'       => LABELS[$sensorName] ?? $sensorName,
        'time'        => $lastReadingTimestamp * MILLISECONDS_PER_SECOND,
        'temperature' => current_temperature($latestSample, $lastDayPoints),
        'filtered'    => $applyMedianFilter,
        'stale'       => $secondsSinceLastReading > STALE_MINUTES * SECONDS_PER_MINUTE,
    ];
    return $reading + battery_fields(load_battery_level($sensorName));
}

/* Battery fields of ?latest=: all null when the sensor never reported a battery level. */
function battery_fields(?array $batteryLevel): array
{
    if ($batteryLevel === null) {
        return [
            'battery'       => null,
            'battery_state' => null,
            'battery_time'  => null,
        ];
    }
    return [
        'battery'       => $batteryLevel['level'],
        'battery_state' => battery_state($batteryLevel['level']),
        'battery_time'  => $batteryLevel['ts'] * MILLISECONDS_PER_SECOND,
    ];
}
