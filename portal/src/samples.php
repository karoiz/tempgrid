<?php
// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit;
}

/* A request carrying any of s, t, k is a sample request; all three are then required. */
function is_sample_request(): bool {
    foreach (SAMPLE_PARAMETERS as $parameterName) {
        if (request_parameter($parameterName) !== null) {
            return true;
        }
    }
    return false;
}

function has_all_sample_parameters(): bool {
    foreach (SAMPLE_PARAMETERS as $parameterName) {
        if (request_parameter($parameterName) === null) {
            return false;
        }
    }
    return true;
}

/* Store a sample: ?s=<sensor-name>&t=<temperature °C>&k=<api-key>. Order of checks follows the protocol. */
function handle_store_sample(): void {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');

    // A misconfigured key is a server-side problem: reject everything until it is fixed.
    if (!is_api_key_valid()) {
        respond_plain_text(500, 'ERR config');
    }

    if (!has_all_sample_parameters()) {
        respond_plain_text(400, 'ERR missing');
    }

    $providedKey = request_parameter(PARAMETER_KEY);
    if (!hash_equals(API_KEY, $providedKey)) {
        respond_plain_text(403, 'ERR key');
    }

    $sensorName = request_parameter(PARAMETER_SENSOR);
    if (!is_valid_sensor_name($sensorName)) {
        respond_plain_text(400, 'ERR name');
    }

    $temperatureText = request_parameter(PARAMETER_TEMPERATURE);
    if (preg_match(TEMPERATURE_PATTERN, $temperatureText) !== 1) {
        respond_plain_text(400, 'ERR temp');
    }

    // Accept both a decimal point and a decimal comma ("21.5" and "21,5").
    $temperature = (float)str_replace(',', '.', $temperatureText);
    if ($temperature < TEMPERATURE_MIN || $temperature > TEMPERATURE_MAX) {
        respond_plain_text(400, 'ERR range');
    }

    if (!is_portal_installed()) {
        respond_plain_text(503, 'ERR setup');
    }

    try {
        $now = time();

        $minimumIntervalSeconds = MIN_INTERVAL_MINUTES * SECONDS_PER_MINUTE;
        if ($minimumIntervalSeconds > 0) {
            $lastStoredTimestamp = last_stored_timestamp($sensorName);
            $hasPreviousSample = $lastStoredTimestamp > 0;
            $secondsSinceLastSample = $now - $lastStoredTimestamp;
            if ($hasPreviousSample && $secondsSinceLastSample < $minimumIntervalSeconds) {
                // Too soon after the previous stored sample of this sensor.
                respond_plain_text(200, 'OK skipped');
            }
        }

        store_sample($sensorName, $now, $temperature);

        if (mt_rand(1, CLEANUP_ONE_IN) === 1) {
            delete_expired_samples($now);
        }
    } catch (Throwable $error) {
        respond_plain_text(500, 'ERR db');
    }

    respond_plain_text(200, 'OK');
}
