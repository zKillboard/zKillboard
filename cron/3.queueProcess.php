<?php

use cvweiss\redistools\RedisTtlCounter;
use cvweiss\redistools\RedisCache;

require_once '../init.php';

//if ($kvc->get("zkb:universeLoaded") != "true") exit();
$fittedArray = [11, 12, 13, 87, 89, 93, 158, 159, 172, 2663, 3772];
$atShipIDs = [2836, 74316, 42246, 32788, 33675, 33397, 32790, 35781, 32207, 74141, 35779, 60764, 3516, 32209, 33395, 42245, 60765, 26842, 2834, 3518, 33673, 97793, 97904, 89808, 89807, 85062, 85229, 85236];

$dateToday = date('Y-m-d');
$dateYesterday = date('Y-m-d', time() - 86400);
$date7Days = time() - (86400 * 7);
$date90Days = time() - (86400 * 90);
$redis->expire("zkb:loot:green:$dateToday", 86400);
$redis->expire("zkb:loot:red:$dateToday", 86400);
$redis->expire("zkb:loot:green:$dateYesterday", 86400);
$redis->expire("zkb:loot:red:$dateYesterday", 86400);

$crestmails = $mdb->getCollection('crestmails');
$killmails = $mdb->getCollection('killmails');
$queueInfo = new MongoQueue($mdb, 'queueInfo');
$nameQueue = new MongoQueue($mdb, 'zkb:updatenames');
$parseQueue = new MongoQueue($mdb, 'tobeparsed', false, false);
$storage = $mdb->getCollection('storage');
$killsLastHour = new RedisTtlCounter('killsLastHour');

$minute = date('Hi');
$time = time() + 63;

// uses semaphore 3999, which is also used in 3.esi_process.php, so that they don't step on each other
$mdb->set("crestmails", ['processed' => 'later'], ['processed' => false], true);
$mdb->set("crestmails", ['processed' => 'fetching'], ['processed' => false], true);
$mdb->set("crestmails", ['processed' => 'processing'], ['processed' => false], true);
$mdb->set("crestmails", ['processed' => ['$exists' => false]], ['processed' => false], true);

