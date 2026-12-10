<?php

require_once __DIR__ . '/../init.php';

// Skip scheduled runs before loading criteria; manual audits and rerolls bypass the schedule.
$audit = in_array('--audit', $argv, true);
$reroll = in_array('--reroll', $argv, true);
$key = 'zkb:dailyHighlights:done:' . date('Ymd');
if (!$audit && !$reroll && (date('Hi') < 1100 || $kvc->get($key) == 'true')) return;

/**
 * Daily highlight rules and their two workers: daily publication and audit.
 * Both use the same evaluator. Mongo source data and cached prices supply facts;
 * absent valuations or history suppress claims instead of inventing zero values.
 * Entry point: cron/9.dailyHighlights.php; --audit builds a report without publishing.
 * All dates are UTC. Only yesterday supplies candidates; earlier days supply history.
 * The daily cron runs once at or after 11:00 UTC; publishDailyHighlights() publishes JSON to the single KV key
 * zkb:highlightKills, retained for three days or until replaced. view/index.php only reads that key.
 * Audit access is restricted at /account/highlights/verify/.
 * --audit scans in memory and prints the restricted report URL. Its completed
 * JSON report is stored under zkb:highlightAudit with a 24-hour TTL.
 * Manual reroll: pass --reroll to rebuild yesterday through the daily cron while
 * holding cron/locks/9.dailyHighlights.php.lock.
 * When changing a rule, update its entry below and its condition in evaluateHighlightCriteria().
 */
