<?php

declare(strict_types=1);

// One API request in a process of its own: php request.php <user id or ''> <method> <uri> <json>

use Libok\Infrastructure\Services\JwtService;
use Symfony\Component\HttpFoundation\Request;

[, $userId, $method, $uri, $json] = $argv;
$application = require dirname(__DIR__, 2) . '/config/app.php';
echo $application->handle(Request::create(
    $uri,
    $method,
    cookies: $userId === '' ? [] : ['access_token' => (new JwtService())->issueAccessToken($userId, [])],
    server: ['CONTENT_TYPE' => 'application/json'],
    content: $json,
))->getStatusCode();