while ($time >= time()) {
    try {
        //if ($kvc->get("zkb:universeLoaded") != "true") break;
        //if ($redis->llen("queueInfo") > 100) sleep(1);
        $row = null;
        $sem = sem_get(3976);
        try {
            sem_acquire($sem);

            $row = $mdb->findDoc('crestmails', ['processed' => 'fetched'], ['killID' => 1]);
            if ($row == null) {
                    $killID = (int) $parseQueue->pop();
                $row = $mdb->findDoc('crestmails', ['killID' => $killID, 'processed' => true]);
                if ($row != null) {
                    continue;
                }
            }
            if ($row != null) $mdb->set('crestmails', $row, ['processed' => 'processing']);
        } finally {
            sem_release($sem);
        }
        if ($row == null) {
            usleep(100000);
            continue;
        }
        if ($row != null) {
            $killID = (int) $row['killID'];
            $mail = Kills::getEsiKill($killID);

            $kill = array();
            $kill['killID'] = $killID;
            $kill['labels'] = [];

            $date = substr($mail['killmail_time'], 0, 19);
            $date = str_replace('.', '-', $date);

            $unixtime = strtotime($date . " UTC");
            $kill['dttm'] = new MongoDB\BSON\UTCDateTime($unixtime * 1000);
            $kill['labels'][] = getGeneralTZ($unixtime);

            $systemID = (int) $mail['solar_system_id'];
            $system = Info::getInfo('solarSystemID', $systemID);
            if ($system == null) {
                $parseQueue->push($killID);
                Util::out("NULL SYSTEM $systemID for killmail $killID " . $unixtime);
                continue;
            }
            $systemLocation = Info::getSystemLocationByKillTime($systemID, $unixtime, $system);

            $solarSystem = array();
            $solarSystem['solarSystemID'] = $systemID;
            $solarSystem['security'] = (double) @$system['secStatus'];
            $solarSystem['constellationID'] = (int) @$systemLocation['constellationID'];
            $solarSystem['regionID'] = (int) @$systemLocation['regionID'];
            $kill['system'] = $solarSystem;
            if (isset($mail['victim']['position'])) {
                $locationID = Info::getLocationID($systemID, $mail['victim']['position']);
                $kill['locationID'] = (int) $locationID;
            }

            $kill['attackerCount'] = sizeof($mail['attackers']);

            $victim = createInvolved($mail['victim']);
            $victim['isVictim'] = true;
            $kill['vGroupID'] = $victim['groupID'];
            $kill['categoryID'] = (int) Info::getInfoField('groupID', $victim['groupID'], 'categoryID');

            $involved = array();
            $involved[] = $victim;

            $atShip = false;
            foreach ($mail['attackers'] as $attacker) {
                $att = createInvolved($attacker);
                $att['isVictim'] = false;
                $involved[] = $att;
                $atShip |= in_array(((int) @$att['shipTypeID']), $atShipIDs);
            }
            $atShip |= in_array($victim['shipTypeID'], $atShipIDs);
            $kill['involved'] = $involved;

            $entities = [];
            foreach ($involved as $entity) {
                foreach (['characterID', 'corporationID', 'allianceID', 'factionID'] as $type) {
                    $id = (int) ($entity[$type] ?? 0);
                    if ($id > 1) $entities["$type:$id"] = ['type' => $type, 'id' => $id];
                }
            }
            $entityInfo = [];
            if (sizeof($entities)) {
                $rows = $mdb->find('information', ['$or' => array_values($entities)], [], null, ['type' => 1, 'id' => 1, 'name' => 1]);
                foreach ($rows as $info) $entityInfo[$info['type'] . ':' . $info['id']] = $info;
            }
            $pendingNames = [];
            foreach ($entities as $key => $entity) {
                $info = $entityInfo[$key] ?? null;
                $defaultName = $entity['type'] . ' ' . $entity['id'];
                if ($info == null) {
                    try {
                        $mdb->insert('information', $entity + ['name' => $defaultName]);
                    } catch (Exception $ex) {}
                }
                if ($info == null || ($info['name'] ?? '') == '' || $info['name'] == $defaultName) {
                    $nameQueue->add($entity['id']);
                    $pendingNames[$key] = $entity;
                }
            }
            for ($iteration = 0; $iteration < 3 && sizeof($pendingNames); $iteration++) {
                sleep(1);
                $rows = $mdb->find('information', ['$or' => array_values($pendingNames)], [], null, ['type' => 1, 'id' => 1, 'name' => 1]);
                foreach ($rows as $info) {
                    $key = $info['type'] . ':' . $info['id'];
                    $defaultName = $info['type'] . ' ' . $info['id'];
                    if (($info['name'] ?? '') != '' && $info['name'] != $defaultName) unset($pendingNames[$key]);
                }
            }
            if (sizeof($pendingNames)) {
                Util::out("Saving killmail $killID with " . sizeof($pendingNames) . " entity names still pending");
            }

            $victimIsCapital = isCapital($victim['shipTypeID']);
            $capitalInvolved = $victimIsCapital;
            $superInvolved = false;
            $titanInvolved = false;
            foreach ($involved as $entity) {
                $groupID = (int) ($entity['groupID'] ?? 0);
                if (in_array($groupID, [30, 485, 513, 547, 659, 883, 902, 1538, 4594, 5120], true)) $capitalInvolved = true;
                if ($groupID == 659) $superInvolved = true;
                if ($groupID == 30) $titanInvolved = true;
            }
            $kill['npc'] = isNPC($kill);
            $kill['awox'] = ($kill['npc'] == true) ? false : isAwox($kill);
            $allianceAwox = ($kill['npc'] == true) ? false : isAwox($kill, 'allianceID');
            $factionAwox = ($kill['npc'] == true) ? false : isAwox($kill, 'factionID');
            $kill['solo'] = ($kill['npc'] == true) ? false : isSolo($kill);

            $items = $mail['victim']['items'];
            $i = array();
            $destroyedValue = getDValue($killID, $items, $date, false);
            $droppedValue = getDValue($killID, $items, $date, true);

            $shipValue = Price::getItemPrice($mail['victim']['ship_type_id'], $date);
            $destroyedValue += $shipValue;
            $fittedValue = getFittedValue($killID, $mail['victim']['items'], $date);
            $fittedValue += $shipValue;
            $totalValue = $destroyedValue + $droppedValue;
            $totalDroppableValue = getTotalDroppableValue($killID, $mail['victim']['items'], $date);

            $isPaddedKill = false;
            $padhash = getPadHash($kill);
            if ($padhash != null) {
                $kill['padhash'] = $padhash;
                if ($redis->get("zkb:padhash:$padhash") == "true") $isPaddedKill = true;
                else $isPaddedKill = ($mdb->count("killmails", ['padhash' => $padhash]) >= 2);

                if ($isPaddedKill) {
                    $redis->setex("zkb:padhash:$padhash", 86400, "true");
                }
            }

            addLabel($kill, $isPaddedKill, 'padding');
            addLabel($kill, true, "cat:" . $kill['categoryID']); 
            $countflag = addLabel($kill, $kill['solo'], 'solo');
            if ($countflag == false) $countflag = addLabel($kill, $kill['attackerCount'] >= 1000, '#:1000+');
            if ($countflag == false) $countflag = addLabel($kill, $kill['attackerCount'] >= 100, '#:100+');
            if ($countflag == false) $countflag = addLabel($kill, $kill['attackerCount'] >= 50, '#:50+');
            if ($countflag == false) $countflag = addLabel($kill, $kill['attackerCount'] >= 25, '#:25+');
            if ($countflag == false) $countflag = addLabel($kill, $kill['attackerCount'] >= 10, '#:10+');
            if ($countflag == false) $countflag = addLabel($kill, $kill['attackerCount'] >= 5, '#:5+');
            if ($countflag == false) $countflag = addLabel($kill, $kill['attackerCount'] >= 2, '#:2+');
            if ($countflag == false) $countflag = addLabel($kill, $kill['attackerCount'] == 1, '#:1');
            addLabel($kill, $kill['npc'], 'npc');
            addLabel($kill, ($kill['npc'] === false && $isPaddedKill === false), 'pvp');
            addLabel($kill, $kill['awox'], 'awox');
            addLabel($kill, $allianceAwox, 'a:awox');
            addLabel($kill, $factionAwox, 'f:awox');
            addLabel($kill, $solarSystem['security'] >= 0.45, 'loc:highsec');
            addLabel($kill, $solarSystem['security'] < 0.45 && $solarSystem['security'] >= 0, 'loc:lowsec');
            addLabel($kill, $solarSystem['security'] < 0 && $solarSystem['regionID'] < 11000001 && $solarSystem['regionID'] != 10000070 && $solarSystem['regionID'] != 10001000, 'loc:nullsec');
            addLabel($kill, $solarSystem['regionID'] == 10000070, 'loc:pochven');
            addLabel($kill, $solarSystem['regionID'] >= 11000000 && $solarSystem['regionID'] < 12000000 && $solarSystem['regionID'] != 11000033, 'loc:w-space');
            addLabel($kill, $solarSystem['regionID'] == 11000033, 'loc:drifter');
            addLabel($kill, $solarSystem['regionID'] >= 12000000 && $solarSystem['regionID'] < 13000000, 'loc:abyssal');
            addLabel($kill, $totalValue < 1000000000, 'isk:under1b');
            addLabel($kill, $totalValue >= 1000000000 && $totalValue < 5000000000, 'isk:1b+');
            addLabel($kill, $totalValue >= 5000000000 && $totalValue < 10000000000, 'isk:5b+');
            addLabel($kill, $totalValue >= 10000000000 && $totalValue < 100000000000, 'isk:10b+');
            addLabel($kill, $totalValue >= 100000000000 && $totalValue < 1000000000000, 'isk:100b+');
            addLabel($kill, $totalValue >= 1000000000000, 'isk:1t+');
            addLabel($kill, $victimIsCapital, 'capital');
            addLabel($kill, $capitalInvolved, 'capinv');
            addLabel($kill, $superInvolved, 'super');
            addLabel($kill, $titanInvolved, 'titan');
            addLabel($kill, (bool) $atShip, 'atShip');

            $fwFaction = fwFaction($kill);
            if ($fwFaction !== null) {
                addLabel($kill, true, $fwFaction);
                if ($fwFaction == "fw:caldari" || $fwFaction == "fw:gallente") {
                    addLabel($kill, true, 'fw:calgal');
                } else if ($fwFaction == "fw:amarr" || $fwFaction == "fw:minmatar") {
                    addLabel($kill, true, 'fw:amamin');
                }
            }

            $zkb = array();

            if (isset($mail['war_id']) && $mail['war_id'] != 0) {
                $kill['warID'] = (int) $mail['war_id'];
            }
            if (isset($kill['locationID'])) {
                $zkb['locationID'] = $kill['locationID'];
            }

            $zkb['hash'] = $row['hash'];
            $zkb['fittedValue'] = round((double) $fittedValue, 2);
            $zkb['droppedValue'] = round((double) $droppedValue, 2);
            $zkb['destroyedValue'] = round((double) $destroyedValue, 2);
            $zkb['totalValue'] = round((double) $totalValue, 2);
            $zkb['totalDroppableValue'] = round((double) $totalDroppableValue, 2);
            $zkb['points'] = ($kill['npc'] == true) ? 1 : (int) Points::getKillPoints($killID);
            $kill['zkb'] = $zkb;
            $kill['damage_taken'] = (int) @$mail['victim']['damage_taken'];
            if (!$isPaddedKill && !$kill['npc']) $kill['padcheck'] = true;

            if (isset($row['labels_override'])) $kill['labels'] = $row['labels_override'];

            $sem = sem_get(3999);
            try {
                sem_acquire($sem);
                $sequence = 1 + ((int) $mdb->findField("killmails", "sequence", [], ['sequence' => -1]));
                $kill['sequence'] = $sequence;

                $relatedKill = null;
                if ($kill['categoryID'] == 6 && !empty($victim['characterID'])) {
                    $currentIsCapsule = $kill['vGroupID'] == 29;
                    $relatedKill = $mdb->findDoc('killmails', [
                        'involved' => ['$elemMatch' => ['isVictim' => true, 'characterID' => $victim['characterID']]],
                        'killID' => $currentIsCapsule ? ['$gte' => $killID - 200, '$lt' => $killID] : ['$gt' => $killID, '$lte' => $killID + 200],
                        'labels' => 'cat:6',
                        'vGroupID' => $currentIsCapsule ? ['$ne' => 29] : 29,
                        '$or' => [['relatedKillID' => ['$exists' => false]], ['relatedKillID' => $killID]],
                    ], ['killID' => $currentIsCapsule ? -1 : 1]);
                    if ($relatedKill != null) $kill['relatedKillID'] = $relatedKill['killID'];
                }

                $session = $mdb->getClient()->startSession();
                try {
                    $session->startTransaction();

                    $bulkOptions = ['ordered' => true, 'session' => $session];
                    $killFilter = ['killID' => $killID];

                    $mdb->getCollection('killmails')->bulkWrite([
                            ['updateOne' => [$killFilter, ['$setOnInsert' => $kill], ['upsert' => true]]],
                    ], $bulkOptions);

                    if ($kill['dttm']->toDateTime()->getTimestamp() >= $date7Days) {
                        $mdb->getCollection('oneWeek')->bulkWrite([
                                ['updateOne' => [$killFilter, ['$setOnInsert' => $kill], ['upsert' => true]]],
                        ], $bulkOptions);
                    }

                    if ($kill['dttm']->toDateTime()->getTimestamp() >= $date90Days) {
                        $mdb->getCollection('ninetyDays')->bulkWrite([
                                ['updateOne' => [$killFilter, ['$setOnInsert' => $kill], ['upsert' => true]]],
                        ], $bulkOptions);
                    }

                    if ($relatedKill != null) {
                        foreach (['killmails', 'oneWeek', 'ninetyDays'] as $collection) {
                            $mdb->getCollection($collection)->bulkWrite([
                                ['updateOne' => [$killFilter, ['$set' => ['relatedKillID' => $relatedKill['killID']]]]],
                                ['updateOne' => [['killID' => $relatedKill['killID']], ['$set' => ['relatedKillID' => $killID]]]],
                            ], $bulkOptions);
                        }
                    }

                    $mdb->getCollection('crestmails')->bulkWrite([
                            ['updateOne' => [['_id' => $row['_id']], ['$set' => ['processed' => true]]]],
                    ], $bulkOptions);

                    $mdb->getCollection('queues')->bulkWrite([
                            ['insertOne' => [['queue' => 'sequences', 'value' => $sequence]]],
                    ], $bulkOptions);

                    $tries = 5;
                    do {
                        try {
                            $session->commitTransaction();
                            $tries = 0;
                            //Util::out("Processed killmail $killID with sequence $sequence");
                        } catch (Exception $exx) {
                            $tries--;
                            if ($tries < 0) throw $exx;
                            Util::out("\n\n ERRROR: Unable to commit transaction, tries remaining: $tries\n\n");
                            usleep(250000);
                        }
                    } while ($tries > 0);

                    $killsLastHour->add($row['killID']);
                    foreach ($relatedKill == null ? [$killID] : [$killID, $relatedKill['killID']] as $cacheKillID) {
                        RedisCache::delete("zkb::detail:$cacheKillID");
                        $redis->del("killmail_cache:$cacheKillID:", "killmail_cache:$cacheKillID:1");
                        $redis->sadd("queueCacheTags", "kill:$cacheKillID");
                        $redis->sadd("queueCacheUrls", "https://zkillboard.com/kill/$cacheKillID/");
                    }
                    $queueInfo->push($killID);
                } catch (Exception $exxx) {
                    if ($session->isInTransaction()) {
                        $session->abortTransaction();
                    }
                    throw $exxx;
                } finally {
                    $session->endSession();
                }

            } finally {
                sem_release($sem);
            }
        }
    } catch (Exception $ex) {
        Util::out("\n\nERROR: post queue process error\n\n");
        Util::out(print_r($ex, true));
    }
}

