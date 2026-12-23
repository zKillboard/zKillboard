#!/usr/bin/php5
<?php

use cvweiss\redistools\RedisTtlCounter;
use cvweiss\redistools\RedisTimeQueue;

require_once '../init.php';

// Ensure we have db and redis access
$mdb->findDoc("killmails");
$redis->del("zkb:websockets"); // clear it on start
$redis->del("zkb:servers"); // clear it on start

$types = $mdb->getCollection("information")->distinct("type");

$hostRedis = new Redis();
$hostRedis->connect($hostname, 6379);

$redisQueues = [];
$redisQueueTypes = [];
$mongoQueueLookup = [];
$lastQueueDiscovery = 0;
$savedQueuePrefix = 'zkb:ztop:queue:';
$savedQueuePrefixLength = strlen($savedQueuePrefix);
$priorKillLog = 0;
$isMaster = null;

$deltaArray = [];
$metrics = [];
$metricIndex = 0;
$serverRows = [];
$knownRedisQueues = [
	'queueAsearchAggregationsSet',
	'queueAsearchKillsSet',
	'queueCacheTags',
	'queueCacheTagsDefer',
	'queueCacheTagsStatsTop',
	'queueCacheUrls',
	'queueCacheUrlsDefer',
	'queueDailyStatsSet',
	'queueItemIndex',
	'queueRelated',
	'queueStats',
	'queueStatsSet',
	'queueStatsUpdated',
	'queueWars',
	'zkb:sequenced_updated',
	'zkb:updatemarket',
	'zkb:updatenames'
];
$mongoBackedQueues = ['queueAPI', 'queueApiCheck', 'queueInfo', 'queuePublish', 'queueRelatedSet', 'queueSocial', 'queueStats', 'queueStatsSet', 'queueWrapped'];
foreach ($knownRedisQueues as $knownRedisQueue) $redis->sadd('queues', $knownRedisQueue);

// Reconcile Mongo queue counters once at startup so stale Redis values do not persist.
foreach ($mongoBackedQueues as $queue) {
	$queueCount = (int) $mdb->count('queues', ['queue' => $queue]);
	$redis->set("zkb:queue:count:$queue", max(0, $queueCount));
}

