<?php

require_once __DIR__ . '/../init.php';
if ($redis->get('zkb:reinforced')) return;

$now = time();
$checkpoint = (array) $kvc->get('zkb:history:checkpoint');
$collection = $mdb->getCollection('killmails');

// Fill missing ISK totals newest first, without replaying pilot history.
foreach (array_reverse((array) ($checkpoint['months'] ?? []), true) as $key => $month) {
    if (isset($month->fitted, $month->droppable)) continue;
    if (time() - $now >= 15) {
        $kvc->set('zkb:history:checkpoint', $checkpoint);
        return;
    }
    $from = strtotime($key . '01');
    $totals = $collection->aggregate([
        ['$match' => ['dttm' => [
            '$gte' => new MongoDB\BSON\UTCDateTime($from * 1000),
            '$lt' => new MongoDB\BSON\UTCDateTime(strtotime('+1 month', $from) * 1000),
        ]]],
        ['$group' => ['_id' => null,
            'fitted' => ['$sum' => '$zkb.fittedValue'],
            'droppable' => ['$sum' => '$zkb.totalDroppableValue'],
        ]],
    ])->toArray();
    $month->fitted = $totals[0]['fitted'] ?? 0;
    $month->droppable = $totals[0]['droppable'] ?? 0;
    unset($checkpoint['completed']);
}
if (($checkpoint['completed'] ?? null) == gmdate('Ymd', $now)) return;

$seen = $months = [];
if ($checkpoint) {
    $start = $checkpoint['start'];
    $months = (array) $checkpoint['months'];
    $slot = $checkpoint['slot'];
    for ($i = 0; $i < $checkpoint['parts']; $i++) {
        $part = $kvc->get("zkb:history:pilots:$slot:$i");
        if ($part === null) throw new RuntimeException('Incomplete history checkpoint');
        $seen += (array) $part;
    }
    unset($part);
} else {
    $first = $collection->findOne([], ['sort' => ['dttm' => 1, 'killID' => 1], 'projection' => ['dttm' => 1]]);
    if (!$first) return;
    $start = strtotime($first['dttm']->toDateTime()->format('Y-m-01'));
}

