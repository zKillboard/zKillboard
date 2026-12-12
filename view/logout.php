<?php

function handler($request, $response, $args, $container) {
    $_SESSION = [];
    session_destroy();

    $cookieParams = session_get_cookie_params();
    unset($cookieParams['lifetime']);
    $cookieParams['expires'] = time() - 3600;
    setcookie(session_name(), '', $cookieParams);
    
    return $response->withHeader('Location', '/')->withStatus(302);
}
