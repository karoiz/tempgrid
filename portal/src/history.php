<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit();
}

/* Sensor history as JSON: ?history=<sensor-name>&days=<1..RETENTION_DAYS>[&raw=1]. */
function handle_history_request(): void
{
    allow_cross_origin_reading();

    $sensorName = $_GET['history'];
    if (!is_valid_sensor_name($sensorName)) {
        respond_json_error(404, ERROR_UNKNOWN_SENSOR);
    }

    $requestedDays = (int) ($_GET['days'] ?? DEFAULT_HISTORY_DAYS);
    $days = max(1, min(RETENTION_DAYS, $requestedDays));

    $rawRequested = !empty($_GET['raw']);
    $applyMedianFilter = MEDIAN_FILTER && !$rawRequested;

    $fromTimestamp = time() - $days * SECONDS_PER_DAY;
    try {
        if (!is_portal_ready()) {
            respond_json_error(503, 'setup');
        }
        $points = load_sensor_points($sensorName, $fromTimestamp, $applyMedianFilter);
        // No points can mean a quiet period of a known sensor, or a sensor that does not exist.
        $isUnknownSensor = count($points) === 0 && !sensor_has_samples($sensorName);
    } catch (Throwable $error) {
        log_error('reading the history', $error);
        respond_json_error(500, 'db');
    }

    if ($isUnknownSensor) {
        respond_json_error(404, ERROR_UNKNOWN_SENSOR);
    }

    // Field names are part of the protocol (docs/protocol.md).
    respond_json(200, [
        'sensor'   => $sensorName,
        'days'     => $days,
        'filtered' => $applyMedianFilter,
        'points'   => $points,
    ]);
}
