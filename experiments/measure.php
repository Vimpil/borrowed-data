<?php

declare(strict_types=1);

/*
 * What do visitors see, and what does the service see, when the service has a bad moment?
 *
 *     php experiments/measure.php 1 > experiments/results/run-1.jsonl
 *
 * Each measurement gets its own nginx, PHP-FPM, Redis and outside service, all on free ports, and throws them away
 * afterwards. Three measurements run side by side. One run takes about six minutes. The number shuffles the order.
 *
 * Needs nginx, php-fpm, redis-server and k6. If they are not in the PATH: NGINX_BIN=... PHP_FPM_BIN=... REDIS_BIN=... K6_BIN=...
 */

const WAYS = ['direct', 'cache', 'backup', 'symfony', 'laravel', 'borrowed'];
const WORKERS = 20; // PHP processes of the website
const SECONDS = 12;

[, $first] = $_SERVER['argv'] + [1 => '1'];
if (str_contains($first, '/')) {
    [$mood, $way] = explode('/', $first);
    echo json_encode(measure($mood, $way), JSON_THROW_ON_ERROR), "\n";
    exit;
}

$waiting = [];
foreach (['well', 'slow', 'broken', 'silent', 'limited', 'new'] as $mood) {
    foreach (WAYS as $way) {
        $waiting[] = "$mood/$way";
    }
}
mt_srand((int) $first);
shuffle($waiting);
$running = [];
while ($waiting !== [] || $running !== []) {
    foreach ($waiting as $i => $next) {
        // Never the same way twice at a time: Symfony locks files in the vendor directory, which all measurements share.
        $way = basename($next);
        if (count($running) < 3 && !isset($running[$way])) {
            unset($waiting[$i]);
            $process = proc_open(['php', __FILE__, $next], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
            $running[$way] = [is_resource($process) ? $process : throw new RuntimeException('Cannot start a measurement'), $pipes[1]];
        }
    }
    foreach ($running as $i => [$process, $said]) {
        $status = proc_get_status($process);
        if (!$status['running']) {
            echo stream_get_contents($said);
            proc_close($process);
            unset($running[$i]);
            if ($status['exitcode'] !== 0) {
                exit(1);
            }
        }
    }
    usleep(100_000);
}

/** @return array<string, mixed> */
function measure(string $mood, string $way): array
{
    $dir = sys_get_temp_dir() . '/borrowed-' . bin2hex(random_bytes(5));
    mkdir($dir);
    [$web, $api, $store] = [freePort(), freePort(), freePort()];
    // "new" is the slow service, but nobody has asked for anything before.
    file_put_contents("$dir/mood", $mood === 'new' ? 'slow' : 'well');
    $root = posix_geteuid() === 0;
    // The service has processes of its own. PHP's built-in server is not enough: now and then it gives two requests to one worker.
    $pool = static fn (string $name, int $workers): string => "[$name]\n" . ($root ? "user = root\ngroup = root\n" : '')
        . "listen = $dir/$name.sock\nlisten.backlog = 1024\npm = static\npm.max_children = $workers\n";
    file_put_contents("$dir/fpm.conf", "[global]\nerror_log = $dir/fpm.log\ndaemonize = no\n" . $pool('service', 150) . $pool('website', WORKERS));
    file_put_contents("$dir/nginx.conf", ($root ? "user root;\n" : '') . "daemon off;\npid $dir/nginx.pid;\nerror_log $dir/nginx.log;\nworker_processes 1;\n"
        . "events { worker_connections 4096; }\nhttp {\naccess_log off;\nfastcgi_temp_path $dir/t1; client_body_temp_path $dir/t2; proxy_temp_path $dir/t3; uwsgi_temp_path $dir/t4; scgi_temp_path $dir/t5;\n"
        . "server { listen 127.0.0.1:$web backlog=2048; location / {\nfastcgi_pass unix:$dir/website.sock;\nfastcgi_param SCRIPT_FILENAME " . __DIR__ . "/page.php;\n"
        . "fastcgi_param REQUEST_METHOD GET;\nfastcgi_param REQUEST_URI \$request_uri;\nfastcgi_param WAY $way;\nfastcgi_param REDIS_PORT $store;\n"
        . "fastcgi_param SERVICE_URL \"http://127.0.0.1:$api/ports/{name}\";\n} }\n"
        . "server { listen 127.0.0.1:$api backlog=2048; location / {\nfastcgi_pass unix:$dir/service.sock;\nfastcgi_param SCRIPT_FILENAME " . __DIR__ . "/service.php;\n"
        . "fastcgi_param REQUEST_METHOD GET;\nfastcgi_param REQUEST_URI \$request_uri;\nfastcgi_param SERVICE_FILES $dir;\n} } }\n");

    $servers = [
        start($dir, 'redis', [tool('REDIS_BIN', 'redis-server'), '--port', (string) $store, '--bind', '127.0.0.1', '--save', '', '--dir', $dir]),
        start($dir, 'fpm', [tool('PHP_FPM_BIN', 'php-fpm'), '-F', '-y', "$dir/fpm.conf", ...($root ? ['-R'] : [])]),
        start($dir, 'nginx', [tool('NGINX_BIN', 'nginx'), '-p', $dir, '-c', "$dir/nginx.conf"]),
    ];
    try {
        for ($i = 0; !file_exists("$dir/website.sock") || !file_exists("$dir/service.sock"); $i++) {
            $i < 250 ? usleep(20_000) : throw new RuntimeException("PHP-FPM does not start. See $dir");
        }
        foreach ([$api, $store, $web] as $port) {
            for ($i = 0; !@fsockopen('127.0.0.1', $port); $i++) {
                $i < 250 ? usleep(20_000) : throw new RuntimeException("Nothing answers on port $port. See $dir");
            }
        }
        if ($mood !== 'new') {
            foreach (['dover', 'calais', 'ostend', 'zeebrugge', 'harwich'] as $port) {
                if (!str_contains((string) @file_get_contents("http://127.0.0.1:$web/$port"), 'high_water')) {
                    throw new RuntimeException("The page does not work. See $dir");
                }
            }
            file_put_contents("$dir/mood", $mood);
        }
        $before = processor();
        $from = microtime(true);
        $visitors = start($dir, 'k6', [tool('K6_BIN', 'k6'), 'run', '--quiet', '--no-usage-report', '-e', "SITE=http://127.0.0.1:$web", '-e', 'SECONDS=' . SECONDS, __DIR__ . '/load.js']);
        while (proc_get_status($visitors)['running']) {
            usleep(50_000);
        }
        $after = processor();
        /** @var array<string, array<string, float>> $k6 */
        $k6 = json_decode((string) file_get_contents("$dir/k6"), true, 512, JSON_THROW_ON_ERROR);
        // The first page of the load, not the start of k6, begins the clock. The five warm-up requests came earlier.
        $asked = array_filter(array_map(floatval(...), file("$dir/requests") ?: []), static fn (float $at): bool => $at >= $from);
        if (isset($k6['dropped_iterations'])) {
            throw new RuntimeException('k6 could not send all visitors');
        }
    } finally {
        foreach ($servers as $server) {
            // The minus stands for the whole group: the servers have child processes.
            posix_kill(-proc_get_status($server)['pid'], SIGKILL);
            proc_close($server);
        }
    }
    exec('rm -r ' . escapeshellarg($dir));
    $n = static fn (string $metric, string $of): float => round($k6[$metric][$of] ?? 0, 1);

    return [
        'service' => $mood, 'way' => $way,
        'visitors' => $n('port_all', 'count'), 'without_data' => $n('port_empty', 'count'), 'left' => $n('port_left', 'count'), 'error_pages' => $n('port_wrong', 'count'),
        'ms_median' => $n('port_ms', 'med'), 'ms_p95' => $n('port_ms', 'p(95)'), 'ms_longest' => $n('port_ms', 'max'),
        'oldest_ms' => isset($k6['age_ms']) ? $n('age_ms', 'max') : null,
        'about_visitors' => $n('about_all', 'count'), 'about_left' => $n('about_left', 'count') + $n('about_wrong', 'count'), 'about_ms_p95' => $n('about_ms', 'p(95)'),
        'requests' => count($asked),
        'processor_busy' => round(100 * ($after[0] - $before[0]) / max(1, $after[1] - $before[1])),
    ];
}

/**
 * @param non-empty-list<string> $command
 *
 * @return resource
 */
function start(string $dir, string $name, array $command)
{
    $process = proc_open(['setsid', ...$command], [1 => ['file', "$dir/$name", 'w'], 2 => ['file', "$dir/$name.err", 'w']], $pipes);

    return is_resource($process) ? $process : throw new RuntimeException("Cannot start $name");
}

function tool(string $variable, string $name): string
{
    return getenv($variable) ?: $name;
}

function freePort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('No free port');

    return (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
}

/** @return array{int, int} work and time of all processor cores since the start of the machine */
function processor(): array
{
    $times = array_map(intval(...), array_slice(preg_split('/\s+/', (string) strtok((string) file_get_contents('/proc/stat'), "\n")) ?: [], 1, 8));

    return [array_sum($times) - $times[3] - $times[4], (int) array_sum($times)];
}
