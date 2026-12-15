// SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
// SPDX-License-Identifier: AGPL-3.0-only

// TempGrid home page: sensor cards, charts and the details dialog.
// Data from the server (SENSOR_CARDS, TEXT, STALE_AFTER_SECONDS, SHOW_EMPTY_STATE, IS_SINGLE_SENSOR_VIEW) is defined
// in an inline script in templates/home.php, before this file.
// The server sends times as Unix time in seconds; they are converted to milliseconds (as Date and the
// chart need them) with secondsToMilliseconds().

// ===================== CONSTANTS =====================
const MILLISECONDS_PER_SECOND = 1000;
const MINUTE_MS = 60 * MILLISECONDS_PER_SECOND;
const HOUR_MS = 60 * MINUTE_MS;
const DAY_MS = 24 * HOUR_MS;
const MAX_JOINED_GAP_MS = 30 * MINUTE_MS;   // gaps longer than this are not joined with a line
const AUTO_REFRESH_MS = 5 * MINUTE_MS;
const DEFAULT_DETAIL_DAYS = 7;
// Time axis: the smallest of these steps that gives at most MAX_TIME_TICKS ticks is used.
const TIME_TICK_STEPS_MS = [HOUR_MS, 2 * HOUR_MS, 3 * HOUR_MS, 6 * HOUR_MS, 12 * HOUR_MS, DAY_MS, 2 * DAY_MS, 7 * DAY_MS];
const MAX_TIME_TICKS = 16;
// Points are drawn as dots only up to this many (about 2 days of 10-minute samples);
// denser charts show just the line, and the point under the cursor is still highlighted.
const MAX_POINTS_WITH_DOTS = 300;
const POINT_DOT_RADIUS = 2;
// Battery state sent by the server for a level below BATTERY_LOW_PERCENT.
const BATTERY_STATE_LOW = 'low';
// Battery icon (SVG, in its own units): body with a terminal on the right; the fill inside
// the body grows with the level and its colour follows the state (see home.css).
const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';
const BATTERY_ICON_WIDTH = 24;
const BATTERY_ICON_HEIGHT = 12;
const BATTERY_BODY_WIDTH = 21;
const BATTERY_BODY_STROKE = 1.5;
const BATTERY_FILL_PADDING = 2.5;
const BATTERY_TERMINAL_WIDTH = 2;
const BATTERY_TERMINAL_HEIGHT = 5;
// Even an empty battery shows a sliver of fill, so the colour is still visible.
const BATTERY_MIN_FILL_WIDTH = 1.5;
const BATTERY_LEVEL_MAX = 100;
// Shown in examples instead of the real key; the same in every language.
const KEY_PLACEHOLDER = 'API_KEY';

// ===================== FORMATTING =====================
function secondsToMilliseconds(seconds) {
  return seconds * MILLISECONDS_PER_SECOND;
}

function cssVariable(name) {
  const styles = getComputedStyle(document.documentElement);
  return styles.getPropertyValue(name).trim();
}

function formatTemperature(value) {
  const number = value.toLocaleString(TEXT.locale, {
    minimumFractionDigits: 1,
    maximumFractionDigits: 1,
  });
  return number + ' °C';
}

function formatAxisTemperature(value) {
  const rounded = Number(value.toFixed(2));
  return rounded.toLocaleString(TEXT.locale) + '°';
}

function formatDateTime(milliseconds) {
  return new Date(milliseconds).toLocaleString(TEXT.locale, {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  });
}

/*
 * Time axis label: day and month at local midnight and for steps of a day or more,
 * otherwise hour and minute. So a multi-day chart with hourly ticks still shows the dates.
 */
function formatTimeTick(milliseconds, stepMs) {
  const date = new Date(milliseconds);
  const isLocalMidnight = date.getHours() === 0 && date.getMinutes() === 0;
  if (stepMs >= DAY_MS || isLocalMidnight) {
    return date.toLocaleDateString(TEXT.locale, { day: '2-digit', month: '2-digit' });
  }
  return date.toLocaleTimeString(TEXT.locale, { hour: '2-digit', minute: '2-digit' });
}

// ===================== TIME AXIS =====================
// The axis is a plain number axis (milliseconds); ticks are placed on full local hours or
// local midnights here, so Chart.js needs no date adapter.

function chooseTimeTickStep(rangeMs) {
  for (const stepMs of TIME_TICK_STEPS_MS) {
    if (rangeMs / stepMs <= MAX_TIME_TICKS) {
      return stepMs;
    }
  }
  return TIME_TICK_STEPS_MS[TIME_TICK_STEPS_MS.length - 1];
}

