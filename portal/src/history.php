<?php
// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit;
}

/* Sensor history as JSON: ?data=<sensor-name>&days=<1..RETENTION_DAYS>[&raw=1]. */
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
