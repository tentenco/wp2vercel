<?php

declare(strict_types=1);

$query = [];
parse_str((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);
$body = (string) file_get_contents('php://input');

http_response_code((int) ($query['status'] ?? 200));
header('Content-Type: application/json');
header('X-Echo: one');
header('X-Echo: two', false);
if (isset($query['retry'])) {
    header('Retry-After: ' . $query['retry']);
}
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'length' => strlen($body),
    'sha1' => sha1($body),
    'digest' => $_SERVER['HTTP_X_VERCEL_DIGEST'] ?? '',
    'agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
]);
