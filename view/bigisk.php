<?php

function handler($request, $response, $args, $container) {
	global $kvc, $mdb;

	$array = json_decode($kvc->get("zkb:topKillsByShip", '[]'), true);
	$data = array('topSet' => $array);
	$update = $mdb->findDoc('keyvalues', ['key' => 'zkb:bigiskUpdated'], [], ['expiresAt' => 1]);
	$data['nextUpdate'] = isset($update['expiresAt']) ? $update['expiresAt']->toDateTime()->getTimestamp() : null;
	
	return $container->get('view')->render($response->withHeader('Cache-Tag', 'www,bigisk'), 'bigisk.pug', $data);
}
