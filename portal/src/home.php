<?php
// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit;
}

/*
 * Home page data: one card per sensor that reported within HIDE_AFTER_DAYS,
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

/* Home page: one chart card per active sensor, plus configuration or database problems if any. */
function handle_home_page(): void {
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

    require PORTAL_DIRECTORY . '/templates/home.php';
    exit;
}
