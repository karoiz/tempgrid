<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit();
}

/* A request carrying any of k, s, t, b is a sample request. */
function is_sample_request(): bool
{
    foreach (SAMPLE_PARAMETERS as $parameterName) {
        if (request_parameter($parameterName) !== null) {
            return true;
        }
    }
    return false;
}

/* k and s are required, and at least one value: t (temperature) or b (battery level). */
function has_required_sample_parameters(): bool
{
    foreach (REQUIRED_SAMPLE_PARAMETERS as $parameterName) {
        if (request_parameter($parameterName) === null) {
            return false;
        }
    }
    foreach (MEASUREMENT_PARAMETERS as $parameterName) {
        if (request_parameter($parameterName) !== null) {
            return true;
        }
    }
    return false;
}

/* Temperature in °C from the text of parameter t, or null when its format or range is wrong. */
function parse_temperature(string $temperatureText): ?float
{
    if (preg_match(TEMPERATURE_PATTERN, $temperatureText) !== 1) {
        return null;
    }
    // Accept both a decimal point and a decimal comma ("21.5" and "21,5").
    return (float) str_replace(',', '.', $temperatureText);
}

function is_temperature_in_range(float $temperature): bool
{
    return $temperature >= TEMPERATURE_MIN && $temperature <= TEMPERATURE_MAX;
}

/* Battery level in percent from the text of parameter b, or null unless it is a whole number 0–100. */
function parse_battery_level(string $batteryLevelText): ?int
{
    if (preg_match(BATTERY_LEVEL_PATTERN, $batteryLevelText) !== 1) {
        return null;
    }
    $batteryLevel = (int) $batteryLevelText;
    if ($batteryLevel < BATTERY_LEVEL_MIN || $batteryLevel > BATTERY_LEVEL_MAX) {
        return null;
    }
    return $batteryLevel;
}

/* True when the sensor's previous stored temperature sample is less than MIN_INTERVAL_MINUTES old. */
function is_too_soon_for_next_sample(string $sensorName, int $now): bool
{
    $minimumIntervalSeconds = MIN_INTERVAL_MINUTES * SECONDS_PER_MINUTE;
    if ($minimumIntervalSeconds <= 0) {
        return false;
    }
    $lastStoredTimestamp = last_stored_timestamp($sensorName);
    $hasPreviousSample = $lastStoredTimestamp > 0;
    $secondsSinceLastSample = $now - $lastStoredTimestamp;
    return $hasPreviousSample && $secondsSinceLastSample < $minimumIntervalSeconds;
}

/*
 * Store a sample: ?k=<api-key>&s=<sensor-name>&t=<temperature °C>&b=<battery %>, with t, b or both.
 * Order of checks follows the protocol. Every parameter is validated before anything is stored:
 * a request with one invalid value stores nothing. An invalid parameter is answered with
 * "ERR <parameter name>" (e.g. "ERR t"); server-side problems with a word ("ERR db").
 */
function handle_store_sample(): void
{
    // A misconfigured key is a server-side problem: reject everything until it is fixed.
    if (!is_api_key_valid()) {
        respond_plain_text(500, 'ERR config');
    }

    if (!has_required_sample_parameters()) {
        respond_plain_text(400, 'ERR missing');
    }

    $providedKey = request_parameter(PARAMETER_KEY);
    if (!hash_equals(API_KEY, $providedKey)) {
        respond_plain_text(403, 'ERR k');
    }

    $sensorName = request_parameter(PARAMETER_SENSOR);
    if (!is_valid_sensor_name($sensorName)) {
        respond_plain_text(400, 'ERR s');
    }

    $temperature = null;
    $temperatureText = request_parameter(PARAMETER_TEMPERATURE);
    if ($temperatureText !== null) {
        $temperature = parse_temperature($temperatureText);
        if ($temperature === null || !is_temperature_in_range($temperature)) {
            respond_plain_text(400, 'ERR t');
        }
    }

    $batteryLevel = null;
    $batteryLevelText = request_parameter(PARAMETER_BATTERY);
    if ($batteryLevelText !== null) {
        $batteryLevel = parse_battery_level($batteryLevelText);
        if ($batteryLevel === null) {
            respond_plain_text(400, 'ERR b');
        }
    }

    $temperatureSkipped = false;
    try {
        if (!is_portal_ready()) {
            respond_plain_text(503, 'ERR setup');
        }

        $now = time();
        // Temperature and battery level are stored together or not at all.
        database()->beginTransaction();

        if ($batteryLevel !== null) {
            // The battery level is always stored: MIN_INTERVAL_MINUTES applies to temperature samples only.
            store_battery_level($sensorName, $now, $batteryLevel);
        }

        if ($temperature !== null) {
            if (is_too_soon_for_next_sample($sensorName, $now)) {
                $temperatureSkipped = true;
            } else {
                store_sample($sensorName, $now, $temperature);
            }
        }

        database()->commit();

        if (mt_rand(1, CLEANUP_ONE_IN) === 1) {
            delete_expired_samples($now);
        }
    } catch (Throwable $error) {
        roll_back_open_transaction();
        log_error('storing a sample', $error);
        respond_plain_text(500, 'ERR db');
    }

    if ($temperatureSkipped) {
        // Too soon after the previous stored sample of this sensor.
        respond_plain_text(200, 'OK skipped');
    }
    respond_plain_text(200, 'OK');
}

/* Undoes an unfinished transaction after an error; ignores errors of the rollback itself. */
function roll_back_open_transaction(): void
{
    try {
        if (is_portal_installed() && database()->inTransaction()) {
            database()->rollBack();
        }
    } catch (Throwable $error) {
        // Nothing more can be done: the request is answered with ERR db anyway.
    }
}
