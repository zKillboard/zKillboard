<?php

function buildWrappedSnapshot($mdb, $userID)
{
    $query = [
        'involved.characterID' => $userID,
        'killID' => ['$gte' => MongoFilter::getFirstKillID(2026, 1)],
        'labels' => 'pvp',
        'dttm' => [
            '$gte' => new MongoDB\BSON\UTCDateTime(strtotime('2026-01-01 UTC') * 1000),
            '$lt' => new MongoDB\BSON\UTCDateTime(strtotime('2027-01-01 UTC') * 1000),
        ],
    ];
    $options = [
        'projection' => [
            '_id' => 0, 'killID' => 1, 'solo' => 1, 'zkb.totalValue' => 1,
            'system.solarSystemID' => 1, 'system.regionID' => 1, 'dttm' => 1, 'categoryID' => 1,
            'zkb.droppedValue' => 1, 'zkb.totalDroppableValue' => 1,
            'vGroupID' => 1, 'attackerCount' => 1, 'damage_taken' => 1, 'labels' => 1,
            'attackers' => ['$map' => [
                'input' => '$involved',
                'in' => ['$cond' => ['$$this.isVictim', null, '$$this.characterID']],
            ]],
            'involved' => ['$elemMatch' => ['characterID' => $userID]],
        ],
        'maxTimeMS' => 30000,
    ];

    $kills = $losses = $solo = $final = $destroyed = $lost = 0;
    $pods = $clones = $capitals = $damage = 0;
    $third = $participation = $witness = $soloLosses = $blob = $friendly = $executions = 0;
    $lootBurned = $lootDropped = $implants = $weekend = 0;
    $regions = $lostShips = $frigate = $recovery = $killValues = $killTimes = $podDates = [];
    $pilots = ['kill' => [], 'loss' => []];
    $ships = $systems = $systemZones = $hours = $days = $space = $biggest = $crowds = [];
    foreach ($mdb->getCollection('killmails')->find($query, $options) as $mail) {
        $pilot = $mail['involved'][0];
        $killID = $mail['killID'];
        $date = $mail['dttm']->toDateTime();
        $time = $date->getTimestamp();
        $ship = $pilot['shipTypeID'] ?? 0;
        $value = $mail['zkb']['totalValue'] ?? 0;
        $capsule = $mail['vGroupID'] == 29;
        if ($pilot['isVictim']) {
            $side = 'loss';
            $losses++;
            $lost += $value;
            $damage += $mail['damage_taken'] ?? 0;
            if (!empty($mail['solo'])) $soloLosses++;
            $dropped = $mail['zkb']['droppedValue'] ?? 0;
            $lootDropped += $dropped;
            $lootBurned += max(0, ($mail['zkb']['totalDroppableValue'] ?? 0) - $dropped);
            if ($capsule) {
                $clones++;
                $podDates[$killID] = gmdate('Y-m-d', $time - 2 * 86400);
            } elseif ($ship && ($mail['categoryID'] ?? 0) == 6) {
                $lostShips[$ship] = ($lostShips[$ship] ?? 0) + 1;
            }
        } else {
            $side = 'kill';
            $kills++;
            $destroyed += $value;
            if ($capsule) $pods++;
            if (in_array('capital', $mail['labels'])) $capitals++;
            if (!empty($mail['solo'])) $solo++;
            if ($mail['attackerCount'] == 3) $third++;
            if ($mail['attackerCount'] >= 50) $blob++;
            if (!empty($pilot['finalBlow'])) {
                $final++;
                if ($capsule) $executions++;
                if (in_array('awox', $mail['labels'])) $friendly++;
            }
            // Frigates and their specialized variants, excluding corvettes.
            if (($mail['categoryID'] ?? 0) == 6 && !$capsule && $value > ($frigate['value'] ?? 0)
                && in_array($pilot['groupID'] ?? 0, [25, 324, 830, 831, 834, 893, 1283, 1527])) {
                $frigate = ['id' => $killID, 'value' => $value, 'ship' => $ship];
            }
            $killValues[$killID] = $value;
            $killTimes[$killID] = $time;
        }
        foreach (array_unique($mail['attackers']) as $id) {
            if ($id <= 3999999 || $id == $userID) continue;
            $pilots[$side][$id] = ($pilots[$side][$id] ?? 0) + 1;
        }
        if ($value > ($biggest[$side]['value'] ?? -1)) {
            $biggest[$side] = ['value' => $value, 'id' => $killID, 'time' => $time];
        }
        if ($mail['attackerCount'] > ($crowds[$side]['count'] ?? 0)) {
            $crowds[$side] = ['count' => $mail['attackerCount'], 'id' => $mail['killID']];
        }
        $system = $mail['system']['solarSystemID'];
        foreach ($mail['labels'] as $label) {
            if (!str_starts_with($label, 'loc:')) continue;
            $zone = substr($label, 4);
            $systemZones[$system] = $zone;
            $space[$zone] = ($space[$zone] ?? 0) + 1;
        }
        if (!empty($mail['system']['regionID'])) $regions[$mail['system']['regionID']] = true;
        if ($date->format('N') >= 6) $weekend++;
        $hour = $date->format('H');
        $day = $date->setTime(0, 0)->getTimestamp();
        $days[$day] = ($days[$day] ?? 0) + 1;
        if ($ship) $ships[$ship] = ($ships[$ship] ?? 0) + 1;
        $systems[$system] = ($systems[$system] ?? 0) + 1;
        $hours[$hour] = ($hours[$hour] ?? 0) + 1;
    }

    if (!empty($biggest['loss']['value'])) {
        foreach ($killValues as $id => $value) {
            if ($killTimes[$id] > $biggest['loss']['time'] && $value > ($recovery['value'] ?? 0)) {
                $recovery = ['id' => $id, 'value' => $value];
            }
        }
    }

    // Only raw killmails have per-attacker damage. Fetch this pilot's entries in batches.
    $raw = $mdb->getCollection('esimails');
    $fields = [
        '_id' => 0, 'victim.damage_taken' => 1,
        'hits' => ['$filter' => ['input' => '$attackers', 'cond' => ['$eq' => ['$$this.character_id', $userID]]]],
    ];
    foreach (array_chunk(array_keys($killValues), 500) as $batch) {
        foreach ($raw->find(['killmail_id' => ['$in' => $batch]], ['projection' => $fields, 'maxTimeMS' => 30000]) as $mail) {
            $hits = array_column($mail['hits'] ?? [], 'damage_done');
            if (!$hits || count($hits) != count($mail['hits'])) continue;
            $dealt = array_sum($hits);
            if ($dealt == 0) $witness++;
            if ($dealt * 100 < ($mail['victim']['damage_taken'] ?? 0)) $participation++;
        }
    }

    // Only installed implants count. Use published prices from two days before each loss.
    $quantities = [];
    $fields = ['_id' => 0, 'killmail_id' => 1, 'victim.items' => 1];
    foreach (array_chunk(array_keys($podDates), 500) as $batch) {
        foreach ($raw->find(['killmail_id' => ['$in' => $batch]], ['projection' => $fields, 'maxTimeMS' => 30000]) as $mail) {
            $day = $podDates[$mail['killmail_id']];
            foreach ($mail['victim']['items'] ?? [] as $item) {
                $typeID = $item['item_type_id'];
                if ($item['flag'] != 89 || $typeID == 33329 || empty($item['quantity_destroyed'])) continue;
                $quantities[$typeID][$day] = ($quantities[$typeID][$day] ?? 0) + $item['quantity_destroyed'];
            }
        }
    }
    if ($quantities) {
        $fields = ['_id' => 0, 'typeID' => 1];
        foreach ($podDates as $day) $fields["prices.$day"] = 1;
        $query = ['typeID' => ['$in' => array_keys($quantities)]];
        foreach ($mdb->find('priceSnapshots', $query, [], null, $fields) as $history) {
            foreach ($quantities[$history['typeID']] as $day => $qty) {
                $implants += $qty * ($history['prices'][$day] ?? 0);
            }
        }
    }
    $plexPrice = $lost ? Price::getItemPrice(44992, null) : 0;
    $plex = $plexPrice > 0.01 ? $lost / $plexPrice : 0;
    $bulk = $lostShips ? array_search(max($lostShips), $lostShips) : null;
    $blobPercent = $kills ? 100 * $blob / $kills : 0;
    $weekendPercent = $weekend ? 100 * $weekend / ($kills + $losses) : 0;

    arsort($pilots['kill']);
    arsort($pilots['loss']);
    $wingmates = array_slice($pilots['kill'], 0, 3, true);
    $nemesis = array_key_first($pilots['loss']);
    $ids = array_keys($wingmates);
    if ($nemesis) $ids[] = $nemesis;
    $names = [];
    if ($ids) {
        $query = ['type' => 'characterID', 'id' => ['$in' => $ids]];
        foreach ($mdb->find('information', $query, [], null, ['id' => 1, 'name' => 1]) as $row) {
            $names[$row['id']] = $row['name'];
        }
    }
    $crew = [];
    foreach ($wingmates as $id => $count) {
        $crew[$id] = ($names[$id] ?? "Pilot $id") . ' · ' . number_format($count);
    }

    ksort($days);
    $streak = $longest = $previous = 0;
    foreach ($days as $day => $count) {
        $streak = $day == $previous + 86400 ? $streak + 1 : 1;
        $longest = max($longest, $streak);
        $previous = $day;
    }
    $busiest = $days ? array_search(max($days), $days) : null;
    arsort($space);
    arsort($ships);
    arsort($systems);
    arsort($hours);
    $ship = array_key_first($ships);
    $system = array_key_first($systems);
    $hour = array_key_first($hours);
    $zone = array_key_first($space);
    $title = match (true) {
        !$kills && !$losses => 'Cloaky Camper',
        $losses > $kills => 'Industrial Stimulus Package',
        $solo * 2 >= $kills => 'Lone Wolf',
        $final * 2 >= $kills => 'Kill Secured',
        default => 'F1 Connoisseur',
    };

    $decimal = static fn($value) => $value < 0.1 ? '<0.1' : number_format($value, 1);
    $quips = require __DIR__ . '/quips.php';
    $quip = static function ($slide, $result) use ($quips) {
        $groups = $quips[$slide];
        $group = $result;
        foreach (array_keys($groups) as $minimum) {
            if (is_int($minimum) && $result >= $minimum) $group = $minimum;
        }
        $choices = array_merge($groups['any'] ?? [], $groups[$group]);
        return $choices[array_rand($choices)];
    };

    $data = [
        'snapshot' => gmdate('M j, Y · H:i'),
        'shipID' => $ship,
        'homeZone' => $systemZones[$system] ?? null,
        'nemesisID' => $nemesis,
        'bulkShipID' => $bulk,
        'slides' => !$kills && !$losses ? [
            39 => ['Flawless victory', '0 losses', 'Immaculate.', $quip('flawless', 'quiet')],
            40 => ['Pacifist of the year', '0 kills', 'CONCORD appreciates your restraint.', $quip('pacifist', 'quiet')],
            41 => ['Financial genius', '0 ISK', 'Lost to PvP in 2026', $quip('genius', 'quiet')],
            37 => ['Your 2026 callsign', $title, 'No PvP killmails on record', $quip('title', $title)],
            42 => ['2027 resolution', 'Undock.', 'We believe in you.', $quip('resolution', 'quiet')],
        ] : [
            $kills ? ['The damage report', number_format($kills) . ($kills == 1 ? ' kill' : ' kills'), $losses ? 'Losses: ' . number_format($losses) : 'No ships lost to PvP',
                $quip('report', match (true) {
                    !$losses => 'clean',
                    $losses > $kills => 'red',
                    $losses == $kills => 'even',
                    default => 'green',
                })] : null,
            $destroyed ? ['Space accounting', Util::formatIsk($destroyed) . ' ISK', 'Total value on your kills' . ($lost ? ' · ' . Util::formatIsk($lost) . ' ISK lost' : ''),
                $quip('accounting', match (true) {
                    !$lost => 'free',
                    abs($destroyed - $lost) <= $destroyed * 0.1 => 'close',
                    $lost > $destroyed => 'deficit',
                    default => 'surplus',
                })] : null,
            $solo ? ['Do you even need comms?', number_format($solo), 'Solo kills',
                $quip('solo', $solo)] : null,
            $final ? ['Last hit department', number_format($final), 'Final blows',
                $quip('final', $final)] : null,
            $ship ? ['Your signature ride', Info::getInfoField('typeID', $ship, 'name') ?: "Type $ship",
                'PvP killmails in this hull: ' . number_format($ships[$ship]),
                $quip('hull', $ships[$ship])] : null,
            $system ? ['Your second home', Info::getInfoField('solarSystemID', $system, 'solarSystemName') ?: "System $system",
                'PvP killmails here: ' . number_format($systems[$system]),
                $quip('system', $systems[$system])] : null,
            $hour !== null ? ['Peak violence', "$hour:00", 'PvP killmails in your busiest hour of the day: ' . number_format($hours[$hour]),
                $quip('hour', (int) $hour)] : null,
            !empty($biggest['kill']['value']) ? ['Your biggest catch', Util::formatIsk($biggest['kill']['value']) . ' ISK', 'Most valuable kill',
                $quip('catch', $biggest['kill']['value']), $biggest['kill']['id']] : null,
            !empty($biggest['loss']['value']) ? ['Your most expensive lesson', Util::formatIsk($biggest['loss']['value']) . ' ISK', 'Most valuable loss',
                $quip('lesson', $biggest['loss']['value']), $biggest['loss']['id']] : null,
            !empty($crowds['kill']) ? ['Just a small gang', number_format($crowds['kill']['count']), 'Most attackers on a kill you joined',
                $quip('gang', $crowds['kill']['count']), $crowds['kill']['id']] : null,
            !empty($crowds['loss']) ? ['Primary is you', number_format($crowds['loss']['count']), 'Most attackers on one of your losses',
                $quip('primary', $crowds['loss']['count']), $crowds['loss']['id']] : null,
            $damage ? ['The unofficial stress test', number_format($damage), 'Total damage taken on your PvP losses',
                $quip('damage', $damage)] : null,
            $zone ? ['Your natural habitat', ucfirst($zone), 'PvP killmails in this type of space: ' . number_format($space[$zone]),
                $quip('habitat', isset($quips['habitat'][$zone]) ? $zone : 'other')] : null,
            $pods ? ['Eggs cracked', number_format($pods), 'Capsule kills',
                $quip('pods', $pods)] : null,
            $clones ? ['Fresh out of the vat', number_format($clones), 'Capsules you lost',
                $quip('clones', $clones)] : null,
            $capitals ? ['The big game hunt', number_format($capitals), 'Capital kills you joined',
                $quip('capitals', $capitals)] : null,
            $ships ? ['Hangar commitment issues', number_format(count($ships)), 'Different ship types on your PvP record',
                $quip('variety', count($ships))] : null,
            $busiest ? ['One more fleet', gmdate('M j', $busiest), 'PvP killmails on your busiest day: ' . number_format($days[$busiest]),
                $quip('day', $days[$busiest])] : null,
            $longest ? ['The undock streak', number_format($longest), 'Longest run of consecutive days with PvP killmails',
                $quip('streak', $longest)] : null,
            $crew ? ['Your favorite wingmates', $crew, 'Most kills shared with you',
                $quip('crew', max($wingmates))] : null,
            $nemesis ? ['Your nemesis', $names[$nemesis] ?? "Pilot $nemesis", 'Your losses with this pilot on the killmail: ' . number_format($pilots['loss'][$nemesis]),
                $quip('nemesis', $pilots['loss'][$nemesis])] : null,
            $third ? ['The third wheel', number_format($third), 'Kills with exactly three attackers',
                $quip('third', $third)] : null,
            $participation ? ['Participation trophy', number_format($participation), 'Kills where you dealt less than 1% of the damage',
                $quip('participation', $participation)] : null,
            $witness ? ['Witness protection', number_format($witness), 'Kills with zero damage from you',
                $quip('witness', $witness)] : null,
            $frigate ? ['Punching above your weight', Util::formatIsk($frigate['value']) . ' ISK',
                'Biggest ship kill in a frigate-class hull (' . Info::getInfoField('typeID', $frigate['ship'], 'name') . ')',
                $quip('punch', $frigate['value']), $frigate['id']] : null,
            $soloLosses ? ['Death before dishonor', number_format($soloLosses), 'Solo losses',
                $quip('duel', $soloLosses)] : null,
            $blob ? ['The Blobfather', $decimal($blobPercent) . '%', 'Your kills with 50 or more attackers',
                $quip('blob', $blobPercent)] : null,
            $friendly ? ['Friendly fire', number_format($friendly), 'Awox kills where you landed the final blow',
                $quip('friendly', $friendly)] : null,
            $executions ? ['The executioner', number_format($executions), 'Final blows on capsules',
                $quip('execution', $executions)] : null,
            $lootBurned ? ['The loot fairy hates you', Util::formatIsk($lootBurned) . ' ISK', 'Loot that could have dropped but was destroyed',
                $quip('burned', $lootBurned)] : null,
            $lootDropped ? ['Generous benefactor', Util::formatIsk($lootDropped) . ' ISK', 'Loot dropped from your losses',
                $quip('donor', $lootDropped)] : null,
            $implants ? ['Brain drain', Util::formatIsk($implants) . ' ISK', 'Installed implants lost with your capsules',
                $quip('brain', $implants)] : null,
            $plex ? ['What could have been', $decimal($plex) . ' PLEX', 'Your losses at ' . Util::formatIsk($plexPrice) . ' ISK per PLEX',
                $quip('plex', $plex)] : null,
            $bulk ? ['Bulk discount', Info::getInfoField('typeID', $bulk, 'name') ?: "Type $bulk", 'Most frequently lost hull · ' . number_format($lostShips[$bulk]) . ' lost',
                $quip('bulk', $lostShips[$bulk])] : null,
            $recovery ? ['Financial recovery', Util::formatIsk($recovery['value']) . ' ISK', 'Biggest kill after your ' . Util::formatIsk($biggest['loss']['value']) . ' ISK loss',
                $quip('recovery', $recovery['value'] / $biggest['loss']['value']), $recovery['id']] : null,
            $weekend ? ['Weekend warrior', $decimal($weekendPercent) . '%', 'Your PvP killmails on Saturdays and Sundays',
                $quip('weekend', $weekendPercent)] : null,
            $regions ? ['The grand tour', number_format(count($regions)), 'Regions on your PvP record',
                $quip('tour', count($regions))] : null,
            ['Your 2026 callsign', $title, 'Systems on your PvP record: ' . number_format(count($systems)),
                $quip('title', $title)],
            ["That's a wrap", [
                $kills ? [number_format($kills) . ($kills == 1 ? ' kill' : ' kills'), $destroyed ? Util::formatIsk($destroyed) . ' ISK' : ''] : null,
                $losses ? [number_format($losses) . ($losses == 1 ? ' loss' : ' losses'), $lost ? Util::formatIsk($lost) . ' ISK' : ''] : null,
            ], count($days) . (count($days) == 1 ? ' active day' : ' active days') . ' · ' . number_format(count($systems)) . (count($systems) == 1 ? ' system' : ' systems'),
                $quip('finale', $title)],
        ],
    ];

    if (!empty($data['shipID'])) {
        $data['ship'] = ['shipTypeID' => $data['shipID']];
        Info::addInfo($data['ship']);
    }
    if (!empty($data['bulkShipID'])) {
        $data['bulkShip'] = ['shipTypeID' => $data['bulkShipID']];
        Info::addInfo($data['bulkShip']);
    }
    $killIDs = array_values(array_unique(array_column($data['slides'], 4)));
    if ($killIDs) {
        $query = ['killID' => ['$in' => $killIDs]];
        $fields = ['_id' => 0, 'killID' => 1, 'zkb.totalValue' => 1, 'victim' => ['$arrayElemAt' => ['$involved', 0]]];
        foreach ($mdb->find('killmails', $query, [], null, $fields) as $mail) {
            Info::addInfo($mail['victim']);
            $data['killmails'][$mail['killID']] = $mail;
        }
    }
    return $data;
}