function addLabel(&$kill, $condition, $label)
{
    if ($condition === true) {
        $kill['labels'][] = $label;
        return true;
    }
    return false;
}

function createInvolved($data)
{
    global $mdb;

    $dataArray = array('character', 'corporation', 'alliance', 'faction');
    $array = array();
    if (isset($data['ship_type_id'])) {
        $array['shipTypeID'] = $data['ship_type_id'];
    }

    foreach ($dataArray as $index) {
        if (isset($data[$index . '_id']) && $data[$index . '_id'] != 0) {
            $array["${index}ID"] = (int) $data[$index . '_id'];
        }
    }
    if (isset($array['shipTypeID'])) {
        $array['groupID'] = (int) Info::getGroupID($array['shipTypeID']);
    }
    if (isset($data['final_blow']) && $data['final_blow'] == true) {
        $array['finalBlow'] = true;
    }

    return $array;
}

function getFittedValue($killID, $items, $dttm)
{
    global $fittedArray;

    $fittedValue = 0;
    foreach ($items as $item) {
        $typeID = (int) $item['item_type_id'];
        if ($typeID == 0) continue;

        $infernoFlag = Info::getFlagLocation($item['flag']);
        $add = in_array($infernoFlag, $fittedArray);
        if ($add) {
            $qty = ((int) @$item['quantity_dropped'] + (int) @$item['quantity_destroyed']);
            $price = Price::getItemPrice($typeID, $dttm);
            $fittedValue += ($qty * $price);
        }
    }
    return $fittedValue;
}