// Stable IDs are shared by stored selections and audit anchors; 71 was removed.
$criteria = [
    1 => ['name' => 'Golden Frigate', 'rule' => 'a non-rookie T1 frigate loss worth at least 1 billion ISK.'],
    2 => ['name' => 'Golden Destroyer', 'rule' => 'a T1 destroyer loss worth at least 1 billion ISK.'],
    3 => ['name' => 'Golden Cruiser', 'rule' => 'a T1 cruiser loss worth at least 3 billion ISK.'],
    4 => ['name' => 'Golden Battlecruiser', 'rule' => 'a T1 battlecruiser loss worth at least 5 billion ISK.'],
    5 => ['name' => 'Ten Billion ISK Pod', 'rule' => 'a capsule loss with at least 10 billion ISK in implants.'],
    6 => ['name' => 'Pocket Fortune', 'rule' => 'a shuttle carrying at least 500 million ISK in cargo.'],
    7 => ['name' => 'Rookie Treasure', 'rule' => 'a corvette carrying at least 100 million ISK in cargo.'],
    8 => ['name' => 'Precious Freight', 'rule' => 'a T1 industrial carrying at least 5 billion ISK in cargo.'],
    9 => ['name' => 'Cargo Eclipses the Hull', 'rule' => 'cargo worth at least 100 times the hull value, with at least 100 million ISK in cargo.'],
    10 => ['name' => 'One Very Expensive Module', 'rule' => 'one fitted module worth at least five times the hull value, with the hull worth at least 100 million ISK.'],
    11 => ['name' => 'Loot Fairy Smiles', 'rule' => 'at least 90% of eligible item value dropped, from at least 1 billion ISK of eligible items.'],
    12 => ['name' => 'Loot Fairy Says NO', 'rule' => 'at most 10% of eligible item value dropped, from at least 1 billion ISK of eligible items.'],
    13 => ['name' => 'Jackpot Drop', 'rule' => 'a single dropped item worth at least 1 billion ISK per unit.'],
    14 => ['name' => 'Jackpot Destroyed', 'rule' => 'a single destroyed item worth at least 1 billion ISK per unit, excluding capsule victims.'],
    15 => ['name' => 'Officer Down', 'rule' => 'at least one officer module fitted on the victim.'],
    16 => ['name' => 'Officer Delivery', 'rule' => 'at least one officer module in cargo.'],
    17 => ['name' => 'Blueprint Briefcase', 'rule' => 'at least 100 distinct blueprint types in cargo; do not assume they are originals.'],
    18 => ['name' => 'SKIN Collection', 'rule' => 'at least 10 distinct SKIN item types in cargo.'],
    19 => ['name' => 'A Million Rounds', 'rule' => 'at least 1 million units of ammunition in cargo.'],
    20 => ['name' => 'Fleet in a Box', 'rule' => 'at least 10 ships recorded in cargo or a ship maintenance bay.'],
    21 => ['name' => 'Frigate versus Battleship', 'rule' => 'a solo battleship loss to a frigate-class attacker.'],
    22 => ['name' => 'Destroyer versus Battleship', 'rule' => 'a solo battleship loss to a destroyer-class attacker.'],
    23 => ['name' => 'Industrial Solo', 'rule' => 'a solo kill credited to an industrial-class attacker ship, excluding capsule victims.'],
    24 => ['name' => 'Mining Ship Solo', 'rule' => 'a solo kill credited to a mining barge or exhumer, excluding capsule victims.'],
    25 => ['name' => 'Rookie Solo', 'rule' => 'a solo kill credited to a corvette, excluding capsule and corvette victims.'],
    26 => ['name' => 'Mirror Match', 'rule' => 'a solo kill where attacker and victim flew the same hull type, excluding capsules and corvettes.'],
    27 => ['name' => 'Frigate Swarm', 'rule' => 'a battleship loss with at least five player attackers, all in frigate-class ships.'],
    28 => ['name' => 'Overkill', 'rule' => 'a frigate or destroyer victim with at least 50 player attackers.'],
    29 => ['name' => 'Everyone Brought the Same Ship', 'rule' => 'at least 10 player attackers, all in the same hull type.'],
    30 => ['name' => 'Every Ship Different', 'rule' => 'at least 10 player attackers, each in a different hull type.'],
    31 => ['name' => 'Mixed Turrets', 'rule' => 'at least one fitted energy turret, hybrid turret, and projectile turret.'],
    32 => ['name' => 'Mixed Turret Sizes', 'rule' => 'fitted small, medium, and large turrets on the same ship.'],
    33 => ['name' => 'Double Propulsion', 'rule' => 'both an afterburner and a microwarpdrive fitted.'],
    34 => ['name' => 'Triple Propulsion', 'rule' => 'an afterburner, microwarpdrive, and micro jump drive fitted.'],
    35 => ['name' => 'Two Kinds of Repair', 'rule' => 'both a local shield booster and local armor repairer fitted.'],
    36 => ['name' => 'Hull Repair Enthusiast', 'rule' => 'at least two local hull repairers fitted.'],
    37 => ['name' => 'Rainbow ECM', 'rule' => 'all four racial ECM jammer types fitted; excludes Falcon, Rook, Kitsune, Scorpion, Blackbird, Griffin, Widow, Tengu, Ibis, and Griffin Navy Issue.'],
    38 => ['name' => 'Fireworks Aboard', 'rule' => 'at least one festival launcher fitted on a non-capsule victim.'],
    39 => ['name' => 'Mining Battleship', 'rule' => 'at least one mining laser fitted on a battleship.'],
    40 => ['name' => 'Purple Extravagance', 'rule' => 'at least three officer modules fitted on one victim.'],
    41 => ['name' => 'Rare Hull of the Day', 'rule' => 'a killmail from the previous complete UTC day for a lost ship type with zero recorded losses in the preceding 90 complete days.'],
    42 => ['name' => 'There Goes the Neighborhood', 'rule' => 'a kill from the previous complete UTC day outside wormhole space in a system with no player ship kills recorded in the preceding seven complete days.'],
    43 => ['name' => 'Splintered Seclusion', 'rule' => 'a kill from the previous complete UTC day in a wormhole system with no player ship kills recorded in that system in the preceding 30 complete days; requires complete history.'],
    44 => ['name' => 'Outlier for Its Hull', 'rule' => 'a loss outside the Capsule group worth at least 5 billion ISK and at least 10 times that hull\'s preceding 30-day median loss value, with at least 100 historical samples.'],
    45 => ['name' => 'NPC Payday', 'rule' => 'an NPC-only kill worth at least 10 billion ISK, using the existing NPC classification.'],
    46 => ['name' => 'NPC Finishing Touch', 'rule' => 'an NPC final blow on a loss worth at least 10 billion ISK that also has player attackers.'],
    47 => ['name' => 'Awox', 'rule' => 'a loss worth at least 5 billion ISK where the victim and player final-blow attacker share a non-NPC corporation.'],
    48 => ['name' => 'Alliance Awox', 'rule' => 'a loss worth at least 5 billion ISK where the victim and player final-blow attacker have different corporations but share a nonzero alliance.'],
    49 => ['name' => 'Many Flags', 'rule' => 'at least 10 distinct nonzero attacker alliances on one killmail.'],
    50 => ['name' => 'Close to Midnight', 'rule' => 'a loss worth at least 1 billion ISK within 60 seconds of either UTC midnight boundary.'],
    51 => ['name' => 'Drone Dealership', 'rule' => 'at least 100 drones in cargo, excluding the drone bay.'],
    52 => ['name' => 'Implant Courier', 'rule' => 'at least 10 distinct implant types in cargo, excluding installed implants.'],
    53 => ['name' => 'Booster Buffet', 'rule' => 'at least 10 distinct consumable booster types in cargo.'],
    54 => ['name' => 'Mobile Neighborhood', 'rule' => 'at least five deployable structures in cargo.'],
    55 => ['name' => 'Fuel Shipment', 'rule' => 'at least 10,000 fuel blocks in cargo.'],
    56 => ['name' => 'Mineral Mountain', 'rule' => 'at least 100 million units of minerals in cargo.'],
    57 => ['name' => 'Salvage Yard', 'rule' => 'at least 35 distinct salvage material types in cargo.'],
    58 => ['name' => 'Spare Wardrobe', 'rule' => 'at least 20 distinct apparel types in cargo.'],
    59 => ['name' => 'Fireworks Warehouse', 'rule' => 'at least 5 distinct firework types and at least 25,000 total festival charge units in cargo.'],
    60 => ['name' => 'Everything Drawer', 'rule' => 'at least 200 distinct item types in cargo.'],
    61 => ['name' => 'Spare Tires', 'rule' => 'at least three afterburners fitted or at least three microwarpdrives fitted; mixed types do not combine toward the threshold.'],
    62 => ['name' => 'Battery Bank', 'rule' => 'every mid slot fitted with a capacitor battery, with at least four mid slots.'],
    63 => ['name' => 'Cap Injector Collection', 'rule' => 'every mid slot fitted with a capacitor booster, with at least four mid slots.'],
    64 => ['name' => 'Four Repair Crews', 'rule' => 'at least four local armor repairers fitted.'],
    65 => ['name' => 'Bulkhead Enthusiast', 'rule' => 'at least three reinforced bulkhead modules fitted.'],
    66 => ['name' => 'Tackle Enthusiast', 'rule' => 'at least two warp scramblers and two stasis webifiers fitted.'],
    67 => ['name' => 'Painted Target', 'rule' => 'at least four target painters fitted.'],
    68 => ['name' => 'Sensor Blackout', 'rule' => 'at least four remote sensor dampeners fitted.'],
    69 => ['name' => 'Smartbomb Rainbow', 'rule' => 'fitted smartbombs covering all four damage types.'],
    70 => ['name' => 'Mixed Repair Service', 'rule' => 'at least one remote shield booster, remote armor repairer, and remote hull repairer fitted.'],
    72 => ['name' => 'Salvage Ship Finish', 'rule' => 'a Noctis recorded as the final-blow ship on a non-capsule loss.'],
    73 => ['name' => 'Logi Gets the Last Word', 'rule' => 'a logistics cruiser or logistics frigate recorded as the final-blow ship on a non-capsule loss.'],
    74 => ['name' => 'Hauler Finishes a Capital', 'rule' => 'an industrial-class attacker ship delivers the final blow on a capital ship.'],
    75 => ['name' => 'Rookie Finishes a Battleship', 'rule' => 'a corvette delivers the final blow on a battleship.'],
    76 => ['name' => 'Fighter Finishes a Frigate', 'rule' => 'a fighter recorded as the final-blow weapon on a frigate-class victim.'],
    77 => ['name' => 'Small Gun, Big Wreck', 'rule' => 'a small turret is the recorded final-blow weapon on a capital ship loss.'],
    78 => ['name' => 'Civilian Finish', 'rule' => 'a module (category 7) whose name contains “Civilian” is the recorded final-blow weapon on a non-capsule, non-corvette ship loss worth at least 100 million ISK.'],
    79 => ['name' => 'Bomb Catches a Pod', 'rule' => 'a bomb is the recorded final-blow weapon on a capsule loss.'],
    80 => ['name' => 'Tiny Contribution, Final Blow', 'rule' => 'the final-blow player dealt positive damage no greater than 1% of summed recorded attacker damage on a loss worth at least 1 billion ISK.'],
    81 => ['name' => 'Evenly Matched Damage', 'rule' => 'exactly two player attackers, no NPC attackers, and each player dealt between 49% and 51% of summed recorded damage to a non-capsule victim.'],
    82 => ['name' => 'One Did the Heavy Lifting', 'rule' => 'at least 20 player attackers, with one dealing at least 95% of summed recorded attacker damage.'],
    83 => ['name' => 'Perfect Split', 'rule' => 'at least five player attackers all have the same positive recorded damage amount.'],
    84 => ['name' => 'One Point of Damage', 'rule' => 'a player attacker records exactly one point of damage on a non-capsule loss worth at least 1 billion ISK.'],
    85 => ['name' => 'Same Hull, Different Flags', 'rule' => 'at least five player attackers all fly the victim\'s hull type and represent at least three distinct nonzero alliances.'],
    86 => ['name' => 'Corporate Gathering', 'rule' => 'at least 20 distinct player attacker corporations on one killmail.'],
    87 => ['name' => 'Independent Crowd', 'rule' => 'at least 10 player attackers from at least five corporations, all with no alliance recorded.'],
    88 => ['name' => 'On the Hour', 'rule' => 'a loss worth at least 1 billion ISK timestamped exactly at minute 00, second 00 UTC.'],
    89 => ['name' => 'Mirror Clock', 'rule' => 'a loss worth at least 1 billion ISK at a UTC time whose hour, minute, and second are equal, such as 12:12:12.'],
    90 => ['name' => 'Calendar Crowd', 'rule' => 'a non-capsule loss with exactly as many distinct player attackers as the UTC day of the month, restricted to days 20 through 31.'],
    91 => ['name' => 'Immediate Rematch', 'rule' => 'the victim of an earlier solo kill scores a solo kill against that attacker within 60 minutes; feature the later kill.'],
    92 => ['name' => 'Mutual Destruction', 'rule' => 'two characters appear as player attackers on each other\'s ship losses within 60 seconds; feature the later loss.'],
    93 => ['name' => 'Pod Follows the Ship', 'rule' => 'a capsule loss worth at least 500 million ISK and at least 10 times the same character\'s preceding ship loss occurs within 60 seconds in the same system; require a positive recorded ship loss value and feature the capsule.'],
    94 => ['name' => 'Back in the Same Hull', 'rule' => 'a character loses the same non-capsule, non-corvette hull type at least three times in one day; feature the third loss.'],
    95 => ['name' => 'Tour of Wrecks', 'rule' => 'a character loses non-capsule ships in at least five distinct systems in one day; feature the loss reaching the fifth system.'],
    96 => ['name' => 'Regional Tour', 'rule' => 'a character loses non-capsule ships in at least three distinct regions in one day; feature the loss reaching the third region.'],
    97 => ['name' => 'Variety Pack', 'rule' => 'a character loses at least five different non-capsule, non-corvette hull types in one day; feature the loss reaching the fifth type.'],
    98 => ['name' => 'Matching Wrecks', 'rule' => 'at least five different characters in the same non-NPC corporation lose the same hull with identical recorded fitted module and rig type quantities within 10 minutes in one system; feature a loss reaching at least five distinct characters.'],
    99 => ['name' => 'Expensive Minute', 'rule' => 'at least three ship losses individually worth 1 billion ISK or more occur in the same system within a rolling 60-second window; feature the loss completing the first qualifying window.'],
    100 => ['name' => 'Same Hunter, New Hull', 'rule' => 'one character scores solo kills in at least three different attacker hull types in one day; feature the kill reaching the third hull type.'],
];

/**
 * Publish yesterday's selection; $reroll replaces an existing selection.
 * cron.sh owns the lock. Save summaries in dailyHighlights; cache prepared JSON
 * under zkb:highlightKills for three days or until replaced. The homepage only reads that key.
 */
