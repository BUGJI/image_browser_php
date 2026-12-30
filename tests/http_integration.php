<?php
/**
 * HTTP 集成测试（需要 curl / gd 扩展与 PHP 内置服务器）
 * 运行：php tests/http_integration.php
 * 覆盖：路径穿越、流式原图代理（Range/HEAD/416/重定向）、Admin 会话/CSRF、
 *       同步任务锁与对账、孤立 manifest 清理。
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__);
$pass = 0;
$fail = 0;
function t_assert($cond, $name) {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}
function t_same($actual, $expected, $name) {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; echo "  PASS  $name\n"; }
    else {
        $fail++;
        echo "  FAIL  $name\n";
        echo "        expected: " . var_export($expected, true) . "\n";
        echo "        actual:   " . var_export($actual, true) . "\n";
    }
}
function rmdir_rec($dir) {
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        if ($f->isDir() && !$f->isLink()) @rmdir($f->getPathname());
        else @unlink($f->getPathname());
    }
    @rmdir($dir);
}
function copy_rec($src, $dst) {
    if (is_dir($src)) {
        if (!is_dir($dst)) mkdir($dst, 0777, true);
        foreach (scandir($src) as $item) {
            if ($item === '.' || $item === '..') continue;
            copy_rec($src . '/' . $item, $dst . '/' . $item);
        }
    } else {
        copy($src, $dst);
    }
}
function free_port() {
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) return random_int(18000, 28000);
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
}
function wait_port($port, $timeout = 5.0) {
    $end = microtime(true) + $timeout;
    while (microtime(true) < $end) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($fp) { fclose($fp); return true; }
        usleep(100000);
    }
    return false;
}
function http_req($method, $url, $opts = []) {
    $ch = curl_init($url);
    $respHeaders = [];
    $headers = $opts['headers'] ?? [];
    $curlOpts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
            if (strpos($line, ':') !== false) $respHeaders[] = trim($line);
            return strlen($line);
        },
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 20,
    ];
    if (!empty($opts['cookie'])) {
        $curlOpts[CURLOPT_COOKIEJAR] = $opts['cookie'];
        $curlOpts[CURLOPT_COOKIEFILE] = $opts['cookie'];
    }
    if ($method === 'HEAD') {
        $curlOpts[CURLOPT_NOBODY] = true;
    } elseif ($method !== 'GET') {
        $curlOpts[CURLOPT_CUSTOMREQUEST] = $method;
    }
    if (array_key_exists('body', $opts)) $curlOpts[CURLOPT_POSTFIELDS] = $opts['body'];
    curl_setopt_array($ch, $curlOpts);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['status' => $status, 'body' => $body === false ? '' : $body, 'headers' => $respHeaders, 'error' => $err];
}
function header_values($headers, $name) {
    $out = [];
    foreach ($headers as $h) {
        $p = strpos($h, ':');
        if ($p === false) continue;
        if (strtolower(trim(substr($h, 0, $p))) === strtolower($name)) $out[] = trim(substr($h, $p + 1));
    }
    return $out;
}
function extract_csrf_input($html) {
    if (preg_match('/name="csrf"\s+value="([^"]+)"/', $html, $m)) return $m[1];
    if (preg_match('/name="csrf-token"\s+content="([^"]+)"/', $html, $m)) return $m[1];
    return '';
}
function session_id_from_headers($headers) {
    foreach (header_values($headers, 'Set-Cookie') as $c) {
        if (preg_match('/PHPSESSID=([^;]+)/', $c, $m)) return $m[1];
    }
    return '';
}

$tmp = sys_get_temp_dir() . '/ib_http_' . bin2hex(random_bytes(4));
$appDir = $tmp . '/app';
$fixtureDir = $tmp . '/mock_fixture';
mkdir($appDir . '/webp_cache/album', 0777, true);
mkdir($fixtureDir . '/album', 0777, true);

foreach (['api.php', 'admin.php', 'sync_webdav.php', 'env.php'] as $f) {
    copy($ROOT . '/' . $f, $appDir . '/' . $f);
}
copy_rec($ROOT . '/lib', $appDir . '/lib');

// fixture
file_put_contents($fixtureDir . '/album/sample.txt', 'hello-sync');
file_put_contents($fixtureDir . '/album/deleted.txt', 'delete me');
file_put_contents($fixtureDir . '/album/bad.png', 'not-a-real-png');
file_put_contents($appDir . '/webp_cache/album/bad.png.webp', 'OLD-VALID');
$helloBin = '';
for ($i = 0; $i < 100000; $i++) $helloBin .= chr($i % 251);
file_put_contents($fixtureDir . '/album/hello.bin', $helloBin);
file_put_contents($appDir . '/webp_cache/album/legit.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lK3Q6wAAAABJRU5ErkJggg=='));

$mockPort = free_port();
$appPort = free_port();

$routerCode = <<<'PHP'
<?php
$port = __PORT__;
$fixture = __DIR__ . '/mock_fixture';
$uriPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (strpos($uriPath, '/dav') !== 0) { http_response_code(404); exit; }
$rel = trim(rawurldecode(substr($uriPath, 4)), '/');
if (strpos($rel, '..') !== false) { http_response_code(403); exit; }
$user = $_SERVER['PHP_AUTH_USER'] ?? '';
$pass = $_SERVER['PHP_AUTH_PW'] ?? '';
if ($user === '' && !empty($_SERVER['HTTP_AUTHORIZATION']) && stripos($_SERVER['HTTP_AUTHORIZATION'], 'Basic ') === 0) {
    $dec = base64_decode(substr($_SERVER['HTTP_AUTHORIZATION'], 6));
    $parts = explode(':', $dec, 2);
    $user = $parts[0] ?? '';
    $pass = $parts[1] ?? '';
}
if ($user !== 'test' || $pass !== 'test') {
    header('WWW-Authenticate: Basic realm="dav"');
    http_response_code(401);
    echo 'auth';
    exit;
}
$method = $_SERVER['REQUEST_METHOD'];
$target = $rel === '' ? $fixture : $fixture . '/' . $rel;
$baseName = basename($rel);
if (($method === 'GET' || $method === 'HEAD')) {
    if ($baseName === 'redir_same.bin') { header('Location: /dav/album/hello.bin', true, 302); exit; }
    if ($baseName === 'redir_cross.bin') { header('Location: http://localhost:' . $port . '/dav/album/hello.bin', true, 302); exit; }
}
function mock_enc($p) { return implode('/', array_map('rawurlencode', explode('/', $p))); }
if ($method === 'PROPFIND') {
    if ($baseName === 'broken') { http_response_code(500); echo 'broken'; exit; }
    if (!file_exists($target)) { http_response_code(404); exit; }
    $items = [[$rel, $target]];
    if (is_dir($target)) {
        foreach (scandir($target) as $it) {
            if ($it === '.' || $it === '..') continue;
            $childRel = $rel === '' ? $it : $rel . '/' . $it;
            $items[] = [$childRel, $target . '/' . $it];
        }
    }
    header('Content-Type: application/xml; charset=utf-8');
    http_response_code(207);
    echo '<?xml version="1.0" encoding="utf-8"?><d:multistatus xmlns:d="DAV:">';
    foreach ($items as $pair) {
        list($irel, $ipath) = $pair;
        $isDir = is_dir($ipath);
        $href = '/dav/' . ($irel === '' ? '' : mock_enc($irel) . ($isDir ? '/' : ''));
        echo '<d:response><d:href>' . htmlspecialchars($href, ENT_XML1) . '</d:href><d:propstat><d:prop>';
        echo '<d:resourcetype>' . ($isDir ? '<d:collection/>' : '') . '</d:resourcetype>';
        echo '<d:displayname>' . htmlspecialchars(basename($ipath), ENT_XML1) . '</d:displayname>';
        echo '<d:getlastmodified>' . gmdate('D, d M Y H:i:s \G\M\T', filemtime($ipath)) . '</d:getlastmodified>';
        if (!$isDir) echo '<d:getcontentlength>' . filesize($ipath) . '</d:getcontentlength>';
        echo '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>';
    }
    echo '</d:multistatus>';
    exit;
}
if ($method === 'GET' || $method === 'HEAD') {
    if (!is_file($target)) { http_response_code(404); echo 'missing'; exit; }
    $data = file_get_contents($target);
    $size = strlen($data);
    header('Content-Type: application/octet-stream');
    header('Accept-Ranges: bytes');
    header('ETag: "' . md5($data) . '"');
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m)) {
        $start = $m[1] === '' ? 0 : (int)$m[1];
        $end = $m[2] === '' ? $size - 1 : (int)$m[2];
        if ($start >= $size || $end < $start) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            header('Content-Length: 0');
            exit;
        }
        $end = min($end, $size - 1);
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        header('Content-Length: ' . ($end - $start + 1));
        if ($method !== 'HEAD') echo substr($data, $start, $end - $start + 1);
        exit;
    }
    header('Content-Length: ' . $size);
    if ($method !== 'HEAD') echo $data;
    exit;
}
http_response_code(405);
PHP;
$routerCode = str_replace('__PORT__', (string)$mockPort, $routerCode);
file_put_contents($tmp . '/mock_router.php', $routerCode);

$envContent = "STORAGE_MODE=webdav\n"
    . "WEBDAV_BASE_URL=http://127.0.0.1:$mockPort/dav\n"
    . "WEBDAV_USERNAME=test\n"
    . "WEBDAV_PASSWORD=test\n"
    . "WEBDAV_INSECURE_TLS=0\n"
    . "ADMIN_TOKEN=secret-token-123\n"
    . "SYNC_BATCH_SIZE=50\n";
file_put_contents($appDir . '/.env', $envContent);

$php = PHP_BINARY;
$extDir = ini_get('extension_dir');
$extArgs = '';
if ($extDir !== '') $extArgs .= ' -d ' . escapeshellarg('extension_dir=' . $extDir);
foreach (['curl', 'gd', 'openssl'] as $ext) $extArgs .= ' -d ' . escapeshellarg('extension=' . $ext);

$descriptors = [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/mock.log', 'a'], 2 => ['file', $tmp . '/mock.err', 'a']];
$mockProc = proc_open(escapeshellarg($php) . $extArgs . ' -S 127.0.0.1:' . $mockPort . ' ' . escapeshellarg($tmp . '/mock_router.php'), $descriptors, $mockPipes, $tmp);
$descriptors2 = [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/app.log', 'a'], 2 => ['file', $tmp . '/app.err', 'a']];
$appProc = proc_open(escapeshellarg($php) . $extArgs . ' -S 127.0.0.1:' . $appPort . ' -t ' . escapeshellarg($appDir), $descriptors2, $appPipes, $appDir);

$okMock = wait_port($mockPort);
$okApp = wait_port($appPort);
if (!$okMock || !$okApp) {
    echo "server failed to start (mock=$okMock app=$okApp)\n";
    $e = @file_get_contents($tmp . '/app.err') . @file_get_contents($tmp . '/mock.err');
    echo $e . "\n";
    if (is_resource($mockProc)) proc_terminate($mockProc);
    if (is_resource($appProc)) proc_terminate($appProc);
    rmdir_rec($tmp);
    exit(1);
}
$base = 'http://127.0.0.1:' . $appPort;

try {
    echo "== API path validation ==\n";
    $r = http_req('GET', $base . '/api.php?action=getImages&path=' . rawurlencode('../'));
    t_same($r['status'], 403, 'getImages rejects traversal');
    $r = http_req('GET', $base . '/api.php?action=getImages&path=' . rawurlencode('%2e%2e/'));
    t_same($r['status'], 403, 'getImages rejects encoded traversal');
    $r = http_req('GET', $base . '/api.php?action=getImages&path=' . rawurlencode('album'));
    t_assert($r['status'] === 200 && strpos($r['body'], 'legit.png') !== false, 'getImages works for legitimate nested path');
    $r = http_req('GET', $base . '/api.php?action=readme&path=' . rawurlencode('../'));
    t_same($r['status'], 403, 'readme rejects traversal');
    $r = http_req('GET', $base . '/api.php?action=thumb&path=' . rawurlencode('../.env'));
    t_same($r['status'], 403, 'thumb rejects traversal');
    $r = http_req('GET', $base . '/api.php?action=original&path=' . rawurlencode('../.env'));
    t_same($r['status'], 403, 'original proxy rejects traversal');

    echo "\n== streaming original proxy ==\n";
    $r = http_req('GET', $base . '/api.php?action=original&path=' . rawurlencode('album/hello.bin'));
    t_assert($r['status'] === 200 && strlen($r['body']) === 100000 && $r['body'] === $helloBin, 'proxy full GET streams body');
    t_assert(count(header_values($r['headers'], 'Access-Control-Allow-Origin')) > 0, 'proxy keeps CORS headers');
    $r = http_req('GET', $base . '/api.php?action=original&path=' . rawurlencode('album/hello.bin'), ['headers' => ['Range: bytes=0-9']]);
    t_same($r['status'], 206, 'proxy Range returns 206');
    t_same($r['body'], substr($helloBin, 0, 10), 'proxy Range body correct');
    $cr = header_values($r['headers'], 'Content-Range');
    t_assert(!empty($cr) && $cr[0] === 'bytes 0-9/100000', 'proxy forwards Content-Range');
    $r = http_req('GET', $base . '/api.php?action=original&path=' . rawurlencode('album/hello.bin'), ['headers' => ['Range: bytes=999999-']]);
    t_same($r['status'], 416, 'proxy unsatisfiable Range returns 416');
    $cr = header_values($r['headers'], 'Content-Range');
    t_assert(!empty($cr) && $cr[0] === 'bytes */100000', 'proxy 416 forwards Content-Range');
    $r = http_req('HEAD', $base . '/api.php?action=original&path=' . rawurlencode('album/hello.bin'));
    t_same($r['status'], 200, 'proxy supports HEAD');
    t_same($r['body'], '', 'proxy HEAD returns no body');
    $cl = header_values($r['headers'], 'Content-Length');
    t_assert(!empty($cl) && $cl[0] === '100000', 'proxy HEAD forwards Content-Length');
    $r = http_req('GET', $base . '/api.php?action=original&path=' . rawurlencode('album/redir_same.bin'));
    t_assert($r['status'] === 200 && $r['body'] === $helloBin, 'proxy follows same-origin redirect');
    $r = http_req('GET', $base . '/api.php?action=original&path=' . rawurlencode('album/redir_cross.bin'));
    t_same($r['status'], 502, 'proxy rejects cross-origin redirect');

    echo "\n== admin session & CSRF ==\n";
    $cookie = $tmp . '/cookies.txt';
    @unlink($cookie);
    $r = http_req('GET', $base . '/admin.php', ['cookie' => $cookie]);
    t_same($r['status'], 200, 'admin login page loads');
    $sid1 = session_id_from_headers($r['headers']);
    $setCookie = implode("\n", header_values($r['headers'], 'Set-Cookie'));
    t_assert(stripos($setCookie, 'HttpOnly') !== false && stripos($setCookie, 'SameSite=Lax') !== false, 'session cookie uses HttpOnly and SameSite=Lax');
    $csrfLogin = extract_csrf_input($r['body']);
    t_assert($csrfLogin !== '', 'login form has CSRF token');
    t_assert(strpos($r['body'], 'name="csrf"') !== false, 'login form includes CSRF field');
    // login without csrf should fail generically
    $r = http_req('POST', $base . '/admin.php', ['cookie' => $cookie, 'body' => http_build_query(['action' => 'login', 'token' => 'secret-token-123'])]);
    t_assert(strpos($r['body'], '页面已过期') !== false, 'login requires CSRF');
    $csrfLogin = extract_csrf_input($r['body']);
    // wrong token
    $r = http_req('POST', $base . '/admin.php', ['cookie' => $cookie, 'body' => http_build_query(['action' => 'login', 'csrf' => $csrfLogin, 'token' => 'wrong'])]);
    t_assert(strpos($r['body'], '口令错误') !== false, 'wrong token rejected with generic message');
    $csrfLogin = extract_csrf_input($r['body']);
    // correct token
    $r = http_req('POST', $base . '/admin.php', ['cookie' => $cookie, 'body' => http_build_query(['action' => 'login', 'csrf' => $csrfLogin, 'token' => 'secret-token-123'])]);
    t_assert($r['status'] === 200 && strpos($r['body'], '退出登录') !== false, 'correct login succeeds');
    $sid2 = session_id_from_headers($r['headers']);
    t_assert($sid1 !== '' && $sid2 !== '' && $sid1 !== $sid2, 'session ID changes after login');
    $adminCsrf = extract_csrf_input($r['body']);
    t_assert($adminCsrf !== '', 'authenticated page has CSRF token');
    t_assert(strpos($r['body'], 'sync_deletion_policy') !== false && strpos($r['body'], 'cleanup_manifest') !== false, 'admin page shows policy selector and cleanup button');

    echo "\n== sync methods / CSRF / config ==\n";
    $r = http_req('GET', $base . '/sync_webdav.php?action=status', ['cookie' => $cookie]);
    t_same($r['status'], 200, 'status GET works authenticated');
    $r = http_req('GET', $base . '/sync_webdav.php?action=list', ['cookie' => $cookie]);
    t_same($r['status'], 405, 'GET list rejected with 405');
    $r = http_req('POST', $base . '/sync_webdav.php?action=list', ['cookie' => $cookie, 'body' => '']);
    t_same($r['status'], 403, 'POST list without CSRF rejected with 403');
    $r = http_req('POST', $base . '/sync_webdav.php?action=config', ['cookie' => $cookie, 'body' => http_build_query(['deletion_policy' => 'report'])]);
    t_same($r['status'], 403, 'config POST without CSRF rejected');
    $r = http_req('POST', $base . '/sync_webdav.php?action=config', [
        'cookie' => $cookie,
        'headers' => ['X-CSRF-Token: ' . $adminCsrf],
        'body' => http_build_query(['deletion_policy' => 'report']),
    ]);
    t_assert($r['status'] === 200 && strpos($r['body'], '"ok":true') !== false, 'config POST with CSRF works');
    $cfgSaved = json_decode(file_get_contents($appDir . '/.sync_config.json'), true);
    t_same($cfgSaved['deletion_policy'] ?? null, 'report', 'config saved with report policy');

    echo "\n== sync task lock / baseline / reconciliation ==\n";
    $syncPost = function ($action, $extra = '') use ($base, $cookie, $adminCsrf) {
        return http_req('POST', $base . '/sync_webdav.php?action=' . $action . $extra, [
            'cookie' => $cookie,
            'headers' => ['X-CSRF-Token: ' . $adminCsrf],
            'body' => '',
        ]);
    };
    $r = $syncPost('list');
    t_assert($r['status'] === 200 && strpos($r['body'], '"phase":"running"') !== false, 'POST list starts task');
    // 第二个 list 在任务运行中应被拒绝
    $r2 = $syncPost('list');
    t_same($r2['status'], 409, 'second list rejected while task active');
    // 并发 run 在第一个 run 持有锁期间；先测试 CLI 执行不会覆盖运行中的任务
    $cliOut = [];
    $cliCode = 0;
    exec(escapeshellarg($php) . $extArgs . ' ' . escapeshellarg($appDir . '/sync_webdav.php') . ' 2>&1', $cliOut, $cliCode);
    t_assert($cliCode !== 0 && strpos(implode("\n", $cliOut), '已有同步任务') !== false, 'CLI refuses while web task active');

    $runStatus = null;
    for ($i = 0; $i < 10; $i++) {
        $r = $syncPost('run');
        $data = json_decode($r['body'], true);
        if (!is_array($data)) break;
        $runStatus = $data;
        if (($data['phase'] ?? '') === 'done' || ($data['phase'] ?? '') === 'cancelled') break;
    }
    t_assert(is_array($runStatus) && ($runStatus['phase'] ?? '') === 'done', 'sync run completes');
    t_assert(file_get_contents($appDir . '/webp_cache/album/sample.txt') === 'hello-sync', 'remote text file synced atomically');
    t_assert(file_get_contents($appDir . '/webp_cache/album/deleted.txt') === 'delete me', 'second remote file synced');
    t_assert(file_get_contents($appDir . '/webp_cache/album/bad.png.webp') === 'OLD-VALID', 'failed image conversion preserves previous valid target');
    $manifest = json_decode(file_get_contents($appDir . '/.sync_manifest.json'), true);
    t_assert(isset($manifest['album/sample.txt'], $manifest['album/deleted.txt']), 'manifest records synced files');
    $report = json_decode(file_get_contents($appDir . '/.sync_reconcile.json'), true);
    t_assert(is_array($report) && ($report['authoritative'] ?? false) === true, 'baseline report authoritative');
    t_assert((int)($report['counts']['missing'] ?? -1) === 0, 'baseline report has no missing files');

    // 远端删除 + 扫描失败目录：不得进行删除判定
    unlink($fixtureDir . '/album/deleted.txt');
    mkdir($fixtureDir . '/broken');
    file_put_contents($fixtureDir . '/broken/inside.txt', 'x');
    $reportBefore = file_get_contents($appDir . '/.sync_reconcile.json');
    $syncPost('list');
    for ($i = 0; $i < 10; $i++) {
        $r = $syncPost('run');
        $data = json_decode($r['body'], true);
        if (!is_array($data) || ($data['phase'] ?? '') === 'done' || ($data['phase'] ?? '') === 'cancelled') break;
    }
    t_assert(file_exists($appDir . '/webp_cache/album/deleted.txt'), 'scan failure does not delete local files');
    t_assert(file_get_contents($appDir . '/.sync_reconcile.json') === $reportBefore, 'non-authoritative scan does not overwrite report');
    $state = json_decode(file_get_contents($appDir . '/.sync_state.json'), true);
    t_assert(($state['reconcile']['authoritative'] ?? null) === false, 'state marks non-authoritative scan');

    // 移除失败目录后再跑：应识别远端缺失但默认不删本地/不清 manifest
    @unlink($fixtureDir . '/broken/inside.txt');
    @rmdir($fixtureDir . '/broken');
    $syncPost('list');
    for ($i = 0; $i < 10; $i++) {
        $r = $syncPost('run');
        $data = json_decode($r['body'], true);
        if (!is_array($data) || ($data['phase'] ?? '') === 'done' || ($data['phase'] ?? '') === 'cancelled') break;
    }
    t_assert(file_exists($appDir . '/webp_cache/album/deleted.txt'), 'default report policy keeps local file on remote deletion');
    $manifest = json_decode(file_get_contents($appDir . '/.sync_manifest.json'), true);
    t_assert(isset($manifest['album/deleted.txt']), 'default report policy keeps manifest entry');
    $report = json_decode(file_get_contents($appDir . '/.sync_reconcile.json'), true);
    t_assert(is_array($report) && in_array('album/deleted.txt', $report['missing'] ?? [], true), 'report lists remote missing file');

    echo "\n== orphan manifest cleanup ==\n";
    $r = http_req('GET', $base . '/admin.php', ['cookie' => $cookie]);
    t_assert(strpos($r['body'], 'album/deleted.txt') !== false, 'admin displays missing remote file preview');
    $adminCsrf = extract_csrf_input($r['body']);
    $r = http_req('POST', $base . '/admin.php', [
        'cookie' => $cookie,
        'body' => http_build_query(['action' => 'cleanup_manifest', 'csrf' => $adminCsrf]),
    ]);
    t_assert(strpos($r['body'], '已清理 1 条孤立 manifest 条目') !== false, 'admin cleanup removes orphan manifest entry');
    $manifest = json_decode(file_get_contents($appDir . '/.sync_manifest.json'), true);
    t_assert(!isset($manifest['album/deleted.txt']), 'orphan manifest entry removed');
    t_assert(file_exists($appDir . '/webp_cache/album/deleted.txt'), 'manifest cleanup does not delete local file');

    echo "\n== logout lifecycle ==\n";
    $adminCsrf = extract_csrf_input($r['body']);
    $r = http_req('POST', $base . '/admin.php', [
        'cookie' => $cookie,
        'body' => http_build_query(['action' => 'logout', 'csrf' => $adminCsrf]),
    ]);
    t_assert(strpos($r['body'], '登录') !== false && strpos($r['body'], '退出登录') === false, 'logout returns to login page');
    $r = http_req('GET', $base . '/sync_webdav.php?action=status', ['cookie' => $cookie]);
    t_same($r['status'], 401, 'session invalid after logout');
} finally {
    stop_server($mockProc);
    stop_server($appProc);
    rmdir_rec($tmp);
}

function stop_server($proc) {
    if (!is_resource($proc)) return;
    $status = @proc_get_status($proc);
    $pid = is_array($status) ? (int)($status['pid'] ?? 0) : 0;
    if (DIRECTORY_SEPARATOR === '\\' && $pid > 0) {
        @exec('taskkill /F /T /PID ' . $pid . ' >NUL 2>&1');
    }
    @proc_terminate($proc);
    @proc_close($proc);
}

echo "\n结果: $pass passed, $fail failed\n";
if ($fail > 0) {
    echo "（若大量失败，请检查 PHP 是否启用 curl/gd 扩展，以及内置服务器日志）\n";
}
exit($fail > 0 ? 1 : 0);
