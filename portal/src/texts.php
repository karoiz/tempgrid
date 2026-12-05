<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit();
}

// User interface texts. Protocol responses (OK, ERR …) are not translated.
const UI_TEXT = [
    'en' => [
        'locale'         => 'en-GB',
        'dateFormat'     => 'd.m.Y H:i',
        'asOf'           => 'As of',
        'headerHint'     => 'charts: last 24 h · click a chart to see the week',
        'cardHint'       => 'last 24 h · click to see 7 days',
        'period24h'      => '24 h',
        'minimum'        => 'min',
        'maximum'        => 'max',
        'days7'          => '7 days',
        'days30'         => '30 days',
        'rawData'        => 'raw data',
        'close'          => 'Close',
        'lastReading'    => 'last reading: ',
        'noNewData'      => 'no new data',
        'batteryLevel'   => 'battery level',
        'replaceBattery' => 'replace the battery',
        'loading'        => 'Loading…',
        'readings'       => 'readings',
        'average'        => 'average',
        'noDataInPeriod' => 'No data in this period.',
        'loadFailed'     => 'Could not load data.',
        'emptyState'     => 'No data yet. Send the first reading, e.g.: ',
        'keyHint'        => 'Replace API_KEY with the key set in config.php.',
        'databaseError'  => 'Database error. The details are in the web server error log.',
        'databaseOutdated' => 'The database was created by another version of the portal. Delete the database file and open this page again to install the portal anew.',
        'sensorNotFound' => 'Unknown sensor: %s',
        'configurationError' => 'Configuration error: API_KEY in config.php is not set correctly, so samples are rejected.',

        // Installer (%s = value filled in by ui_format()).
        'installTitle'              => 'installation',
        'installIntro'              => 'The portal is not installed yet: its database does not exist. Review the checks and the planned actions below, then click Install. Nothing is created before you do.',
        'checksHeading'             => 'Checks',
        'actionsHeading'            => 'What the installer will do',
        'installButton'             => 'Install',
        'cannotInstall'             => 'Installation is not possible until the errors above are fixed.',
        'manualSetup'               => 'If PHP cannot create the database directory, create it yourself (e.g. over SSH) and make it writable by PHP:',
        'checkAgain'                => 'Check again',
        'checkPhp'                  => 'PHP version',
        'phpTooOld'                 => '%s – version %s or newer is required',
        'checkSqlite'               => 'SQLite support',
        'sqliteMissing'             => 'the pdo_sqlite extension is not enabled',
        'checkConfig'               => 'Configuration',
        'configLoaded'              => 'config.php loaded',
        'configMissing'             => 'config.php not found – default settings are used (template: config.example.php)',
        'checkApiKey'               => 'API key',
        'apiKeySet'                 => 'set',
        'apiKeyInvalid'             => 'not set correctly – fix the configuration in config.php',
        'checkDirectory'            => 'Database directory',
        'directoryWritable'         => '%s exists and is writable',
        'directoryNotWritable'      => '%s exists but PHP cannot write to it',
        'directoryWillBeCreated'    => '%s does not exist yet and will be created',
        'directoryCannotBeCreated'  => '%s cannot be created – PHP cannot write to %s',
        'checkLocation'             => 'Database location',
        'locationOutside'           => 'outside the web root – not reachable over HTTP',
        'locationInside'            => 'inside the web root – anyone could download the database unless HTTP access to its directory is blocked',
        'locationUnknown'           => 'the web root is unknown – make sure the database cannot be downloaded over HTTP',
        'checkProtection'           => 'HTTP protection',
        'protectionHtaccessExists'  => '%s already exists; the installer will not change it – check that it denies access',
        'protectionHtaccessMissing' => 'the directory is not protected yet – keep the .htaccess option below selected',
        'protectionNginx'           => 'nginx ignores .htaccess files – add this block to the server configuration:',
        'protectionUnknownServer'   => 'unrecognized web server (%s) – block HTTP access to the directory in its configuration',
        'actionCreateDirectory'     => 'Create the directory %s (permissions %s).',
        'actionCreateHtaccess'      => 'Create %s that blocks HTTP access to the directory:',
        'actionCreateDatabase'      => 'Create the database %s with the tables readings and battery_levels.',
        'reportHeading'             => 'Installation result',
        'reportDirectoryCreated'    => 'Directory created: %s',
        'reportDirectoryFailed'     => 'Could not create the directory %s: %s',
        'reportHtaccessCreated'     => 'File created: %s',
        'reportHtaccessFailed'      => 'Could not create %s: %s',
        'reportDatabaseCreated'     => 'Database created: %s',
        'reportDatabaseFailed'      => 'Could not create the database %s: %s',
        'reportSuccess'             => 'The portal is installed.',
        'reportFailure'             => 'Installation did not finish. Fix the problem and try again.',
        'verifyProtection'          => 'Check the protection: this link must return 403 (Forbidden), not download the file:',
        'openPortal'                => 'Open the portal',
    ],
    'pl' => [
        'locale'         => 'pl-PL',
        'dateFormat'     => 'd.m.Y H:i',
        'asOf'           => 'Stan na',
        'headerHint'     => 'wykresy: ostatnie 24 h · kliknij, aby zobaczyć tydzień',
        'cardHint'       => 'ostatnie 24 h · kliknij, aby zobaczyć 7 dni',
        'period24h'      => '24 h',
        'minimum'        => 'min',
        'maximum'        => 'max',
        'days7'          => '7 dni',
        'days30'         => '30 dni',
        'rawData'        => 'surowe dane',
        'close'          => 'Zamknij',
        'lastReading'    => 'ostatni pomiar: ',
        'noNewData'      => 'brak nowych danych',
        'batteryLevel'   => 'poziom baterii',
        'replaceBattery' => 'wymień baterię',
        'loading'        => 'Wczytywanie…',
        'readings'       => 'pomiarów',
        'average'        => 'średnia',
        'noDataInPeriod' => 'Brak danych w tym okresie.',
        'loadFailed'     => 'Nie udało się pobrać danych.',
        'emptyState'     => 'Brak danych. Wyślij pierwszy pomiar, np.: ',
        'keyHint'        => 'Zamień API_KEY na klucz ustawiony w config.php.',
        'databaseError'  => 'Błąd bazy danych. Szczegóły są w logu błędów serwera WWW.',
        'databaseOutdated' => 'Baza danych została utworzona przez inną wersję portalu. Usuń plik bazy i otwórz tę stronę ponownie, aby zainstalować portal od nowa.',
        'sensorNotFound' => 'Nieznany czujnik: %s',
        'configurationError' => 'Błąd konfiguracji: zmienna API_KEY w config.php jest ustawiona niepoprawnie, więc próbki są odrzucane.',

        'installTitle'              => 'instalacja',
        'installIntro'              => 'Portal nie jest jeszcze zainstalowany: jego baza danych nie istnieje. Przejrzyj poniższe sprawdzenia i planowane działania, a potem kliknij „Zainstaluj”. Do tego momentu nic nie zostanie utworzone.',
        'checksHeading'             => 'Sprawdzenia',
        'actionsHeading'            => 'Co zrobi instalator',
        'installButton'             => 'Zainstaluj',
        'cannotInstall'             => 'Instalacja nie jest możliwa, dopóki powyższe błędy nie zostaną usunięte.',
        'manualSetup'               => 'Jeśli PHP nie może utworzyć katalogu bazy, utwórz go samodzielnie (np. przez SSH) i nadaj PHP prawo zapisu:',
        'checkAgain'                => 'Sprawdź ponownie',
        'checkPhp'                  => 'Wersja PHP',
        'phpTooOld'                 => '%s – wymagana jest wersja %s lub nowsza',
        'checkSqlite'               => 'Obsługa SQLite',
        'sqliteMissing'             => 'rozszerzenie pdo_sqlite nie jest włączone',
        'checkConfig'               => 'Konfiguracja',
        'configLoaded'              => 'wczytano config.php',
        'configMissing'             => 'nie znaleziono config.php – używane są ustawienia domyślne (wzór: config.example.php)',
        'checkApiKey'               => 'Klucz API',
        'apiKeySet'                 => 'ustawiony',
        'apiKeyInvalid'             => 'ustawiony niepoprawnie – popraw konfigurację config.php',
        'checkDirectory'            => 'Katalog bazy',
        'directoryWritable'         => '%s istnieje i ma prawo zapisu',
        'directoryNotWritable'      => '%s istnieje, ale PHP nie może w nim zapisywać',
        'directoryWillBeCreated'    => '%s jeszcze nie istnieje i zostanie utworzony',
        'directoryCannotBeCreated'  => 'nie można utworzyć %s – PHP nie ma prawa zapisu w %s',
        'checkLocation'             => 'Położenie bazy',
        'locationOutside'           => 'poza katalogiem WWW – niedostępna przez HTTP',
        'locationInside'            => 'w katalogu WWW – każdy mógłby pobrać bazę, jeśli dostęp HTTP do jej katalogu nie zostanie zablokowany',
        'locationUnknown'           => 'nie udało się ustalić katalogu WWW – upewnij się, że bazy nie da się pobrać przez HTTP',
        'checkProtection'           => 'Ochrona HTTP',
        'protectionHtaccessExists'  => '%s już istnieje; instalator go nie zmieni – sprawdź, czy blokuje dostęp',
        'protectionHtaccessMissing' => 'katalog nie jest jeszcze chroniony – zostaw zaznaczoną opcję .htaccess poniżej',
        'protectionNginx'           => 'nginx ignoruje pliki .htaccess – dodaj ten blok do konfiguracji serwera:',
        'protectionUnknownServer'   => 'nierozpoznany serwer WWW (%s) – zablokuj dostęp HTTP do katalogu w jego konfiguracji',
        'actionCreateDirectory'     => 'Utworzenie katalogu %s (uprawnienia %s).',
        'actionCreateHtaccess'      => 'Utworzenie pliku %s, który blokuje dostęp HTTP do katalogu:',
        'actionCreateDatabase'      => 'Utworzenie bazy %s z tabelami readings i battery_levels.',
        'reportHeading'             => 'Wynik instalacji',
        'reportDirectoryCreated'    => 'Utworzono katalog: %s',
        'reportDirectoryFailed'     => 'Nie udało się utworzyć katalogu %s: %s',
        'reportHtaccessCreated'     => 'Utworzono plik: %s',
        'reportHtaccessFailed'      => 'Nie udało się utworzyć %s: %s',
        'reportDatabaseCreated'     => 'Utworzono bazę: %s',
        'reportDatabaseFailed'      => 'Nie udało się utworzyć bazy %s: %s',
        'reportSuccess'             => 'Portal jest zainstalowany.',
        'reportFailure'             => 'Instalacja nie została dokończona. Usuń problem i spróbuj ponownie.',
        'verifyProtection'          => 'Sprawdź ochronę: ten link musi zwrócić błąd 403 (Forbidden), a nie pobrać plik:',
        'openPortal'                => 'Przejdź do portalu',
    ],
];

// Texts used by assets/home.js; only these are sent to the browser.
const BROWSER_TEXT_KEYS = [
    'locale',
    'cardHint',
    'period24h',
    'minimum',
    'maximum',
    'lastReading',
    'noNewData',
    'batteryLevel',
    'replaceBattery',
    'loading',
    'readings',
    'average',
    'noDataInPeriod',
    'loadFailed',
    'emptyState',
    'keyHint',
];

function current_language(): string
{
    if (array_key_exists(LANGUAGE, UI_TEXT)) {
        return LANGUAGE;
    }
    return 'en';
}

function ui_text(string $key): string
{
    return UI_TEXT[current_language()][$key];
}

/* Translated UI text with %s placeholders filled in. */
function ui_format(string $key, string ...$values): string
{
    return sprintf(ui_text($key), ...$values);
}

/* The texts listed in BROWSER_TEXT_KEYS, in the current language, for the home page script. */
function browser_texts(): array
{
    $texts = [];
    foreach (BROWSER_TEXT_KEYS as $key) {
        $texts[$key] = ui_text($key);
    }
    return $texts;
}
