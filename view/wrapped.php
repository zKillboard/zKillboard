<?php

if (time() >= strtotime('2027-01-15 00:00 UTC')) return $response->withStatus(410);

$key = "zkb:wrapped:2026:$userID";
$data = $kvc->get($key, null, true);
if ($data !== null) {
    global $cookie_secret;
    $data['wrapID'] = $userID;
    $data['shareToken'] = hash_hmac('sha256', $key, $cookie_secret);
    return $container->get('view')->render($response, 'wrapped.pug', $data);
}

if ($redis->get("$key:failed")) {
    return $container->get('view')->render($response->withStatus(503)->withHeader('Retry-After', '30'), 'wrapped.pug', ['failed' => true]);
}

if ($redis->set("$key:pending", '1', ['nx', 'ex' => 600])) {
    try {
        $queue = new MongoQueue($mdb, 'queueWrapped', false, false);
        $queue->push($userID);
    } catch (Throwable $e) {
        $redis->del("$key:pending");
        throw $e;
    }
}

return $container->get('view')->render($response->withStatus(202)->withHeader('Refresh', '3'), 'wrapped.pug', ['showAds' => false]);