function getDValue($killID, $items, $dttm, $dropped)
{
    $droppedOrDestroyed = 'quantity_' . ($dropped == true ? 'dropped' : 'destroyed');

    $dValue = 0;
    foreach ($items as $item) {
        $qty = ((int) @$item[$droppedOrDestroyed]);
        if ($qty > 0) $dValue += processItems($killID, [$item], $dttm);
    }
    return $dValue;
}

function getTotalDroppableValue($killID, $items, $dttm, $isCargo = false)
{
    if ($killID < 21112472) {
        return 0;
    }

    $totalDroppableValue = 0;
    foreach ($items as $item) {
        $flagLocation = Info::getFlagLocation((int) @$item['flag']);
        if ($flagLocation == 2663 || $flagLocation == 3772 || $flagLocation == 89) {
            continue;
        }

        $totalDroppableValue += getItemValue($killID, $item, $dttm, $isCargo);

        if (@is_array($item['items'])) {
            $totalDroppableValue += getTotalDroppableValue($killID, $item['items'], $dttm, true);
        }
    }

    return $totalDroppableValue;
}

function getItemValue($killID, $item, $dttm, $isCargo = false)
{
    $typeID = (int) $item['item_type_id'];
    if ($typeID == 0) return 0;
    $flag = (int) @$item['flag'];

    if ($typeID == 33329 && $flag == 89) $price = 0.01;
    else if ($flag == 179) $price = 0.01;
    else $price = Price::getItemPrice($typeID, $dttm);

    if ($killID < 21112472 && $isCargo) {
        $itemName = Info::getInfoField("typeID", $typeID, "name");
        if ($itemName == null) $itemName = "TypeID $typeID";
        if (strpos($itemName, 'Blueprint') !== false) $item['singleton'] = 2;
    }
    if (@$item['singleton'] == 2) {
        $price = 0.01;
    }

    return $price * (@$item['quantity_dropped'] + @$item['quantity_destroyed']);
}