$lastKillCountSent = null;
$machineRequests = [];
$lastMachineRequests = 0;
$previousCpu = null;
$hour = date('H');
while ($hour == date('H')) {
	$curSecond = (int) date('s');

	// primary could change while we're running, to prevent conflicts, periodically check
	if ($isMaster == null || $curSecond % 15 == 0) $isMaster = areWeMaster();

	$metrics = [];
	$metricIndex = 0;
	$serverRows = [];

	$isHardened = $redis->ttl('zkb:isHardened');
	if ($isHardened > 0) {
		addInfo('seconds remaining in Cached/Hardened Mode', $isHardened);
		addInfo('', 0);
	}

	if (time() - $lastQueueDiscovery >= 60) {
		$lastQueueDiscovery = time();
		$currentQueueTypes = [];
		$iterator = null;
		do {
			$keys = $redis->scan($iterator, $savedQueuePrefix . '*', 1000);
			if ($keys === false) continue;
			foreach ($keys as $key) {
				$queue = substr($key, $savedQueuePrefixLength);
				if ($queue == '') continue;
				$queueType = $redis->get($key);
				if ($queueType === false) continue;
				$redisQueues[$queue] = true;
				$redisQueueTypes[$queue] = (int) $queueType;
			}
		} while ($iterator > 0);

		$queues = $redis->sMembers('queues');
		$queues = array_merge($queues, $knownRedisQueues);
		$registeredQueues = [];
		foreach ($queues as $queue) {
			if (!is_string($queue) || trim($queue) == '') continue;
			$registeredQueues[$queue] = true;
		}
		foreach ($registeredQueues as $queue => $v) {
			if ($redis->type($queue) == Redis::REDIS_NOT_FOUND && $redis->type($queue . 'Set') != Redis::REDIS_NOT_FOUND) {
				$currentQueueTypes[$queue] = Redis::REDIS_SET;
				$queues[] = $queue;
			}
		}
		$mongoQueues = $mdb->getCollection('queues')->distinct('queue');
		if (!is_array($mongoQueues)) $mongoQueues = [];
		$mongoQueueLookup = [];
		foreach ($mongoQueues as $queue) {
			if (!is_string($queue) || trim($queue) == '') continue;
			$mongoQueueLookup[$queue] = true;
			$queues[] = $queue;
		}
		foreach ($queues as $queue) {
			if (!is_string($queue) || trim($queue) == '') continue;
			$queueType = $redis->type($queue);
			if (isset($currentQueueTypes[$queue])) $queueType = $currentQueueTypes[$queue];
			if ($queueType == Redis::REDIS_NOT_FOUND && !isset($mongoQueueLookup[$queue])) continue;
			$currentQueueTypes[$queue] = $queueType;
			$isNewQueue = !isset($redisQueues[$queue]);
			$redisQueues[$queue] = true;
			$redisQueueTypes[$queue] = $queueType;
			if ($isNewQueue) $redis->setex($savedQueuePrefix . $queue, 86400, $queueType);
		}
		ksort($redisQueues, SORT_NATURAL | SORT_FLAG_CASE);
	}

	$queueMetrics = [];
	foreach ($redisQueues as $queue => $v) {
		$queueLabel = preg_replace('/^queue/i', '', $queue);
		$queueLabel = preg_replace('/^zkb:/i', '', $queueLabel);
		if ($queueLabel === '') $queueLabel = $queue;

		$queueType = $redisQueueTypes[$queue];
		if (in_array($queue, $mongoBackedQueues)) {
			$counterKey = "zkb:queue:count:$queue";
			$queueCount = $redis->get($counterKey);
			if ($queueCount === false || $queueCount === null) {
				$queueCount = $mdb->count('queues', ['queue' => $queue]);
				$redis->set($counterKey, $queueCount);
			}
			$queueCount = max(0, (int) $queueCount);
			if ($redis->type($queue) == Redis::REDIS_LIST) $queueCount += $redis->lLen($queue);
			else if ($redis->type($queue) == Redis::REDIS_SET) $queueCount += $redis->scard($queue);
		}
		else if ($queueType == Redis::REDIS_SET && $redis->type($queue) == Redis::REDIS_NOT_FOUND) $queueCount = $redis->scard($queue . 'Set');
		else if ($queueType == Redis::REDIS_SET) $queueCount = $redis->scard($queue);
		else if ($queueType == Redis::REDIS_LIST) $queueCount = $redis->lLen($queue);
		else if ($queueType == Redis::REDIS_ZSET) $queueCount = $redis->zCard($queue);
		else $queueCount = 0;

		if ($queueCount == 0 && isset($mongoQueueLookup[$queue])) {
			$queueCount = $mdb->count('queues', ['queue' => $queue]);
		}

		$queueMetrics[] = [
			'label' => $queueLabel,
			'count' => $queueCount,
			'source' => $queue
		];
	}

	usort($queueMetrics, function ($a, $b) {
		$cmp = strnatcasecmp($a['label'], $b['label']);
		if ($cmp != 0) return $cmp;
		return strnatcasecmp($a['source'], $b['source']);
	});

	foreach ($queueMetrics as $queueMetric) {
		addInfo($queueMetric['label'], $queueMetric['count']);
		if ($queueMetric['source'] == 'queueStatsSet') $kvc->setex('zkb:queueStatsSet:count', 300, $queueMetric['count']);
	}

	addInfo('', 0);

	if (((int) $redis->get("tobefetched")) > 100000) addInfo('Kills remaining to be fetched. *', $redis->get("tobefetched"));
	else addInfo('Kills remaining to be fetched.', $mdb->count("crestmails", ['processed' => false]));

	$parseQueue = new MongoQueue($mdb, 'tobeparsed', false, false);
	addInfo('Kills remaining to be parsed.', $parseQueue->count());
	$killsLastHour = new RedisTtlCounter('killsLastHour', 3600);
	$kCount = $killsLastHour->count();
	addInfo('Kills parsed last hour', $kCount);

	addInfo('Killmails delayed', $mdb->count('crestmails', ['processed' => 'delayed', 'delay' => ['$gt' => 0]]));

	if ($kCount != $lastKillCountSent || (time() % 5 == 0)) {
		$serverStatus = $redis->get('tqStatus');
		$loggedIn = $redis->get('tqCount');
	$redis->publish("public", json_encode(['action' => 'tqStatus', 'tqStatus' => $serverStatus, 'tqCount' => $loggedIn, 'kills' => $kCount]));
	$redis->setex("tqKillCount", 900, $kCount);
	$lastKillCountSent = $kCount;
}
$totalKills = $mdb->count("killmails");
$topKillID = max(1, $mdb->findField('killmails', 'killID', [], ['killID' => -1]));
addInfo('Total Kills (' . number_format(($totalKills / $topKillID) * 100, 1) . '%)', $totalKills);
addInfo('Top killID', $topKillID);
addInfo('', 0);
	$nonApiCount = $mdb->count('visitorlog', ['uri' => '/navbar/']);
	addInfo('Visitors in last 5 minutes: Page loads', $nonApiCount);
	$uniqueUsers = $mdb->getCollection('visitorlog')->distinct('ip', ['uri' => '/navbar/']);
	addInfo('Visitors in last 5 minutes: Unique', count($uniqueUsers));
	$apiCount = $mdb->count('visitorlog', ['api' => true]);
	addInfo('Requests in last 5 minutes: API', $apiCount);

	if ($isMaster) {
		if (time() - $lastMachineRequests >= 5) {
			$machineRequests = iterator_to_array($mdb->getCollection('visitorlog')->aggregate([
				['$match' => ['dttm' => ['$gte' => new MongoDB\BSON\UTCDateTime((time() - 300) * 1000)], 'machineName' => ['$exists' => true]]],
				['$group' => ['_id' => '$machineName', 'count' => ['$sum' => 1]]],
				['$sort' => ['_id' => 1]]
			]));
			$lastMachineRequests = time();
		}
		foreach ($machineRequests as $machine) {
			addInfo('Requests in last 5 minutes: ' . $machine['_id'], $machine['count']);
		}
	}

	$ws = $redis->hgetall('zkb:websockets');
	$total = 0;
	foreach ($ws as $s => $c) {
		$total += (int) $c;
	}
	addInfo('Websocket connections', $total);

	addInfo('ESI calls in last 5 minutes: Successful', Status::getStatus('esi', true), false);
	addInfo('ESI calls in last 5 minutes: Failed', Status::getStatus('esi', false), false);
	addInfo('SSO calls in last 5 minutes: Successful', Status::getStatus('sso', true), false);
	addInfo('SSO calls in last 5 minutes: Failed', Status::getStatus('sso', false), false);

	$ssoCorps = new RedisTimeQueue("zkb:ssoCorps", 3600);
	addInfo('', 0, false);
	addInfo('Character Scopes to check', (int) $redis->get('zkb:charKillmailScopesPending'), false);
	addInfo('Character Scopes', (int) $redis->get('zkb:charKillmailScopesTotal'), false);
	addInfo('Corporation Scopes to check', (int) $redis->get("zkb:corpKillmailScopesPending"), false);
	addInfo('Corporation Scopes', (int) $redis->get("zkb:corpKillmailScopesTotal"), false);

	addInfo('', 0, false);
	addInfo('access token avg request time in ms.', getRedisAvg('timer:sso', Status::getStatus('esi', true)), false);
	addInfo('killmail characters avg request time in ms.', getRedisAvg('timer:characters', 1000), false);
	addInfo('killmail corporations avg request time in ms.', getRedisAvg('timer:corporations', 500), false);

	addInfo('', 0, false);
	foreach ($types as $type) {
		addInfo("{$type}s", (int) $redis->get("zkb:unique:$type"), false);
	}

	addInfo('', 0, true);
	$sponsored = Mdb::group("sponsored", [], ['entryTime' => ['$gte' => $mdb->now(86400 * -7)]], [], 'isk', ['iskSum' => -1]);
	if ($sponsored == null) $sponsored = [['iskSum' => 0]];
	$sponsored = array_shift($sponsored);
	$sponsored = Util::formatIsk($sponsored['iskSum']);
	$balance = Util::formatIsk((float) $mdb->findField("payments", "balance", ['ref_type' => 'player_donation'], ['_id' => -1]));
	addInfo('Sponsored Killmails (inflated)', $sponsored, true, false);
	addInfo('Wallet Balance', $balance, true, false);

	addInfo('', 0);
	addInfo('Load Counter', $redis->get("zkb:load"));
	addinfo("Reinforced Mode", (int) $redis->get("zkb:reinforced"));
	addinfo("420'ed", max(0, $redis->ttl("zkb:420ed")));
	addinfo("420 Prone", (int) ($redis->get("zkb:420prone") == "true"));

	$info = $hostRedis->info('memory');
	$mem = $info['used_memory_human'];

	$stats = $mdb->getDb()->command(['dbstats' => 1])->toArray()[0];
	$dataSize = number_format(($stats['dataSize'] + $stats['indexSize']) / (1024 * 1024 * 1024), 2);
	$storageSize = number_format(($stats['storageSize'] + @$stats['indexStorageSize']) / (1024 * 1024 * 1024), 2);

	$memory = getSystemMemInfo();
	$memTotal = number_format((int) $memory['MemTotal'] / (1024 * 1024), 2);
	$memUsed = number_format(((int) $memory['MemTotal'] - (int) $memory['MemFree'] - (int) $memory['Cached']) / (1024 * 1024), 2);

	$cpuTimes = array_map('intval', array_slice(preg_split('/\s+/', trim(strtok(file_get_contents('/proc/stat'), "\n"))), 1, 8));
	$cpuTotal = array_sum($cpuTimes);
	$cpuActive = $cpuTimes[0] + $cpuTimes[2];
	$cpu = $previousCpu !== null && $cpuTotal > $previousCpu['total']
		? 100 * ($cpuActive - $previousCpu['active']) / ($cpuTotal - $previousCpu['total'])
		: null;
	$previousCpu = ['total' => $cpuTotal, 'active' => $cpuActive];
	$cpu = str_pad(is_numeric($cpu) ? number_format((float) $cpu, 1, '.', '') : 'N/A', 5, " ", STR_PAD_LEFT);
	$load = str_pad(Util::getLoad(), 5, " ", STR_PAD_LEFT);
	$memUsed = str_pad($memUsed, 5, " ", STR_PAD_LEFT);
	$memTotal = str_pad($memTotal, 5, " ", STR_PAD_LEFT);
	$storageSize = str_pad($storageSize, 5, " ", STR_PAD_LEFT);
	$dataSize = str_pad($dataSize, 5, " ", STR_PAD_LEFT);
	$line = exec('date') . " CPU: $cpu% Load: $load  Memory: ${memUsed}G/${memTotal}G  Redis: $mem  MongoDB: ${storageSize}G/${dataSize}G";

	$role = Util::getRole($hostRedis);
	$line = ($isMaster ? 'm' : 's') . substr($role, 0, 1) . " $line";
	$redis->hset("zkb:servers", $hostname, $line);
	//$redis->setex("zkb:memused", 300, $memUsed);
	if (!$isMaster) {
		sleep(1);
		continue;
	}

	$ws = $redis->hgetall('zkb:servers');
	$servers = [];
	foreach ($ws as $s => $l) {
		$servers[] = $s;
	}
	sort($servers);
	foreach ($servers as $s) {
		$l = $redis->hget('zkb:servers', $s);
		$serverRows[] = [
			'host' => $s,
			'line' => $l
		];
	}

	$payloadMetrics = $metrics;
	$esiBuckets = Status::getEsiStatus();
	$redis->publish("ztop", json_encode([
		'action' => 'ztop',
		'payload' => [
			'timestamp' => time(),
			'metrics' => $payloadMetrics,
			'servers' => $serverRows,
			'esiBuckets' => $esiBuckets
		]
	]));

	while ($curSecond == date('s')) usleep(100000);
}