/* Tick values between minMs and maxMs, on full local hours (steps under a day) or local midnights. */
function buildTimeTicks(minMs, maxMs, stepMs) {
  const tickValues = [];
  const tickDate = new Date(minMs);

  if (stepMs < DAY_MS) {
    const stepHours = stepMs / HOUR_MS;
    tickDate.setMinutes(0, 0, 0);
    const firstTickHour = Math.ceil(tickDate.getHours() / stepHours) * stepHours;
    tickDate.setHours(firstTickHour);
    while (tickDate.getTime() <= maxMs) {
      if (tickDate.getTime() >= minMs) {
        tickValues.push(tickDate.getTime());
      }
      tickDate.setHours(tickDate.getHours() + stepHours);
    }
  } else {
    const stepDays = stepMs / DAY_MS;
    tickDate.setHours(0, 0, 0, 0);
    while (tickDate.getTime() <= maxMs) {
      if (tickDate.getTime() >= minMs) {
        tickValues.push(tickDate.getTime());
      }
      tickDate.setDate(tickDate.getDate() + stepDays);
    }
  }

  return tickValues;
}

// ===================== STATISTICS =====================
// points = [[timestamp (Unix time in seconds), temperature], ...]

function temperatureRange(points) {
  if (points.length === 0) {
    return null;
  }
  let minimum = Infinity;
  let maximum = -Infinity;
  for (const [, temperature] of points) {
    if (temperature < minimum) {
      minimum = temperature;
    }
    if (temperature > maximum) {
      maximum = temperature;
    }
  }
  return { minimum, maximum };
}

function averageTemperature(points) {
  let sum = 0;
  for (const [, temperature] of points) {
    sum += temperature;
  }
  return sum / points.length;
}

// ===================== CHARTS =====================
function createChart(canvas, points, isLarge, visibleRangeMs) {
  const accentColor = cssVariable('--accent');
  const mutedColor = cssVariable('--muted');
  const gridColor = cssVariable('--grid');
  const now = Date.now();
  const axisStartMs = now - visibleRangeMs;
  const tickStepMs = chooseTimeTickStep(visibleRangeMs);

  const dataset = {
    data: points.map(([timestamp, temperature]) => ({ x: secondsToMilliseconds(timestamp), y: temperature })),
    borderColor: accentColor,
    backgroundColor: accentColor,
    borderWidth: isLarge ? 1.5 : 1.2,
    pointRadius: points.length <= MAX_POINTS_WITH_DOTS ? POINT_DOT_RADIUS : 0,
    pointHoverRadius: 5,
    tension: 0,
    spanGaps: MAX_JOINED_GAP_MS,
  };

  const timeAxis = {
    type: 'linear',
    min: axisStartMs,
    max: now,
    afterBuildTicks: axis => {
      const tickValues = buildTimeTicks(axisStartMs, now, tickStepMs);
      axis.ticks = tickValues.map(value => ({ value }));
    },
    ticks: {
      color: mutedColor,
      maxRotation: 0,
      callback: value => formatTimeTick(value, tickStepMs),
    },
    grid: { color: gridColor },
  };

  const temperatureAxis = {
    ticks: { color: mutedColor, callback: formatAxisTemperature },
    grid: { color: gridColor },
    grace: '5%',
  };

  const tooltipCallbacks = {
    title: items => formatDateTime(items[0].parsed.x),
    label: item => formatTemperature(item.parsed.y),
  };

  return new Chart(canvas, {
    type: 'line',
    data: { datasets: [dataset] },
    options: {
      animation: false,
      parsing: false,
      // Points come from the server sorted by time, so Chart.js can skip its own sorting checks.
      normalized: true,
      responsive: true,
      maintainAspectRatio: false,
      interaction: { mode: 'nearest', axis: 'x', intersect: false },
      plugins: {
        legend: { display: false },
        tooltip: { callbacks: tooltipCallbacks },
      },
      scales: { x: timeAxis, y: temperatureAxis },
    },
  });
}

// ===================== SENSOR CARDS (LAST 24 H) =====================
const cardsContainer = document.getElementById('sensor-cards');

function showEmptyState() {
  const exampleUrl = location.origin + location.pathname + '?k=' + KEY_PLACEHOLDER + '&s=test&t=21.5';

  const emptyState = document.createElement('div');
  emptyState.className = 'empty-state';
  emptyState.append(TEXT.emptyState);
  const exampleCode = document.createElement('code');
  exampleCode.textContent = exampleUrl;
  emptyState.append(exampleCode);

  const keyHint = document.createElement('div');
  keyHint.textContent = TEXT.keyHint;
  emptyState.append(keyHint);

  cardsContainer.append(emptyState);
}

function appendMetaItem(metaElement, text, className) {
  const item = document.createElement('span');
  if (className) {
    item.className = className;
  }
  item.textContent = text;
  metaElement.append(item);
}

