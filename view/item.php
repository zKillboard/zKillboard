<?php

function handler($request, $response, $args, $container) {
    global $mdb, $redis, $templates;

    $id = $args['id'];
    if (!is_numeric($id)) {
        return $response->withHeader('Location', '/')->withStatus(302);
    }
    $id = (int) $id;

    $info = $mdb->findDoc('information', ['type' => 'typeID', 'id' => (int) $id, 'cacheTime' => 3600]);
    if ($info == null) {
        return $container->get('view')->render($response->withStatus(404)->withHeader('Cache-Tag', "www,error,404,item,type:$id"), '404.pug', ['message' => 'Item not found']);
    }
    
    $info['typeName'] = $info['name'];
    $info['description'] = str_replace('<br>', "\n", @$info['description']);
    $info['description'] = strip_tags(@$info['description']);
    $info['price'] = Price::getItemPrice($id, date('Ymd'));

    $doc = $mdb->findDoc('killmails', ['involved.shipTypeID' => (int) $id]);
    $hasKills = $doc !== null;

    $info['attributes'] = array();

    $snapshot = $mdb->getCollection('priceSnapshots')->findOne(
        ['typeID' => $id],
        ['projection' => ['_id' => 0, 'prices' => 1]]
    );
    $market = $mdb->findDoc('prices', ['typeID' => $id]) ?? [];
    unset($market['typeID']);
    unset($market['_id']);
    $market = ($snapshot['prices'] ?? []) + $market;
    krsort($market);
    $market = array_slice($market, 0, 30);
    $info['market'] = $market;

    $kills = $mdb->find('itemmails', ['typeID' => (int) $id], ['killID' => -1], 50);
    if ($kills == null) $kills = [];
    $victims = [];
    foreach ($kills as $row) {
        $kill = $mdb->findDoc('killmails', ['killID' => $row['killID']]);
        if ($kill && @$kill['involved']) {
            $victim = $kill['involved'][0];
            $victim['destroyed'] = $row['killID'];
            $victims[] = $victim;
        }
    }
    Info::addInfo($victims);

    $info['typeID'] = $id;
    $data = array('info' => $info, 'hasKills' => $hasKills, 'kills' => $victims);
    return $container->get('view')->render($response->withHeader('Cache-Tag', "www,item,type:$id"), 'item.pug', $data);
}
