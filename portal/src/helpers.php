<?php
// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit;
}

function html(string $text): string {
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function is_valid_sensor_name($value): bool {
    if (!is_string($value)) {
        return false;
    }
    if (strlen($value) > SENSOR_NAME_MAX_LENGTH) {
        return false;
    }
    return preg_match(SENSOR_NAME_PATTERN, $value) === 1;
}

/* API_KEY is required: at least API_KEY_MIN_LENGTH characters, letters and digits only. */
function is_api_key_valid(): bool {
    if (!is_string(API_KEY)) {
        return false;
    }
    if (strlen(API_KEY) < API_KEY_MIN_LENGTH) {
        return false;
    }
    return preg_match(API_KEY_PATTERN, API_KEY) === 1;
}

/*
 * Value of a request parameter from the form body (POST) or the query string (GET), or null if absent.
 * Cookies are never read. A parameter sent as an array (e.g. s[]=x) yields an empty string, which
 * fails every validation.
 */
function request_parameter(string $name): ?string {
    $value = null;
    if (array_key_exists($name, $_POST)) {
        $value = $_POST[$name];
    } elseif (array_key_exists($name, $_GET)) {
        $value = $_GET[$name];
    }
    if ($value === null) {
        return null;
    }
    if (!is_string($value)) {
        return '';
    }
    return $value;
}

/* Sends one line of plain text with the given HTTP status and ends the request. */
function respond_plain_text(int $statusCode, string $line): void {
    http_response_code($statusCode);
    echo $line . "\n";
    exit;
}

/* Sends {"error":"<code>"} with the given HTTP status and ends the request. */
function respond_json_error(int $statusCode, string $errorCode): void {
    http_response_code($statusCode);
    echo json_encode(['error' => $errorCode]);
    exit;
}

/* URL of a file in assets/, with its modification time appended so browsers fetch it again after an update. */
function asset_url(string $fileName): string {
    $relativePath = 'assets/' . $fileName;
    $modificationTime = @filemtime(PORTAL_DIRECTORY . '/' . $relativePath);
    if ($modificationTime === false) {
        return $relativePath;
    }
    return $relativePath . '?v=' . $modificationTime;
}