function fillCardMeta(metaElement, sensor) {
  const lastReadingMs = secondsToMilliseconds(sensor.lastReadingTime);
  appendMetaItem(metaElement, TEXT.lastReading + formatDateTime(lastReadingMs));

  const ageMs = Date.now() - lastReadingMs;
  if (ageMs > secondsToMilliseconds(STALE_AFTER_SECONDS)) {
    appendMetaItem(metaElement, TEXT.noNewData, 'stale');
  }

  const range = temperatureRange(sensor.lastDayPoints);
  if (range) {
    const minimumText = formatTemperature(range.minimum);
    const maximumText = formatTemperature(range.maximum);
    appendMetaItem(metaElement, `${TEXT.period24h}: ${TEXT.minimum} ${minimumText} / ${TEXT.maximum} ${maximumText}`);
  }

  if (sensor.battery) {
    appendBatteryItem(metaElement, sensor.battery);
  }
}

function createSvgElement(tagName, attributes) {
  const element = document.createElementNS(SVG_NAMESPACE, tagName);
  for (const [name, value] of Object.entries(attributes)) {
    element.setAttribute(name, String(value));
  }
  return element;
}

/* Battery icon whose fill is proportional to the level (0–100). */
function createBatteryIcon(level) {
  const icon = createSvgElement('svg', {
    class: 'battery-icon',
    viewBox: `0 0 ${BATTERY_ICON_WIDTH} ${BATTERY_ICON_HEIGHT}`,
    width: BATTERY_ICON_WIDTH,
    height: BATTERY_ICON_HEIGHT,
    'aria-hidden': 'true',
  });

  const halfStroke = BATTERY_BODY_STROKE / 2;
  const body = createSvgElement('rect', {
    class: 'battery-body',
    x: halfStroke,
    y: halfStroke,
    width: BATTERY_BODY_WIDTH - BATTERY_BODY_STROKE,
    height: BATTERY_ICON_HEIGHT - BATTERY_BODY_STROKE,
    rx: 2,
    'stroke-width': BATTERY_BODY_STROKE,
  });

  const terminal = createSvgElement('rect', {
    class: 'battery-terminal',
    x: BATTERY_BODY_WIDTH,
    y: (BATTERY_ICON_HEIGHT - BATTERY_TERMINAL_HEIGHT) / 2,
    width: BATTERY_TERMINAL_WIDTH,
    height: BATTERY_TERMINAL_HEIGHT,
    rx: 1,
  });

  const maximumFillWidth = BATTERY_BODY_WIDTH - 2 * BATTERY_FILL_PADDING;
  const proportionalFillWidth = maximumFillWidth * level / BATTERY_LEVEL_MAX;
  const fill = createSvgElement('rect', {
    class: 'battery-fill',
    x: BATTERY_FILL_PADDING,
    y: BATTERY_FILL_PADDING,
    width: Math.max(BATTERY_MIN_FILL_WIDTH, proportionalFillWidth),
    height: BATTERY_ICON_HEIGHT - 2 * BATTERY_FILL_PADDING,
    rx: 1,
  });

  icon.append(body, terminal, fill);
  return icon;
}

/* Latest battery level: an icon and the percentage; a low battery is highlighted with a hint. */
function appendBatteryItem(metaElement, battery) {
  let text = `${battery.level}%`;
  if (battery.state === BATTERY_STATE_LOW) {
    text += ' – ' + TEXT.replaceBattery;
  }

  appendMetaItem(metaElement, text, 'battery battery-' + battery.state);
  const batteryItem = metaElement.lastElementChild;
  batteryItem.title = TEXT.batteryLevel;
  batteryItem.prepend(createBatteryIcon(battery.level));
}

/* Page of one sensor: ?sensor=<sensor-name> on the same address. */
function sensorPageUrl(sensorName) {
  const parameters = new URLSearchParams({ sensor: sensorName });
  return '?' + parameters.toString();
}

/* Sensor name in the card header: a link to the sensor's own page, except on that page itself. */
function fillSensorName(nameElement, sensor) {
  if (IS_SINGLE_SENSOR_VIEW) {
    nameElement.textContent = sensor.label;
    return;
  }
  const link = document.createElement('a');
  link.href = sensorPageUrl(sensor.name);
  link.textContent = sensor.label;
  nameElement.append(link);
}

