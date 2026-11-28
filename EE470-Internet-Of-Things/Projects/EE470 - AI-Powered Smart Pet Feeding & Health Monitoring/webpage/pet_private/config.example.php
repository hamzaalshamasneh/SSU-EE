<?php

return [
    'db_host' => '',

    'db_name' => '',

    'db_user' => '',

    'db_pass' => '',

    // Calendar days and displayed times use California time.
    'timezone' => 'America/Los_Angeles',

    // Use this same value in the future ESP8266 code.
    'device_key' => '',

    // Paste the exact value using Google AI Studio's Copy key button.
    'gemini_key' => '',

    'gemini_model' => 'gemini-3.5-flash-lite',

    // Optional yellow-LED analysis expires after 30 minutes.
    'warning_ttl' => 1800,
];
