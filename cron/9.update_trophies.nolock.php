<?php

require_once "../init.php";

$mdb->set('statistics', ['type' => 'characterID', 'calcTrophies' => true, 'calcTrophies_updated' => ['$exists' => false]], ['calcTrophies_updated' => 0], true);

$minute = date("Hi");
while ($minute == date("Hi")) {
	$twentyFourHoursAgo = time() - 86400;
	$cursor = $mdb->find('statistics', ['type' => 'characterID', 'calcTrophies' => true, 'calcTrophies_updated' => ['$lte' => $twentyFourHoursAgo]], [], 100, ['id' => 1]);

	foreach ($cursor as $row) {
		$characterID = (int) @$row['id'];
		if ($characterID <= 0) {
			continue;
		}

		$lockKey = "zkb:trophies:lock:$characterID";
		if ($redis->set($lockKey, 'true', ['nx', 'ex' => 1800]) !== true) continue;

		try {
			$pending = $mdb->findDoc('statistics', ['type' => 'characterID', 'id' => $characterID, 'calcTrophies' => true, 'calcTrophies_updated' => ['$lte' => $twentyFourHoursAgo]], [], ['id' => 1]);
			if ($pending == null) continue;

			$trophies = Trophies::getTrophies($characterID);
			$trophies['id'] = $characterID;
			$trophies['calcTrophies_updated'] = time();
			$cutoff = time();
			$records = ['cutoff' => $cutoff, 'biggestSolo' => null, 'biggestKill' => null, 'biggestLoss' => null, 'mostKillsDay' => null, 'mostActiveDay' => null, 'longestStreak' => null, 'firstKills' => [], 'mostIskDay' => null, 'mostSoloDay' => null, 'longestKillingStreak' => null, 'mostExpensivePod' => null, 'mostSystemsDay' => null, 'favoriteHuntingGround' => null];
			$days = [];
			$killDays = [];
			$iskDays = [];
			$soloDays = [];
			$systemDays = [];
			$systemKills = [];
			// One indexed history scan per character, retaining the victim and this character.
			$kills = $mdb->getCollection('killmails')->aggregate([
				['$match' => ['involved.characterID' => $characterID, 'dttm' => ['$lt' => new MongoDB\BSON\UTCDateTime($cutoff * 1000)]]],
				['$project' => ['_id' => 0, 'killID' => 1, 'dttm' => 1, 'solo' => 1, 'zkb.totalValue' => 1, 'system.solarSystemID' => 1,
					'victim' => ['$arrayElemAt' => ['$involved', 0]],
					'involved' => ['$filter' => ['input' => '$involved', 'as' => 'pilot', 'cond' => ['$eq' => ['$$pilot.characterID', $characterID]]]],
				]],
			]);
			foreach ($kills as $kill) {
				$time = $kill['dttm']->toDateTime()->getTimestamp();
				$day = gmdate('Y-m-d', $time);
				$days[$day] = ($days[$day] ?? 0) + 1;
				$entry = ['killID' => (int) $kill['killID'], 'time' => $time];
				$hasKill = false;
				$value = (float) ($kill['zkb']['totalValue'] ?? 0);
				foreach ($kill['involved'] as $pilot) {
					$isVictim = !empty($pilot['isVictim']);
					$recordTypes = [$isVictim ? 'biggestLoss' : 'biggestKill'];
					if (!$isVictim && !empty($kill['solo'])) $recordTypes[] = 'biggestSolo';
					if (!$isVictim && (int) ($kill['victim']['groupID'] ?? 0) == 29) $recordTypes[] = 'mostExpensivePod';
					foreach ($recordTypes as $recordType) {
						$best = $records[$recordType];
						if ($best === null || $value > $best['value'] || ($value == $best['value'] && [$time, $entry['killID']] < [$best['time'], $best['killID']])) {
							$records[$recordType] = $entry + ['value' => $value, 'shipTypeID' => (int) ($kill['victim']['shipTypeID'] ?? 0)];
						}
					}
					if ($isVictim) continue;
					$hasKill = true;
					$shipTypeID = (int) ($kill['victim']['shipTypeID'] ?? 0);
					if ($shipTypeID <= 0) continue;
					$first = $records['firstKills'][$shipTypeID] ?? null;
					if ($first === null || [$time, $entry['killID']] < [$first['time'], $first['killID']]) {
						$records['firstKills'][$shipTypeID] = $entry + ['shipTypeID' => $shipTypeID, 'name' => "Type $shipTypeID"];
					}
				}
				if ($hasKill) {
					$killDays[$day] = ($killDays[$day] ?? 0) + 1;
					$iskDays[$day] = ($iskDays[$day] ?? 0) + $value;
					if (!empty($kill['solo'])) $soloDays[$day] = ($soloDays[$day] ?? 0) + 1;
					$systemID = (int) ($kill['system']['solarSystemID'] ?? 0);
					if ($systemID > 0) {
						$systemDays[$day][$systemID] = true;
						$systemKills[$systemID] = ($systemKills[$systemID] ?? 0) + 1;
					}
				}
			}

			ksort($days);
			foreach ($days as $day => $count) {
				foreach (['mostActiveDay' => $count, 'mostKillsDay' => $killDays[$day] ?? 0, 'mostIskDay' => round($iskDays[$day] ?? 0, 2), 'mostSoloDay' => $soloDays[$day] ?? 0, 'mostSystemsDay' => count($systemDays[$day] ?? [])] as $recordType => $value) {
					if ($value > ($records[$recordType]['count'] ?? 0)) $records[$recordType] = ['day' => $day, 'count' => $value];
				}
			}
			foreach (['longestStreak' => $days, 'longestKillingStreak' => $killDays] as $recordType => $activeDays) {
				ksort($activeDays);
				$previous = null;
				$length = 0;
				foreach ($activeDays as $day => $count) {
					$time = strtotime($day . ' UTC');
					if ($previous === null || $time - $previous != 86400) {
						$start = $day;
						$length = 0;
					}
					$length++;
					if ($length > ($records[$recordType]['days'] ?? 0)) $records[$recordType] = ['start' => $start, 'end' => $day, 'days' => $length];
					$previous = $time;
				}
			}
			// System ID breaks ties deterministically.
			ksort($systemKills);
			foreach ($systemKills as $systemID => $count) {
				if ($count > ($records['favoriteHuntingGround']['count'] ?? 0)) $records['favoriteHuntingGround'] = ['solarSystemID' => $systemID, 'count' => $count];
			}
			if ($records['favoriteHuntingGround']) {
				$systemID = $records['favoriteHuntingGround']['solarSystemID'];
				$system = $mdb->findDoc('information', ['type' => 'solarSystemID', 'id' => $systemID], [], ['name' => 1]);
				$records['favoriteHuntingGround']['name'] = $system['name'] ?? "System $systemID";
			}

			$shipTypeIDs = array_keys($records['firstKills']);
			foreach (['biggestSolo', 'biggestKill', 'biggestLoss', 'mostExpensivePod'] as $recordType) {
				if (!empty($records[$recordType]['shipTypeID'])) $shipTypeIDs[] = $records[$recordType]['shipTypeID'];
			}
			if ($shipTypeIDs) {
				$ships = $mdb->getCollection('information')->find(['type' => 'typeID', 'id' => ['$in' => array_values(array_unique($shipTypeIDs))]], ['projection' => ['id' => 1, 'name' => 1, 'pip' => 1]]);
				foreach ($ships as $ship) {
					if (isset($records['firstKills'][$ship['id']])) {
						$records['firstKills'][$ship['id']]['name'] = $ship['name'];
						$records['firstKills'][$ship['id']]['pip'] = $ship['pip'] ?? '';
					}
					foreach (['biggestSolo', 'biggestKill', 'biggestLoss', 'mostExpensivePod'] as $recordType) {
						if (($records[$recordType]['shipTypeID'] ?? 0) == $ship['id']) {
							$records[$recordType]['name'] = $ship['name'];
							$records[$recordType]['pip'] = $ship['pip'] ?? '';
						}
					}
				}
			}
			usort($records['firstKills'], fn($a, $b) => [$a['time'], $a['killID'], $a['shipTypeID']] <=> [$b['time'], $b['killID'], $b['shipTypeID']]);
			$records['updated'] = time();
			$mdb->insertUpdate('trophies', ['id' => $characterID], [
				'trophies' => $trophies,
				'personalRecords' => $records,
				'updated' => Mdb::now(),
			]);
			$redis->sadd('queueCacheTags', "trophy:$characterID");

			$mdb->set('statistics', ['type' => 'characterID', 'id' => $characterID], ['calcTrophies' => false, 'calcTrophies_updated' => $trophies['calcTrophies_updated']]);
		} finally {
			$redis->del($lockKey);
		}
	}
	sleep(1);
}