function createSensorCard(sensor) {
  const card = document.createElement('div');
  card.className = 'card';
  card.tabIndex = 0;
  card.innerHTML =
    '<div class="card-header"><span class="sensor-name"></span><span class="sensor-value"></span></div>' +
    '<div class="card-meta"></div>' +
    '<div class="card-chart"><canvas></canvas></div>' +
    '<div class="card-hint"></div>';

  fillSensorName(card.querySelector('.sensor-name'), sensor);
  card.querySelector('.sensor-value').textContent = formatTemperature(sensor.currentTemperature);
  card.querySelector('.card-hint').textContent = TEXT.cardHint;
  fillCardMeta(card.querySelector('.card-meta'), sensor);

  const openDetails = () => openDetailsDialog(sensor);
  // A click or Enter on the sensor-name link follows the link instead of opening the dialog.
  const isFromLink = event => event.target.closest('a') !== null;
  card.addEventListener('click', event => {
    if (!isFromLink(event)) {
      openDetails();
    }
  });
  card.addEventListener('keydown', event => {
    const isActivationKey = event.key === 'Enter' || event.key === ' ';
    if (isActivationKey && !isFromLink(event)) {
      event.preventDefault();
      openDetails();
    }
  });

  return card;
}

// ===================== DETAILS DIALOG =====================
const detailsDialog = document.getElementById('details-dialog');
const detailsTitle = document.getElementById('details-title');
const detailsStats = document.getElementById('details-stats');
const detailsCanvas = document.getElementById('details-chart');
const rawDataCheckbox = document.getElementById('raw-data-checkbox');   // absent when the median filter is off
const periodButtons = detailsDialog.querySelectorAll('button[data-days]');

let detailsChart = null;
let selectedSensor = null;
let selectedDays = DEFAULT_DETAIL_DAYS;

function highlightPeriodButton(days) {
  for (const button of periodButtons) {
    const isSelected = Number(button.dataset.days) === days;
    button.classList.toggle('active', isSelected);
  }
}

async function fetchSensorHistory(sensorName, days, raw) {
  const parameters = new URLSearchParams({ history: sensorName, days: String(days) });
  if (raw) {
    parameters.set('raw', '1');
  }
  const response = await fetch('?' + parameters.toString(), { cache: 'no-store' });
  if (!response.ok) {
    throw new Error('History request failed with HTTP ' + response.status);
  }
  const history = await response.json();
  return history.points;
}

function describePoints(points) {
  const range = temperatureRange(points);
  if (!range) {
    return TEXT.noDataInPeriod;
  }
  const parts = [
    `${points.length} ${TEXT.readings}`,
    `${TEXT.minimum} ${formatTemperature(range.minimum)}`,
    `${TEXT.maximum} ${formatTemperature(range.maximum)}`,
    `${TEXT.average} ${formatTemperature(averageTemperature(points))}`,
  ];
  return parts.join(' · ');
}

async function loadDetailsChart(days) {
  selectedDays = days;
  highlightPeriodButton(days);
  detailsStats.textContent = TEXT.loading;

  try {
    const showRawData = rawDataCheckbox !== null && rawDataCheckbox.checked;
    const points = await fetchSensorHistory(selectedSensor.name, days, showRawData);

    if (detailsChart) {
      detailsChart.destroy();
    }
    detailsChart = createChart(detailsCanvas, points, true, days * DAY_MS);
    detailsStats.textContent = describePoints(points);
  } catch (error) {
    detailsStats.textContent = TEXT.loadFailed;
  }
}

function openDetailsDialog(sensor) {
  selectedSensor = sensor;
  detailsTitle.textContent = sensor.label;
  detailsDialog.showModal();
  loadDetailsChart(DEFAULT_DETAIL_DAYS);
}

for (const button of periodButtons) {
  button.addEventListener('click', () => loadDetailsChart(Number(button.dataset.days)));
}

if (rawDataCheckbox) {
  rawDataCheckbox.addEventListener('change', () => loadDetailsChart(selectedDays));
}

document.getElementById('details-close').addEventListener('click', () => detailsDialog.close());

// Clicking the dark backdrop around the dialog closes it.
detailsDialog.addEventListener('click', event => {
  if (event.target === detailsDialog) {
    detailsDialog.close();
  }
});

// ===================== START =====================
// Runs last, after every function and variable above has been defined.
function renderSensorCards() {
  if (SHOW_EMPTY_STATE) {
    showEmptyState();
  }
  for (const sensor of SENSOR_CARDS) {
    const card = createSensorCard(sensor);
    // The card must be in the document before its chart is created, so the chart can size itself.
    cardsContainer.append(card);
    createChart(card.querySelector('canvas'), sensor.lastDayPoints, false, DAY_MS);
  }
}

renderSensorCards();

// ===================== AUTO REFRESH =====================
// Reload the page every 5 minutes, but not while the details dialog is open.
setInterval(() => {
  if (!detailsDialog.open) {
    location.reload();
  }
}, AUTO_REFRESH_MS);