function processItems($killID, $items, $dttm, $isCargo = false, $parentFlag = 0)
{
    $totalCost = 0;
    foreach ($items as $item) {
        $totalCost += processItem($killID, $item, $dttm, $isCargo, $parentFlag);
        if (@is_array($item['items'])) {
            $itemContainerFlag = $item['flag'];
            $totalCost += processItems($killID, $item['items'], $dttm, true, $itemContainerFlag);
        }
    }

    return $totalCost;
}

function processItem($killID, $item, $dttm, $isCargo = false, $parentContainerFlag = -1)
{
    global $mdb;

    $typeID = (int) $item['item_type_id'];

    if ($typeID == 33329 && $item['flag'] == 89) $price = 0.01; // Golden pod implant can't be destroyed
    else if ($item['flag'] == 179) $price = 0.01; // Ships in frigate bay have no real value for killmail
    else $price = Price::getItemPrice($typeID, $dttm);

    if ($killID < 21112472 && $isCargo) {
        $itemName = Info::getInfoField("typeID", $typeID, "name");
        if ($itemName == null) $itemName = "TypeID $typeID";
        if (strpos($itemName, 'Blueprint') !== false) $item['singleton'] = 2;
    }
    if ($item['singleton'] == 2) {
        $price = 0.01;
    }

    trackItem($typeID, (int) @$item['quantity_dropped'], (int) @$item['quantity_destroyed'], $price, $dttm, $item['flag']);

    return $price * (@$item['quantity_dropped'] + @$item['quantity_destroyed']);
}

