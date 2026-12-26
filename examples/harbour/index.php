<?php

declare(strict_types=1);

/*
 * The page of the harbour office. In three terminals, from the main directory:
 *
 *     docker compose up
 *     mkdir -p /tmp/service && PHP_CLI_SERVER_WORKERS=8 SERVICE_FILES=/tmp/service php -S 127.0.0.1:8099 experiments/service.php
 *     PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8000 examples/harbour/index.php
 *
 * Open http://127.0.0.1:8000/dover, then give the service a bad day and open it again:
 *
 *     echo -n broken > /tmp/service/mood        (or slow, silent, limited, well)
 */

use BorrowedData\BorrowedData;
use BorrowedData\HttpService;
use BorrowedData\Rules;
use BorrowedData\State;

require __DIR__ . '/../../vendor/autoload.php';

$port = trim((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: 'dover';
$redis = new Redis();
$redis->connect(getenv('REDIS_HOST') ?: '127.0.0.1', (int) (getenv('REDIS_PORT') ?: 6379), 0.5, null, 0, 0.2);
$tides = new BorrowedData($redis, 'tides', new HttpService('http://127.0.0.1:8099/ports/{name}'), new Rules(freshMs: 10_000, leaseMs: 2_500));

$answer = $tides->get($port);
$tide = $answer->value === null ? null : json_decode($answer->value, true);
$when = is_array($tide) ? $tide['high_water'] : '';

$text = match ($answer->state) {
    State::Fresh => "High water at $when.",
    State::Old => sprintf('High water at %s, as known %d seconds ago. There is nothing newer yet.', $when, intdiv((int) $answer->ageMs, 1_000)),
    State::Absent => 'The institute does not know this port.',
    State::Unknown => 'The tide times are not available at the moment. Please ask the harbour master.',
};
header('Content-Type: text/plain; charset=utf-8');
$text .= "\n\n(for the log: " . $answer->state->value . ($answer->why === '' ? '' : ', ' . $answer->why) . ")\n";
header('Content-Length: ' . strlen($text));
echo $text;

// Send the page now. PHP usually holds back the first 4 KB, so flush() alone is not enough.
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}
// The visitor has it. Now there is time to ask again.
$tides->refresh();
