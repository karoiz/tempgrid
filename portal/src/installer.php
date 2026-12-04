<?php
// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit;
}

// Shown instead of the home page until the database file exists. It first only reports
// what it found and what it would do; files are created only after the user clicks Install.

function database_directory(): string {
    return dirname(database_file_path());
}

function htaccess_path(): string {
    return database_directory() . '/' . HTACCESS_FILE_NAME;
}

function normalize_path_separators(string $path): string {
    return rtrim(str_replace('\\', '/', $path), '/');
}

/* The closest directory on the way up from $path (itself included) that already exists. */
function nearest_existing_directory(string $path): string {
    $directory = $path;
    while (!is_dir($directory)) {
        $parentDirectory = dirname($directory);
        if ($parentDirectory === $directory) {
            break;
        }
        $directory = $parentDirectory;
    }
    return $directory;
}

/* Absolute path with symbolic links resolved, also for paths that do not exist yet. */
function resolve_path(string $path): string {
    $existingDirectory = nearest_existing_directory($path);
    $missingPart = substr(normalize_path_separators($path), strlen(normalize_path_separators($existingDirectory)));
    $resolvedExistingDirectory = realpath($existingDirectory);
    if ($resolvedExistingDirectory === false) {
        $resolvedExistingDirectory = $existingDirectory;
    }
    return normalize_path_separators($resolvedExistingDirectory) . $missingPart;
}

/* Resolved document root of the web server, or null when the server does not report it. */
function web_root(): ?string {
    $documentRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($documentRoot === '') {
        return null;
    }
    $resolvedDocumentRoot = realpath($documentRoot);
    if ($resolvedDocumentRoot === false) {
        return null;
    }
    return normalize_path_separators($resolvedDocumentRoot);
}

function is_database_inside_web_root(): ?bool {
    $webRoot = web_root();
    if ($webRoot === null) {
        return null;
    }
    $databasePath = resolve_path(database_file_path());
    return strpos($databasePath, $webRoot . '/') === 0;
}

/* URL path of the database file (e.g. /data/temps.db), or null when it is outside the web root. */
function database_url_path(): ?string {
    if (is_database_inside_web_root() !== true) {
        return null;
    }
    $relativePath = substr(resolve_path(database_file_path()), strlen(web_root()));
    return $relativePath;
}

function detect_web_server(): string {
    $serverSoftware = strtolower((string)($_SERVER['SERVER_SOFTWARE'] ?? ''));
    if (strpos($serverSoftware, 'apache') !== false) {
        return WEB_SERVER_APACHE;
    }
    if (strpos($serverSoftware, 'litespeed') !== false) {
        return WEB_SERVER_APACHE;
    }
    if (strpos($serverSoftware, 'nginx') !== false) {
        return WEB_SERVER_NGINX;
    }
    return WEB_SERVER_OTHER;
}

/* Name of the system user PHP runs as, or null when it cannot be determined. */
function php_process_user(): ?string {
    if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
        return null;
    }
    $userInfo = posix_getpwuid(posix_geteuid());
    if ($userInfo === false) {
        return null;
    }
    return $userInfo['name'];
}

/*
 * The .htaccess option is offered when the database may be reachable over HTTP
 * (inside the web root, or the web root is unknown), the server may read .htaccess
 * and no such file exists yet.
 */
function is_htaccess_option_offered(): bool {
    if (is_database_inside_web_root() === false) {
        return false;
    }
    if (detect_web_server() === WEB_SERVER_NGINX) {
        return false;
    }
    return !file_exists(htaccess_path());
}

function make_check(string $status, string $titleKey, string $detail): array {
    return [
        'status' => $status,
        'title'  => ui_text($titleKey),
        'detail' => $detail,
    ];
}

function check_php_version(): array {
    if (version_compare(PHP_VERSION, MINIMUM_PHP_VERSION, '>=')) {
        return make_check(CHECK_OK, 'checkPhp', PHP_VERSION);
    }
    return make_check(CHECK_ERROR, 'checkPhp', ui_format('phpTooOld', PHP_VERSION, MINIMUM_PHP_VERSION));
}

function check_sqlite_support(): array {
    if (extension_loaded('pdo_sqlite')) {
        return make_check(CHECK_OK, 'checkSqlite', 'pdo_sqlite');
    }
    return make_check(CHECK_ERROR, 'checkSqlite', ui_text('sqliteMissing'));
}

