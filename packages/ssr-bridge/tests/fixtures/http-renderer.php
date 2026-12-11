<?php

declare(strict_types=1);

$path = $_SERVER['REQUEST_URI'] ?? '';

if ($path === '/redirect/render') {
    header('Location: /redirect-target', true, 307);

    return;
}

if ($path === '/redirect-target') {
    file_put_contents(getenv('SSR_TEST_REDIRECT_MARKER') ?: throw new RuntimeException(), 'requested');

    return;
}

if ($path === '/status/render') {
    http_response_code(302);
    echo '<p>Redirect response</p>';

    return;
}

if ($path === '/render' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && json_decode(file_get_contents('php://input') ?: '', true) === [
        'component' => 'Home',
        'props' => ['name' => 'Ada'],
    ]) {
    echo '<p>Home: Ada</p>';

    return;
}

http_response_code(404);
