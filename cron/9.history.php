<?php

// Build monthly detail from one chronological pass. Keep pilot IDs out of the page cache.
$cache = __DIR__ . '/../cache/history-details.json';
$checkpoint = __DIR__ . '/../cache/history-pilots.json';
if (is_file($cache) && is_file($checkpoint) && gmdate('Ymd', filemtime($cache)) == gmdate('Ymd')) return;

require_once __DIR__ . '/../init.php';
if ($redis->get('zkb:reinforced')) return;

$collection = $mdb->getCollection('killmails');
$now = time();
if (is_file($checkpoint)) {
    $state = json_decode(file_get_contents($checkpoint), true, 512, JSON_THROW_ON_ERROR);
    $savedStart = $start = $state['start'];
    $seen = $state['seen'];
    $months = $state['months'];
    unset($state);
} else {
    $first = $collection->findOne([], ['sort' => ['dttm' => 1, 'killID' => 1], 'projection' => ['dttm' => 1]]);
    if (!$first) return;
    $start = strtotime($first['dttm']->toDateTime()->format('Y-m-01'));
    $seen = $months = [];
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
            'zkb.droppedValue' => 1, 'zkb.destroyedValue' => 1, 'zkb.totalDroppableValue' => 1,
        ],
        'batchSize' => 1000,
    ]);
    $m = array_fill_keys(['sample', 'pvp', 'npc', 'solo', 'capitals', 'supers', 'titans', 'structures',
        'ganks', 'fw', 'dropped', 'destroyed', 'new', 'returning'], 0);
    $pilots = $corps = $alliances = $systems = $regions = $prices = $space = $zones = $fleet = [];
    $total = $capitalIsk = $eligible = $loot = $over1 = $over10 = $over100 = 0;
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
        $eligible += $droppable;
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
        $m['loot'] = $eligible ? $loot * 100 / $eligible : null;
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
foreach ([$checkpoint => $state, $cache => $months] as $file => $data) {
    if ($file == $checkpoint && $state['start'] == ($savedStart ?? null)) continue;
    $json = json_encode($data, JSON_THROW_ON_ERROR);
    if (file_put_contents("$file.tmp", $json) !== strlen($json) || !rename("$file.tmp", $file)) {
        throw new RuntimeException("Could not publish $file");
    }
}
if ($start <= $now) touch($cache, $now - 86400);
