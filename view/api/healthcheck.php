<?php

function handler($request, $response, $args, $container) {
    global $mongoConnString;

    $hostname = gethostname();
    $res = ['host' => $hostname];
    $res['systemActive'] = !file_exists('/run/systemd/shutdown/scheduled') && !file_exists('/run/nologin');

    try {
        // Port 6380 proxies to the primary; check this host's Redis on 6379.
        $redis = new Redis();
        $redis->connect('127.0.0.1', 6379, 0.5, null, 0, 0.5);
        $redis->ping();
        $res['redis'] = true;
        $res['redis-error'] = null;
    } catch (Exception $e) {
        $res['redis'] = false;
        $res['redis-error'] = iconv('UTF-8', 'UTF-8//IGNORE', $e->getMessage());
    }

    try {
        // Preserve authentication and TLS settings, but only check local MongoDB.
        $mongoHealthConnString = preg_replace('~^(mongodb://(?:[^@/]+@)?)[^/]+~', '${1}127.0.0.1:27017', $mongoConnString);
        $client = new MongoDB\Client($mongoHealthConnString, [
            'directConnection' => true,
            'connectTimeoutMS' => 500,
            'serverSelectionTimeoutMS' => 500,
            'socketTimeoutMS' => 500,
        ]);
        $r = $client->selectDatabase('zkillboard')->command(['hello' => 1])->toArray()[0];
        $res['mongo'] = true;
        $res['mongo-error'] = null;
        $res['isMongoPrimary'] = $r['isWritablePrimary'] ?? false;
    } catch (Exception $e) {
        $res['mongo'] = false;
        $res['mongo-error'] = $e->getMessage();
    }

    $response = $response->withStatus($res['mongo'] && $res['redis'] ? 200 : 503);
    $response = $response->withHeader('Access-Control-Allow-Origin', '*');
    $response = $response->withHeader('Access-Control-Allow-Methods', 'GET, POST');
    $response = $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    $response = $response->withHeader('Cache-Tag', 'www,api,healthcheck');
    $response = $response->withHeader('Cache-Control', 'public, max-age=' . (20 - (time() % 20)));
    
    $response->getBody()->write(json_encode($res));
    return $response;
}
