<?php

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

date_default_timezone_set('UTC');

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');


function reply(array $data, int $status = 200): void
{
    http_response_code($status);

    header('Content-Type: application/json; charset=utf-8');

    echo json_encode(
        $data,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
    );

    exit;
}


set_exception_handler(function (Throwable $e): void {
    error_log('Pet monitor: ' . $e->getMessage());

    reply([
        'ok' => false,
        'error' => 'Server error. Check the PHP error log and database setup.'
    ], 500);
});


function cfg(): array
{
    static $config;

    if ($config === null) {
        $path = dirname(__DIR__, 2) . '/pet_private/config.php';

        if (!is_file($path)) {
            throw new RuntimeException('Private configuration missing.');
        }

        $config = require $path;
    }

    return $config;
}


function db(): PDO
{
    static $pdo;

    if ($pdo === null) {
        $c = cfg();

        $pdo = new PDO(
            "mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4",
            $c['db_user'],
            $c['db_pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );

        // Store all event timestamps in UTC.
        $pdo->exec("SET time_zone = '+00:00'");
    }

    return $pdo;
}


function method(string $allowed): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $allowed) {
        header('Allow: ' . $allowed);

        reply([
            'ok' => false,
            'error' => 'Use ' . $allowed . '.'
        ], 405);
    }
}


function device_auth(): void
{
    $key = $_SERVER['HTTP_X_DEVICE_KEY'] ?? '';

    if (!$key || !hash_equals(cfg()['device_key'], $key)) {
        reply([
            'ok' => false,
            'error' => 'Invalid device key.'
        ], 401);
    }
}


function browser_session(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('EE470PET');

        session_set_cookie_params([
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
            'path' => '/Chartjs/',
        ]);

        session_start();
    }

    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }

    return $_SESSION['csrf'];
}


function browser_auth(): void
{
    $csrf = browser_session();

    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

    session_write_close();

    if (!$sent || !hash_equals($csrf, $sent)) {
        reply([
            'ok' => false,
            'error' => 'Reload the dashboard and try again.'
        ], 403);
    }
}


function demo_mode(): int
{
    $value = $_GET['demo'] ?? '0';

    if (!in_array($value, ['0', '1'], true)) {
        reply([
            'ok' => false,
            'error' => 'Invalid data mode.'
        ], 422);
    }

    return (int)$value;
}


function bounds(int $days): array
{
    static $today;

    if ($today === null) {
        $today = new DateTimeImmutable(
            'today',
            new DateTimeZone(cfg()['timezone'])
        );
    }

    return [
        $today->modify('-' . ($days - 1) . ' days'),
        $today->modify('+1 day')
    ];
}


function sql_time(DateTimeImmutable $date): string
{
    return $date
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d H:i:s');
}


function event_row(array $row): array
{
    $date = new DateTimeImmutable(
        $row['timestamp'],
        new DateTimeZone('UTC')
    );

    return [
        'event_id' => (int)$row['event_id'],

        'timestamp' => $date->format('Y-m-d\TH:i:s.v\Z'),

        'x' => (int)round(
            (float)$date->format('U.u') * 1000
        ),

        'duration_s' => (int)$row['duration_s'],

        'ATE_g' => (float)$row['ATE_g'],

        'code' => (int)$row['code'],
    ];
}


function recent_feedings(int $demo, int $limit = 20): array
{
    $limit = max(1, min(100, $limit));

    $q = db()->prepare(
        "SELECT
            event_id,
            `timestamp`,
            duration_s,
            ATE_g,
            code
         FROM FeedingEvents
         WHERE is_test = ?
           AND code = 1
           AND duration_s > 0
           AND ATE_g > 0
         ORDER BY `timestamp` DESC, event_id DESC
         LIMIT $limit"
    );

    $q->execute([$demo]);

    return array_map('event_row', $q->fetchAll());
}


function period_rows(int $demo, int $days): array
{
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
           AND code = 1
           AND duration_s > 0
           AND ATE_g > 0
           AND `timestamp` >= ?
           AND `timestamp` < ?
         ORDER BY `timestamp`, event_id'
    );

    $q->execute([
        $demo,
        sql_time($from),
        sql_time($to)
    ]);

    return array_map('event_row', $q->fetchAll());
}


function totals(array $rows): array
{
    $grams = array_sum(array_column($rows, 'ATE_g'));

    $seconds = array_sum(array_column($rows, 'duration_s'));

    return [
        'grams' => $grams,
        'seconds' => $seconds,
        'count' => count($rows),

        // Weighted speed: total grams / total seconds.
        'speed' => $seconds > 0
            ? $grams / $seconds
            : null,
    ];
}


function daily_rows(array $rows): array
{
    [$start] = bounds(7);

    $days = [];

    for ($i = 0; $i < 7; $i++) {
        $date = $start
            ->modify("+$i days")
            ->format('Y-m-d');

        $days[$date] = [
            'date' => $date,
            'grams' => 0,
            'seconds' => 0,
            'events' => 0,
        ];
    }

    foreach ($rows as $row) {
        $date = (new DateTimeImmutable($row['timestamp']))
            ->setTimezone(new DateTimeZone(cfg()['timezone']))
            ->format('Y-m-d');

        if (isset($days[$date])) {
            $days[$date]['grams'] += $row['ATE_g'];
            $days[$date]['seconds'] += $row['duration_s'];
            $days[$date]['events']++;
        }
    }

    return array_values($days);
}


function validate_event(array $p): array
{
    $keys = array_keys($p);
    sort($keys);

    if ($keys !== ['ATE_g', 'code', 'duration_s']) {
        throw new InvalidArgumentException(
            'Send only duration_s, ATE_g, and code.'
        );
    }

    if (
        !is_int($p['duration_s'])
        || !is_int($p['code'])
        || !(is_int($p['ATE_g']) || is_float($p['ATE_g']))
        || !is_finite((float)$p['ATE_g'])
    ) {
        throw new InvalidArgumentException(
            'Duration and code must be integers; grams must be numeric.'
        );
    }

    $duration = $p['duration_s'];
    $grams = round((float)$p['ATE_g'], 3);
    $code = $p['code'];

    $validRefill = (
        $code === -1
        && $duration === -1
    );

    $validEating = (
        $code === 1
        && $duration > 0
        && $duration <= 86400
        && $grams > 0
    );

    if (
        $grams < 0
        || $grams > 15000
        || !($validRefill || $validEating)
    ) {
        throw new InvalidArgumentException(
            'Invalid event. REFILL: code -1, duration -1; '
            . 'ATE: code 1, positive duration and grams.'
        );
    }

    return [
        $duration,
        number_format($grams, 3, '.', ''),
        $code
    ];
}
