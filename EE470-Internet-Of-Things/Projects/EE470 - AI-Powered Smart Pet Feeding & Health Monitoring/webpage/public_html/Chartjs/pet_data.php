<?php

require __DIR__ . '/pet_common.php';

method('GET');

$demo = demo_mode();

$days = $_GET['days'] ?? '1';

if (!in_array($days, ['1', '7', '30'], true)) {
    reply([
        'ok' => false,
        'error' => 'Choose 1, 7, or 30 days.'
    ], 422);
}

$days = (int)$days;


// Read a consistent database snapshot.
db()->beginTransaction();

$today = totals(period_rows($demo, 1));

$weekRows = period_rows($demo, 7);
$week = totals($weekRows);

$rows = period_rows($demo, $days);
$period = totals($rows);

$latest = recent_feedings($demo, 1);

[$from, $to] = bounds($days);


$q = db()->prepare(
    'SELECT
        event_id,
        `timestamp`,
        duration_s,
        ATE_g,
        code
     FROM FeedingEvents
     WHERE is_test = ?
       AND `timestamp` >= ?
       AND `timestamp` < ?
     ORDER BY `timestamp` DESC, event_id DESC
     LIMIT 50'
);

$q->execute([
    $demo,
    sql_time($from),
    sql_time($to)
]);

$records = array_map('event_row', $q->fetchAll());

db()->commit();


reply([
    'ok' => true,

    'is_test' => (bool)$demo,

    'timezone' => cfg()['timezone'],

    'days' => $days,

    'from_ms' => $from->getTimestamp() * 1000,

    'to_ms' => $to->getTimestamp() * 1000,

    'latest_feeding_id' => $latest[0]['event_id'] ?? null,

    'stats' => [
        'today_g' => $today['grams'],

        'today_speed' => $today['speed'],

        // Exactly seven calendar days, including empty days.
        'average_daily_g' => $week['grams'] / 7,

        'period_speed' => $period['speed'],

        'period_events' => $period['count'],
    ],

    'feedings' => $rows,

    'daily' => daily_rows($weekRows),

    'records' => $records,
]);
