<?php

$mt = 128; $workerID = $mt; do { $mt--; $workerID = $mt; $pid = pcntl_fork(); } while ($pid > 0 && $mt > 0); if ($pid > 0) exit();

require_once '../init.php';

if (isset($cronForks[basename(__FILE__)]) && $mt > $cronForks[basename(__FILE__)]) exit();

if ($mt < 8) {
	$queue = 'queueAsearchKillsSet';
} else {
	$queue = 'queueAsearchAggregationsSet';
}

$minute = date('Hi');
while ($minute == date('Hi')) {
    $key = null;
    try {
        usleep(100000);
        if ($redis->get("zkb:reinforced") == true) break;
        if ($redis->ping() != 1) connectRedis();

		$key = $redis->spop($queue);
        if ($key == null) { sleep(1); continue; }
        if ($redis->get("$key:result") !== false) continue;

        $serial = $redis->get("$key:params");
        if ($serial == null) continue;

        if ($redis->get($key) !== "PROCESSING") {
            $redis->del("$key:params");
            continue;
        }

        $job = unserialize($serial);
        $result = AdvancedSearch::runQueuedQuery($job);

        if ($redis->ping() != 1) connectRedis();
        if (!empty($job['monthly'])) {
            $kvc->setex("$key:result", (int) ($job['cacheTime'] ?? 900), serialize($result));
            $redis->setex("$key:result", (int) ($job['cacheTime'] ?? 900), 'READY');
        } else {
            $redis->setex("$key:result", (int) ($job['cacheTime'] ?? 900), serialize($result));
        }
        $redis->del("$key:params");
        $redis->del($key);
    } catch (Exception $e) {
        if (isset($key)) {
            $redis->del($key);
            $redis->del("$key:params");
        }
        if ($e->getCode() != 50) Util::out(print_r($e, true));
    }
}