function publishDailyHighlights($criteria, $reroll = false)
{
    global $mdb, $redis, $kvc;

    // cron.sh serializes this job. Manual rerolls must hold the same lock.
    $date = gmdate('Y-m-d', strtotime('yesterday UTC'));
    $collection = $mdb->getCollection('dailyHighlights');
    // Reuse the published selection unless this is an explicit reroll.
    $existing = $collection->findOne(['_id' => $date], ['projection' => ['highlights' => 1]]);
    $names = array_map(fn($criterion) => $criterion['name'], $criteria);
    if (!$existing || $reroll) {
        if ($reroll && !$existing) throw new InvalidArgumentException('Cannot reroll an unpublished day.');
        $deadline = microtime(true) + 180;
        $start = strtotime("$date UTC");
        $order = array_keys($names);
        shuffle($order);
        // Reuse the history query to count published criteria over the prior 30 days.
        $summaries = [];
        $appearances = [];
        $since = gmdate('Y-m-d', $start - 30 * 86400);
        foreach ($collection->find(['_id' => ['$gte' => gmdate('Y-m-d', $start - 90 * 86400), '$lt' => $date]], ['projection' => ['summary' => 1, 'highlights.criterion' => 1], 'maxTimeMS' => 30000]) as $row) {
            $summaries[$row['_id']] = $row['summary'];
            if ($row['_id'] < $since) continue;
            foreach ($row['highlights'] ?? [] as $highlight) {
                $criterion = $highlight['criterion'];
                $appearances[$criterion] = ($appearances[$criterion] ?? 0) + 1;
            }
        }
        // Prefer the least-shown criteria; equal counts retain the shuffled order.
        usort($order, fn($a, $b) => ($appearances[$a] ?? 0) <=> ($appearances[$b] ?? 0));
        $history = buildHighlightHistory($summaries, $date);
        unset($summaries);

        // Load local group names and the two price snapshots needed for yesterday.
        $groups = [];
        foreach ($mdb->getCollection('information')->find(['type' => 'groupID'], ['projection' => ['id' => 1, 'name' => 1], 'maxTimeMS' => 30000]) as $row) {
            $groups[$row['id']] = $row['name'];
        }
        if (!$groups) throw new RuntimeException('Daily highlights requires local static data.');
        $prices = [];
        foreach ([$date, gmdate('Y-m-d', $start - 86400)] as $day) {
            $row = $mdb->getCollection('priceSnapshots')->findOne(['date' => $day], ['projection' => ['prices' => 1], 'maxTimeMS' => 30000]);
            $prices[$day] = $row['prices'] ?? [];
        }
        // Read yesterday in time order so linked kills and daily milestones work.
        $cursor = $mdb->getCollection('killmails')->find(['dttm' => [
            '$gte' => new MongoDB\BSON\UTCDateTime($start * 1000),
            '$lt' => new MongoDB\BSON\UTCDateTime(($start + 86400) * 1000),
        ]], ['projection' => ['killID' => 1, 'dttm' => 1, 'system' => 1, 'zkb.totalValue' => 1, 'solo' => 1, 'npc' => 1], 'sort' => ['dttm' => 1, 'killID' => 1], 'limit' => 100001, 'batchSize' => 500, 'maxTimeMS' => 120000]);
        $types = $state = $candidates = $counts = $batch = [];
        $summary = ['hulls' => [], 'systems' => []];
        $total = 0;
        // Batches bound raw-mail memory and avoid one database request per killmail.
        foreach ($cursor as $row) {
            if (++$total > 100000 || microtime(true) > $deadline) throw new RuntimeException('Daily highlights exceeded its daily processing bound; nothing published.');
            $batch[$row['killID']] = $row;
            if (count($batch) < 500) continue;
            processHighlightBatch($batch, $types, $groups, $prices, $history, $state, $summary, $candidates, $counts, $names, $deadline);
            $batch = [];
        }
        if ($batch) processHighlightBatch($batch, $types, $groups, $prices, $history, $state, $summary, $candidates, $counts, $names, $deadline);
        // Randomize candidates, then choose up to six different kills and criteria.
        foreach ($candidates as &$pool) shuffle($pool);
        unset($pool);
        $highlights = [];
        $seen = [];
        // Take one unused kill per criterion, stopping when six cards have been selected.
        foreach ($order as $criterion) {
            foreach ($candidates[$criterion] ?? [] as $candidate) {
                if (isset($seen[$candidate['killID']])) continue;
                $highlights[] = $candidate + ['criterion' => $criterion];
                $seen[$candidate['killID']] = true;
                break;
            }
            if (count($highlights) == 6) break;
        }
        // Publish atomically; only an explicit reroll replaces an existing selection.
        $collection->updateOne(['_id' => $date], [($reroll ? '$set' : '$setOnInsert') => [
            'highlights' => $highlights, 'summary' => $summary, 'recordedKills' => $total, 'created' => time(),
        ]], ['upsert' => true]);
    } else {
        $highlights = $existing['highlights'];
    }

    // Prepare homepage cards and explanations; cache for three days or until replaced.
    $today = strtotime('today UTC');
    $highlights = array_filter($highlights, fn($highlight) => strtotime($highlight['killTime']) >= $today - 86400 && strtotime($highlight['killTime']) < $today);
    $highlightKills = $highlights ? Kills::getDetails(array_column($highlights, 'killID'), true) : [];
    foreach ($highlights as $highlight) {
        if (!isset($highlightKills[$highlight['killID']])) throw new RuntimeException('Daily highlights is waiting for killmail details.');
        $highlightKills[$highlight['killID']]['highlightName'] = $names[$highlight['criterion']];
        $highlightKills[$highlight['killID']]['highlightExplanation'] = formatHighlightExplanation($highlight['fact']);
    }
    $kvc->setex('zkb:highlightKills', 3 * 86400, json_encode($highlightKills));
    $redis->sadd('queueCacheTags', 'index');
    Util::out("Daily highlights: $date, " . count($highlightKills) . ' prepared highlights');
}

/**
 * Build an audit in one command, reading source killmails in batches of 500.
 * Progress stays in memory; only the completed report is stored in KV for 24h.
 * Older days supply history; only yesterday supplies displayed examples.
 */
function auditDailyHighlights($criteria)
{
    global $mdb, $kvc;

    $names = array_map(fn($criterion) => $criterion['name'], $criteria);
    // Scan yesterday and its preceding 90 complete UTC days only.
    $today = strtotime('today UTC');
    $collection = $mdb->getCollection('killmails');
    $last = $collection->findOne(['categoryID' => 6, 'dttm' => ['$gte' => new MongoDB\BSON\UTCDateTime(($today - 91 * 86400) * 1000), '$lt' => new MongoDB\BSON\UTCDateTime($today * 1000)]], ['sort' => ['dttm' => -1, 'killID' => -1], 'projection' => ['dttm' => 1, 'killID' => 1], 'maxTimeMS' => 30000]);
    if (!$last) throw new RuntimeException('No killmails available for the audit.');
    // Keep scan position, daily history and matching examples in memory.
    $progress = [
        'cutoff' => $last['dttm']->toDateTime()->getTimestamp(), 'cutoffID' => $last['killID'],
        'lastTime' => $today - 91 * 86400, 'lastID' => 0, 'date' => null, 'examined' => 0,
        'state' => [], 'summary' => ['hulls' => [], 'systems' => []],
        'summaries' => [], 'incompleteDays' => [], 'examples' => [], 'skipped' => [], 'missingPrices' => [],
    ];
    $groups = $types = [];
    foreach ($mdb->getCollection('information')->find(['type' => 'groupID'], ['projection' => ['id' => 1, 'name' => 1], 'maxTimeMS' => 30000]) as $row) {
        $groups[$row['id']] = $row['name'];
    }
    if (!$groups) throw new RuntimeException('Local static data is unavailable.');
    // Read the archive chronologically in bounded batches.
    $candidateDate = gmdate('Y-m-d', $today - 86400);
    $loadedDate = null;
    $prices = $history = [];
    while (true) {
        $rows = $collection->find([
            'categoryID' => 6,
            '$and' => [
                ['$or' => [
                    ['dttm' => ['$gt' => new MongoDB\BSON\UTCDateTime($progress['lastTime'] * 1000)]],
                    ['dttm' => new MongoDB\BSON\UTCDateTime($progress['lastTime'] * 1000), 'killID' => ['$gt' => $progress['lastID']]],
                ]],
                ['$or' => [
                    ['dttm' => ['$lt' => new MongoDB\BSON\UTCDateTime($progress['cutoff'] * 1000)]],
                    ['dttm' => new MongoDB\BSON\UTCDateTime($progress['cutoff'] * 1000), 'killID' => ['$lte' => $progress['cutoffID']]],
                ]],
            ],
        ], ['sort' => ['dttm' => 1, 'killID' => 1], 'limit' => 500, 'projection' => ['killID' => 1, 'dttm' => 1, 'system' => 1, 'zkb.totalValue' => 1, 'solo' => 1, 'npc' => 1], 'maxTimeMS' => 30000])->toArray();
        if (!$rows) break;
        // Split at UTC day boundaries: connections never cross the candidate day.
        $days = [];
        foreach ($rows as $row) $days[$row['dttm']->toDateTime()->format('Y-m-d')][$row['killID']] = $row;
        foreach ($days as $date => $batch) {
            // Finish the previous day's summary and retain only the last 90 days.
            if ($date !== $progress['date']) {
                if ($progress['date'] !== null) $progress['summaries'][$progress['date']] = $progress['summary'];
                $progress['date'] = $date;
                $progress['state'] = [];
                $progress['summary'] = ['hulls' => [], 'systems' => []];
                $oldest = gmdate('Y-m-d', strtotime($date . ' UTC') - 90 * 86400);
                foreach (array_keys($progress['summaries']) as $day) if ($day < $oldest) unset($progress['summaries'][$day]);
                foreach (array_keys($progress['incompleteDays']) as $day) if ($day < $oldest) unset($progress['incompleteDays'][$day]);
            }
            // Historical days only build summaries; prices and comparisons are needed for yesterday.
            if ($date == $candidateDate && $loadedDate !== $date) {
                $summaries = $progress['summaries'];
                // Gaps in the local archive are unknown history, not proven zero-loss days.
                foreach ($progress['incompleteDays'] as $day => $unused) unset($summaries[$day]);
                $history = buildHighlightHistory($summaries, $date);
                $prices = [];
                foreach ([$date, gmdate('Y-m-d', strtotime($date . ' UTC') - 86400)] as $priceDay) {
                    $snapshot = $mdb->getCollection('priceSnapshots')->findOne(['date' => $priceDay], ['projection' => ['prices' => 1], 'maxTimeMS' => 30000]);
                    $prices[$priceDay] = $snapshot['prices'] ?? [];
                    if (!$snapshot) $progress['missingPrices'][$priceDay] = true;
                }
                $loadedDate = $date;
            }
            // Evaluate this batch and retain the newest example for each matching rule.
            $candidates = $counts = [];
            $skippedBefore = array_sum($progress['skipped']);
            processHighlightBatch($batch, $types, $groups, $prices, $history, $progress['state'], $progress['summary'], $candidates, $counts, $names, INF, $progress['skipped']);
            if (array_sum($progress['skipped']) > $skippedBefore) $progress['incompleteDays'][$date] = true;
            foreach ($candidates as $criterion => $pool) {
                usort($pool, fn($a, $b) => strcmp($b['killTime'], $a['killTime']));
                $progress['examples'][$criterion] = reset($pool) + ['criterion' => $criterion, 'date' => $date];
            }
            $last = end($batch);
            $progress['lastTime'] = $last['dttm']->toDateTime()->getTimestamp();
            $progress['lastID'] = $last['killID'];
            $progress['examined'] += count($batch);
        }
    }
    // Save only the finished audit report; KV expires it after 24 hours.
    $report = [
        'examples' => $progress['examples'], 'examined' => $progress['examined'],
        'date' => $progress['date'], 'cutoff' => gmdate('Y-m-d H:i:s', $progress['cutoff']),
        'allFound' => count($progress['examples']) == count($names),
        'skipped' => $progress['skipped'], 'missingPriceDays' => count($progress['missingPrices']),
        'updated' => gmdate('Y-m-d H:i:s'), 'expiresAt' => time() + 86400,
    ];
    // Cache display labels, rules and explanations so the view only reads the report.
    $rules = [];
    foreach ($criteria as $id => $criterion) $rules[$id] = formatHighlightExplanation($criterion['rule']);
    foreach ($report['examples'] ?? [] as $criterion => $example) {
        $report['examples'][$criterion]['explanation'] = formatHighlightExplanation($example['fact']);
        preg_match_all('/killmails? (\d+(?:, \d+)*)/', $example['fact'], $related, PREG_SET_ORDER);
        $ids = [];
        foreach ($related as $match) foreach (explode(', ', $match[1]) as $id) if ((int) $id != $example['killID']) $ids[(int) $id] = true;
        $report['examples'][$criterion]['related'] = array_keys($ids);
    }
    $report['names'] = $names;
    $report['rules'] = $rules;
    Util::out('Highlight audit: ' . count($progress['examples']) . '/' . count($names) . ' types; ' . $progress['examined'] . ' ship kills; through ' . $progress['date'] . '; complete');
    $kvc->setex('zkb:highlightAudit', 86400, json_encode($report, JSON_THROW_ON_ERROR));
}

