<?php

declare(strict_types=1);

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$payload = file_get_contents('php://input');
file_put_contents((string) getenv('TEXT_TEST_CAPTURE'), json_encode([
    'path' => $path,
    'body' => json_decode((string) $payload, true),
    'headers' => getallheaders(),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
header('Content-Type: application/json');
header('X-Request-ID: test-request');
$text = '{"flagged":false,"categories":[],"reason":"内容正常"}';
if ($path === '/v1/chat/completions') {
    echo json_encode(['id' => 'chat-test', 'choices' => [
        ['message' => ['content' => $text]],
    ]]);
} elseif ($path === '/v1/responses') {
    echo json_encode(['id' => 'responses-test', 'output' => [
        ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]],
    ]]);
} elseif ($path === '/v1/messages') {
    echo json_encode(['id' => 'anthropic-test', 'content' => [
        ['type' => 'text', 'text' => $text],
    ]]);
} elseif (str_starts_with((string) $path, '/v1beta/models/')) {
    echo json_encode(['candidates' => [
        ['content' => ['parts' => [['text' => $text]]]],
    ]]);
} else {
    http_response_code(404);
    echo '{}';
}
