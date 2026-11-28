<?php

require __DIR__ . '/pet_common.php';

$csrf = browser_session();

session_write_close();

?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<title>Smart Pet Feeding | EE470</title>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js"></script>

<style>
:root {
    color-scheme: light;
    --ink: #14243b;
    --muted: #66758b;
    --line: #dce5ef;
    --blue: #2867c7;
    --teal: #168579;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: #f2f5fa;
    color: var(--ink);
    font: 15px/1.55 system-ui, sans-serif;
}

main {
    max-width: 1180px;
    margin: auto;
    padding: 32px 20px 60px;
}

a {
    color: var(--blue);
}

h1 {
    font-size: clamp(26px, 4vw, 38px);
    line-height: 1.15;
    margin: 10px 0;
}

h2 {
    font-size: 19px;
    margin: 0 0 12px;
}

.muted,
small {
    color: var(--muted);
}

.top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 16px;
    flex-wrap: wrap;
}

.eyebrow {
    font-size: 12px;
    letter-spacing: .13em;
    font-weight: 750;
    color: var(--teal);
}

.panel,
.card {
    background: white;
    border: 1px solid var(--line);
    border-radius: 16px;
    padding: 22px;
}

.panel {
    margin-top: 20px;
}

.controls {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}

select,
button {
    font: inherit;
    border-radius: 9px;
    padding: 9px 13px;
    border: 1px solid #bdcce0;
    background: white;
    color: var(--ink);
}

button {
    cursor: pointer;
    background: var(--blue);
    color: white;
    border-color: var(--blue);
    font-weight: 650;
}

button:disabled {
    opacity: .55;
    cursor: wait;
}

select:focus,
button:focus {
    outline: 3px solid #9bc4ff;
}

.cards {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 14px;
    margin-top: 20px;
}

.card small {
    display: block;
}

.number {
    font-size: 29px;
    font-weight: 750;
    letter-spacing: -.03em;
}

.unit {
    font-size: 14px;
    color: var(--muted);
}

.chart {
    height: 285px;
    position: relative;
}

.badge {
    display: inline-block;
    border-radius: 99px;
    padding: 5px 11px;
    background: #edf1f6;
    font-size: 12px;
    font-weight: 750;
}

.NORMAL {
    background: #dbf3e8;
    color: #13653c;
}

.UNUSUAL {
    background: #fff0c7;
    color: #805b00;
}

.INSUFFICIENT_DATA {
    background: #e8edf5;
    color: #485b79;
}

.notice {
    padding: 12px 15px;
    border-radius: 9px;
    margin-top: 14px;
    background: #fff0ce;
    color: #795600;
}

.error {
    color: #a21a28;
}

.table-wrap {
    overflow: auto;
}

table {
    border-collapse: collapse;
    width: 100%;
    font-size: 14px;
}

th,
td {
    text-align: left;
    padding: 11px;
    border-bottom: 1px solid var(--line);
    white-space: nowrap;
}

th {
    color: var(--muted);
    font-weight: 650;
}

#analysisText {
    white-space: pre-wrap;
}

footer {
    margin-top: 24px;
    color: var(--muted);
    font-size: 13px;
}

@media (max-width: 850px) {
    .cards {
        grid-template-columns: repeat(2, 1fr);
    }
}

@media (max-width: 480px) {
    main {
        padding: 20px 12px;
    }

    .panel,
    .card {
        padding: 16px;
    }

    .cards {
        gap: 9px;
    }

    .number {
        font-size: 25px;
    }
}
</style>
</head>

<body>
<main>

<div class="top">
    <div>
        <div class="eyebrow">
            EE470 · INTERNET OF THINGS
        </div>

        <h1>Smart Pet Feeding</h1>

        <p class="muted">
            Feeding activity, consumption, and Gemini analysis.
        </p>
    </div>

    <a href="/IoT.html">
        Back to semester page
    </a>
</div>


