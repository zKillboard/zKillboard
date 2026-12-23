<?php

function handler($request, $response, $args, $container)
{
    global $kvc, $cookie_secret;

    $error = $response->withHeader('Cache-Control', 'public, max-age=60')
        ->withHeader('CDN-Cache-Control', 'public, max-age=60')
        ->withHeader('Cloudflare-CDN-Cache-Control', 'public, max-age=60');
    $expires = strtotime('2027-01-15 00:00 UTC');
    if (time() >= $expires) return $error->withStatus(410);

    $id = (int) $args['id'];
    $key = "zkb:wrapped:2026:$id";
    $valid = $id > 0 && hash_equals(hash_hmac('sha256', $key, $cookie_secret), $args['token']);
    $data = $valid ? $kvc->get($key, null, true) : null;
    if ($data === null) {
        return $container->get('view')->render($error->withStatus(404), 'wrapped_404.html', []);
    }

    $data['wrapID'] = $id;
    $data['wrapName'] = Info::getInfoField('characterID', $id, 'name') ?: "Pilot $id";
    $data['shareToken'] = $args['token'];
    $ttl = max(0, min(3600, $expires - time()));
    $response = $response->withHeader('X-Robots-Tag', 'noindex')
        ->withHeader('Cache-Control', "public, max-age=$ttl")
        ->withHeader('CDN-Cache-Control', "public, max-age=$ttl")
        ->withHeader('Cloudflare-CDN-Cache-Control', "public, max-age=$ttl");
    return $container->get('view')->render($response, 'wrapped.pug', $data);
}