// Stop between months during the initial backfill. Recheck the previous month for two days.
while ($start <= $now) {
    if (time() - $now >= 20 && !isset($state)) break;
    $end = strtotime('+1 month', $start);
    if ($end > $now - 2 * 86400) $state ??= compact('start', 'seen', 'months');
    $key = gmdate('Ym', $start);
    $rows = $collection->find(['dttm' => [
        '$gte' => new MongoDB\BSON\UTCDateTime($start * 1000),
        '$lt' => new MongoDB\BSON\UTCDateTime(min($end, $now) * 1000),
    ]], [
        'sort' => ['dttm' => 1, 'killID' => 1],
        'projection' => [
            '_id' => 0, 'dttm' => 1, 'labels' => 1, 'vGroupID' => 1, 'attackerCount' => 1,
            'system.regionID' => 1, 'system.solarSystemID' => 1, 'involved.characterID' => 1,
            'involved.corporationID' => 1, 'involved.allianceID' => 1, 'zkb.totalValue' => 1,
            'zkb.droppedValue' => 1, 'zkb.destroyedValue' => 1, 'zkb.totalDroppableValue' => 1, 'zkb.fittedValue' => 1,
        ],
        'batchSize' => 1000,
    ]);
    $m = array_fill_keys(['sample', 'pvp', 'npc', 'solo', 'capitals', 'supers', 'titans', 'structures',
        'ganks', 'fw', 'dropped', 'destroyed', 'fitted', 'droppable', 'new', 'returning'], 0);
    $pilots = $corps = $alliances = $systems = $regions = $prices = $space = $zones = $fleet = [];
    $total = $capitalIsk = $loot = $over1 = $over10 = $over100 = 0;
    foreach ($rows as $row) {
        $m['sample']++;
        $labels = array_flip($row['labels'] ?? []);
        $zkb = $row['zkb'];
        $value = (float) $zkb['totalValue'];
        $prices[] = $value;
        $total += $value;
        $over1 += $value > 1e9;
        $over10 += $value > 1e10;
        $over100 += $value > 1e11;
        $m['dropped'] += $zkb['droppedValue'];
        $m['destroyed'] += $zkb['destroyedValue'];
        $droppable = $zkb['totalDroppableValue'] ?? 0;
        $m['droppable'] += $droppable;
        $m['fitted'] += $zkb['fittedValue'] ?? 0;
        $loot += min($droppable, $zkb['droppedValue']);
        $group = (int) ($row['vGroupID'] ?? 0);
        if (in_array($group, [30, 485, 513, 547, 659, 883, 902, 1538, 4594, 5120], true)) {
            $m['capitals']++;
            $capitalIsk += $value;
        }
        // The super and titan labels also include attackers. Count only victim hulls.
        $m['supers'] += $group == 659;
        $m['titans'] += $group == 30;
        $m['structures'] += isset($labels['cat:65']);
        $m['ganks'] += isset($labels['ganked']);
        $m['npc'] += isset($labels['npc']);
        $m['fw'] += isset($labels['fw:calgal']) || isset($labels['fw:amamin']);
        $location = $zone = 'other';
        foreach ($labels as $label => $unused) {
            if (str_starts_with($label, 'loc:')) $location = substr($label, 4);
            if (str_starts_with($label, 'tz:')) $zone = substr($label, 3);
        }
        $space[$location] = ($space[$location] ?? 0) + 1;
        $zones[$zone] = ($zones[$zone] ?? 0) + 1;

        if (!isset($labels['pvp'])) continue;
        $m['pvp']++;
        $m['solo'] += isset($labels['solo']);
        $count = $row['attackerCount'];
        $size = match (true) {
            $count == 1 => '1', $count < 5 => '2–4', $count < 10 => '5–9',
            $count < 25 => '10–24', $count < 50 => '25–49', $count < 100 => '50–99',
            $count < 1000 => '100–999', default => '1000+',
        };
        $fleet[$size] = ($fleet[$size] ?? 0) + 1;
        $systems[$row['system']['solarSystemID']] = true;
        $region = $row['system']['regionID'];
        $regions[$region] = ($regions[$region] ?? 0) + 1;
        $time = $row['dttm']->toDateTime()->getTimestamp();
        foreach ($row['involved'] as $pilot) {
            if (($pilot['corporationID'] ?? 0) > 1999999) $corps[$pilot['corporationID']] = true;
            if (!empty($pilot['allianceID'])) $alliances[$pilot['allianceID']] = true;
            $id = $pilot['characterID'] ?? 0;
            if ($id < 4000000) continue;
            if (!isset($pilots[$id])) {
                if (!isset($seen[$id])) $m['new']++;
                elseif ($time - $seen[$id] >= 90 * 86400) $m['returning']++;
            }
            $pilots[$id] = $time;
        }
    }
    $n = $m['sample'];
    if ($n) {
        sort($prices, SORT_NUMERIC);
        $m['median'] = ($prices[intdiv($n - 1, 2)] + $prices[intdiv($n, 2)]) / 2;
        $m['over1'] = $over1 * 100 / $n;
        $m['over10'] = $over10 * 100 / $n;
        $m['over100'] = $over100 * 100 / $n;
        $m['capitalShare'] = $total ? $capitalIsk * 100 / $total : null;
        $m['loot'] = $m['droppable'] ? $loot * 100 / $m['droppable'] : null;
        $m['soloShare'] = $m['pvp'] ? $m['solo'] * 100 / $m['pvp'] : null;
        $m['characters'] = count($pilots);
        $m['corporations'] = count($corps);
        $m['alliances'] = count($alliances);
        $m['systems'] = count($systems);
        $m['perPilot'] = $pilots ? $m['pvp'] / count($pilots) : null;
        arsort($regions);
        $m['regions'] = array_slice($regions, 0, 10, true);
        $months[$key] = $m + compact('space', 'zones', 'fleet');
    }
    if ($end <= $now) {
        foreach ($pilots as $id => $time) $seen[$id] = $time;
    }
    $start = $end;
}
$state ??= compact('start', 'seen', 'months');

// Write the inactive slot first so interrupted jobs can resume from the last complete checkpoint.
if ($state['start'] != ($checkpoint['start'] ?? null)) {
    $slot = 1 - ($checkpoint['slot'] ?? 0);
    $parts = 0;
    foreach (array_chunk($state['seen'], 100000, true) as $part) {
        $kvc->set("zkb:history:pilots:$slot:$parts", $part);
        $parts++;
    }
    $checkpoint = ['start' => $state['start'], 'months' => $state['months'], 'slot' => $slot, 'parts' => $parts];
}

$kvc->set('zkb:history:details', ['updated' => $now, 'months' => $months]);
if ($start > $now) {
    $checkpoint['completed'] = gmdate('Ymd', $now);
    $redis->sadd('queueCacheTags', 'history');
}
$kvc->set('zkb:history:checkpoint', $checkpoint);
