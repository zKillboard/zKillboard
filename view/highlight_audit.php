<?php

function handler($request, $response, $args, $container) {
    global $redis, $kvc;

    if (!User::isLoggedIn()) {
        $sessID = session_id();
        $redis->setex("forward:$sessID", 900, $request->getUri()->getPath());
        return $response->withStatus(302)->withHeader('Location', '/ccpoauth2/');
    }

    // zKillboard and Squizz Caphinator, resolved through ESI.
    if (!in_array((int) User::getUserID(), [93382481, 1633218082], true)) {
        $response->getBody()->write('Forbidden');
        return $response->withStatus(403)->withHeader('Cache-Control', 'no-store');
    }

    $report = json_decode($kvc->get('zkb:highlightAudit', 'null'), true);
    if (!$report || ($report['expiresAt'] ?? 0) <= time()) {
        $response->getBody()->write('No active highlight audit. Run cron/9.dailyHighlights.php --audit to generate a report valid for 24 hours.');
        return $response->withStatus(410)->withHeader('Cache-Control', 'no-store');
    }
    $names = $report['names'];
    $rules = $report['rules'];
    $today = strtotime('today UTC');
    foreach ($report['examples'] ?? [] as $criterion => $example) {
        $killTime = strtotime($example['killTime']);
        if ($killTime < $today - 86400 || $killTime >= $today) unset($report['examples'][$criterion]);
    }
    $report['allFound'] = count($report['examples'] ?? []) == count($names);
    return $container->get('view')->render($response->withHeader('Cache-Control', 'no-store')->withHeader('Cloudflare-CDN-Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow'), 'highlight_audit.pug', [
        'pageTitle' => 'Highlight verification', 'highlightNames' => $names, 'rules' => $rules, 'report' => $report,
        'missingOnly' => ($args['filter'] ?? '') == 'missing',
    ]);
}
