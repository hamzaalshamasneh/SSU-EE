<?php

require __DIR__ . '/pet_common.php';

method('GET');
device_auth();


$row = db()->query(
    'SELECT
        source_event_id,
        status,
        analyzed_at
     FROM FeedingAIState
     WHERE is_test = 0'
)->fetch();


$latest = recent_feedings(0, 1);

$age = null;

if ($row && $row['analyzed_at']) {
    $date = new DateTimeImmutable(
        $row['analyzed_at'],
        new DateTimeZone('UTC')
    );

    $age = time() - $date->getTimestamp();
}


$fresh = (
    $age !== null
    && $age >= 0
    && $age <= cfg()['warning_ttl']
    && $latest
    && (int)$row['source_event_id']
        === $latest[0]['event_id']
);


$status = $fresh
    ? $row['status']
    : 'UNKNOWN';


reply([
    'ok' => true,

    'warning' => $status === 'UNUSUAL',

    'status' => $status,

    'source_event_id' => $fresh
        ? (int)$row['source_event_id']
        : null,

    'valid_for_s' => $fresh
        ? cfg()['warning_ttl'] - $age
        : 0,
]);
