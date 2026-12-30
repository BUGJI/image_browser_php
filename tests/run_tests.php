<?php
/**
 * 轻量无依赖测试：php tests/run_tests.php
 * 覆盖路径安全、原子写入/锁、对账与 manifest 清理、WebDAV 工具、CSRF/限流纯逻辑。
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__);
require_once $ROOT . '/lib/fs.php';
require_once $ROOT . '/lib/paths.php';
require_once $ROOT . '/lib/webdav.php';
require_once $ROOT . '/lib/sync.php';
require_once $ROOT . '/lib/security.php';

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
function t_rmdir($dir) {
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

echo "== paths ==\n";
t_same(ib_normalize_relative_path('', true), '', 'empty root path allowed');
t_same(ib_normalize_relative_path('相册 2026/子目录/a b.webp', false), '相册 2026/子目录/a b.webp', 'Chinese and spaces preserved');
t_same(ib_normalize_relative_path('a//b/./c', false), 'a/b/c', 'duplicate slashes and dot segments normalized');
t_assert(ib_normalize_relative_path('../secret', false) === false, 'reject ../ traversal');
t_assert(ib_normalize_relative_path('a/../../secret', false) === false, 'reject nested traversal');
t_assert(ib_normalize_relative_path('%2e%2e/secret', false) === false, 'reject encoded traversal');
t_assert(ib_normalize_relative_path('%252e%252e/secret', false) === false, 'reject double-encoded traversal');
t_assert(ib_normalize_relative_path('/etc/passwd', false) === false, 'reject absolute path');
t_assert(ib_normalize_relative_path('C:/Windows/win.ini', false) === false, 'reject Windows drive path');
t_assert(ib_normalize_relative_path('a\\b', false) === false, 'reject backslash separator');
t_assert(ib_normalize_relative_path("a\0b", false) === false, 'reject NUL byte');
t_assert(ib_normalize_relative_path('a%2fb', false) === false, 'reject encoded slash');

$tmp = sys_get_temp_dir() . '/ib_tests_' . bin2hex(random_bytes(4));
$root = $tmp . '/root';
$sibling = $tmp . '/root2';
mkdir($root . '/相册 2026', 0777, true);
mkdir($sibling, 0777, true);
file_put_contents($root . '/相册 2026/a b.webp', 'x');
file_put_contents($sibling . '/secret.txt', 's');

$err = null;
$rp = ib_resolve_under_root($root, '相册 2026/a b.webp', $err);
t_assert($rp !== false && is_file($rp), 'resolve legitimate nested Chinese path');
$err = null;
t_assert(ib_resolve_under_root($root, '相册 2026/../相册 2026/a b.webp', $err) === false && $err === 'invalid', 'resolve rejects ../ even if it stays inside');
$err = null;
t_assert(ib_resolve_under_root($root, '', $err) === realpath($root), 'resolve empty path returns root');
$err = null;
t_assert(ib_resolve_under_root($root, 'missing', $err) === false && $err === 'not_found', 'missing path reports not_found');

// 同级前缀目录（root2）不应被当作 root 内部路径
t_assert(ib_path_within_root(realpath($root), realpath($sibling . '/secret.txt')) === false, 'sibling-prefix path rejected');
// 符号链接逃逸（Windows 无权限时跳过创建）
$link = $root . '/escape_link';
$symlinkCreated = @symlink($sibling, $link);
if ($symlinkCreated) {
    $err = null;
    t_assert(ib_resolve_under_root($root, 'escape_link/secret.txt', $err) === false && $err === 'outside', 'symlink escape rejected');
    t_assert(ib_is_safe_traversal_dir(realpath($root), $link) === false, 'symlink dir skipped by traversal');
} else {
    echo "  SKIP  symlink escape test (cannot create symlink on this platform)\n";
}

// 已有文件可被解析后仍保证在根目录内
$innerLink = $root . '/inner_link.txt';
if (@symlink($root . '/相册 2026/a b.webp', $innerLink)) {
    $err = null;
    t_assert(ib_resolve_under_root($root, 'inner_link.txt', $err) !== false, 'inside symlink resolves within root');
    t_assert(ib_is_safe_traversal_file(realpath($root), $innerLink) === true, 'inside symlink file accepted by traversal check');
}
@unlink($innerLink);

echo "\n== atomic fs & locks ==\n";
$jsonFile = $root . '/state.json';
t_assert(ib_write_json_atomic($jsonFile, ['a' => 1]), 'atomic write json');
$corrupt = false;
t_same(ib_read_json($jsonFile, $corrupt), ['a' => 1], 'read valid json');
t_assert($corrupt === false, 'valid json not marked corrupt');
t_assert(ib_write_json_atomic($jsonFile, ['a' => 2]), 'atomic replace json');
t_same(ib_read_json($jsonFile), ['a' => 2], 'replaced json readable');
file_put_contents($jsonFile, '{"a":');
$corrupt = false;
t_same(ib_read_json($jsonFile, $corrupt), null, 'corrupt json returns null');
t_assert($corrupt === true, 'corrupt json flagged');
$lockFile = $root . '/state.lock';
$l1 = ib_lock_acquire($lockFile, false, LOCK_EX);
t_assert($l1 !== null, 'non-blocking lock acquired');
$l2 = ib_lock_acquire($lockFile, false, LOCK_EX);
t_assert($l2 === null, 'second non-blocking lock fails while held');
ib_lock_release($l1);
$l3 = ib_lock_acquire($lockFile, false, LOCK_EX);
t_assert($l3 !== null, 'lock available after release');
ib_lock_release($l3);

echo "\n== reconcile & manifest cleanup ==\n";
$manifest = [
    'b/keep.jpg' => ['mtime' => 't1', 'size' => 10, 'local' => 'keep.jpg.webp'],
    'c/size.jpg' => ['mtime' => 't1', 'size' => 10, 'local' => 'size.jpg.webp'],
    'a/gone.jpg' => ['mtime' => 't0', 'size' => 5, 'local' => 'gone.jpg.webp'],
];
$seen = [
    'b/keep.jpg' => ['mtime' => 't1', 'size' => 10],
    'c/size.jpg' => ['mtime' => 't1', 'size' => 11],
    'd/new.jpg' => ['mtime' => 't2', 'size' => 20],
];
$r = ib_reconcile_manifest($manifest, $seen);
t_same($r['new'], ['d/new.jpg'], 'reconcile detects new');
t_same($r['changed'], ['c/size.jpg'], 'reconcile detects changed by size');
t_same($r['missing'], ['a/gone.jpg'], 'reconcile detects missing remote');
t_same($r['unchanged_count'], 1, 'reconcile counts unchanged');
$r2 = ib_reconcile_manifest(array_reverse($manifest, true), array_reverse($seen, true));
t_same($r2, $r, 'reconcile output deterministic regardless of input order');

$mf = $root . '/manifest.json';
$rep = $root . '/reconcile.json';
$mfLock = $root . '/manifest.lock';
ib_write_json_atomic($mf, $manifest);
$cleanupNoReport = ib_cleanup_orphan_manifest($mf, $rep, $mfLock);
t_assert($cleanupNoReport['ok'] === false, 'cleanup without report fails safely');
ib_write_json_atomic($rep, ['missing' => ['a/gone.jpg', 'not/in/manifest.jpg'], 'counts' => ['missing' => 2]]);
$cleanup = ib_cleanup_orphan_manifest($mf, $rep, $mfLock);
t_assert($cleanup['ok'] === true && $cleanup['removed'] === 1, 'cleanup removes only orphan manifest entries');
$after = ib_read_json($mf);
t_assert(!isset($after['a/gone.jpg']) && isset($after['b/keep.jpg']) && isset($after['c/size.jpg']), 'cleanup keeps non-orphan entries');
$reportAfter = ib_read_json($rep);
t_assert(($reportAfter['pruned_missing_total'] ?? 0) === 1, 'cleanup updates report metadata');
$cleanup2 = ib_cleanup_orphan_manifest($mf, $rep, $mfLock);
t_assert($cleanup2['ok'] === true && $cleanup2['removed'] === 0, 'cleanup is idempotent');

echo "\n== webdav helpers ==\n";
$url = ib_encode_webdav_url('https://example.com:443/%E4%B8%AD%E6%96%87 base', '相册 2026/a b%20c.jpg');
t_assert(strpos($url, 'https://example.com:443/') === 0, 'webdav url keeps scheme/host/port');
t_assert(strpos($url, 'a%20b%2520c.jpg') !== false, 'extra file segment encoded once (literal % encoded)');
$url2 = ib_encode_webdav_url('https://example.com/dav', 'foo/中文.webp');
t_same($url2, 'https://example.com/dav/foo/%E4%B8%AD%E6%96%87.webp', 'webdav url encodes spaces/Chinese');

t_same(ib_webdav_resolve_url('https://a.test/dav/x/y', '../z?q=1'), 'https://a.test/dav/z?q=1', 'resolve relative redirect');
t_same(ib_webdav_resolve_url('https://a.test/dav/x', '/root/p'), 'https://a.test/root/p', 'resolve absolute-path redirect');
t_same(ib_webdav_resolve_url('https://a.test/dav/x', '//cdn.test/p'), 'https://cdn.test/p', 'resolve protocol-relative redirect');

t_assert(ib_webdav_redirect_allowed('https://a.test/dav/x', 'https://a.test/dav/y') === true, 'same-origin redirect allowed');
t_assert(ib_webdav_redirect_allowed('https://a.test/dav/x', 'http://a.test/dav/y') === false, 'https downgrade redirect rejected');
t_assert(ib_webdav_redirect_allowed('https://a.test/dav/x', 'https://evil.test/dav/y') === false, 'cross-host redirect rejected');
t_assert(ib_webdav_redirect_allowed('http://a.test/dav/x', 'https://a.test/dav/y') === true, 'http to https upgrade allowed');
t_assert(ib_webdav_redirect_allowed('https://a.test:8443/x', 'https://a.test/y') === false, 'cross-port redirect rejected');

$tls = ib_webdav_tls_options([]);
t_assert($tls[CURLOPT_SSL_VERIFYPEER] === true && $tls[CURLOPT_SSL_VERIFYHOST] === 2, 'TLS verification enabled by default');
$tlsInsecure = ib_webdav_tls_options(['WEBDAV_INSECURE_TLS' => '1']);
t_assert($tlsInsecure[CURLOPT_SSL_VERIFYPEER] === false && $tlsInsecure[CURLOPT_SSL_VERIFYHOST] === 0, 'insecure TLS only via explicit config');
t_assert(ib_webdav_insecure_enabled(['WEBDAV_INSECURE_TLS' => '0']) === false, 'insecure flag default off');
$tlsCa = ib_webdav_tls_options(['WEBDAV_CA_BUNDLE' => '/tmp/ca.pem']);
t_assert(($tlsCa[CURLOPT_CAINFO] ?? '') === '/tmp/ca.pem', 'custom CA bundle supported');

echo "\n== security helpers ==\n";
$_SESSION = [];
$tok = ib_csrf_token();
t_assert(strlen($tok) === 64, 'csrf token generated');
t_assert(ib_csrf_verify($tok) === true, 'csrf token verifies');
t_assert(ib_csrf_verify('wrong') === false, 'invalid csrf token rejected');
t_assert(ib_csrf_verify('') === false, 'empty csrf token rejected');
t_same(ib_login_throttle_delay_for_failures(0), 0.0, 'no delay with 0 failures');
t_same(ib_login_throttle_delay_for_failures(2), 0.0, 'no delay with 2 failures');
t_same(ib_login_throttle_delay_for_failures(3), 0.25, 'progressive delay at 3 failures');
t_same(ib_login_throttle_delay_for_failures(6), 2.0, 'progressive delay capped at 2s');
t_same(ib_login_throttle_delay_for_failures(50), 2.0, 'delay remains bounded');
$now = 1000000;
$pruned = ib_login_throttle_prune([
    'old' => ['attempts' => [$now - 1000]],
    'recent' => ['attempts' => [$now - 10, $now]],
], $now);
t_assert(!isset($pruned['old']) && isset($pruned['recent']), 'throttle prunes expired records');
$many = [];
for ($i = 0; $i < 700; $i++) $many['k' . $i] = ['attempts' => [$now], 'last' => $now];
$limited = ib_login_throttle_prune($many, $now);
t_assert(count($limited) === 500, 'throttle state is bounded to 500 entries');

echo "\n== deployment protection docs/rules ==\n";
$htaccess = file_get_contents($ROOT . '/.htaccess');
t_assert(strpos($htaccess, 'well-known') !== false, '.htaccess exempts only .well-known');
t_assert(strpos($htaccess, 'env\\.php') !== false || strpos($htaccess, 'env.php') !== false, '.htaccess denies env.php');
t_assert(strpos($htaccess, 'sync_state') !== false && strpos($htaccess, 'sync_manifest') !== false, '.htaccess covers sync runtime files');
$readme = file_get_contents($ROOT . '/README.md');
t_assert(strpos($readme, 'location ~ /\\.(?!well-known/)') !== false, 'README includes Nginx dotfile deny rule');
t_assert(strpos($readme, 'php -S') !== false && strpos($readme, '切勿用于生产') !== false, 'README warns PHP built-in server is dev-only');

t_rmdir($tmp);

echo "\n结果: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
