<?php

// Run with: php scratch/r2agents.php
if (PHP_SAPI !== 'cli') exit();

chdir(__DIR__ . '/..');
require_once 'init.php';

$r2 = CloudFlare::getR2Client(
    $CF_ACCOUNT_ID,
    $CF_R2_ACCESS_KEY,
    $CF_R2_SECRET_KEY
);

CloudFlare::r2upload($r2, $CF_R2_BUCKET, 'setup/r2z2/AGENTS.md', 'AGENTS.md', [
    'ContentType' => 'text/markdown; charset=utf-8'
]);
Util::out('Uploaded setup/r2z2/AGENTS.md to R2');

CloudFlare::purgeUrls($CF_ZONE_ID, $CF_API_TOKEN, ['https://r2z2.zkillboard.com/AGENTS.md']);
Util::out('Purged https://r2z2.zkillboard.com/AGENTS.md from Cloudflare cache');
