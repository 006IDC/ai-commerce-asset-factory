<?php

declare(strict_types=1);

$path = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = (string) $_SERVER['REQUEST_METHOD'];
if ($path === '/health') {
    echo 'ok';
    return;
}
if ($path === '/clip.mp4') {
    header('Content-Type: video/mp4');
    readfile(__DIR__ . '/video-fixture.mp4');
    return;
}
header('Content-Type: application/json');
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer local-video-test') {
    http_response_code(401);
    echo '{}';
    return;
}
$statePath = getenv('STUDIO_VIDEO_TEST_STATE');
$state = json_decode((string) file_get_contents($statePath), true);
if ($path === '/v1/videos' && $method === 'POST') {
    $id = 'openai-' . (count($state) + 1);
    $state[$id] = [
        'prompt' => $_POST['prompt'] ?? '', 'size' => $_POST['size'] ?? '',
        'seconds' => $_POST['seconds'] ?? '', 'model' => $_POST['model'] ?? '',
        'reference_sha256' => isset($_FILES['input_reference']) ? hash_file('sha256', $_FILES['input_reference']['tmp_name']) : '',
        'queries' => 0, 'downloaded' => false,
    ];
    file_put_contents($statePath, json_encode($state), LOCK_EX);
    echo json_encode(['id' => $id]);
    return;
}
if (preg_match('#^/v1/videos/(openai-[0-9]+)(/content)?$#', $path, $matches) && isset($state[$matches[1]])) {
    $id = $matches[1];
    if (!empty($matches[2])) {
        $state[$id]['downloaded'] = true;
        file_put_contents($statePath, json_encode($state), LOCK_EX);
        header('Content-Type: video/mp4');
        readfile(__DIR__ . '/video-fixture.mp4');
        return;
    }
    ++$state[$id]['queries'];
    file_put_contents($statePath, json_encode($state), LOCK_EX);
    echo json_encode(['id' => $id, 'status' => $state[$id]['queries'] === 1 ? 'in_progress' : 'completed']);
    return;
}
if ($path === '/v2/video_generation' && $method === 'POST') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $prompt = (string) ($body['content'][0]['text'] ?? '');
    $taskId = 'motion-' . (count($state) + 1);
    $images = array_slice($body['content'] ?? [], 1);
    $key = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
    $state[$taskId] = [
        'prompt' => $prompt, 'ratio' => $body['ratio'] ?? null, 'model' => $body['model'] ?? '',
        'roles' => array_column($images, 'role'),
        'images' => array_map(static fn (array $image): string => hash('sha256', base64_decode(explode(',', $image['image_url']['url'], 2)[1], true)), $images),
        'request_id' => $key, 'queries' => 0,
    ];
    file_put_contents($statePath, json_encode($state), LOCK_EX);
    if ($prompt === 'Unknown submission') {
        http_response_code(502);
        echo '{"error":"Mock transport lost its acknowledgement"}';
        return;
    }
    if ($prompt === 'Rejected submission') {
        http_response_code(422);
        echo '{"error":"Mock rejected before generation"}';
        return;
    }
    echo json_encode(['task_id' => $taskId]);
    return;
}
if (preg_match('#^/v2/query/video_generation/([a-z0-9-]+)$#', $path, $matches)) {
    $id = $matches[1];
    if (!isset($state[$id])) {
        http_response_code(404);
        echo '{}';
        return;
    }
    ++$state[$id]['queries'];
    file_put_contents($statePath, json_encode($state), LOCK_EX);
    $status = match (true) {
        $state[$id]['prompt'] === 'Failed video' => 'failed',
        $state[$id]['queries'] === 1 => 'running',
        default => 'succeeded',
    };
    echo json_encode(['task' => ['id' => $id, 'status' => $status, 'content' => [
        'url' => 'http://' . $_SERVER['HTTP_HOST'] . '/clip.mp4',
    ]]]);
    return;
}
http_response_code(404);
echo '{}';