function trackItem($typeID, $dropped, $destroyed, $price, $dttm, $flag)
{
    global $redis, $dateToday, $dateYesterday;
    $dttm = substr($dttm, 0, 10);

    switch ($typeID) {
        case 40520:
        case 44992:
            $d = new RedisTtlCounter("ttlc:item:$typeID:dropped", 86400 * 7);
            $l = new RedisTtlCounter("ttlc:item:$typeID:destroyed", 86400 * 7);
            trackItemLoop($d, $dropped);
            trackItemLoop($l, $destroyed);
            break;
    }
    if ($flag != 2663 && $flag != 3772 && $flag != 89) {
        if ($dttm == $dateToday || $dttm == $dateYesterday) {
            $redis->incrBy("zkb:loot:green:$dttm", round($price * $dropped));
            $redis->incrBy("zkb:loot:red:$dttm", round($price * $destroyed));
        }
    }
}

function trackItemLoop($ttlc, $j)
{
    for ($i = 0; $i < $j; $i++) {
        $ttlc->add(uniqid("", true));
    }
}

function isAwox($row, $affiliation = 'corporationID')
{
    $victim = $row['involved'][0];
    $vGroupID = $row['vGroupID'];
    if ($vGroupID == 237 || $vGroupID == 29) {
        return false;
    }
    if (isset($victim[$affiliation]) && $vGroupID != 29) {
        $victimAffiliationID = $victim[$affiliation];
        if ($victimAffiliationID > 0) {
            foreach ($row['involved'] as $key => $involved) {
                if ($key == 0) {
                    continue;
                }
                if (!isset($involved['finalBlow'])) {
                    continue;
                }
                if ($involved['finalBlow'] != true) {
                    continue;
                }

                if (!isset($involved[$affiliation])) {
                    continue;
                }
                $attackerAffiliationID = $involved[$affiliation];
                if ($attackerAffiliationID == 0) {
                    continue;
                }
                if (($involved['corporationID'] ?? 0) <= 1999999) {
                    continue;
                }
                if ($victimAffiliationID == $attackerAffiliationID) {
                    return true;
                }
            }
        }
    }

    return false;
}

