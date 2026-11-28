<?php

require __DIR__ . '/pet_common.php';

method('POST');
device_auth();


$contentType = strtolower(
    trim(
        explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]
    )
);

if ($contentType !== 'application/json') {
    reply([
        'ok' => false,
        'error' => 'Use Content-Type: application/json.'
    ], 415);
}


$eventKey = $_SERVER['HTTP_X_EVENT_ID'] ?? '';

if (!preg_match('/^[A-Za-z0-9_-]{16,96}$/D', $eventKey)) {
    reply([
        'ok' => false,
        'error' => 'Supply a unique X-Event-ID header of 16-96 '
            . 'letters, digits, hyphens, or underscores.'
    ], 422);
}


// Optional header for testing. Future ESP code will use live mode.
$test = $_SERVER['HTTP_X_TEST_MODE'] ?? '0';

if (!in_array($test, ['0', '1'], true)) {
    reply([
        'ok' => false,
        'error' => 'Invalid X-Test-Mode.'
    ], 422);
}

$demo = (int)$test;


$raw = file_get_contents(
    'php://input',
    false,
    null,
    0,
    2049
);

if ($raw === false || strlen($raw) > 2048) {
    reply([
        'ok' => false,
        'error' => 'Request too large.'
    ], 413);
}


try {
    $p = json_decode(
        $raw,
        true,
        16,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($p)) {
        throw new InvalidArgumentException(
            'Expected a JSON object.'
        );
    }

    [$duration, $grams, $code] = validate_event($p);

} catch (JsonException | InvalidArgumentException $e) {
    reply([
        'ok' => false,
        'error' => $e->getMessage()
    ], 422);
}


// Test and live requests have separate ID namespaces.
$hash = hash('sha256', $demo . ':' . $eventKey);

$duplicate = false;


try {
    $q = db()->prepare(
        'INSERT INTO FeedingEvents
            (
                request_key,
                `timestamp`,
                duration_s,
                ATE_g,
                code,
                is_test
            )
         VALUES (?, UTC_TIMESTAMP(3), ?, ?, ?, ?)'
    );

    $q->execute([
        $hash,
        $duration,
        $grams,
        $code,
        $demo
    ]);

} catch (PDOException $e) {
    // MySQL error 1062: the unique request key already exists.
    if ((int)($e->errorInfo[1] ?? 0) !== 1062) {
        throw $e;
    }

    $duplicate = true;
}


$q = db()->prepare(
    'SELECT
        event_id,
        `timestamp`,
        duration_s,
        ATE_g,
        code
     FROM FeedingEvents
     WHERE request_key = ?'
);

$q->execute([$hash]);

$row = $q->fetch();

if (!$row) {
    throw new RuntimeException('Saved event not found.');
}


// A retry must contain the same event values.
if (
    (int)$row['duration_s'] !== $duration
    || (int)$row['code'] !== $code
    || number_format(
        (float)$row['ATE_g'],
        3,
        '.',
        ''
    ) !== $grams
) {
    reply([
        'ok' => false,
        'error' => 'This X-Event-ID was already used with different data.'
    ], 409);
}


reply([
    'ok' => true,
    'duplicate' => $duplicate,
    'is_test' => (bool)$demo,
    'event' => event_row($row),
], $duplicate ? 200 : 201);
