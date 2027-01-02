<?php

declare(strict_types=1);

// One API request in a process of its own: php request.php <access token or ''> <method> <uri> <json> [refresh token] [two-factor challenge]

use Symfony\Component\HttpFoundation\Request;

[, $token, $method, $uri, $json] = $argv;
$application = require dirname(__DIR__, 2) . '/config/app.php';
echo $application->handle(Request::create(
    $uri,
    $method,
    cookies: array_filter(['access_token' => $token, 'refresh_token' => $argv[5] ?? '', 'two_factor' => $argv[6] ?? '']),
    server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost'],
    content: $json,
))->getStatusCode();
