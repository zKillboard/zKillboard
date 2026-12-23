<?php

$expires = strtotime('2027-01-15 00:00 UTC');
if (time() >= $expires) exit();

require_once __DIR__ . '/../init.php';
require_once __DIR__ . '/wrapped/snapshot.php';

$queue = new MongoQueue($mdb, 'queueWrapped', false, false);
$minute = date('Hi');
while ($minute == date('Hi') && time() < $expires) {
    if ($redis->get('zkb:reinforced')) break;
    $userID = $queue->pop();
    if (!$userID) {
        // Poll the queue counter while idle. Check Mongo again at least once a minute.
        do {
            sleep(1);
        } while ($minute == date('Hi') && !$redis->get('zkb:queue:count:queueWrapped'));
        continue;
    }

    $key = "zkb:wrapped:2026:$userID";
    try {
        if ($kvc->get($key) !== null) continue;
        $data = buildWrappedSnapshot($mdb, $userID);
        $ttl = $expires - time();
        if ($ttl <= 0) break;
        $kvc->setex($key, $ttl, $data);
    } catch (Throwable $e) {
        Util::out("Wrapped failed for $userID: " . $e->getMessage());
        $redis->setex("$key:failed", 30, '1');
    } finally {
        $redis->del("$key:pending");
    }
}
