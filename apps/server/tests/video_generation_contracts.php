<?php

declare(strict_types=1);

use app\service\VideoJobRequest;
use app\service\GenerationItemQueue;
use app\service\SystemSettings;
use think\App;
use think\facade\Db;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$database = (string) getenv('PHP_DB_DATABASE');
if (!is_file($database) || !str_starts_with(realpath($database), realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR)) {
    throw new RuntimeException('Run this contract with tests/run-contracts.php and its isolated database.');
}
$app = (new App($root))->initialize();
$merchantId = (int) Db::name('merchants')->where('slug', 'test-merchant')->value('id');
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$assert($merchantId > 0, 'Video test fixture is incomplete.');
$temp = dirname($database);
$gatewayState = $temp . '/video-requests.json';
file_put_contents($gatewayState, '{}');
$localOrigin = static function (): string {
    $socket = stream_socket_server('tcp://127.0.0.1:0', $number, $error);
    if (!is_resource($socket)) throw new RuntimeException('Isolated server port unavailable: ' . $error);
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    return 'http://' . $address;
};
$gatewayUrl = $localOrigin();
$appUrl = $localOrigin();
$environment = array_merge(getenv(), [
    'PHP_VIDEO_GATEWAY_ENABLED' => '1',
    'PHP_VIDEO_BASE_URL' => $gatewayUrl,
    'PHP_VIDEO_SERVICE_KEY' => 'local-video-test',
    'PHP_VIDEO_MODEL' => 'gateway/minimax-h3',
    'PHP_VIDEO_768P_CREDITS_PER_SECOND' => '2',
    'PHP_VIDEO_2K_CREDITS_PER_SECOND' => '4',
    'PHP_CONTENT_SAFETY_ENABLED' => '0',
    'PHP_SUB2API_ENABLED' => '0',
    'PHP_STORAGE_DRIVER' => 'local',
    'STUDIO_VIDEO_TEST_STATE' => $gatewayState,
    'ASSET_FACTORY_REMOTE_MEDIA_TEST_ORIGIN' => $gatewayUrl,
]);
$start = static function (array $command, string $name) use ($temp, $root, $environment) {
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $temp . '/' . $name . '.log', 'a'], 2 => ['file', $temp . '/' . $name . '.log', 'a']], $pipes, $root, $environment);
    if (!is_resource($process)) throw new RuntimeException('Unable to start isolated ' . $name);
    return $process;
};
$servers = [];
$serverArgs = static fn (string $origin): array => [PHP_BINARY, '-S', substr($origin, strlen('http://'))];
$cookieJar = $temp . '/video-session.cookies';
$request = static function (string $path, ?array $post = null, array $headers = [], bool $follow = false) use ($appUrl, $cookieJar): array {
    $curl = curl_init($appUrl . $path);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 15,
        CURLOPT_COOKIEFILE => $cookieJar, CURLOPT_COOKIEJAR => $cookieJar, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_MAXREDIRS => 3,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($post !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, array_filter($post, static fn ($field): bool => $field instanceof CURLFile)
            ? $post : http_build_query($post));
    }
    $raw = curl_exec($curl);
    if ($raw === false) throw new RuntimeException(curl_error($curl));
    $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $response = ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'headers' => substr($raw, 0, $headerSize), 'body' => substr($raw, $headerSize)];
    unset($curl);
    return $response;
};
$csrf = static function (array $response): string {
    if (!preg_match('/name="_token" value="([^"]+)"/', $response['body'], $match)) {
        throw new RuntimeException('Missing CSRF form token.');
    }
    return $match[1];
};
$worker = static function () use ($start, $temp): void {
    $process = $start([PHP_BINARY, 'think', 'jobs:work', '--once'], 'video-worker');
    $status = proc_close($process);
    $log = (string) file_get_contents($temp . '/video-worker.log');
    if ($status !== 0 || preg_match('/Fatal error|\[(?:\w+Exception|Error)\]/', $log)) {
        throw new RuntimeException('Local worker did not complete: ' . $log);
    }
};
$submit = static function (string $prompt, array $images = [], string $mode = 'reference', string $token = '', string $resolution = '768P') use ($request, $csrf): array {
    $form = [
        '_token' => $csrf($request('/workspace/video')), 'prompt' => $prompt,
        'duration' => '4', 'resolution' => $resolution, 'aspect_ratio' => '9:16',
        'reference_mode' => $mode, 'reference_count' => (string) count($images),
        'client_request_id' => $token ?: bin2hex(random_bytes(16)),
    ];
    foreach ($images as $index => $image) {
        $form['images[' . $index . ']'] = new CURLFile($image, 'image/png', 'reference-' . $index . '.png');
    }
    return $request('/workspace/video', $form);
};
$job = static fn (string $prompt): array => Db::name('generation_jobs')->where('merchant_id', $merchantId)->where('task_brief', $prompt)->find();
$processReady = static function () use ($worker): void {
    $worker();
    $worker();
};
$poll = static function (array $job) use ($worker): void {
    Db::name('generation_job_items')->where('job_id', $job['id'])->update(['next_retry_at' => null]);
    $worker();
};
$balance = static fn (): int => (int) Db::name('merchants')->where('id', $merchantId)->value('credit_balance');
$mock = static fn (): array => array_values(json_decode((string) file_get_contents($gatewayState), true));

