<?php

declare(strict_types=1);

/* Prints the tables of docs/RESULTS.md: the middle of the runs, and the range where the runs differ. */

$runs = [];
$busy = [];
foreach (glob(__DIR__ . '/results/run-*.jsonl') ?: [] as $file) {
    foreach (file($file) ?: [] as $line) {
        /** @var array{service: string, way: string, processor_busy: int|float, ...} $r */
        $r = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $runs[$r['service']][$r['way']][] = $r;
        $busy[] = $r['processor_busy'];
    }
}
$show = static function (array $values, string $unit = '', int $decimals = 0): string {
    sort($values);
    $text = static fn (float|int $v): string => number_format($v, $decimals) . $unit;
    [$low, $middle, $high] = [$text($values[0]), $text($values[intdiv(count($values), 2)]), $text($values[count($values) - 1])];

    return $low === $high ? $middle : "$middle ($low to $high)";
};
$share = static fn (array $rows, array $of, string $all): array => array_map(
    static fn (array $r): float => 100 * array_sum(array_intersect_key($r, array_flip($of))) / max(1, $r[$all]),
    $rows,
);
$names = ['direct' => 'No cache', 'cache' => 'Simple cache', 'backup' => 'Simple cache and backup', 'symfony' => 'Symfony Cache', 'laravel' => 'Laravel `Cache::flexible`', 'borrowed' => 'This library'];
$titles = [
    'well' => 'All is well (answers after 0.3 s)', 'slow' => 'Slow (1.5 s)', 'broken' => 'Broken (error 500 at once)', 'silent' => 'Silent (no answer)',
    'limited' => 'Limited (5 requests per second, then error 429)', 'new' => 'Slow, and nothing is known yet',
];
foreach ($titles as $service => $title) {
    echo "\n### $title\n\n| | Visitors without data | Visitors of \"about\" who gave up | Half of the pages within | 95% within | Oldest data shown | Requests to the service in 12 s |\n|---|---:|---:|---:|---:|---:|---:|\n";
    foreach ($names as $way => $name) {
        $r = $runs[$service][$way];
        $ages = array_filter(array_column($r, 'oldest_ms'), is_numeric(...));
        printf(
            "| %s | %s | %s | %s | %s | %s | %s |\n",
            $name,
            $show($share($r, ['without_data', 'left', 'error_pages'], 'visitors'), '%'),
            $show($share($r, ['about_left'], 'about_visitors'), '%'),
            $show(array_column($r, 'ms_median'), ' ms'),
            $show(array_column($r, 'ms_p95'), ' ms'),
            $ages === [] ? '-' : $show(array_map(static fn (int|float|string $ms): float => (float) $ms / 1_000, $ages), ' s', 1),
            $show(array_column($r, 'requests')),
        );
    }
}
printf("\nProcessor busy during the measurements: %s\n", $show($busy, '%'));
