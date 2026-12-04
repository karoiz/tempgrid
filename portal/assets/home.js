// TempGrid home page: sensor cards, charts and the details dialog.
// Data from the server (SENSOR_CARDS, TEXT, STALE_AFTER_MS, SHOW_EMPTY_STATE, IS_SINGLE_SENSOR_VIEW) is defined
// in an inline script in templates/home.php, before this file.

// ===================== CONSTANTS =====================
const MINUTE_MS = 60 * 1000;
const DAY_MS = 24 * 60 * MINUTE_MS;
const MAX_JOINED_GAP_MS = 30 * MINUTE_MS;   // gaps longer than this are not joined with a line
const AUTO_REFRESH_MS = 5 * MINUTE_MS;
const DEFAULT_DETAIL_DAYS = 7;
// Shown in examples instead of the real key; the same in every language.
const KEY_PLACEHOLDER = 'API_KEY';

// ===================== FORMATTING =====================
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

// ===================== STATISTICS =====================
// points = [[timestampMs, temperature], ...]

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

  const dataset = {
    data: points.map(([timestampMs, temperature]) => ({ x: timestampMs, y: temperature })),
    borderColor: accentColor,
    backgroundColor: accentColor,
    borderWidth: isLarge ? 1.5 : 1.2,
    pointRadius: 2,
    pointHoverRadius: 5,
    tension: 0,
    spanGaps: MAX_JOINED_GAP_MS,
  };

  const timeAxis = {
    type: 'time',
    min: now - visibleRangeMs,
    max: now,
    time: {
      displayFormats: { minute: 'HH:mm', hour: 'HH:mm', day: 'dd.MM' },
    },
    ticks: { color: mutedColor, maxTicksLimit: 16, maxRotation: 0 },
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
  const exampleUrl = location.origin + location.pathname + '?s=test&t=21.5&k=' + KEY_PLACEHOLDER;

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
  appendMetaItem(metaElement, TEXT.lastReading + formatDateTime(sensor.lastReadingMs));

  const ageMs = Date.now() - sensor.lastReadingMs;
  if (ageMs > STALE_AFTER_MS) {
    appendMetaItem(metaElement, TEXT.noNewData, 'stale');
  }

  const range = temperatureRange(sensor.lastDayPoints);
  if (range) {
    const minimumText = formatTemperature(range.minimum);
    const maximumText = formatTemperature(range.maximum);
    appendMetaItem(metaElement, `${TEXT.period24h}: ${TEXT.minimum} ${minimumText} / ${TEXT.maximum} ${maximumText}`);
  }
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
  const parameters = new URLSearchParams({ data: sensorName, days: String(days) });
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
