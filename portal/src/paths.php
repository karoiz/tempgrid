<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit();
}

// Path helpers. All paths are handled with forward slashes, also on Windows.

/*
 * Path with backslashes turned into slashes, repeated slashes collapsed and "." / ".." segments
 * resolved, e.g. "//data/./tempgrid.db" becomes "/data/tempgrid.db". Works for paths that do not exist yet.
 * Needed because __DIR__ is "/" on some hostings, so __DIR__ . '/data/tempgrid.db' gives "//data/tempgrid.db".
 */
function clean_path(string $path): string
{
    $pathWithSlashes = str_replace('\\', '/', $path);
    $isAbsolute = strpos($pathWithSlashes, '/') === 0;

    $segments = [];
    foreach (explode('/', $pathWithSlashes) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        $canGoUp = count($segments) > 0 && end($segments) !== '..';
        if ($segment === '..' && $canGoUp) {
            array_pop($segments);
            continue;
        }
        if ($segment === '..' && $isAbsolute) {
            // Above the root there is nothing to go up to.
            continue;
        }
        $segments[] = $segment;
    }

    $cleanedPath = implode('/', $segments);
    if ($isAbsolute) {
        $cleanedPath = '/' . $cleanedPath;
    }
    if ($cleanedPath === '') {
        $cleanedPath = '.';
    }
    return $cleanedPath;
}

/* The closest directory on the way up from $path (itself included) that already exists. */
function nearest_existing_directory(string $path): string
{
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

/*
 * Absolute, cleaned path with symbolic links resolved, also for paths that do not exist yet:
 * the existing part is resolved with realpath(), the missing rest is appended unchanged.
 */
function resolve_path(string $path): string
{
    $cleanedPath = clean_path($path);
    $existingDirectory = nearest_existing_directory($cleanedPath);
    // A relative path whose first part does not exist yet stops at ".", which is not a prefix of it.
    $missingPart = $cleanedPath;
    if ($existingDirectory !== '.') {
        $missingPart = substr($cleanedPath, strlen($existingDirectory));
    }

    $resolvedExistingDirectory = realpath($existingDirectory);
    if ($resolvedExistingDirectory === false) {
        $resolvedExistingDirectory = $existingDirectory;
    }
    return clean_path($resolvedExistingDirectory . '/' . $missingPart);
}

/* True when $path lies below $directory (both cleaned, absolute paths). */
function is_path_inside_directory(string $path, string $directory): bool
{
    $directoryPrefix = rtrim($directory, '/') . '/';
    return strpos($path, $directoryPrefix) === 0;
}

/* Resolved document root of the web server, or null when the server does not report it. */
function web_root(): ?string
{
    $documentRoot = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($documentRoot === '') {
        return null;
    }
    $resolvedDocumentRoot = realpath($documentRoot);
    if ($resolvedDocumentRoot === false) {
        return null;
    }
    return clean_path($resolvedDocumentRoot);
}