<section class="panel">
    <div class="controls">
        <label>
            Records

            <select id="mode">
                <option value="0">Live data</option>
                <option value="1">Sample data</option>
            </select>
        </label>

        <label>
            Graphs

            <select id="days">
                <option value="1">Today</option>

                <option value="7">
                    Last 7 calendar days
                </option>

                <option value="30">
                    Last 30 calendar days
                </option>
            </select>
        </label>

        <button id="refresh">Refresh</button>

        <span
            id="connection"
            class="muted"
            role="status"
        >
            Loading…
        </span>
    </div>

    <div
        id="sampleNote"
        class="notice"
        hidden
    >
        Sample records selected. These are simulated events,
        separate from the real ESP8266 readings.
    </div>

    <small id="zone"></small>
</section>


<div class="cards">
    <div class="card">
        <small>Total consumption today</small>

        <span id="today" class="number">—</span>

        <span class="unit">g</span>
    </div>

    <div class="card">
        <small>Consumption speed today</small>

        <span id="todaySpeed" class="number">—</span>

        <span class="unit">g/sec</span>
    </div>

    <div class="card">
        <small>
            Average daily consumption · 7 days
        </small>

        <span id="dailyAvg" class="number">—</span>

        <span class="unit">g/day</span>
    </div>

    <div class="card">
        <small>
            Consumption speed · selected period
        </small>

        <span id="periodSpeed" class="number">—</span>

        <span class="unit">g/sec</span>
    </div>
</div>


<section class="panel">
    <div class="top">
        <h2>Food consumed over time</h2>

        <button id="analyze">
            Analyze with Gemini
        </button>
    </div>

    <div class="chart">
        <canvas
            id="foodChart"
            aria-label="Food consumed in grams over time"
            role="img"
        ></canvas>
    </div>
</section>


<section class="panel">
    <h2>Feeding duration over time</h2>

    <div class="chart">
        <canvas
            id="durationChart"
            aria-label="Feeding duration in seconds over time"
            role="img"
        ></canvas>
    </div>

    <small id="eventCount"></small>
</section>


<section
    class="panel"
    aria-live="polite"
>
    <div class="top">
        <h2>Gemini feeding analysis</h2>

        <span id="aiStatus" class="badge">
            NOT ANALYZED
        </span>
    </div>

    <p id="analysisText">Click Analyze to compare the latest eating event with previous feeding records.</p>

    <small id="aiMeta"></small>

    <div
        class="table-wrap"
        id="comparisonWrap"
        hidden
    >
        <table>
            <thead>
                <tr>
                    <th>Measurement</th>
                    <th>Previous average</th>
                    <th>Latest event</th>
                </tr>
            </thead>

            <tbody id="comparison"></tbody>
        </table>
    </div>
</section>


<section class="panel">
    <h2>
        Daily consumption · last 7 calendar days
    </h2>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Food consumed (g)</th>
                    <th>Feeding duration (sec)</th>
                    <th>Eating events</th>
                </tr>
            </thead>

            <tbody id="dailyRows"></tbody>
        </table>
    </div>

    <small>
        Days with no recorded eating events contribute zero
        to the seven-day average. This does not prove the pet
        ate nothing.
    </small>
</section>


<section class="panel">
    <h2>
        Latest 50 events in the selected period
    </h2>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Received time</th>
                    <th>Event</th>
                    <th>Duration (sec)</th>
                    <th>Consumed / refill total (g)</th>
                    <th>Speed (g/sec)</th>
                </tr>
            </thead>

            <tbody id="records"></tbody>
        </table>
    </div>

    <small>
        REFILL grams mean the new total food weight after
        refill. Only ATE events appear on the graphs and
        contribute to consumption statistics.
    </small>
</section>


<footer>
    Refreshes every 10 seconds. Times are shown in the
    configured project timezone. This dashboard reports
    recorded feeding events; it does not receive the
    bowl’s current weight.
</footer>

</main>


