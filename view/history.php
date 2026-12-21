<?php

function handler($request, $response, $args, $container)
{
    global $mdb;

    $months = [];
    $current = (int) gmdate('Ym');
    $stats = $mdb->findField('statistics', 'months', ['type' => 'label', 'id' => 'all']);
    foreach ($stats ?? [] as $key => $row) {
        if ($key > $current) continue;
        $months[$key] = ['kills' => (int) $row['shipsDestroyed'], 'isk' => $row['iskDestroyed'] ?? null];
    }

    // An archive backfill can cover months missing from a partial database.
    $archive = __DIR__ . '/../cache/history.json';
    if (is_file($archive)) {
        foreach (json_decode(file_get_contents($archive), true) as $key => $row) {
            if ($key < $current && $row['kills'] > ($months[$key]['kills'] ?? 0)) {
                $months[$key] = $row;
            }
        }
    }
    $details = __DIR__ . '/../cache/history-details.json';
    $regions = [];
    if (is_file($details)) {
        foreach (json_decode(file_get_contents($details), true, 512, JSON_THROW_ON_ERROR) as $key => $row) {
            if (isset($months[$key])) $months[$key] += $row;
        }
        foreach (file(__DIR__ . '/../public/data/mapRegions.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $region = json_decode($line, true);
            $regions[$region['id']] = $region['regionName'];
        }
    }
    if (isset($months[$current])) {
        $months[$current]['partialDays'] = (int) gmdate('j');
    }
    ksort($months);

    return $container->get('view')->render(
        $response->withHeader('Cache-Tag', 'www,history,label:all')->withHeader('Cloudflare-CDN-Cache-Control', 'public, max-age=3600'),
        'history.pug',
        [
            'months' => $months,
            'regions' => $regions,
            'detailsUpdated' => is_file($details) ? gmdate('M j, Y H:i', filemtime($details)) : null,
            'pageType' => 'history',
        ]
    );
}
