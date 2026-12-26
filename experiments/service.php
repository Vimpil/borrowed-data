<?php

declare(strict_types=1);

/*
 * The outside service, on a bad day if wanted. Run it with several workers:
 *
 *     PHP_CLI_SERVER_WORKERS=64 SERVICE_FILES=/tmp/service php -S 127.0.0.1:8099 experiments/service.php
 *
 * It reads its mood from $SERVICE_FILES/mood and writes one line per request to $SERVICE_FILES/requests. It knows
 * nothing about the code that is measured.
 */

$files = (string) getenv('SERVICE_FILES');
$mood = @file_get_contents("$files/mood") ?: 'well';
$name = rawurldecode(basename((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH)));
$asked = microtime(true);
file_put_contents("$files/requests", sprintf("%.6f %s %s%s\n", $asked, $mood, $name, isset($_SERVER['HTTP_X_API_KEY']) ? ' ' . $_SERVER['HTTP_X_API_KEY'] : ''), FILE_APPEND | LOCK_EX);

if ($mood === 'limited') {
    // At most 5 requests per second, counted in a file of its own.
    $counter = fopen("$files/second-" . (int) $asked, 'c+');
    if ($counter !== false) {
        flock($counter, LOCK_EX);
        $count = (int) stream_get_contents($counter) + 1;
        ftruncate($counter, 0);
        rewind($counter);
        fwrite($counter, (string) $count);
        fclose($counter);
        if ($count > 5) {
            http_response_code(429);
            header('Retry-After: 1');
            exit;
        }
    }
}
if ($mood === 'nonsense') {
    echo '<h1>Welcome to our new website</h1>';
    exit;
}
while ($mood === 'endless') {
    echo str_repeat('high water ', 1_000);
}
if ($mood === 'broken') {
    http_response_code(500);
    exit;
}
usleep(match ($mood) {
    'slow' => 1_500_000,
    'silent' => 5_000_000, // longer than anybody waits, and short enough that no request queues uncounted
    default => 300_000,
});
if ($name === 'atlantis') {
    http_response_code(404);
    exit;
}
header('Content-Type: application/json');
echo json_encode(['port' => $name, 'high_water' => date('H:i', (int) $asked + 20_000), 'measured_at' => $asked]);
