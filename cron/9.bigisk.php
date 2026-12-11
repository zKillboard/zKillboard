<?php

require_once '../init.php';

$key = 'zkb:bigisk';
if ($kvc->get($key) && $kvc->get('zkb:topKillsByShip') !== null) exit();

$killmails = $mdb->getCollection('killmails');
$ships = $mdb->getCollection('information')->find(['type' => 'typeID', 'categoryID' => 6], ['projection' => ['id' => 1]]);
$kills = [];
foreach ($ships as $ship) {
    $kill = $killmails->findOne(
        ['involved.0.shipTypeID' => (int) $ship['id'], 'zkb.fittedValue' => ['$gt' => 0]],
        [
            'sort' => ['zkb.fittedValue' => -1],
            'hint' => ['involved.0.shipTypeID' => 1, 'zkb.fittedValue' => -1],
            'projection' => ['killID' => 1, 'zkb.fittedValue' => 1],
            'maxTimeMS' => 30000,
        ]
    );
    if ($kill !== null) $kills[] = $kill;
}

usort($kills, fn($a, $b) => $b['zkb']['fittedValue'] <=> $a['zkb']['fittedValue']);
$kills = Kills::getDetails($kills, true);
$kvc->set('zkb:topKillsByShip', json_encode($kills, JSON_THROW_ON_ERROR));
$kvc->setex($key, 7 * 86400, true);