function addInfo($text, $number, $left = true, $format = true)
{
	global $deltaArray, $metrics, $metricIndex;


	$prevNumber = @$deltaArray[$text];
	$delta = (float) $number - (float) $prevNumber;
	$deltaArray[$text] = $number;

	if ($delta > 0) {
		$delta = "+$delta";
	}
	$dtext = $delta == 0 ? '' : "($delta)";
	$num = $format ? number_format($number, 0) : $number;
	if ($text == '') $num = '';
	$label = "$text $dtext";
	if ($text == '') {
		$metrics[] = ['type' => 'separator', 'index' => $metricIndex++];
		return;
	}
	$metrics[] = [
		'type' => 'metric',
		'index' => $metricIndex++,
		'left' => $left,
		'text' => $text,
		'label' => $label,
		'num' => $num,
		'raw' => $number,
		'delta' => $delta
	];
}

function getSystemMemInfo()
{
	$data = explode("\n", file_get_contents('/proc/meminfo'));
	$meminfo = array();
	foreach ($data as $line) {
		if ($line == '') {
			continue;
		}
		list($key, $val) = explode(':', $line);
		$meminfo[$key] = trim($val);
	}

	return $meminfo;
}


function getLoad()
{
	$output = array();
	$result = exec('cat /proc/loadavg', $output);

	$split = explode(' ', $result);
	$load = $split[0];

	return $load;
}

