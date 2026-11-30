<?php

declare(strict_types=1);

use app\service\AiCapability;
use app\service\NewApiClient;
use app\service\SystemSettings;
use app\service\TextInferenceGateway;
use app\service\commerce\Sub2ApiCommerceListingCopyTransport;
use think\App;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$app = (new App($root))->initialize();
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!is_resource($socket)) {
    throw new RuntimeException('Unable to reserve local mock HTTP port: ' . $error);
}
$port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$capture = tempnam(sys_get_temp_dir(), 'text-inference-capture-');
$stdout = tempnam(sys_get_temp_dir(), 'text-inference-out-');
$stderr = tempnam(sys_get_temp_dir(), 'text-inference-err-');
if ($capture === false || $stdout === false || $stderr === false) {
    throw new RuntimeException('Unable to allocate text inference mock files.');
}
$process = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root . '/public', $root . '/tests/support/text_inference_router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
    $pipes,
    $root,
    array_merge(is_array(getenv()) ? getenv() : [], ['TEXT_TEST_CAPTURE' => $capture])
);
if (!is_resource($process)) {
    throw new RuntimeException('Unable to start local text inference mock.');
}
if (is_resource($pipes[0] ?? null)) {
    fclose($pipes[0]);
}
for ($attempt = 0; $attempt < 30; $attempt++) {
    $ready = @fsockopen('127.0.0.1', $port, $connectError, $connectMessage, 0.1);
    if (is_resource($ready)) {
        fclose($ready);
        break;
    }
    usleep(100000);
}
try {
    $settings = $app->make(SystemSettings::class);
    $settings->setMany([
        'text_gateway_enabled' => '1',
        'text_gateway_base_url' => 'http://127.0.0.1:' . $port,
        'text_gateway_service_key' => 'test-only-key',
        'text_gateway_safety_text_model' => 'test-text-model',
        'text_gateway_safety_vision_model' => 'test-vision-model',
        'text_gateway_listing_copy_model' => 'test-copy-model',
    ], 1);
    $gateway = $app->make(TextInferenceGateway::class);
    $image = 'data:image/png;base64,' . base64_encode('test-image');
    $payload = ['messages' => [['role' => 'user', 'content' => [
        ['type' => 'text', 'text' => '检查图片'],
        ['type' => 'image_url', 'image_url' => ['url' => $image]],
    ]]], 'max_tokens' => 400];
    $expectedPaths = [
        'openai_chat' => '/v1/chat/completions',
        'openai_responses' => '/v1/responses',
        'anthropic_messages' => '/v1/messages',
        'gemini_generate_content' => '/v1beta/models/test-vision-model:generateContent',
    ];
    foreach ($expectedPaths as $protocol => $path) {
        $settings->setMany(['text_gateway_protocol' => $protocol], 1);
        $result = $gateway->request(AiCapability::SAFETY_VISION, $payload, 10);
        $assert(($result['ok'] ?? false) === true, "{$protocol} request failed: " . (string) ($result['message'] ?? ''));
        $assert(str_contains((string) ($result['data']['choices'][0]['message']['content'] ?? ''), 'flagged'), "{$protocol} output was not normalized.");
        $wire = json_decode((string) file_get_contents($capture), true);
        $assert(is_array($wire) && $wire['path'] === $path, "{$protocol} endpoint mismatch.");
        $body = (array) $wire['body'];
        if ($protocol === 'openai_chat') {
            $assert(($body['messages'][0]['content'][1]['image_url']['url'] ?? '') === $image, 'Chat image data URL changed.');
        } elseif ($protocol === 'openai_responses') {
            $assert(($body['input'][0]['content'][1]['type'] ?? '') === 'input_image' && ($body['store'] ?? true) === false, 'Responses image or retention shape mismatch.');
        } elseif ($protocol === 'anthropic_messages') {
            $assert(($body['messages'][0]['content'][1]['source']['media_type'] ?? '') === 'image/png' && ($body['max_tokens'] ?? 0) === 400, 'Anthropic image or token shape mismatch.');
        } else {
            $assert(($body['contents'][0]['parts'][1]['inline_data']['mime_type'] ?? '') === 'image/png', 'Gemini inline image shape mismatch.');
        }
    }
    $settings->setMany(['text_gateway_protocol' => 'openai_chat', 'text_gateway_base_url' => 'http://127.0.0.1:' . $port . '/v1'], 1);
    $versionedBase = $gateway->request(AiCapability::SAFETY_VISION, $payload, 10);
    $versionedWire = json_decode((string) file_get_contents($capture), true);
    $assert(($versionedBase['ok'] ?? false) === true && ($versionedWire['path'] ?? '') === '/v1/chat/completions', 'Versioned OpenAI base URL duplicated /v1.');
    $settings->setMany(['text_gateway_base_url' => 'http://127.0.0.1:' . $port], 1);
    $settings->setMany(['text_gateway_protocol' => 'openai_responses'], 1);
    $moderation = $app->make(NewApiClient::class)->moderateContent('普通商品描述', null, '', '');
    $assert(($moderation['ok'] ?? false) === true && ($moderation['flagged'] ?? true) === false, 'Live content safety consumer did not reach alternate text transport.');
    $copy = $app->make(Sub2ApiCommerceListingCopyTransport::class)->generate('请起草文案', 1, 'test-call');
    $assert(($copy['model'] ?? '') === 'test-copy-model' && str_contains((string) ($copy['content'] ?? ''), 'flagged'), 'Live listing-copy consumer did not reach alternate text transport.');
    $settings->setMany(['text_gateway_enabled' => '0'], 1);
    $assert(!$gateway->enabled(), 'Legacy Sub2API default was not restored.');
} finally {
    proc_terminate($process);
    proc_close($process);
    @unlink($capture);
    @unlink($stdout);
    @unlink($stderr);
}
echo "Text inference protocol contracts completed successfully.\n";
