<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit();
}

/*
 * Home page data: one card per sensor with its current value and the points of the last 24 hours.
 * All sensors: only those that reported within HIDE_AFTER_DAYS.
 * One selected sensor ($selectedSensorName): shown however long ago it reported.
 */
function load_sensor_cards(int $now, ?string $selectedSensorName): array
{
    $latestSamples = load_latest_samples($selectedSensorName);
    $batteryLevels = load_battery_levels_for_cards($selectedSensorName);
    $hideSilentSensors = $selectedSensorName === null;

    $hideIfLastSampleBefore = $now - HIDE_AFTER_DAYS * SECONDS_PER_DAY;
    $lastDayStart = $now - SECONDS_PER_DAY;
    $cards = [];

    foreach ($latestSamples as $latestSample) {
        $sensorName = $latestSample['sensor'];
        $lastReadingTimestamp = (int) $latestSample['ts'];

        if ($hideSilentSensors && $lastReadingTimestamp < $hideIfLastSampleBefore) {
            continue;
        }

        $lastDayPoints = load_sensor_points($sensorName, $lastDayStart, MEDIAN_FILTER);

        $currentTemperature = current_temperature($latestSample, $lastDayPoints);

        $cards[] = [
            'name'               => $sensorName,
            'label'              => LABELS[$sensorName] ?? $sensorName,
            'currentTemperature' => $currentTemperature,
            'lastReadingMs'      => $lastReadingTimestamp * MILLISECONDS_PER_SECOND,
            'lastDayPoints'      => $lastDayPoints,
            'battery'            => battery_card_data($batteryLevels[$sensorName] ?? null),
        ];
    }

    return $cards;
}

/* Battery levels needed on the page: of all sensors, or only of the selected one. */
function load_battery_levels_for_cards(?string $selectedSensorName): array
{
    if ($selectedSensorName === null) {
        return load_battery_levels();
    }
    $batteryLevel = load_battery_level($selectedSensorName);
    if ($batteryLevel === null) {
        return [];
    }
    return [$selectedSensorName => $batteryLevel];
}

/* Battery part of a sensor card: level and state, or null when the sensor never reported one. */
function battery_card_data(?array $batteryLevel): ?array
{
    if ($batteryLevel === null) {
        return null;
    }
    return [
        'level' => $batteryLevel['level'],
        'state' => battery_state($batteryLevel['level']),
    ];
}

/* Sensor selected with ?sensor=<sensor-name>, or null for the page with all sensors. */
function selected_sensor_parameter(): ?string
{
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
function handle_home_page(): void
{
    $configurationErrorMessage = null;
    if (!is_api_key_valid()) {
        $configurationErrorMessage = ui_text('configurationError');
    }

    $selectedSensorName = selected_sensor_parameter();
    $isSingleSensorView = $selectedSensorName !== null;
    $pageTitle = PAGE_TITLE;
    $sensorCards = [];
    // A message shown instead of the cards: database error or unknown sensor.
    $pageMessage = null;

    // A name in an invalid format cannot belong to any sensor: it is reported like an unknown one.
    $isInvalidSensorName = $isSingleSensorView && !is_valid_sensor_name($selectedSensorName);
    if (!$isInvalidSensorName) {
        try {
            if (is_database_schema_current()) {
                $sensorCards = load_sensor_cards(time(), $selectedSensorName);
            } else {
                http_response_code(503);
                $pageMessage = ui_text('databaseOutdated');
            }
        } catch (Throwable $error) {
            log_error('loading the home page', $error);
            http_response_code(500);
            $pageMessage = ui_text('databaseError');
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
    exit();
}