function getRedisAvg($list, $maxCount)
{
	global $redis;

	while ($redis->llen($list) > $maxCount) $redis->lpop($list);
	$list = $redis->lrange($list, 0, -1);
	$sum = 0;
	$c = 0;
	foreach ($list as $l) {
		$sum += $l;
		$c++;
	}
	return ($c > 0 ? (round($sum / $c, 0)) : 0);
}

$mmongoClient = null;
$madmin = null;
function areWeMaster()
{
	global $mongoConnString, $hostname, $mmongoClient, $madmin, $env;

	if ($env == "development") return true;

	$masterHostname = null;

	if ($mmongoClient == null) $mmongoClient = new MongoDB\Client($mongoConnString, [], ['connectTimeoutMS' => 7200000, 'socketTimeoutMS' => 7200000]);
	if ($madmin == null) $madmin = $mmongoClient->selectDatabase('admin');
	
	try {
		$r = $madmin->command(['replSetGetStatus' => []])->toArray()[0];
	} catch (MongoDB\Driver\Exception\CommandException $e) {
		// Not running with replication, assume we're the master
		if ($e->getCode() == 76 || strpos($e->getMessage(), 'not running with --replSet') !== false) {
			return true;
		}
		throw $e;
	}

	// if running standalone (e.g. for testing)
	if (@$r['code'] == 76) $r['members'] = [["name" => $hostname . ':27017', 'state' => 1]];

	foreach ($r['members'] as $member) {
		$server = (split(':', $member['name']))[0];
		$state = $member['state'];
		if ($state == 1) $masterHostname = $server;
		if ($state == 1 && $server == $hostname) $isMaster = true;
	}
	return ($masterHostname == $hostname);
}