<script>
const csrf = <?= json_encode(
    $csrf,
    JSON_HEX_TAG
    | JSON_HEX_AMP
    | JSON_HEX_APOS
    | JSON_HEX_QUOT
) ?>;

const el = id => document.getElementById(id);

const fmt = (value, digits = 2) => {
    if (value === null || value === undefined) {
        return '—';
    }

    return Number(value).toFixed(digits);
};

let zone = 'America/Los_Angeles';

let latestId = null;
let analyzedId = null;

let generation = 0;
let busy = false;

const charts = [];


function stamp(value, full = false) {
    return new Intl.DateTimeFormat('en-US', {
        timeZone: zone,
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',

        ...(full ? {
            second: '2-digit'
        } : {})
    }).format(new Date(value));
}


function tableRows(id, rows) {
    const body = el(id);

    body.replaceChildren();

    for (const values of rows) {
        const tr = document.createElement('tr');

        for (const value of values) {
            const td = document.createElement('td');

            td.textContent = String(value);

            tr.append(td);
        }

        body.append(tr);
    }
}


function resetAI(
    message = 'Click Analyze to compare the latest eating event with previous feeding records.'
) {
    analyzedId = null;

    el('aiStatus').textContent = 'NOT ANALYZED';
    el('aiStatus').className = 'badge';

    el('analysisText').textContent = message;

    el('aiMeta').textContent = '';

    el('comparisonWrap').hidden = true;
}


async function api(url, options = {}) {
    const response = await fetch(url, {
        cache: 'no-store',
        credentials: 'same-origin',
        ...options
    });

    let data;

    try {
        data = await response.json();

    } catch {
        throw new Error(
            'The server did not return JSON. Check the PHP file and error log.'
        );
    }

    if (!response.ok || !data.ok) {
        throw new Error(
            data.error || `Server error ${response.status}`
        );
    }

    return data;
}


function drawChart(
    id,
    rows,
    field,
    label,
    color,
    from,
    to
) {
    const chart = new Chart(el(id), {
        type: 'bar',

        data: {
            datasets: [
                {
                    label,

                    data: rows.map(row => ({
                        x: row.x,
                        y: row[field]
                    })),

                    backgroundColor: color,

                    borderRadius: 3,

                    barThickness: 12
                }
            ]
        },

        options: {
            responsive: true,

            maintainAspectRatio: false,

            animation: false,

            parsing: false,

            plugins: {
                legend: {
                    display: false
                },

                tooltip: {
                    callbacks: {
                        title: items =>
                            stamp(items[0].parsed.x, true),

                        label: item =>
                            `${label}: ${fmt(item.parsed.y)}`
                    }
                }
            },

            scales: {
                x: {
                    type: 'linear',

                    min: from,

                    max: to,

                    offset: false,

                    title: {
                        display: true,
                        text: 'Received time'
                    },

                    ticks: {
                        maxTicksLimit: 7,

                        callback: value => stamp(value)
                    }
                },

                y: {
                    beginAtZero: true,

                    title: {
                        display: true,
                        text: label
                    }
                }
            }
        }
    });

    charts.push(chart);
}