/**
 * Load raw mail and static types in batches, then collect summaries and candidates.
 * Input must be chronological. $state is same-day connection state; $summary holds
 * hull values and location counts. Null $skipped makes missing inputs fatal for
 * publication; the audit records omissions and excludes incomplete history days.
 */
function processHighlightBatch($batch, &$types, $groups, $prices, $history, &$state, &$summary, &$candidates, &$counts, $names, $deadline, &$skipped = null)
{
    global $mdb;
    // Fetch raw killmails together and collect every referenced ship, weapon and item type.
    $mails = $needed = [];
    foreach ($mdb->getCollection('esimails')->find(['killmail_id' => ['$in' => array_keys($batch)]], ['projection' => ['_id' => 0], 'maxTimeMS' => 30000]) as $mail) {
        $mails[$mail['killmail_id']] = $mail;
        $needed[$mail['victim']['ship_type_id']] = true;
        foreach ($mail['attackers'] as $a) foreach (['ship_type_id', 'weapon_type_id'] as $key) if (!empty($a[$key])) $needed[$a[$key]] = true;
        $stack = $mail['victim']['items'] ?? [];
        while ($stack) {
            $item = array_pop($stack);
            $needed[$item['item_type_id']] = true;
            foreach ($item['items'] ?? [] as $child) $stack[] = $child;
        }
    }
    // Missing raw mail must not silently make historical zero-loss claims true.
    if (count($mails) != count($batch) && $skipped === null) throw new RuntimeException('Daily highlights is waiting for missing raw killmails.');
    // Load uncached static types and normalize dogma attributes and ship classes.
    $needed = array_diff_key($needed, $types);
    if ($needed) {
        foreach ($needed as $id => $unused) $types[$id] = [];
        foreach ($mdb->getCollection('information')->find(['type' => 'typeID', 'id' => ['$in' => array_keys($needed)]], ['projection' => ['id' => 1, 'name' => 1, 'groupID' => 1, 'categoryID' => 1, 'dogma_attributes' => 1], 'maxTimeMS' => 30000]) as $t) {
            $g = $groups[$t['groupID'] ?? 0] ?? null;
            $t['group'] = $g;
            $t['attributes'] = array_column($t['dogma_attributes'] ?? [], 'value', 'attribute_id');
            unset($t['dogma_attributes']);
            $t['frigate'] = in_array($g, ['Frigate', 'Assault Frigate', 'Interceptor', 'Covert Ops', 'Stealth Bomber', 'Electronic Attack Ship', 'Logistics Frigate', 'Expedition Frigate']);
            $t['destroyer'] = in_array($g, ['Destroyer', 'Interdictor', 'Command Destroyer', 'Tactical Destroyer']);
            $t['industrial'] = in_array($g, ['Hauler', 'Industrial', 'Blockade Runner', 'Deep Space Transport']);
            $t['capital'] = in_array((int) ($t['groupID'] ?? 0), [30, 485, 513, 547, 659, 883, 902, 1538, 4594, 5120], true);
            $types[$t['id']] = $t;
        }
    }
    // Process in the caller's time order; publication fails on missing required data.
    foreach ($batch as $id => $kill) {
        if (microtime(true) > $deadline) throw new RuntimeException('Daily highlights timed out; nothing published.');
        if (!isset($mails[$id])) {
            $skipped['rawKillmails'] = ($skipped['rawKillmails'] ?? 0) + 1;
            continue;
        }
        $mail = $mails[$id];
        $type = (int) $mail['victim']['ship_type_id'];
        $ship = $types[$type] ?? [];
        // Without victim classification the daily historical summary is incomplete.
        if (!isset($ship['categoryID'], $ship['group'])) {
            if ($skipped === null) throw new RuntimeException("Missing victim static data: $type");
            $skipped['victimTypes'] = ($skipped['victimTypes'] ?? 0) + 1;
            continue;
        }
        // Count ship losses by hull and player ship kills by location for future history.
        if ($ship['categoryID'] == 6) {
            $summary['hulls'][$type][] = $kill['zkb']['totalValue'] ?? null;
            if (!empty($mail['victim']['character_id']) && $ship['group'] != 'Capsule') {
                $system = (int) ($kill['system']['solarSystemID'] ?? 0);
                if (!$system) {
                    if ($skipped === null) throw new RuntimeException('Missing killmail system classification.');
                    $skipped['systemMetadata'] = ($skipped['systemMetadata'] ?? 0) + 1;
                } else $summary['systems'][$system] = ($summary['systems'][$system] ?? 0) + 1;
            }
        }
        // Use the price day offset, then evaluate rules with the same-day connection state.
        $priceDate = gmdate('Y-m-d', strtotime($mail['killmail_time']) - 3601);
        $facts = evaluateHighlightCriteria($kill, $mail, $types, $prices[$priceDate] ?? [], $history, $state, time());
        foreach ($facts as $criterion => $fact) {
            $counts[$criterion] = ($counts[$criterion] ?? 0) + 1;
            // Six distinct candidates suffice: at most five can have been used earlier.
            $slot = $counts[$criterion] <= 6 ? $counts[$criterion] - 1 : random_int(0, $counts[$criterion] - 1);
            // The verification scan keeps the latest candidates; daily selection stays random.
            if ($skipped !== null) $slot = ($counts[$criterion] - 1) % 6;
            if ($slot >= 6) continue;
            $candidates[$criterion][$slot] = ['killID' => $id, 'killTime' => $mail['killmail_time'], 'name' => $names[$criterion], 'fact' => $fact, 'shipTypeID' => $type, 'shipName' => $ship['name'] ?? "Type $type"];
        }
    }
}

