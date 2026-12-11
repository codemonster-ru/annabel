<?php

switch ($_SERVER['REQUEST_URI']) {
    case '/redirect':
        header('Location: /direct', true, 302);
        header('X-Test-Value: one');
        header('X-Test-Value: two', false);
        echo 'Continue at the new location.';
        break;
    case '/direct':
        header('X-Test-Direct: reached');
        echo 'Direct response.';
        break;
    default:
        http_response_code(404);
        echo 'Missing page.';
}
