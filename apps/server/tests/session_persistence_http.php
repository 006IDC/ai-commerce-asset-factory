<?php

declare(strict_types=1);

/**
 * Live HTTP regression for an isolated local test server.
 *
 * Usage:
 *   php tests/session_persistence_http.php http://localhost:8098 merchant@example.test 'TestOnly!2026'
 */

$baseUrl = rtrim((string) ($argv[1] ?? 'http://localhost:8098'), '/');
$origin = parse_url($baseUrl);
if (($origin['scheme'] ?? '') !== 'http' || !in_array($origin['host'] ?? '', ['localhost', '127.0.0.1'], true)
    || !empty($origin['user']) || !empty($origin['pass']) || !empty($origin['path'])
    || !empty($origin['query']) || !empty($origin['fragment'])) {
    throw new RuntimeException('Session regression requires an isolated loopback HTTP origin.');
}
$email = (string) ($argv[2] ?? 'merchant@example.test');
$password = (string) ($argv[3] ?? 'TestOnly!2026');
$cookieJar = tempnam(sys_get_temp_dir(), 'asset-factory-session-');
if ($cookieJar === false) {
    throw new RuntimeException('Unable to create the session regression cookie jar.');
}

$request = static function (string $method, string $path, ?array $form = null) use ($baseUrl, $cookieJar): array {
    $handle = curl_init($baseUrl . $path);
    if ($handle === false) {
        throw new RuntimeException('Unable to initialize cURL.');
    }
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_HTTPHEADER => ['Accept: text/html,application/json'],
    ]);
    if ($form !== null) {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($form));
        curl_setopt($handle, CURLOPT_HTTPHEADER, [
            'Accept: text/html,application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ]);
    }
    $raw = curl_exec($handle);
    if (!is_string($raw)) {
        $message = curl_error($handle);
        throw new RuntimeException('HTTP request failed: ' . $message);
    }
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $effectiveUrl = (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
    return ['status' => $status, 'body' => substr($raw, $headerSize), 'url' => $effectiveUrl];
};

$csrfToken = static function (string $html): string {
    if (preg_match('/<meta\s+name="csrf-token"\s+content="([^"]*)"/i', $html, $matches) !== 1
        && preg_match('/<input[^>]+name="_token"[^>]+value="([^"]*)"/i', $html, $matches) !== 1) {
        throw new RuntimeException('Missing CSRF token.');
    }
    return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
};

try {
    $loginPage = $request('GET', '/login');
    if ($loginPage['status'] !== 200) {
        throw new RuntimeException('Login page did not return 200.');
    }
    $csrf = $csrfToken($loginPage['body']);
    $login = $request('POST', '/login', [
        '_token' => $csrf,
        'email' => $email,
        'password' => $password,
        'return_to' => '/workspace/generate',
    ]);
    if ($login['status'] !== 200 || !str_contains($login['url'], '/workspace/')) {
        throw new RuntimeException('Merchant login did not reach the workspace.');
    }

    $pollStatuses = [];
    for ($index = 0; $index < 7; $index++) {
        $status = $request('GET', '/workspace/jobs/status');
        $pollStatuses[] = $status['status'];
        if ($status['status'] !== 200) {
            throw new RuntimeException('Authenticated task polling failed after ' . ($index * 10) . ' seconds.');
        }
        if ($index < 6) {
            sleep(10);
        }
    }

    $crossPage = $request('GET', '/workspace/free-create');
    if ($crossPage['status'] !== 200 || !str_contains($crossPage['body'], 'data-free-form')) {
        throw new RuntimeException('The authenticated cross-page request did not reach free creation.');
    }

    $suite = $request('GET', '/workspace/generate?new=1');
    if ($suite['status'] !== 200 || !str_contains($suite['body'], 'data-brief-form')) {
        throw new RuntimeException('The authenticated suite form could not be read after the session wait.');
    }
    // An intentionally invalid brief exercises authenticated CSRF-protected POST
    // without saving a product, sending generation or charging any credits.
    $draftName = '会话保持回归未保存商品';
    $save = $request('POST', '/workspace/generate/brief', [
        '_token' => $csrfToken($suite['body']),
        'brief_id' => 0,
        'name' => $draftName,
        'confirmed_facts' => '',
    ]);
    if ($save['status'] !== 200 || !str_contains($save['url'], 'new=1')
        || !str_contains($save['body'], 'value="' . $draftName . '"')
        || !str_contains($save['body'], '上次未保存的文字已保留')) {
        throw new RuntimeException('Authenticated brief validation did not retain the draft after the session wait.');
    }

    echo 'session_persistence_http: ok (' . implode(',', $pollStatuses) . "; cross-page draft POST=200)\n";

} finally {
    if (is_file($cookieJar)) {
        unlink($cookieJar);
    }
}
