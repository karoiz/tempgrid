<?php
// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit;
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
 * Home page data: one card per sensor with its current value and the points of the last 24 hours.
 * All sensors: only those that reported within HIDE_AFTER_DAYS.
 * One selected sensor ($selectedSensorName): shown however long ago it reported.
 */
function load_sensor_cards(int $now, ?string $selectedSensorName): array {
    $latestSamples = load_latest_samples($selectedSensorName);
    $hideSilentSensors = $selectedSensorName === null;

    $hideIfLastSampleBefore = $now - HIDE_AFTER_DAYS * SECONDS_PER_DAY;
    $lastDayStart = $now - SECONDS_PER_DAY;
    $cards = [];

    foreach ($latestSamples as $latestSample) {
        $sensorName = $latestSample['sensor'];
        $lastReadingTimestamp = (int)$latestSample['ts'];

        if ($hideSilentSensors && $lastReadingTimestamp < $hideIfLastSampleBefore) {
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

/* Sensor selected with ?sensor=<sensor-name>, or null for the page with all sensors. */
function selected_sensor_parameter(): ?string {
    if (!array_key_exists('sensor', $_GET)) {
        return null;
    }
    $value = $_GET['sensor'];
    if (!is_string($value)) {
        return '';
    }
    return $value;
}

/*
 * Home page: one chart card per active sensor, or only the sensor chosen with ?sensor=<sensor-name>,
 * plus configuration, database or sensor problems if any.
 */
function handle_home_page(): void {
    $configurationErrorMessage = null;
    if (!is_api_key_valid()) {
        $configurationErrorMessage = ui_text('configurationError');
    }

    $selectedSensorName = selected_sensor_parameter();
    $isSingleSensorView = $selectedSensorName !== null;
    $pageTitle = PAGE_TITLE;
    $sensorCards = [];
    // A message shown instead of the cards: database error, invalid or unknown sensor.
    $pageMessage = null;

    if ($isSingleSensorView && !is_valid_sensor_name($selectedSensorName)) {
        http_response_code(400);
        $pageMessage = ui_format('invalidSensorName', $selectedSensorName);
    } else {
        try {
            $sensorCards = load_sensor_cards(time(), $selectedSensorName);
        } catch (Throwable $error) {
            $pageMessage = ui_text('databaseError') . database_file_path();
        }
    }

    if ($isSingleSensorView && $pageMessage === null && count($sensorCards) === 0) {
        http_response_code(404);
        $pageMessage = ui_format('sensorNotFound', $selectedSensorName);
    }

    if ($isSingleSensorView && count($sensorCards) > 0) {
        $pageTitle = PAGE_TITLE . ' – ' . $sensorCards[0]['label'];
    }

    // The example of a first sample is shown only on the page with all sensors, when it is empty.
    $showEmptyState = !$isSingleSensorView && $pageMessage === null && count($sensorCards) === 0;

    // Flags that make json_encode output safe to embed inside a <script> element.
    $jsonForScriptFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;

    require PORTAL_DIRECTORY . '/templates/home.php';
    exit;
}