/**
 * Build 7/30/90-day comparisons from complete daily summaries.
 * Missing days suppress the affected comparisons; they never count as zero kills.
 */
function buildHighlightHistory($summaries, $date)
{
    $start = strtotime($date . ' UTC');
    $history = $values = [];
    $seven = $thirty = $ninety = true;
    $hulls90 = $systems30 = [];
    // Accumulate each comparison window and record gaps in daily coverage.
    for ($i = 1; $i <= 90; $i++) {
        $day = gmdate('Y-m-d', $start - $i * 86400);
        if (!isset($summaries[$day])) {
            $ninety = false;
            if ($i <= 30) $thirty = false;
            if ($i <= 7) $seven = false;
            continue;
        }
        foreach ($summaries[$day]['hulls'] ?? [] as $type => $prices) {
            $hulls90[$type] = ($hulls90[$type] ?? 0) + count($prices);
            if ($i <= 30) foreach ($prices as $price) $values[$type][] = $price;
        }
        if ($i <= 30) foreach ($summaries[$day]['systems'] ?? [] as $id => $count) $systems30[$id] = ($systems30[$id] ?? 0) + $count;
        if ($i <= 7) foreach ($summaries[$day]['systems'] ?? [] as $id => $count) $history['systems'][$id] = ($history['systems'][$id] ?? 0) + $count;
    }
    // Expose comparisons only when every day in their window is present.
    if (!$seven) unset($history['systems']);
    else $history['systems'] = $history['systems'] ?? [];
    if ($thirty) $history['systems30'] = $systems30;
    // Calculate hull medians from at least 100 known valuations over 30 days.
    if ($thirty) foreach ($values as $type => $prices) {
        $history['hulls'][$type] = count($prices);
        // Null valuations count as hull losses, but cannot enter a median.
        $prices = array_values(array_filter($prices, fn($p) => $p !== null));
        if (count($prices) < 100) continue;
        sort($prices, SORT_NUMERIC);
        $middle = intdiv(count($prices), 2);
        $history['medians'][$type] = count($prices) % 2 ? $prices[$middle] : ($prices[$middle - 1] + $prices[$middle]) / 2;
        $history['samples'][$type] = count($prices);
    }
    if ($ninety) $history['hulls90'] = $hulls90;
    return $history;
}

/**
 * Evaluate one killmail using supplied static data, prices, history and UTC clock.
 * Returns criterion ID => explanation. Requires a ship victim from yesterday.
 * Process in time/killID order and reset $state each UTC day for linked kills.
 * Criterion IDs match the titles and human-readable rules in $criteria.
 */
