<?php

$stopAt = microtime(true) + 60;
require_once __DIR__ . '/../init.php';

// Populate the static store before switching any readers to it.
// cron.sh holds this script's flock; use the same lock for manual rebuilds.
$today = gmdate('Y-m-d');
$collection = $mdb->getCollection('priceSnapshots');
$dates = [];

if (isset($argv[1])) {
    $start = $argv[1];
    $end = $argv[2] ?? $start;
    foreach ([$start, $end] as $date) {
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date || $date < '2003-01-01' || $date >= $today) {
            throw new InvalidArgumentException('Expected dates between 2003-01-01 and yesterday (YYYY-MM-DD).');
        }
    }
    if ($start > $end) throw new InvalidArgumentException('Start date must not follow end date.');
    for ($day = new DateTimeImmutable($end); $day->format('Y-m-d') >= $start; $day = $day->modify('-1 day')) {
        $dates[] = $day->format('Y-m-d');
    }
} else {
    if ($kvc->get("zkb:universeSdeVersion") == null) exit();
    $published = [];
    foreach ($collection->find(['date' => ['$gte' => '2003-01-01', '$lt' => $today]], ['projection' => ['_id' => 0, 'date' => 1]]) as $row) {
        $published[$row['date']] = true;
    }
    // Finalize yesterday only after today's market-history import finishes.
    $latest = $kvc->get('tq:pricesChecked:' . gmdate('Ymd')) == 'true' ? '-1 day' : '-2 days';
    for ($day = new DateTimeImmutable($today . ' ' . $latest); $day->format('Y-m-d') >= '2003-01-01'; $day = $day->modify('-1 day')) {
        $date = $day->format('Y-m-d');
        if (isset($published[$date])) continue;
        $dates[] = $date;
    }
}

if (!$dates) exit();
$typeIDs = [];
foreach ($mdb->getCollection('prices')->find(['typeID' => ['$gt' => 0]], ['projection' => ['_id' => 0, 'typeID' => 1]]) as $row) {
    $typeIDs[(int) $row['typeID']] = true;
}
if (!$typeIDs) throw new RuntimeException('No source prices; refusing to publish prices.');
foreach ($mdb->find('information', ['type' => 'typeID', 'id' => ['$gt' => 0]], [], null, ['id' => 1]) as $type) {
    $typeIDs[(int) $type['id']] = true;
}
ksort($typeIDs, SORT_NUMERIC);

foreach ($dates as $date) {
    // Check between dates so a day's calculations and transaction finish together.
    if (microtime(true) >= $stopAt) {
        Util::out("Time budget reached; next date: $date");
        break;
    }
    $prices = [];
    foreach ($typeIDs as $typeID => $unused) {
        $price = (float) Price::getItemPrice($typeID, "$date 12:00", false, true);
        if ($price > 0.01) $prices[$typeID] = $price;
    }
    $json = json_encode((object) $prices, JSON_THROW_ON_ERROR);

    // Both lookup directions commit together; failed writes leave neither half published.
    $session = $mdb->getClient()->startSession();
    try {
        $session->startTransaction();
        $operations = [];
        foreach ($prices as $typeID => $price) {
            $operations[] = ['updateOne' => [['typeID' => $typeID], ['$set' => ["prices.$date" => $price]], ['upsert' => true]]];
            if (count($operations) >= 500) {
                $collection->bulkWrite($operations, ['ordered' => false, 'session' => $session]);
                $operations = [];
            }
        }
        if ($operations) $collection->bulkWrite($operations, ['ordered' => false, 'session' => $session]);
        $collection->updateOne(['date' => $date], ['$set' => [
            'json' => $json,
            'updated' => time(),
        ]], ['upsert' => true, 'session' => $session]);
        $session->commitTransaction();
    } catch (Throwable $ex) {
        if ($session->isInTransaction()) $session->abortTransaction();
        throw $ex;
    } finally {
        $session->endSession();
    }
    Util::out("Published static prices for $date (" . count($prices) . ' types)');
}