function check_configuration_file(): array {
    if (is_file(PORTAL_DIRECTORY . '/config.php')) {
        return make_check(CHECK_OK, 'checkConfig', ui_text('configLoaded'));
    }
    return make_check(CHECK_WARNING, 'checkConfig', ui_text('configMissing'));
}

function check_api_key(): array {
    if (!is_api_key_valid()) {
        return make_check(CHECK_ERROR, 'checkApiKey', ui_text('apiKeyInvalid'));
    }
    return make_check(CHECK_OK, 'checkApiKey', ui_text('apiKeySet'));
}

function check_database_directory(): array {
    $directory = database_directory();

    if (is_dir($directory)) {
        if (is_writable($directory)) {
            return make_check(CHECK_OK, 'checkDirectory', ui_format('directoryWritable', $directory));
        }
        return make_check(CHECK_ERROR, 'checkDirectory', ui_format('directoryNotWritable', $directory));
    }

    $existingParentDirectory = nearest_existing_directory($directory);
    if (is_writable($existingParentDirectory)) {
        return make_check(CHECK_OK, 'checkDirectory', ui_format('directoryWillBeCreated', $directory));
    }
    return make_check(CHECK_ERROR, 'checkDirectory', ui_format('directoryCannotBeCreated', $directory, $existingParentDirectory));
}

function check_database_location(): array {
    $isInsideWebRoot = is_database_inside_web_root();
    if ($isInsideWebRoot === null) {
        return make_check(CHECK_WARNING, 'checkLocation', ui_text('locationUnknown'));
    }
    if ($isInsideWebRoot) {
        return make_check(CHECK_WARNING, 'checkLocation', ui_text('locationInside'));
    }
    return make_check(CHECK_OK, 'checkLocation', ui_text('locationOutside'));
}

/* Only relevant when the database is inside the web root. */
function check_http_protection(): array {
    $webServer = detect_web_server();

    if ($webServer === WEB_SERVER_NGINX) {
        return make_check(CHECK_WARNING, 'checkProtection', ui_text('protectionNginx'));
    }
    if (file_exists(htaccess_path())) {
        return make_check(CHECK_OK, 'checkProtection', ui_format('protectionHtaccessExists', htaccess_path()));
    }
    if ($webServer === WEB_SERVER_APACHE) {
        return make_check(CHECK_WARNING, 'checkProtection', ui_text('protectionHtaccessMissing'));
    }
    $serverSoftware = (string)($_SERVER['SERVER_SOFTWARE'] ?? '?');
    return make_check(CHECK_WARNING, 'checkProtection', ui_format('protectionUnknownServer', $serverSoftware));
}

function run_installation_checks(): array {
    $checks = [
        check_php_version(),
        check_sqlite_support(),
        check_configuration_file(),
        check_api_key(),
        check_database_directory(),
        check_database_location(),
    ];
    if (is_database_inside_web_root() === true) {
        $checks[] = check_http_protection();
    }
    return $checks;
}

function has_failed_check(array $checks): bool {
    foreach ($checks as $check) {
        if ($check['status'] === CHECK_ERROR) {
            return true;
        }
    }
    return false;
}

/* nginx has no .htaccess; this block goes into the server configuration instead. */
function nginx_protection_snippet(): string {
    $databaseUrlPath = database_url_path();
    $directoryUrlPath = dirname($databaseUrlPath);
    // Block the whole directory; if the database sits directly in the web root, block the file
    // prefix instead (it also covers SQLite's -wal and -shm files).
    $blockedUrlPrefix = $directoryUrlPath . '/';
    if ($directoryUrlPath === '/') {
        $blockedUrlPrefix = $databaseUrlPath;
    }
    return 'location ^~ ' . $blockedUrlPrefix . ' {' . "\n"
         . '    deny all;' . "\n"
         . '}';
}

/* Shell commands for creating the database directory by hand when PHP cannot do it. */
function manual_setup_commands(): string {
    $quotedDirectory = escapeshellarg(database_directory());
    $commands = 'mkdir -p ' . $quotedDirectory . "\n";
    $phpUser = php_process_user();
    if ($phpUser !== null) {
        $commands .= 'chown ' . escapeshellarg($phpUser) . ' ' . $quotedDirectory . "\n";
    }
    $commands .= 'chmod ' . decoct(DATABASE_DIRECTORY_PERMISSIONS) . ' ' . $quotedDirectory;
    return $commands;
}

