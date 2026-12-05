<?php

/*
 * php-cs-fixer configuration: the PHP code of the portal follows PER Coding Style 3.0.
 *
 * Check:  composer cs-check   (shows the differences, changes nothing)
 * Fix:    composer cs-fix
 */

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__ . '/portal')
    // Third-party code and data are never reformatted.
    // The local config.php is included too, so it keeps the style of config.example.php.
    ->exclude(['assets', 'data']);

return (new PhpCsFixer\Config())
    ->setRules([
        '@PER-CS3x0' => true,
    ])
    ->setFinder($finder);