async function refresh() {
    if (busy) {
        return;
    }

    busy = true;

    const mine = generation;

    try {
        const url =
            `pet_data.php?days=${el('days').value}`
            + `&demo=${el('mode').value}`;

        const data = await api(url);

        if (mine !== generation) {
            return;
        }

        zone = data.timezone;

        latestId = data.latest_feeding_id;

        if (
            analyzedId !== null
            && analyzedId !== latestId
        ) {
            resetAI(
                'A newer eating event has arrived. Click Analyze for an updated comparison.'
            );
        }

        el('sampleNote').hidden = !data.is_test;

        el('zone').textContent =
            `Timezone: ${zone}. Graphs share the same time range.`;

        el('today').textContent =
            fmt(data.stats.today_g, 1);

        el('todaySpeed').textContent =
            fmt(data.stats.today_speed, 3);

        el('dailyAvg').textContent =
            fmt(data.stats.average_daily_g, 1);

        el('periodSpeed').textContent =
            fmt(data.stats.period_speed, 3);

        while (charts.length) {
            charts.pop().destroy();
        }

        if (typeof Chart !== 'undefined') {
            drawChart(
                'foodChart',
                data.feedings,
                'ATE_g',
                'Food consumed (g)',
                '#2867c7',
                data.from_ms,
                data.to_ms
            );

            drawChart(
                'durationChart',
                data.feedings,
                'duration_s',
                'Duration (sec)',
                '#168579',
                data.from_ms,
                data.to_ms
            );
        }

        tableRows(
            'dailyRows',

            data.daily.map(row => [
                row.date,
                fmt(row.grams, 1),
                row.seconds,
                row.events
            ])
        );

        const records = data.records.length
            ? data.records.map(row => [
                row.event_id,

                stamp(row.timestamp, true),

                row.code === 1 ? 'ATE' : 'REFILL',

                row.code === 1 ? row.duration_s : '—',

                fmt(row.ATE_g, 1),

                row.code === 1
                    ? fmt(row.ATE_g / row.duration_s, 3)
                    : '—'
            ])

            : [
                [
                    '—',
                    'No records yet',
                    '—',
                    '—',
                    '—',
                    '—'
                ]
            ];

        tableRows('records', records);

        el('eventCount').textContent =
            `${data.stats.period_events} eating events in this period. `
            + 'REFILL events are excluded from both graphs.';

        el('connection').textContent =
            typeof Chart === 'undefined'

                ? 'Data loaded; chart library unavailable. Check your internet connection.'

                : `Updated ${new Date().toLocaleTimeString()}`;

        el('connection').className = 'muted';

    } catch (error) {
        if (mine === generation) {
            el('connection').textContent = error.message;
            el('connection').className = 'error';
        }

    } finally {
        busy = false;

        if (mine !== generation) {
            refresh();
        }
    }
}


el('analyze').addEventListener('click', async () => {
    const button = el('analyze');

    const mine = generation;

    button.disabled = true;

    el('analysisText').textContent =
        'Analyzing recent feeding records…';

    try {
        const data = await api(
            `pet_analyze.php?demo=${el('mode').value}`,

            {
                method: 'POST',

                headers: {
                    'X-CSRF-Token': csrf
                }
            }
        );

        if (mine !== generation) {
            return;
        }

        if (
            latestId !== null
            && data.event_id < latestId
        ) {
            resetAI(
                'A newer eating event arrived during analysis. Click Analyze again.'
            );

            return;
        }

        analyzedId = data.event_id;

        el('aiStatus').textContent =
            data.status.replaceAll('_', ' ');

        el('aiStatus').className =
            `badge ${data.status}`;

        el('analysisText').textContent =
            data.analysis;

        el('aiMeta').textContent =
            `${data.model} · ${data.record_count} eating records `
            + `· latest event #${data.event_id}`;

        tableRows('comparison', [
            [
                'Duration (sec)',
                fmt(data.baseline.duration_s, 1),
                data.latest.duration_s
            ],

            [
                'Food consumed (g)',
                fmt(data.baseline.ATE_g, 1),
                fmt(data.latest.ATE_g, 1)
            ],

            [
                'Eating speed (g/sec)',
                fmt(data.baseline.speed_g_s, 3),
                fmt(data.latest.speed_g_s, 3)
            ]
        ]);

        el('comparisonWrap').hidden = false;

    } catch (error) {
        if (mine === generation) {
            resetAI(error.message);

            el('aiStatus').textContent = 'UNAVAILABLE';
        }

    } finally {
        button.disabled = false;
    }
});


el('refresh').addEventListener(
    'click',
    refresh
);


for (const id of ['mode', 'days']) {
    el(id).addEventListener('change', () => {
        generation++;

        latestId = null;

        resetAI();

        refresh();
    });
}


refresh();

setInterval(refresh, 10000);
</script>

</body>
</html>