function isSolo($killmail)
{
    // Rookie ships, shuttles, and capsules are not considered as solo
    $victimGroupID = $killmail['vGroupID'];
    if (in_array($victimGroupID, [29, 31, 237])) {
        return false;
    }

    // Only ships can be solo'ed
    $categoryID = Info::getInfoField('groupID', $victimGroupID, 'categoryID');
    if ($categoryID != 6) {
        return false;
    }

    $numPlayers = 0;
    $involved = $killmail['involved'];
    array_shift($involved);
    foreach ($involved as $attacker) {
        if (@$attacker['characterID'] > 3999999) {
            ++$numPlayers;
        }
        if ($numPlayers > 1) {
            return false;
        }
        $shipTypeID = @$attacker['shipTypeID'];
        $groupID = Info::getInfoField('shipTypeID', $shipTypeID, 'groupID');
        $catID = Info::getInfoField('groupID', $groupID, 'categoryID');
        if ($catID == 65) return false; // If a citadel is on the killmail, its not solo
    }
    // Ensure that at least 1 player is on the kill so as not to count losses against NPC's
    return $numPlayers == 1;
}

function isNPC(&$killmail)
{
    $involved = $killmail['involved'];
    $victim = array_shift($involved);
    if (!isset($victim['characterID']) && $victim['corporationID'] > 1 && $victim['corporationID'] < 1999999) return true;

    foreach ($involved as $attacker) {
        if (@$attacker['characterID'] > 3999999) {
            return false;
        }
        if (@$attacker['corporationID'] > 1999999) {
            return false;
        }
    }

    return true;
}

