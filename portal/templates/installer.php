<?php

// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit();
}
// Variables: $checks, $canInstall, $showManualSetup, $showNginxSnippet,
// $htaccessCheckedByDefault, $databaseUrlPath, $report, $installationSucceeded.
?><!doctype html>
<html lang="<?= html(current_language()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<meta name="generator" content="TempGrid <?= html(TEMPGRID_VERSION) ?>">
<title><?= html(PAGE_TITLE) ?> – <?= html(ui_text('installTitle')) ?></title>
<link rel="stylesheet" href="<?= html(asset_url('base.css')) ?>">
<link rel="stylesheet" href="<?= html(asset_url('installer.css')) ?>">
</head>
<body>
<header>
  <h1><?= html(PAGE_TITLE) ?> – <?= html(ui_text('installTitle')) ?></h1>
  <span class="page-info">TempGrid <?= html(TEMPGRID_VERSION) ?></span>
</header>
<main>

<?php if ($report !== null): ?>
  <section>
    <h2><?= html(ui_text('reportHeading')) ?></h2>
    <ul>
      <?php foreach ($report as $entry): ?>
      <li>
        <span class="status status-<?= html($entry['status']) ?>"><?= check_status_symbol($entry['status']) ?></span>
        <span><?= html($entry['text']) ?></span>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($installationSucceeded): ?>
      <p><strong><?= html(ui_text('reportSuccess')) ?></strong></p>
      <?php if ($databaseUrlPath !== null): ?>
        <p><?= html(ui_text('verifyProtection')) ?> <a href="<?= html($databaseUrlPath) ?>" target="_blank" rel="noopener"><?= html($databaseUrlPath) ?></a></p>
      <?php endif; ?>
      <?php if ($showNginxSnippet): ?>
        <p><?= html(ui_text('protectionNginx')) ?></p>
        <pre><?= html(nginx_protection_snippet()) ?></pre>
      <?php endif; ?>
      <p><a href="?"><?= html(ui_text('openPortal')) ?></a></p>
    <?php else: ?>
      <p><strong><?= html(ui_text('reportFailure')) ?></strong></p>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php if (!$installationSucceeded): ?>
  <?php if ($report === null): ?>
  <section>
    <p><?= html(ui_text('installIntro')) ?></p>
  </section>
  <?php endif; ?>

  <section>
    <h2><?= html(ui_text('checksHeading')) ?></h2>
    <ul>
      <?php foreach ($checks as $check): ?>
      <li>
        <span class="status status-<?= html($check['status']) ?>"><?= check_status_symbol($check['status']) ?></span>
        <span><?= html($check['title']) ?>: <span class="detail"><?= html($check['detail']) ?></span></span>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($showNginxSnippet): ?>
      <pre><?= html(nginx_protection_snippet()) ?></pre>
    <?php endif; ?>
  </section>

  <?php if ($canInstall): ?>
  <section>
    <h2><?= html(ui_text('actionsHeading')) ?></h2>
    <form method="post">
      <ul>
        <?php if (!is_dir(database_directory())): ?>
        <li>
          <span class="status">•</span>
          <span><?= html(ui_format('actionCreateDirectory', database_directory(), decoct(DATABASE_DIRECTORY_PERMISSIONS))) ?></span>
        </li>
        <?php endif; ?>
        <?php if (is_htaccess_option_offered()): ?>
        <li>
          <span class="status"><input type="checkbox" id="create-htaccess" name="create_htaccess" value="1"<?= $htaccessCheckedByDefault ? ' checked' : '' ?>></span>
          <span>
            <label for="create-htaccess"><?= html(ui_format('actionCreateHtaccess', htaccess_path())) ?></label>
            <pre><?= html(HTACCESS_CONTENT) ?></pre>
          </span>
        </li>
        <?php endif; ?>
        <li>
          <span class="status">•</span>
          <span><?= html(ui_format('actionCreateDatabase', database_file_path())) ?></span>
        </li>
      </ul>
      <button type="submit" name="install" value="1" class="install-button"><?= html(ui_text('installButton')) ?></button>
    </form>
  </section>
  <?php else: ?>
  <section>
    <p><?= html(ui_text('cannotInstall')) ?></p>
    <?php if ($showManualSetup): ?>
    <p><?= html(ui_text('manualSetup')) ?></p>
    <pre><?= html(manual_setup_commands()) ?></pre>
    <?php endif; ?>
    <p><a href="?"><?= html(ui_text('checkAgain')) ?></a></p>
  </section>
  <?php endif; ?>
<?php endif; ?>

</main>
</body>
</html>
