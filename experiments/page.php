<?php

declare(strict_types=1);

/*
 * The website of the experiment, behind nginx and PHP-FPM.
 *     /dover  shows data of the service, or that there is none
 *     /about  needs nothing from anybody. It shows whether the rest of the website still works.
 */

$name = ltrim((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
header('Content-Type: application/json');
if ($name === 'about') {
    echo '{"about":"us"}';
    exit;
}

require __DIR__ . '/../vendor/autoload.php';

[$ask, $afterThePage] = (require __DIR__ . '/ways.php')($_SERVER['WAY'], $_SERVER['SERVICE_URL'], '127.0.0.1', (int) $_SERVER['REDIS_PORT']);
echo $ask($name) ?? '{"measured_at":null}';
fastcgi_finish_request();
$afterThePage();