/* Text of the last PHP warning, used to explain why a file operation failed. */
function last_php_error_message(): string {
    $lastError = error_get_last();
    if ($lastError === null) {
        return '?';
    }
    return $lastError['message'];
}

function make_report_entry(string $status, string $text): array {
    return [
        'status' => $status,
        'text'   => $text,
    ];
}

/*
 * Creates the directory, the optional .htaccess and the database, in this order, so the database
 * never exists unprotected. Stops at the first failure. Never overwrites an existing file.
 */
function run_installation(bool $createHtaccess): array {
    $report = [];
    $directory = database_directory();

    if (!is_dir($directory)) {
        $directoryCreated = @mkdir($directory, DATABASE_DIRECTORY_PERMISSIONS, true);
        if (!$directoryCreated) {
            $report[] = make_report_entry(CHECK_ERROR, ui_format('reportDirectoryFailed', $directory, last_php_error_message()));
            return $report;
        }
        // mkdir() applies the umask; set the intended permissions explicitly.
        @chmod($directory, DATABASE_DIRECTORY_PERMISSIONS);
        $report[] = make_report_entry(CHECK_OK, ui_format('reportDirectoryCreated', $directory));
    }

    if ($createHtaccess) {
        $htaccessPath = htaccess_path();
        // Mode 'x' fails if the file already exists, so nothing is ever overwritten.
        $htaccessFile = @fopen($htaccessPath, 'x');
        if ($htaccessFile === false) {
            $report[] = make_report_entry(CHECK_ERROR, ui_format('reportHtaccessFailed', $htaccessPath, last_php_error_message()));
            return $report;
        }
        fwrite($htaccessFile, HTACCESS_CONTENT);
        fclose($htaccessFile);
        $report[] = make_report_entry(CHECK_OK, ui_format('reportHtaccessCreated', $htaccessPath));
    }

    try {
        $connection = open_database_connection();
        create_database_schema($connection);
    } catch (Throwable $error) {
        $report[] = make_report_entry(CHECK_ERROR, ui_format('reportDatabaseFailed', database_file_path(), $error->getMessage()));
        return $report;
    }
    $report[] = make_report_entry(CHECK_OK, ui_format('reportDatabaseCreated', database_file_path()));

    return $report;
}

function report_has_failure(array $report): bool {
    foreach ($report as $entry) {
        if ($entry['status'] === CHECK_ERROR) {
            return true;
        }
    }
    return false;
}

function check_status_symbol(string $status): string {
    if ($status === CHECK_OK) {
        return '✔';
    }
    if ($status === CHECK_WARNING) {
        return '⚠';
    }
    return '✖';
}

/* Installer page: checks and planned actions, or (after Install) the report of what was done. */
function handle_installer(): void {
    header('Cache-Control: no-store');

    $installRequested = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['install']);
    $checksBeforeInstallation = run_installation_checks();
    $report = null;
    if ($installRequested && !has_failed_check($checksBeforeInstallation)) {
        $createHtaccess = is_htaccess_option_offered() && isset($_POST['create_htaccess']);
        $report = run_installation($createHtaccess);
    }

    $checks = run_installation_checks();
    $canInstall = !has_failed_check($checks);
    // Shell commands help only when the problem is the database directory itself.
    $showManualSetup = check_database_directory()['status'] === CHECK_ERROR;
    $isInsideWebRoot = is_database_inside_web_root() === true;
    $showNginxSnippet = $isInsideWebRoot && detect_web_server() === WEB_SERVER_NGINX;
    $htaccessCheckedByDefault = $isInsideWebRoot;
    $databaseUrlPath = database_url_path();

    render_installer_page($checks, $canInstall, $showManualSetup, $showNginxSnippet, $htaccessCheckedByDefault, $databaseUrlPath, $report);
    exit;
}

/* Renders templates/installer.php with the variables below. */
function render_installer_page(
    array $checks,
    bool $canInstall,
    bool $showManualSetup,
    bool $showNginxSnippet,
    bool $htaccessCheckedByDefault,
    ?string $databaseUrlPath,
    ?array $report
): void {
    $installationSucceeded = $report !== null && !report_has_failure($report);
    require PORTAL_DIRECTORY . '/templates/installer.php';
}