// https://forums.eveonline.com/default.aspx?g=posts&m=4900335#post4900335 (now dead)
// https://web.archive.org/web/20250212235351/https://forums-archive.eveonline.com/message/4900335/#post4900335
function getPadHash($killmail)
{
    global $mdb;

    if ($killmail['npc'] == true) return;

    $victim = array_shift($killmail['involved']);
    $victimID = (int) @$victim['characterID'] == 0 ? 'None' : $victim['characterID'];
    if ($victimID == 0) return;
    $shipTypeID = (int) $victim['shipTypeID'];
    if ($shipTypeID == 0) return;
    $groupID = (int) Info::getInfoField('groupID', $victim['groupID'], 'groupID');
    $categoryID = (int) Info::getInfoField('groupID', $victim['groupID'], 'categoryID');
    if ($categoryID != 6) return; // Only ships, ignore POS modules, etc.
    if ($victimID == "None") return "unpiloted";

    if ($groupID == 31) { // Shuttles
        $dttm = $killmail['dttm']->toDateTime()->getTimestamp();
        $dttm = $dttm - ($dttm % 3600);
        $locationID = isset($killmail['locationID']) ? $killmail['locationID'] : $killmail['system']['solarSystemID'];

        return "$victimID:$groupID:$locationID:$dttm";
    }

    $attackers = $killmail['involved'];
    while ($next = array_shift($attackers)) {
        if (@$next['finalBlow'] == false) continue;
        $attacker = $next;
        break;
    }
    if ($attacker == null) $attacker = $attackers[0];
    $attackerID = (int) @$attacker['characterID'];

    $dttm = $killmail['dttm']->toDateTime()->getTimestamp();
    $dttm = $dttm - ($dttm % 900);

    return "$victimID:$attackerID:$shipTypeID:$dttm";
}

// Determining if a ship is a Capital Ship by the definition of the game's market data,
// and if that ship falls under "Capital Ships" or not.
function isCapital($typeID) {
    global $mdb, $redis;

    $key = "market:isCapital:$typeID";
    $is = $redis->get($key);
    if ($is !== false) return (bool) $is;

    $mGroupID = Info::getInfoField("typeID", $typeID, "market_group_id");
    do {
        $mGroup = Info::getInfo("marketGroupID", $mGroupID);
        $mGroupID = (int) @$mGroup['parent_group_id'];
        if ($mGroupID == 1381 || $mGroupID == 2288) $is = true;
    } while ($is == false && $mGroupID > 0);

    $redis->setex($key, 86400, "$is");
    return $is;
}

function getGeneralTZ($unix_timestamp) {
    $hour = (int) gmdate('H', $unix_timestamp);

    switch (true) {
        case ($hour >= 8 && $hour < 14):
            return 'tz:au';
        case ($hour >= 14 && $hour < 17):
            return 'tz:ru';
        case ($hour >= 17 && $hour < 22):
            return 'tz:eu';
        case ($hour >= 4 && $hour < 8):
            return 'tz:usw';
            //case ($hour >= 22 || $hour < 4):
        default:
            return 'tz:use';
    }
}

/**
 * Check for faction warfare IDs on the killmail,
 * if two warring factions are present, return the faction of the victim.
 */
function fwFaction($kill) {	
    $involved = $kill['involved'];
    $factions = [];
    foreach ($involved as $attacker) {
        if (isset($attacker['factionID']) == false) continue;
        $attackerFactionID = (int) $attacker['factionID'];
        $factions[$attackerFactionID] = true;
    }
    // Caldari and Gallente?
    if (isset($factions[500001]) && isset($factions[500004])) {
        $victim = $kill['involved'][0];
        $victimFactionID = (int) @$victim['factionID'];
        if ($victimFactionID == 500001) return "fw:gallente"; // Gallente won the fight
        if ($victimFactionID == 500004) return "fw:caldari"; // Caldari won the fight
        return null;
    }
    // Amarr and Minmatar?
    if (isset($factions[500003]) && isset($factions[500002])) {
        $victim = $kill['involved'][0];
        $victimFactionID = (int) @$victim['factionID'];
        if ($victimFactionID == 500003) return "fw:minmatar"; // Minmatar won the fight
        if ($victimFactionID == 500002) return "fw:amarr"; // Amarr won the fight
        return null;
    }
    return null;
}