try {
    $servers[] = $start([...$serverArgs($gatewayUrl), 'tests/support/video_gateway_mock.php'], 'video-gateway');
    $servers[] = $start([...$serverArgs($appUrl), '-t', 'public', 'public/router.php'], 'video-studio');
    foreach ([$gatewayUrl . '/health', $appUrl . '/login'] as $probe) {
        for ($attempt = 0; $attempt < 50 && @file_get_contents($probe) === false; $attempt++) usleep(100000);
        $assert($attempt < 50, 'Local server failed to start.');
    }
    $assert($request('/workspace/video')['status'] === 302, 'Video creation must require merchant login.');
    $request('/login', ['_token' => $csrf($request('/login')), 'email' => 'merchant@example.test', 'password' => 'TestOnly!2026'], [], true);
    $video = $request('/workspace/video');
    $assert($video['status'] === 200 && str_contains($video['body'], '视频创作'), 'Merchant video page did not render.');
    $before = $balance();
    $stable = 'studio-video-test-fixed-key';
    $receive = $submit('Text video', [], 'reference', $stable);
    $assert($receive['status'] === 302, 'Text video did not queue: ' . substr(strip_tags($receive['body']), 0, 600));
    $assert($submit('Text video', [], 'reference', $stable)['status'] === 302, 'Repeated submission was not recognized.');
    $assert((int) Db::name('generation_jobs')->where('task_brief', 'Text video')->count() === 1, 'Repeated submission created multiple video jobs.');
    $text = $job('Text video');
    $processReady();
    $assert($mock()[0]['roles'] === [] && $mock()[0]['ratio'] === '9:16' && $mock()[0]['model'] === 'gateway/minimax-h3', 'Text request contract drifted.');
    $current = $job('Text video');
    $assert($current['status'] === 'running' && $balance() === $before - 8,
        'Text work did not reserve its price: ' . json_encode([$current['status'], $current['estimated_credits'], $before, $balance()]));
    $poll($text);
    $assert($job('Text video')['status'] === 'running', 'Pending video was treated like a failed result.');
    Db::name('generation_job_items')->where('job_id', $text['id'])->update([
        'status' => 'processing', 'worker_slot' => 1, 'updated_at' => date('Y-m-d H:i:s', time() - 1800),
    ]);
    $app->make(GenerationItemQueue::class)->recoverStale();
    $assert(Db::name('generation_job_items')->where('job_id', $text['id'])->value('status') === 'queued', 'Known task ID was not resumed after an interrupted poll.');
    $poll($text);
    $assert(count($mock()) === 1, 'Worker recovery triggered a second create.');
    $assetId = (int) Db::name('assets')->where('job_id', $text['id'])->where('media_type', 'video')->value('id');
    $assert($job('Text video')['status'] === 'completed' && (int) $job('Text video')['actual_credits'] === 8 && $assetId > 0, 'Video result did not settle.');
    $thumb = $request('/workspace/assets/' . $assetId . '/video', null, ['Range: bytes=0-63']);
    $download = $request('/workspace/assets/' . $assetId . '/download');
    $assert($thumb['status'] === 206 && strlen($thumb['body']) === 64 && preg_match('/^Content-Range:\s*bytes 0-63\//mi', $thumb['headers']) === 1,
        'Video preview should support byte ranges: status=' . $thumb['status'] . ', bytes=' . strlen($thumb['body'])
            . ', content headers=' . json_encode(preg_grep('/^content[- ]/i', explode("\r\n", $thumb['headers']))));
    $assert($download['status'] === 200 && hash_equals(hash_file('sha256', __DIR__ . '/support/video-fixture.mp4'), hash('sha256', $download['body'])), 'Download did not return the video bytes.');
    $assert($request('/workspace/assets/' . ($assetId + 1000000) . '/video')['status'] === 404, 'Unavailable video must not be served.');
    $assert(str_contains($request('/workspace/jobs?type=video')['body'], '/workspace/assets/' . $assetId . '/video'), 'Saved video missing from works page.');
    echo "[ok] authenticated video request, duplicate safety, pending query, download, playback range and billing\n";

    $images = [];
    for ($i = 0; $i < 10; $i++) {
        $img = imagecreatetruecolor(256, 256);
        imagefill($img, 0, 0, imagecolorallocate($img, 20 * $i, 100, 200));
        $path = $temp . '/video-ref-' . $i . '.png';
        imagepng($img, $path);
        $images[] = $path;
    }
    $assert($submit('Too many references', $images)['status'] === 422, 'The request accepted more than 9 references.');
    $assert($submit('First frame video', [$images[0]], 'first_frame')['status'] === 302, 'First-frame request was not created.');
    $processReady();
    $assert($mock()[1]['roles'] === ['first_frame'] && $mock()[1]['ratio'] === null, 'First frame did not use the original aspect ratio.');
    $poll($job('First frame video'));
    $poll($job('First frame video'));

    $references = array_slice($images, 0, 9);
    $assert($submit('Nine reference video', $references)['status'] === 302, 'The request did not accept nine references.');
    $multi = $job('Nine reference video');
    $context = VideoJobRequest::context($multi);
    $assert(count($context['references']) === 9 && !isset($context['references'][0]['url']), 'Reference files were not retained as private attachments.');
    $firstReference = $app->getRuntimePath() . 'video-references/' . $merchantId . '/' . $context['references'][0]['id'];
    $assert(is_file($firstReference), 'Reference file was not staged in private storage.');
    $processReady();
    $assert(!is_file($firstReference), 'Private reference file was retained after confirmed dispatch.');
    $assert($mock()[2]['roles'] === array_fill(0, 9, 'reference_image')
        && $mock()[2]['images'] === array_map(static fn (string $image): string => hash_file('sha256', $image), $references),
        'A reference image was dropped or reordered by the adapter.');
    $poll($multi);
    $poll($multi);
    $assert($job('Nine reference video')['status'] === 'completed' && $balance() === $before - 24, 'Multiple-reference result did not settle once.');
    echo "[ok] first-frame mode, all nine ordered image references, strict over-limit rejection and private input storage\n";

    $assert($submit('Failed video')['status'] === 302, 'Failure scenario could not start.');
    $processReady();
    $poll($job('Failed video'));
    $failed = $job('Failed video');
    $assert($failed['status'] === 'failed' && $balance() === $before - 24, 'Confirmed failed task did not refund.');
    $assert($submit('Rejected submission')['status'] === 302, 'Rejection scenario could not start.');
    $processReady();
    $assert($job('Rejected submission')['status'] === 'failed' && $balance() === $before - 24, 'Confirmed rejection did not refund.');

    $assert($submit('Unknown submission')['status'] === 302, 'Unknown scenario could not start.');
    $processReady();
    $unknown = $job('Unknown submission');
    $count = count($mock());
    $worker();
    $assert($job('Unknown submission')['status'] === 'manual_review' && $balance() === $before - 32 && count($mock()) === $count, 'Unknown create must not be replayed or automatically refunded.');
    $request('/admin/login', ['_token' => $csrf($request('/admin/login')), 'email' => 'admin@example.test', 'password' => 'TestOnly!2026'], [], true);
    $adminJobs = $request('/admin/jobs?status=manual_review');
    $result = $request('/admin/jobs/' . (int) $unknown['id'] . '/video-review', [
        '_token' => $csrf($adminJobs), 'action' => 'refund', 'checked' => '1', 'evidence_note' => 'Local mock test receipt',
    ]);
    $assert($result['status'] === 302 && $job('Unknown submission')['status'] === 'failed' && $balance() === $before - 24, 'Verified administrative reconciliation did not refund.');
    $request('/admin/jobs/' . (int) $unknown['id'] . '/video-review', [
        '_token' => $csrf($request('/admin/jobs')), 'action' => 'refund', 'checked' => '1', 'evidence_note' => 'Repeat test receipt',
    ]);
    $assert($balance() === $before - 24, 'Repeated administrative reconciliation refunded twice.');
    echo "[ok] confirmed failure, explicit rejection, ambiguous create reservation and manual reconciliation\n";

    $adminId = (int) Db::name('admin_users')->where('email', 'admin@example.test')->value('id');
    $app->make(SystemSettings::class)->setMany([
        'video_protocol' => 'openai_videos', 'video_model' => 'gateway/video-model',
        'video_openai_720p_credits_per_second' => '3',
    ], $adminId);
    $secondFixture = $temp . '/video-compatible-ref.png';
    $img = imagecreatetruecolor(720, 1280);
    imagepng($img, $secondFixture);
    $assert($submit('Compatible wrong-size reference', [$images[0]], resolution: '720x1280')['status'] === 422,
        'OpenAI-compatible input accepted a reference with a different pixel size.');
    $assert($submit('Compatible video', [$secondFixture], resolution: '720x1280')['status'] === 302, 'Compatible video was not queued.');
    $processReady();
    $compatible = $job('Compatible video');
    $poll($compatible);
    $poll($compatible);
    $requests = $mock();
    $last = end($requests);
    $assert($last['model'] === 'gateway/video-model' && $last['size'] === '720x1280' && $last['seconds'] === '4'
        && $last['reference_sha256'] === hash_file('sha256', $secondFixture)
        && $last['downloaded'] && $job('Compatible video')['status'] === 'completed' && $balance() === $before - 36,
        'OpenAI-compatible multipart input, authenticated output or settlement failed.');
    echo "[ok] OpenAI Videos-compatible protocol, single-reference multipart, authenticated content and separate pricing\n";
} finally {
    foreach ($servers as $server) {
        proc_terminate($server);
        proc_close($server);
    }
}
