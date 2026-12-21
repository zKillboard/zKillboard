<?php

use cvweiss\redistools\RedisTtlCounter;

require_once '../init.php';

$time = time();
$time = $time - ($time % 3600);
$key = "zkb:everyHour:$time";
if ($kvc->get($key) == true) {
    exit();
}

$killsLastHour = new RedisTtlCounter('killsLastHour', 3600);
$kills = $killsLastHour->count();
$count = $mdb->count('killmails');

if ($kills > 0) {
    Util::out(number_format($kills, 0).' kills added, now at '.number_format($count, 0).' kills.');
}

$parameters = ['groupID' => 30, 'isVictim' => false, 'pastSeconds' => (86400 * 90), 'nolimit' => true];
$redis->set('zkb:titans', serialize(Stats::getTop('characterID', $parameters)));

$parameters = ['groupID' => 659, 'isVictim' => false, 'pastSeconds' => (86400 * 90), 'nolimit' => true];
$redis->set('zkb:supers', serialize(Stats::getTop('characterID', $parameters)));

$result = $mdb->getCollection('information')->updateMany(
    [
        'name' => ['$type' => 'string'],
        '$expr' => [
            '$ne' => [
                ['$toLower' => '$name'],
                ['$toLower' => '$l_name'],
            ],
        ],
    ],
    [
        [
            '$set' => [
                'l_name' => ['$toLower' => '$name'],
            ],
        ],
    ]
);

Util::out('l_name has been updated: ' . $result->getModifiedCount() . ' rows modified.', 'l_name update');

$kvc->setex($key, 3600, true);

// Rebuild at UTC rollover, then refresh today and yesterday for late arrivals.
$today = $time - ($time % 86400);
$activity = json_decode($redis->get('zkb:homeActivity'), true);
$start = $today - 86400;
if (!isset($activity[gmdate('Y-m-d', $today)])) {
    // 90 visible dates including today, plus a week for the moving average.
    $start = $today - 96 * 86400;
    $activity = [];
}
for ($day = $start; $day <= $today; $day += 86400) {
    $activity[gmdate('Y-m-d', $day)] = ['kills' => 0, 'isk' => 0];
}

$rows = $mdb->getCollection('killmails')->aggregate([
    ['$match' => ['dttm' => [
        '$gte' => new MongoDB\BSON\UTCDateTime($start * 1000),
        '$lt' => new MongoDB\BSON\UTCDateTime(($today + 86400) * 1000),
    ]]],
    ['$group' => [
        '_id' => ['$dateToString' => ['format' => '%Y-%m-%d', 'date' => '$dttm']],
        'kills' => ['$sum' => 1],
        'isk' => ['$sum' => '$zkb.totalValue'],
    ]],
]);
foreach ($rows as $row) {
    $activity[$row['_id']] = ['kills' => $row['kills'], 'isk' => round($row['isk'])];
}
// Prefer the deduplicated archive snapshot until local history catches up.
$archive = __DIR__ . '/../cache/homeActivity.json';
if (is_file($archive)) {
    foreach (json_decode(file_get_contents($archive), true) as $date => $day) {
        if (isset($activity[$date]) && $day['kills'] > $activity[$date]['kills']) {
            $activity[$date] = $day;
        }
    }
}
$redis->setex('zkb:homeActivity', 86400, json_encode($activity));