function evaluateHighlightCriteria($kill, $mail, $types, $prices, $history, &$state, $now)
{
    // Restrict every rule to ship victims from the previous complete UTC day.
    $facts = [];
    $v = $mail['victim'];
    $typeID = (int) $v['ship_type_id'];
    $ship = $types[$typeID] ?? [];
    if ((int) ($ship['categoryID'] ?? 0) !== 6) return [];
    $group = $ship['group'] ?? '';
    $value = (float) ($kill['zkb']['totalValue'] ?? 0);
    $isk = number_format($value, 0) . ' ISK recorded loss';
    $time = strtotime($mail['killmail_time']);
    $today = $now - $now % 86400;
    if ($time < $today - 86400 || $time >= $today) return [];
    // Extract victim identity, location and hull classifications used by the rules.
    $id = (int) $mail['killmail_id'];
    $character = (int) ($v['character_id'] ?? 0);
    $system = (int) $mail['solar_system_id'];
    $region = (int) ($kill['system']['regionID'] ?? 0);
    $pod = $group == 'Capsule';
    $rookie = $group == 'Corvette';
    $playerShip = $character > 0 && ($ship['categoryID'] ?? 0) == 6 && !$pod;
    $capital = $ship['capital'] ?? false;
    $battleship = in_array($group, ['Battleship', 'Black Ops', 'Marauder']);
    $solo = !empty($kill['solo']);
    // Deduplicate player attackers, total damage and identify the final blow.
    $players = [];
    $npc = 0;
    $damage = 0;
    $damageKnown = true;
    $final = [];
    foreach ($mail['attackers'] as $a) {
        $damageKnown = $damageKnown && isset($a['damage_done']);
        $damage += (int) ($a['damage_done'] ?? 0);
        if (!empty($a['final_blow'])) $final = $a;
        if (!empty($a['character_id'])) {
            $cid = (int) $a['character_id'];
            if (isset($players[$cid])) {
                $players[$cid]['damage_done'] += (int) ($a['damage_done'] ?? 0);
                if (($players[$cid]['ship_type_id'] ?? 0) != ($a['ship_type_id'] ?? 0)) $players[$cid]['ship_type_id'] = 0;
            } else $players[$cid] = $a;
        } else $npc++;
    }
    // Summarize player hulls, affiliations and damage for fleet composition rules.
    $n = count($players);
    $hulls = $alliances = $corporations = $amounts = [];
    $known = true;
    $allFrigates = true;
    $unaligned = true;
    foreach ($players as $a) {
        $at = $types[$a['ship_type_id'] ?? 0] ?? [];
        $known = $known && isset($at['group']);
        $allFrigates = $allFrigates && !empty($at['frigate']);
        $hulls[(int) ($a['ship_type_id'] ?? 0)] = true;
        if (!empty($a['alliance_id'])) $alliances[(int) $a['alliance_id']] = true;
        if (!empty($a['corporation_id'])) $corporations[(int) $a['corporation_id']] = true;
        $unaligned = $unaligned && empty($a['alliance_id']);
        $amounts[] = (int) ($a['damage_done'] ?? 0);
    }
    // Resolve the solo attacker's hull and the final-blow hull and weapon.
    $attacker = $n == 1 ? reset($players) : [];
    $at = $types[$attacker['ship_type_id'] ?? 0] ?? [];
    $ft = $types[$final['ship_type_id'] ?? 0] ?? [];
    $weapon = $types[$final['weapon_type_id'] ?? 0] ?? [];
    $wg = $weapon['group'] ?? '';
    $fg = $ft['group'] ?? '';
    // Initialize cargo, fitting and valuation totals; track missing prices separately.
    $fitted = $fitTypes = $cargoTypes = $cargoGroups = $cargoCategories = [];
    $turretSizes = $ecm = $smartbomb = $midModules = [];
    $cargo = $implants = $eligible = $dropped = $maxModule = 0;
    $cargoKnown = $implantKnown = $eligibleKnown = $fitKnown = true;
    $officerFit = $officerCargo = $ships = $ammunition = 0;
    $prop = ['ab' => 0, 'mwd' => 0];
    $stack = [];
    // Walk nested items, preserving whether they belong to cargo rather than the fit.
    foreach ($v['items'] ?? [] as $item) $stack[] = [$item, false];
    while ($stack) {
        [$item, $nestedCargo] = array_pop($stack);
        $tid = (int) $item['item_type_id'];
        $t = $types[$tid] ?? [];
        $g = $t['group'] ?? '';
        $cat = (int) ($t['categoryID'] ?? 0);
        $flag = (int) ($item['flag'] ?? -1);
        $qty = (int) ($item['quantity_dropped'] ?? 0) + (int) ($item['quantity_destroyed'] ?? 0);
        if ($qty <= 0) continue;
        // Use inventory flags to distinguish fitted modules, rigs, cargo and contained items.
        $fit = !$nestedCargo && $flag >= 11 && $flag <= 34;
        $rig = !$nestedCargo && $flag >= 92 && $flag <= 98;
        $inCargo = $nestedCargo || in_array($flag, [5, 133, 134, 135, 136, 137, 138, 139, 140, 141, 142, 143, 148, 149, 151, 154, 155, 177, 181, 183, 185, 186, 188]);
        foreach ($item['items'] ?? [] as $child) $stack[] = [$child, $inCargo || $flag == 90];
        // Apply nominal values for blueprint copies and special items before totaling value.
        $price = ($item['singleton'] ?? 0) == 2 ? 0.01 : ($prices[$tid] ?? null);
        if (($tid == 33329 && $flag == 89) || $flag == 179) $price = 0.01;
        $worth = ($price ?? 0) * $qty;
        // Count cargo by type, group and category, including ammunition and officer modules.
        if ($inCargo) {
            $cargo += $worth;
            $cargoKnown = $cargoKnown && $price !== null;
            $cargoTypes[$tid] = true;
            $cargoGroups[$g][$tid] = ($cargoGroups[$g][$tid] ?? 0) + $qty;
            $cargoCategories[$cat][$tid] = ($cargoCategories[$cat][$tid] ?? 0) + $qty;
            if ($cat == 8 && preg_match('/Ammo|Hybrid Charge|Projectile|Frequency Crystal|Missile|Torpedo|Rocket|Bomb|Plasma Charge|Exotic Plasma|Festival Charges|Advanced .* Charge|Advanced .* Crystal/', $g) && !in_array($g, ['Capacitor Booster Charge', 'Scanner Probe', 'Survey Probe'])) $ammunition += $qty;
            if ($cat == 7 && ($t['attributes'][1692] ?? 0) == 5) $officerCargo += $qty;
        }
        if (($inCargo || $flag == 90) && $cat == 6) $ships += $qty;
        if (!$nestedCargo && $flag == 89) {
            $implants += $worth;
            $implantKnown = $implantKnown && $price !== null;
        }
        // Rules 13–14: identify individual high-value dropped or destroyed items.
        if ($price >= 1e9 && !empty($item['quantity_dropped'])) $facts[13] = ($t['name'] ?? $tid) . ': ' . number_format($price) . ' ISK per dropped unit';
        if (!$pod && $price >= 1e9 && !empty($item['quantity_destroyed'])) $facts[14] = ($t['name'] ?? $tid) . ': ' . number_format($price) . ' ISK per destroyed unit';
        // Total loot-eligible value, excluding installed rigs, implants and other fixed slots.
        if ($nestedCargo || (!$rig && $flag != 89 && !($flag >= 125 && $flag <= 132) && $flag != 179)) {
            $eligible += $worth;
            $dropped += ($price ?? 0) * (int) ($item['quantity_dropped'] ?? 0);
            $eligibleKnown = $eligibleKnown && $price !== null;
        }
        // Record mid-slot occupancy and module quantities for fitting comparisons.
        if ($fit && $flag >= 19 && $flag <= 26 && $cat != 8) $midModules[$flag] = $cat == 7 ? $g : '';
        if (($fit || $rig) && !$cat) $fitKnown = false;
        if (($fit || $rig) && $cat == 7) $fitTypes[$tid] = ($fitTypes[$tid] ?? 0) + $qty;
        if (!$fit || $cat != 7) continue;
        // Classify fitted modules by role, size, propulsion and officer meta group.
        if ($g == 'Warp Scrambler' && stripos($t['name'] ?? '', 'Scrambler') === false) $g = 'Warp Disruptor';
        $fitted[$g] = ($fitted[$g] ?? 0) + $qty;
        $maxModule = max($maxModule, $price ?? 0);
        if (($t['attributes'][1692] ?? 0) == 5) $officerFit += $qty;
        if (in_array($g, ['Energy Weapon', 'Hybrid Weapon', 'Projectile Weapon'])) $turretSizes[(int) ($t['attributes'][128] ?? 0)] = true;
        if ($g == 'Propulsion Module' || $g == 'Afterburner') {
            if (stripos($t['name'] ?? '', 'Afterburner') !== false) $prop['ab'] += $qty;
            if (stripos($t['name'] ?? '', 'Microwarpdrive') !== false) $prop['mwd'] += $qty;
        }
        // Use dogma strengths and damage attributes to identify racial ECM and smartbomb coverage.
        if ($g == 'ECM') {
            $strengths = array_intersect_key($t['attributes'], array_flip([238, 239, 240, 241]));
            if (count($strengths) == 4 && count(array_keys($strengths, max($strengths))) == 1) $ecm[array_search(max($strengths), $strengths)] = true;
        }
        if ($g == 'Smart Bomb') foreach ([114, 116, 117, 118] as $damageType) if (($t['attributes'][$damageType] ?? 0) > 0) $smartbomb[$damageType] = true;
    }
    // Rules 1–10: expensive hulls, implants, cargo and modules relative to hull value.
    foreach ([1 => ['Frigate', 1e9], 2 => ['Destroyer', 1e9], 3 => ['Cruiser', 3e9], 4 => ['Combat Battlecruiser', 5e9]] as $criterion => [$hullGroup, $minimum]) {
        if (($group == $hullGroup || ($criterion == 4 && $group == 'Attack Battlecruiser')) && ($ship['attributes'][422] ?? 0) == 1 && $value >= $minimum) $facts[$criterion] = $isk;
    }
    if ($pod && $implantKnown && $implants >= 1e10) $facts[5] = number_format($implants) . ' ISK in implants';
    foreach ([6 => ['Shuttle', 5e8], 7 => ['Corvette', 1e8], 8 => ['Hauler', 5e9]] as $criterion => [$hullGroup, $minimum]) {
        if ($group == $hullGroup && $cargoKnown && $cargo >= $minimum && ($criterion != 8 || ($ship['attributes'][422] ?? 0) == 1)) $facts[$criterion] = number_format($cargo) . ' ISK in cargo';
    }
    $hullValue = $prices[$typeID] ?? 0;
    if ($cargoKnown && $hullValue > 0 && $cargo >= 1e8 && $cargo >= 100 * $hullValue) $facts[9] = number_format($cargo) . ' ISK cargo; ' . number_format($cargo / $hullValue, 1) . ' times the hull value';
    if ($hullValue >= 1e8 && $maxModule >= 5 * $hullValue) $facts[10] = number_format($maxModule) . ' ISK fitted module; ' . number_format($hullValue) . ' ISK hull';
    // Rules 11–12: compare dropped value with all loot-eligible value.
    if ($eligibleKnown && $eligible >= 1e9) {
        $ratio = $dropped / $eligible;
        if ($ratio >= .9) $facts[11] = number_format($ratio * 100, 1) . '% of ' . number_format($eligible) . ' ISK eligible item value dropped';
        if ($ratio <= .1) $facts[12] = number_format($ratio * 100, 1) . '% of ' . number_format($eligible) . ' ISK eligible item value dropped';
    }
    // Rules 15–20: officer modules, blueprint and SKIN collections, ammunition and carried ships.
    if ($officerFit) $facts[15] = "$officerFit officer module" . ($officerFit == 1 ? '' : 's') . " fitted";
    if ($officerCargo) $facts[16] = "$officerCargo officer module" . ($officerCargo == 1 ? '' : 's') . " in cargo";
    foreach ([17 => [9, 100], 18 => [91, 10]] as $criterion => [$cat, $minimum]) if (count($cargoCategories[$cat] ?? []) >= $minimum) $facts[$criterion] = count($cargoCategories[$cat]) . ' distinct item types in cargo';
    if ($ammunition >= 1000000) $facts[19] = number_format($ammunition) . ' ammunition units in cargo';
    if ($ships >= 10) $facts[20] = "$ships ships in cargo or a ship maintenance bay";
    // Rules 21–26: unusual solo matchups based on attacker and victim hulls.
    if ($solo && $n == 1) {
        $ag = $at['group'] ?? '';
        $line = ($at['name'] ?? 'Unknown hull') . ' recorded as the solo attacker';
        if ($battleship && !empty($at['frigate'])) $facts[21] = $line;
        if ($battleship && !empty($at['destroyer'])) $facts[22] = $line;
        if (!$pod && !empty($at['industrial'])) $facts[23] = $line;
        if (!$pod && in_array($ag, ['Mining Barge', 'Exhumer'])) $facts[24] = $line;
        if (!$pod && !$rookie && $ag == 'Corvette') $facts[25] = $line;
        if (!$pod && !$rookie && ($attacker['ship_type_id'] ?? 0) == $typeID) $facts[26] = 'Both pilots flew ' . ($ship['name'] ?? $typeID) . '; recorded solo kill';
    }
    // Rules 27–30: attacker fleet size and hull composition.
    if ($battleship && $n >= 5 && $known && $allFrigates) $facts[27] = "$n player attackers, all in frigate-class ships";
    if ((!empty($ship['frigate']) || !empty($ship['destroyer'])) && $n >= 50) $facts[28] = "$n distinct player attackers";
    if ($n >= 10 && $known && count($hulls) == 1) $facts[29] = "$n player attackers, all flying " . ($types[array_key_first($hulls)]['name'] ?? array_key_first($hulls));
    if ($n >= 10 && $known && count($hulls) == $n) $facts[30] = "$n player attackers in $n different hull types";
    // Rules 31–40 and 61–70: unusual fitted module combinations and counts.
    foreach ([31 => ['Energy Weapon', 'Hybrid Weapon', 'Projectile Weapon'], 35 => ['Shield Booster', 'Armor Repair Unit'], 70 => ['Remote Shield Booster', 'Remote Armor Repairer', 'Remote Hull Repairer']] as $criterion => $groups) {
        if (count(array_intersect($groups, array_keys($fitted))) == count($groups)) $facts[$criterion] = 'Fitted: ' . implode(', ', $groups);
    }
    if (isset($turretSizes[1], $turretSizes[2], $turretSizes[3])) $facts[32] = 'Small, medium and large turrets fitted';
    if ($prop['ab'] && $prop['mwd']) {
        $facts[33] = $prop['ab'] . ' afterburners and ' . $prop['mwd'] . ' microwarpdrives fitted';
        if (!empty($fitted['Micro Jump Drive'])) $facts[34] = $facts[33] . ', plus a micro jump drive';
    }
    foreach ([36 => ['Hull Repair Unit', 2], 40 => ['', 3], 64 => ['Armor Repair Unit', 4], 65 => ['Reinforced Bulkhead', 3], 67 => ['Target Painter', 4], 68 => ['Sensor Dampener', 4]] as $criterion => [$g, $minimum]) {
        $count = $criterion == 40 ? $officerFit : ($fitted[$g] ?? 0);
        if ($count >= $minimum) $facts[$criterion] = "$count " . ($criterion == 40 ? 'officer modules' : $g) . ' fitted';
    }
    if (count($ecm) == 4 && !in_array($ship['name'] ?? '', ['Falcon', 'Rook', 'Kitsune', 'Scorpion', 'Blackbird', 'Griffin', 'Widow', 'Tengu', 'Ibis', 'Griffin Navy Issue'], true)) $facts[37] = 'All four racial ECM jammer types fitted';
    if (!$pod && !empty($fitted['Festival Launcher'])) $facts[38] = $fitted['Festival Launcher'] . ' festival launchers fitted';
    if ($battleship && !empty($fitted['Mining Laser'])) $facts[39] = $fitted['Mining Laser'] . ' mining lasers fitted';
    if ($prop['ab'] >= 3 || $prop['mwd'] >= 3) $facts[61] = implode(' and ', array_filter([
        $prop['ab'] >= 3 ? $prop['ab'] . ' afterburners' : null,
        $prop['mwd'] >= 3 ? $prop['mwd'] . ' microwarpdrives' : null,
    ])) . ' fitted';
    $midSlots = (int) ($ship['attributes'][13] ?? 0);
    if ($midSlots >= 4 && count($midModules) == $midSlots) {
        foreach ([62 => ['Capacitor Battery', 'capacitor batteries'], 63 => ['Capacitor Booster', 'capacitor boosters']] as $criterion => [$moduleGroup, $label]) {
            if (count(array_keys($midModules, $moduleGroup, true)) == $midSlots) $facts[$criterion] = 'All ' . $midSlots . ' mid slots fitted with ' . $label;
        }
    }
    if (($fitted['Warp Scrambler'] ?? 0) >= 2 && ($fitted['Stasis Web'] ?? 0) >= 2) $facts[66] = $fitted['Warp Scrambler'] . ' warp scramblers and ' . $fitted['Stasis Web'] . ' stasis webifiers fitted';
    if (count($smartbomb) == 4) $facts[69] = 'Fitted smartbombs cover all four damage types';
    // Rules 41–44: compare this loss with complete prior hull and system history.
    if (isset($history['hulls90']) && ($history['hulls90'][$typeID] ?? 0) == 0) $facts[41] = '0 recorded hull losses in the preceding 90 complete UTC days';
    if ($system && ($system < 31000000 || $system >= 32000000) && isset($history['systems']) && empty($history['systems'][$system])) $facts[42] = 'No player ship kills recorded in this system in the preceding seven complete UTC days';
    if ($system >= 31000000 && $system < 32000000 && isset($history['systems30']) && empty($history['systems30'][$system])) $facts[43] = 'No player ship kills recorded in this wormhole system in the preceding 30 complete UTC days';
    if (!$pod && $value >= 5e9 && ($history['medians'][$typeID] ?? 0) > 0 && $value >= 10 * $history['medians'][$typeID]) $facts[44] = $isk . '; preceding 30-day median ' . number_format($history['medians'][$typeID]) . ' ISK (' . ($history['samples'][$typeID] ?? $history['hulls'][$typeID]) . ' samples)';
    // Rules 45–48: valuable NPC kills and final blows by the victim's corporation or alliance.
    if (!empty($kill['npc']) && $value >= 1e10) $facts[45] = $isk . '; existing NPC-only classification';
    if ($final && empty($final['character_id']) && $n && $value >= 1e10) $facts[46] = $isk . "; NPC final blow and $n player attackers";
    if (!empty($final['character_id'])) {
        if ($value >= 5e9 && ($v['corporation_id'] ?? 0) >= 98000000 && ($v['corporation_id'] ?? 0) == ($final['corporation_id'] ?? 0)) $facts[47] = 'Victim and final-blow player share corporation ' . $v['corporation_id'];
        if ($value >= 5e9 && !empty($v['alliance_id']) && $v['alliance_id'] == ($final['alliance_id'] ?? 0) && !empty($v['corporation_id']) && !empty($final['corporation_id']) && $v['corporation_id'] != $final['corporation_id']) $facts[48] = 'Different corporations, both in alliance ' . $v['alliance_id'];
    }
    // Rules 49–50: many attacker alliances and valuable kills near UTC midnight.
    if (count($alliances) >= 10) $facts[49] = count($alliances) . ' distinct nonzero attacker alliances';
    $second = $time % 86400;
    if ($value >= 1e9 && ($second <= 60 || $second >= 86340)) $facts[50] = $isk . '; ' . gmdate('H:i:s', $time) . ' UTC';
    // Rules 51–60: cargo collections, using distinct types or total units as each rule requires.
    foreach ([51 => ['category', 18, 100, false], 52 => ['group', 'Cyberimplant', 10, true], 53 => ['group', 'Booster', 10, true], 54 => ['category', 22, 5, false], 55 => ['group', 'Fuel Block', 10000, false], 56 => ['group', 'Mineral', 100000000, false], 57 => ['group', 'Salvaged Materials', 35, true], 58 => ['category', 30, 20, true], 59 => ['group', 'Festival Charges', 25000, false]] as $criterion => [$kind, $key, $minimum, $distinct]) {
        $items = $kind == 'category' ? ($cargoCategories[$key] ?? []) : ($cargoGroups[$key] ?? []);
        // Implant groups have individual names; dogma distinguishes implants from boosters.
        if ($criterion == 52) {
            $items = [];
            foreach ($cargoTypes as $tid => $unused) if (($types[$tid]['attributes'][331] ?? 0) > 0) $items[$tid] = 1;
        }
        $count = $distinct ? count($items) : array_sum($items);
        if ($criterion == 59) {
            if (count($items) >= 5 && $count >= $minimum) $facts[59] = number_format(count($items)) . ' distinct firework types; ' . number_format($count) . ' total units in cargo';
            continue;
        }
        if ($count >= $minimum) $facts[$criterion] = number_format($count) . ($distinct ? ' distinct types' : ' units') . ' of ' . ([51 => 'drones', 52 => 'implants', 53 => 'consumable boosters', 54 => 'deployables', 55 => 'fuel blocks', 56 => 'minerals', 57 => 'salvage materials', 58 => 'apparel', 59 => 'festival charges'][$criterion]) . ' in cargo';
    }
    if (count($cargoTypes) >= 200) $facts[60] = count($cargoTypes) . ' distinct item types in cargo';
    // Rules 72–79: unusual ships or weapons delivering the final blow.
    $finish = ($ft['name'] ?? 'Unknown hull') . ' final-blow ship; ' . ($weapon['name'] ?? 'unknown weapon') . ' recorded weapon';
    if (!$pod && ($final['ship_type_id'] ?? 0) == 2998) $facts[72] = $finish;
    if (!$pod && in_array($fg, ['Logistics', 'Logistics Frigate'])) $facts[73] = $finish;
    if ($capital && !empty($ft['industrial'])) $facts[74] = $finish;
    if ($battleship && $fg == 'Corvette') $facts[75] = $finish;
    if (!empty($ship['frigate']) && ($weapon['categoryID'] ?? 0) == 87) $facts[76] = ($weapon['name'] ?? 'Fighter') . ' delivered the final blow on ' . ($ship['name'] ?? 'a frigate');
    if ($capital && in_array($wg, ['Energy Weapon', 'Hybrid Weapon', 'Projectile Weapon']) && ($weapon['attributes'][128] ?? 0) == 1) $facts[77] = $finish;
    if (!$pod && !$rookie && $value >= 1e8 && ($weapon['categoryID'] ?? 0) == 7 && stripos($weapon['name'] ?? '', 'civilian') !== false) $facts[78] = $finish;
    if ($pod && in_array($wg, ['Bomb', 'Bomb ECM', 'Bomb Energy'])) $facts[79] = $finish;
    // Rules 80–84: unusual damage contributions among attackers.
    if ($damageKnown && !empty($final['character_id']) && $damage > 0 && ($final['damage_done'] ?? 0) > 0 && $final['damage_done'] <= .01 * $damage && $value >= 1e9) $facts[80] = $final['damage_done'] . " of $damage recorded damage; final blow; $isk";
    if ($damageKnown && !$pod && $n == 2 && !$npc && $damage > 0 && min($amounts) >= .49 * $damage && max($amounts) <= .51 * $damage) $facts[81] = implode(' and ', $amounts) . ' recorded damage; two player attackers, no NPC attackers';
    if ($damageKnown && $n >= 20 && $damage > 0 && max($amounts) >= .95 * $damage) $facts[82] = max($amounts) . " of $damage recorded damage by one of $n player attackers";
    if ($damageKnown && $n >= 5 && min($amounts) > 0 && count(array_unique($amounts)) == 1) $facts[83] = "$n player attackers each recorded " . $amounts[0] . ' damage';
    if (!$pod && $value >= 1e9 && in_array(1, $amounts, true)) $facts[84] = "A player attacker recorded exactly one damage; $isk";
    // Rules 85–87: shared hulls and attacker corporation or alliance composition.
    if ($n >= 5 && $known && count($hulls) == 1 && isset($hulls[$typeID]) && count($alliances) >= 3) $facts[85] = "$n player attackers in the victim's hull type; " . count($alliances) . ' alliances';
    if (count($corporations) >= 20) $facts[86] = count($corporations) . ' distinct player attacker corporations';
    if ($n >= 10 && count($corporations) >= 5 && $unaligned) $facts[87] = "$n player attackers from " . count($corporations) . ' corporations; none with an alliance recorded';
    // Rules 88–90: UTC clock patterns and attacker counts matching the calendar day.
    if ($value >= 1e9 && gmdate('i:s', $time) == '00:00') $facts[88] = $isk . '; ' . gmdate('H:i:s', $time) . ' UTC';
    if ($value >= 1e9 && gmdate('H', $time) == gmdate('i', $time) && gmdate('i', $time) == gmdate('s', $time)) $facts[89] = $isk . '; ' . gmdate('H:i:s', $time) . ' UTC';
    if (!$pod && (int) gmdate('j', $time) >= 20 && $n == (int) gmdate('j', $time)) $facts[90] = "$n player attackers on UTC day " . gmdate('j', $time);

    // The worker supplies timestamp/killID order, so ties and milestone kills are stable.
    // Rules 91 and 100: reversed solo matchups and a hunter's third distinct hull.
    if ($solo && $n == 1 && $character) {
        $hunter = (int) $attacker['character_id'];
        $prior = $state['solo'][$hunter][$character] ?? null;
        if ($prior && $time - $prior['time'] <= 3600) $facts[91] = 'Reversed solo matchup within ' . ($time - $prior['time']) . ' seconds; earlier killmail ' . $prior['id'];
        $state['solo'][$character][$hunter] = ['time' => $time, 'id' => $id];
        if (!empty($attacker['ship_type_id']) && isset($at['group'])) {
            $previous = count($state['hunter'][$hunter] ?? []);
            $state['hunter'][$hunter][$attacker['ship_type_id']] = true;
            if ($previous == 2 && count($state['hunter'][$hunter]) == 3) $facts[100] = "Player $hunter reached three different solo attacker hull types today";
        }
    }
    // Rule 92: find pilots appearing on each other's ship losses within a minute.
    if ($playerShip) {
        foreach ($players as $hunter => $a) {
            if ($hunter == $character) continue;
            $prior = $state['attacks'][$hunter][$character] ?? null;
            if ($prior && $time - $prior['time'] <= 60) $facts[92] = 'Both pilots appear on each other’s ship losses within ' . ($time - $prior['time']) . ' seconds; earlier killmail ' . $prior['id'];
            $state['attacks'][$character][$hunter] = ['time' => $time, 'id' => $id];
        }
    }
    // Rule 93: compare a pod loss with the same pilot's recent ship loss in this system.
    $prior = $state['ship'][$character][$system] ?? null;
    if ($pod && $character && $value >= 5e8 && $prior && $prior['value'] > 0 && $value >= 10 * $prior['value'] && $time - $prior['time'] <= 60) $facts[93] = $isk . '; at least 10 times the same pilot’s ' . number_format($prior['value']) . ' ISK ship loss ' . ($time - $prior['time']) . ' seconds earlier in this system (killmail ' . $prior['id'] . ')';
    // Rules 94–97: remember daily losses and emit the kill reaching each milestone.
    if ($playerShip) {
        $state['ship'][$character][$system] = ['time' => $time, 'id' => $id, 'value' => $value];
        if (!$rookie) {
            $state['hull'][$character][$typeID] = ($state['hull'][$character][$typeID] ?? 0) + 1;
            if ($state['hull'][$character][$typeID] == 3) $facts[94] = 'Third loss today in ' . ($ship['name'] ?? $typeID) . " for player $character";
        }
        foreach ([95 => ['system', $system, 5], 96 => ['region', $region, 3], 97 => ['type', $typeID, 5]] as $criterion => [$key, $entity, $minimum]) {
            if (!$entity || ($criterion == 97 && $rookie)) continue;
            $before = count($state['tour'][$key][$character] ?? []);
            $state['tour'][$key][$character][$entity] = true;
            if ($before == $minimum - 1 && count($state['tour'][$key][$character]) == $minimum) $facts[$criterion] = "Player $character reached $minimum distinct $key" . 's in recorded ship losses today';
        }
        // Rule 98: group matching hulls and fits by corporation and system within ten minutes.
        if (($v['corporation_id'] ?? 0) >= 98000000 && $fitKnown && $fitTypes) {
            ksort($fitTypes);
            $signature = $system . ':' . $v['corporation_id'] . ':' . $typeID . ':' . json_encode($fitTypes);
            foreach ($state['fits'][$signature] ?? [] as $other => $prior) {
                if ($time - $prior['time'] > 600) unset($state['fits'][$signature][$other]);
            }
            unset($state['fits'][$signature][$character]);
            $state['fits'][$signature][$character] = ['time' => $time, 'id' => $id];
            // The latest five distinct pilots suffice to prove a qualifying group.
            if (count($state['fits'][$signature]) > 5) unset($state['fits'][$signature][array_key_first($state['fits'][$signature])]);
            if (count($state['fits'][$signature]) >= 5) $facts[98] = 'At least 5 distinct characters from the same corporation lost the same hull with matching fitted module and rig quantities in this system within 10 minutes; killmails ' . implode(', ', array_column($state['fits'][$signature], 'id'));
        }
    }
    // Rule 99: emit the first rolling minute with three expensive ship losses per system.
    if (($ship['categoryID'] ?? 0) == 6 && !$pod && $value >= 1e9 && empty($state['minuteDone'][$system])) {
        $state['minute'][$system][] = ['time' => $time, 'id' => $id];
        $state['minute'][$system] = array_values(array_filter($state['minute'][$system], fn($r) => $time - $r['time'] <= 60));
        if (count($state['minute'][$system]) >= 3) {
            $facts[99] = 'Third ship loss worth at least 1 billion ISK in this system within 60 seconds; killmails ' . implode(', ', array_column($state['minute'][$system], 'id'));
            $state['minuteDone'][$system] = true;
        }
    }
    return $facts;
}

