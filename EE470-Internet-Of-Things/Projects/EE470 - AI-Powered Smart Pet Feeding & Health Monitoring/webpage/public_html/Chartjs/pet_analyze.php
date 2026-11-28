<?php

require __DIR__ . '/pet_common.php';

method('POST');
browser_auth();

$demo = demo_mode();

$rows = recent_feedings($demo, 20);


if (count($rows) < 2) {
    reply([
        'ok' => false,
        'error' => 'At least two eating records are needed '
            . 'to compare a latest event with previous events.'
    ], 422);
}


if (!cfg()['gemini_key']) {
    reply([
        'ok' => false,
        'error' => 'Add your Gemini API key to the private configuration first.'
    ], 503);
}


if (!function_exists('curl_init')) {
    reply([
        'ok' => false,
        'error' => 'Enable the PHP cURL extension in Hostinger.'
    ], 503);
}


$latest = $rows[0];

$previous = array_slice($rows, 1);

$sum = totals($previous);

$baseline = [
    'events' => count($previous),

    'duration_s' => $sum['seconds'] / count($previous),

    'ATE_g' => $sum['grams'] / count($previous),

    'speed_g_s' => $sum['speed'],
];

$latest['speed_g_s'] =
    $latest['ATE_g'] / $latest['duration_s'];


$input = [
    'timezone' => cfg()['timezone'],

    'current_time' => gmdate('c'),

    'latest' => $latest,

    'previous_averages' => $baseline,

    'last_20_or_fewer_eating_records_newest_first' => $rows,

    'last_7_calendar_days' =>
        daily_rows(period_rows($demo, 7)),

    'sample_data' => (bool)$demo,
];


// Limit AI requests to one per 30 seconds for each data mode.
$q = db()->prepare(
    'UPDATE FeedingAIState
     SET next_allowed_at =
         DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 SECOND)
     WHERE is_test = ?
       AND (
           next_allowed_at IS NULL
           OR next_allowed_at <= UTC_TIMESTAMP()
       )'
);

$q->execute([$demo]);

if ($q->rowCount() !== 1) {
    header('Retry-After: 30');

    reply([
        'ok' => false,
        'error' => 'Please wait 30 seconds between AI analyses.'
    ], 429);
}


$instruction = <<<'PROMPT'
Analyze numeric pet-feeding records for an EE470 monitoring project. Use only supplied data.
Compare the latest event's duration, grams consumed, and eating speed with previous_averages.
The baseline excludes the latest event. Baseline speed means total previous grams divided by total previous seconds.
Identify material increases or decreases and repeated patterns. Explain with actual numbers in plain English.
Consider the seven-calendar-day totals, but today is incomplete. A day with no recorded events may reflect missing monitoring, not zero eating.
There is no pet-specific healthy intake target. Do not invent one, diagnose illness, or present this as medical advice.
Use INSUFFICIENT_DATA if the history is too limited or inconsistent; otherwise use NORMAL or UNUSUAL.
Return only a JSON object with status and analysis. Keep analysis to 2-4 sentences and at most 110 words.
PROMPT;


$payload = [
    'systemInstruction' => [
        'parts' => [
            ['text' => $instruction]
        ],
    ],

    'contents' => [
        [
            'role' => 'user',

            'parts' => [
                [
                    'text' => json_encode(
                        $input,
                        JSON_THROW_ON_ERROR
                    )
                ]
            ],
        ]
    ],

    'generationConfig' => [
        'temperature' => 0.2,

        'maxOutputTokens' => 2048,

        'thinkingConfig' => [
            'thinkingLevel' => 'MINIMAL',
        ],

        'responseMimeType' => 'application/json',

        'responseJsonSchema' => [
            'type' => 'object',

            'properties' => [
                'status' => [
                    'type' => 'string',

                    'enum' => [
                        'NORMAL',
                        'UNUSUAL',
                        'INSUFFICIENT_DATA'
                    ],
                ],

                'analysis' => [
                    'type' => 'string',
                ],
            ],

            'required' => [
                'status',
                'analysis'
            ],
        ],
    ],
];


try {
    $url =
        'https://generativelanguage.googleapis.com/v1beta/models/'
        . rawurlencode(cfg()['gemini_model'])
        . ':generateContent';

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_POST => true,

        CURLOPT_RETURNTRANSFER => true,

        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . cfg()['gemini_key'],
        ],

        CURLOPT_POSTFIELDS => json_encode(
            $payload,
            JSON_THROW_ON_ERROR
        ),

        CURLOPT_CONNECTTIMEOUT => 8,

        CURLOPT_TIMEOUT => 25,

        CURLOPT_SSL_VERIFYPEER => true,

        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $raw = curl_exec($ch);

    $http = (int)curl_getinfo(
        $ch,
        CURLINFO_HTTP_CODE
    );

    curl_close($ch);

    if ($raw === false || $http !== 200) {
        throw new RuntimeException(
            'Gemini HTTP ' . $http
        );
    }

    $response = json_decode(
        $raw,
        true,
        64,
        JSON_THROW_ON_ERROR
    );

    $candidate = $response['candidates'][0] ?? [];

    if (($candidate['finishReason'] ?? '') !== 'STOP') {
        throw new RuntimeException(
            'Incomplete Gemini response.'
        );
    }

    $text = '';

    foreach (
        $candidate['content']['parts'] ?? []
        as $part
    ) {
        if (empty($part['thought'])) {
            $text .= $part['text'] ?? '';
        }
    }

    $answer = json_decode(
        $text,
        true,
        16,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($answer)
        || !in_array(
            $answer['status'] ?? '',
            [
                'NORMAL',
                'UNUSUAL',
                'INSUFFICIENT_DATA'
            ],
            true
        )
        || !is_string($answer['analysis'] ?? null)
        || !trim($answer['analysis'])
        || strlen($answer['analysis']) > 5000
    ) {
        throw new RuntimeException(
            'Invalid Gemini result.'
        );
    }

} catch (Throwable $e) {
    error_log('Pet AI: ' . $e->getMessage());

    reply([
        'ok' => false,
        'error' => 'AI analysis is currently unavailable. Please try again.'
    ], 502);
}


// Store only the status needed by the optional warning LED.
// The analysis paragraph itself is not stored.
$q = db()->prepare(
    'UPDATE FeedingAIState
     SET source_event_id = ?,
         status = ?,
         analyzed_at = UTC_TIMESTAMP()
     WHERE is_test = ?
       AND (
           source_event_id IS NULL
           OR source_event_id <= ?
       )'
);

$q->execute([
    $latest['event_id'],
    $answer['status'],
    $demo,
    $latest['event_id'],
]);


reply([
    'ok' => true,

    'status' => $answer['status'],

    'analysis' => $answer['analysis'],

    'model' => cfg()['gemini_model'],

    'record_count' => count($rows),

    'event_id' => $latest['event_id'],

    'latest' => $latest,

    'baseline' => $baseline,
]);
