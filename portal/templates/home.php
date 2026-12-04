<?php
// Part of the TempGrid portal: loaded by index.php, never opened directly.
if (!defined('PORTAL_DIRECTORY')) {
    http_response_code(403);
    exit;
}
// Variables: $sensorCards, $pageTitle, $isSingleSensorView, $configurationErrorMessage, $pageMessage,
// $showEmptyState, $jsonForScriptFlags.
?><!doctype html>
<html lang="<?= html(current_language()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= html($pageTitle) ?></title>
<link rel="stylesheet" href="<?= html(asset_url('base.css')) ?>">
<link rel="stylesheet" href="<?= html(asset_url('home.css')) ?>">
</head>
<body>
<header>
  <h1><?= html($pageTitle) ?></h1>
  <span class="page-info">
    <?= html(ui_text('asOf')) ?> <?= html(date(ui_text('dateFormat'))) ?> · <?= html(ui_text('headerHint')) ?>
  </span>
</header>

<main id="sensor-cards">
<?php if ($configurationErrorMessage !== null): ?>
  <div class="configuration-error"><?= html($configurationErrorMessage) ?></div>
<?php endif; ?>
<?php if ($pageMessage !== null): ?>
  <div class="empty-state"><?= html($pageMessage) ?></div>
<?php endif; ?>
</main>

<dialog id="details-dialog">
  <div class="dialog-header">
    <span class="dialog-title" id="details-title"></span>
    <div class="dialog-controls">
      <button data-days="1"><?= html(ui_text('period24h')) ?></button>
      <button data-days="7"><?= html(ui_text('days7')) ?></button>
      <button data-days="30"><?= html(ui_text('days30')) ?></button>
      <?php if (MEDIAN_FILTER): ?>
      <label class="raw-data-toggle">
        <input type="checkbox" id="raw-data-checkbox"> <?= html(ui_text('rawData')) ?>
      </label>
      <?php endif; ?>
      <button id="details-close" aria-label="<?= html(ui_text('close')) ?>">✕</button>
    </div>
  </div>
  <div class="detail-chart"><canvas id="details-chart"></canvas></div>
  <div class="detail-stats" id="details-stats"></div>
</dialog>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-adapter-date-fns@3.0.0/dist/chartjs-adapter-date-fns.bundle.min.js"></script>
<script>
// ===================== DATA FROM THE SERVER =====================
const SENSOR_CARDS = <?= json_encode($sensorCards, $jsonForScriptFlags) ?>;
const TEXT = <?= json_encode(browser_texts(), $jsonForScriptFlags) ?>;
const STALE_AFTER_MS = <?= STALE_MINUTES * SECONDS_PER_MINUTE * MILLISECONDS_PER_SECOND ?>;
const SHOW_EMPTY_STATE = <?= $showEmptyState ? 'true' : 'false' ?>;
const IS_SINGLE_SENSOR_VIEW = <?= $isSingleSensorView ? 'true' : 'false' ?>;
</script>
<script src="<?= html(asset_url('home.js')) ?>"></script>
</body>
</html>