/** Escape explanations, resolve entity names, and mark quantities for JS formatting. */
function formatHighlightExplanation($fact)
{
    $fact = str_replace('recorded implants', 'implants', $fact);
    // Match entity references and numbers after escaping text for safe HTML output.
    return preg_replace_callback(
        '/\b(?:[Pp]layer|corporation|alliance) \d+\b|\bkillmails? \d+(?:, \d+)*|\b\d{2}:\d{2}:\d{2}\b|(?<![\pL\pN.,#&])\d+(?:,\d{3})*(?:\.\d+)?(?:%| (?:billion |million )?ISK)?(?![\pL\pN])/u',
        function ($match) {
            $text = $match[0];
            // Replace character, corporation and alliance IDs with their display names.
            if (preg_match('/^([Pp]layer|corporation|alliance) (\d+)$/', $text, $entity)) {
                $type = strtolower($entity[1]) == 'player' ? 'character' : $entity[1];
                $name = Info::getInfoField($type . 'ID', (int) $entity[2], 'name') ?: 'Unknown ' . $type;
                return htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
            }
            // Leave times and killmail IDs intact; mark quantities for the site's JS formatters.
            if (str_contains($text, ':') || str_starts_with($text, 'killmail')) return $text;
            $raw = (float) str_replace(',', '', $text);
            $format = str_contains($text, '.') ? 'format-dec1' : 'format-int-once';
            if (str_ends_with($text, 'ISK')) {
                if (str_contains($text, 'billion')) $raw *= 1000000000;
                if (str_contains($text, 'million')) $raw *= 1000000;
                $format = 'format-isk-once-i';
            } elseif (str_ends_with($text, '%')) $format = 'format-pct-once';
            return '<span data-format="' . $format . '" data-raw="' . $raw . '">' . $text . '</span>';
        },
        htmlspecialchars($fact, ENT_QUOTES, 'UTF-8')
    );
}

// Audits are manual, independent of the daily publication schedule.
if ($audit) {
    auditDailyHighlights($criteria);
    Util::out('Highlight audit: ' . rtrim($fullAddr, '/') . '/account/highlights/verify/ (expires in 24 hours)');
    return;
}

// Mark the scheduled run complete only after publication.
publishDailyHighlights($criteria, $reroll);
if (!$reroll) $kvc->setex($key, 86400, 'true');
