<?php
/**
 * sync_webdav.php - WebDAV 同步引擎
 * =====================================================
 * 把远程 WebDAV 原图同步到本地 webp_cache：
 *   - 图片 (png/jpg/jpeg/webp)：下载 → 等比缩放（宽 > max_width 时）→ 压缩 webp（quality）
 *     → 命名 xxx.原扩展.webp（与现有 webp_cache 命名一致）
 *   - gif：直接复制保留动画，命名 xxx.gif（不压缩，避免丢动画）
 *   - md/txt 等非图片：原样复制，保留原名
 *   - 增量：本地已存在 + 远程 mtime 未变 → 跳过
 *   - 黑名单目录/文件：.seekMeta/.seekTrash/@eaDir/#recycle/.thumbnails/Thumbs.db/.DS_Store
 *
 * 运行方式：
 *   CLI（推荐，一次跑完，不受 max_execution_time 限制）：
 *     php sync_webdav.php [--full]
 *   Web（admin 面板前端轮询分批，单请求 < 45s 安全）：
 *     POST sync_webdav.php?action=list     # 开始：建立任务（CSRF）
 *     POST sync_webdav.php?action=run      # 处理一批（CSRF）
 *     GET  sync_webdav.php?action=status   # 查询进度
 *     POST sync_webdav.php?action=cancel   # 取消（CSRF）
 *     GET  sync_webdav.php?action=config   # 获取配置
 *     POST sync_webdav.php?action=config   # 保存配置（CSRF）
 *
 * 配置优先级：.sync_config.json (admin 面板保存) > 内置默认
 *   .env 仅保留 SYNC_BATCH_SIZE（每批文件数）
 */

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/lib/fs.php';
require_once __DIR__ . '/lib/paths.php';
require_once __DIR__ . '/lib/webdav.php';
require_once __DIR__ . '/lib/security.php';
require_once __DIR__ . '/lib/sync.php';

$env = loadEnv();

// JSON API 模式下把 PHP fatal 转成 JSON 返回，前端能显示具体错误而不是"请求失败"
if (PHP_SAPI !== 'cli') {
    register_shutdown_function(function () {
        $e = error_get_last();
        if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(200);
            }
            echo json_encode(['error' => 'PHP Fatal: ' . $e['message'] . ' @ ' . $e['file'] . ':' . $e['line']], JSON_UNESCAPED_UNICODE);
        }
    });
}

$IS_CLI = (PHP_SAPI === 'cli');

// 本地存储模式：不启用 WebDAV 同步
$storageMode = strtolower(trim((string)($env['STORAGE_MODE'] ?? 'webdav')));
if ($storageMode === 'local') {
    if ($IS_CLI) {
        echo "当前为本地存储模式（STORAGE_MODE=local），未启用 WebDAV 同步。\n";
        exit(1);
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => '当前为本地存储模式，未启用 WebDAV 同步'], JSON_UNESCAPED_UNICODE);
    exit;
}

$remoteBase = $env['WEBDAV_BASE_URL'] ?? '';
$cacheDir   = __DIR__ . '/webp_cache';
$stateFile  = __DIR__ . '/.sync_state.json';
$manifestFile = __DIR__ . '/.sync_manifest.json';
$configFile = __DIR__ . '/.sync_config.json';
$reportFile = __DIR__ . '/.sync_reconcile.json';
$cancelFile = __DIR__ . '/.sync_cancel.json';
$runLockFile = __DIR__ . '/.sync_run.lock';
$stateLockFile = __DIR__ . '/.sync_state.lock';
$manifestLockFile = __DIR__ . '/.sync_manifest.lock';

// ---------- 配置（优先级: .sync_config.json > 默认） ----------
$DEFAULTS = [
    'whitelist' => 'png,jpg,jpeg,webp,gif,md,txt',
    'blacklist' => '.seekMeta,.seekTrash,@eaDir,#recycle,.thumbnails,Thumbs.db,.DS_Store',
    'quality'   => '30',
    'max_width' => '300',
    'batch_size'=> '50',
    'deletion_policy' => 'report',
];

function loadConfig() {
    global $env, $configFile, $DEFAULTS;
    $cfg = $DEFAULTS;
    // 1. .env 仅覆盖 batch_size（少量留给 CLI 的调优项）
    if (isset($env['SYNC_BATCH_SIZE']) && $env['SYNC_BATCH_SIZE'] !== '' && $env['SYNC_BATCH_SIZE'] !== null) {
        $cfg['batch_size'] = $env['SYNC_BATCH_SIZE'];
    }
    // 2. .sync_config.json 覆盖一切（admin 面板保存）
    if (is_file($configFile)) {
        $j = ib_read_json($configFile);
        if (is_array($j)) {
            foreach ($cfg as $k => $v) {
                if (isset($j[$k]) && $j[$k] !== '') $cfg[$k] = (string)$j[$k];
            }
        }
    }
    if (!in_array($cfg['deletion_policy'], ['report', 'prune_manifest', 'delete_local'], true)) {
        $cfg['deletion_policy'] = 'report';
    }
    return $cfg;
}

function saveConfigToFile($cfg) {
    global $configFile;
    $policy = $cfg['deletion_policy'] ?? 'report';
    if (!in_array($policy, ['report', 'prune_manifest', 'delete_local'], true)) $policy = 'report';
    $clean = [
        'whitelist' => $cfg['whitelist'],
        'blacklist' => $cfg['blacklist'],
        'quality'   => (string)(int)$cfg['quality'],
        'max_width' => (string)(int)$cfg['max_width'],
        'batch_size'=> (string)(int)$cfg['batch_size'],
        'deletion_policy' => $policy,
    ];
    return ib_write_json_atomic($configFile, $clean);
}

$cfg = loadConfig();
$WHITELIST = array_values(array_filter(array_map('strtolower', array_map('trim', explode(',', $cfg['whitelist'])))));
$BLACKLIST = array_values(array_filter(array_map('trim', explode(',', $cfg['blacklist']))));
$QUALITY   = max(1, min(100, (int)$cfg['quality']));
$MAX_WIDTH = max(16, (int)$cfg['max_width']);
$BATCH_SIZE= max(1, (int)$cfg['batch_size']);
$DELETION_POLICY = $cfg['deletion_policy'];
$TIME_BUDGET = 40;   // 单批最长处理秒数（Web 模式 300s 内留足余量）
$SCAN_DIRS_PER_BATCH = 20; // 单批最多扫描的远程目录数

// ---------- URL / 状态 / manifest 辅助 ----------
/** href → 规范化本地路径比较串（取 path 部分并保证尾部 /；兼容绝对/相对 href） */
function hrefToPath($href) {
    $dec = rawurldecode($href);
    $p = parse_url($dec, PHP_URL_PATH);
    if ($p !== null) $dec = $p;
    if (substr($dec, -1) !== '/') $dec .= '/';
    return $dec;
}

function loadState() {
    global $stateFile;
    $s = ib_read_json($stateFile);
    return is_array($s) ? $s : null;
}
function saveState($s) {
    global $stateFile;
    $s['updated_at'] = time();
    return ib_write_json_atomic($stateFile, $s);
}
function loadManifest() {
    global $manifestFile;
    $m = ib_read_json($manifestFile, $corrupt);
    if (!is_array($m)) {
        if ($corrupt) error_log('[image_browser] manifest corrupt, treating as empty');
        return [];
    }
    return $m;
}
function saveManifest($m) {
    global $manifestFile, $manifestLockFile;
    $lock = ib_lock_acquire($manifestLockFile, true, LOCK_EX);
    $ok = ib_write_json_atomic($manifestFile, $m);
    if ($lock) ib_lock_release($lock);
    return $ok;
}

function writeCancelMarker($taskId) {
    global $cancelFile;
    return ib_write_json_atomic($cancelFile, ['task_id' => (string)$taskId, 'time' => time()]);
}
function clearCancelMarker($taskId = null) {
    global $cancelFile;
    if (!is_file($cancelFile)) return;
    if ($taskId === null) { @unlink($cancelFile); return; }
    $c = ib_read_json($cancelFile);
    if (!is_array($c) || (string)($c['task_id'] ?? '') === (string)$taskId) @unlink($cancelFile);
}
function isCancelRequested($taskId) {
    global $cancelFile;
    if (!is_file($cancelFile)) return false;
    $c = ib_read_json($cancelFile);
    return is_array($c) && (string)($c['task_id'] ?? '') === (string)$taskId;
}

// ---------- WebDAV PROPFIND ----------
function davPropfind($url) {
    global $env;
    $error = null;
    return ib_webdav_propfind($env, $url, $error);
}

/** 解析 PROPFIND 207 响应 → ['dirs'=>[href...], 'files'=>[ ['name','href','mtime','size'] ...]] */
function parsePropfind($xml) {
    $doc = @simplexml_load_string($xml);
    if ($doc === false) return null;
    // 注意：registerXPathNamespace 只对当前对象生效，xpath() 返回的子元素
    // 不继承注册，必须对每个子元素（$r、$ps）也注册，否则 dav: 前缀报
    // "Undefined namespace prefix"（服务器返回大写 D: 前缀时尤其常见）
    $doc->registerXPathNamespace('dav', 'DAV:');
    $responses = $doc->xpath('//dav:response');
    $dirs = []; $files = [];
    foreach ($responses as $r) {
        $r->registerXPathNamespace('dav', 'DAV:');
        $href = '';
        $hrefNodes = $r->xpath('dav:href');
        if ($hrefNodes && count($hrefNodes) > 0) $href = trim((string)$hrefNodes[0]);
        if ($href === '') continue;

        $isDir = false;
        $hrefName = rawurldecode(basename(rtrim($href, '/')));
        $displayName = '';
        $mtime = ''; $size = '';
        $propstats = $r->xpath('dav:propstat');
        foreach ($propstats as $ps) {
            $ps->registerXPathNamespace('dav', 'DAV:');
            $status = '';
            $st = $ps->xpath('dav:status');
            if ($st && count($st) > 0) $status = trim((string)$st[0]);
            if (stripos($status, '200') === false) continue;
            $rt = $ps->xpath('dav:prop/dav:resourcetype/dav:collection');
            if ($rt && count($rt) > 0) $isDir = true;
            $dn = $ps->xpath('dav:prop/dav:displayname');
            if ($dn && count($dn) > 0 && trim((string)$dn[0]) !== '') $displayName = trim((string)$dn[0]);
            $ml = $ps->xpath('dav:prop/dav:getlastmodified');
            if ($ml && count($ml) > 0) $mtime = trim((string)$ml[0]);
            $cl = $ps->xpath('dav:prop/dav:getcontentlength');
            if ($cl && count($cl) > 0) $size = trim((string)$cl[0]);
        }
        // 以 href 的实际路径段作为文件名（displayname 仅作兜底），避免与下载 URL 不一致
        $name = $hrefName !== '' ? $hrefName : $displayName;
        if ($isDir) $dirs[] = $href;
        else $files[] = ['name' => $name, 'href' => $href, 'mtime' => $mtime, 'size' => (int)$size];
    }
    return ['dirs' => $dirs, 'files' => $files];
}

// ---------- 下载文件（流式写入临时文件，手动处理安全重定向） ----------
function downloadFile($url, $dest) {
    global $env;
    $error = null;
    $ok = ib_webdav_download($env, $url, $dest, $error);
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => ($error ?: '下载失败')];
}

// ---------- 压缩为 webp（等比缩放 + quality） ----------
function compressToWebp($srcPath, $destPath, $quality, $maxWidth) {
    $info = @getimagesize($srcPath);
    if (!$info) return false;
    $w = $info[0]; $h = $info[1];
    switch ($info[2]) {
        case IMAGETYPE_PNG:  $img = @imagecreatefrompng($srcPath);  break;
        case IMAGETYPE_JPEG: $img = @imagecreatefromjpeg($srcPath); break;
        case IMAGETYPE_WEBP: $img = @imagecreatefromwebp($srcPath); break;
        default: return false;
    }
    if (!$img) return false;

    if ($w > $maxWidth) {
        $nh = max(1, (int)round($h * $maxWidth / $w));
        $dst = @imagecreatetruecolor($maxWidth, $nh);
        if (!$dst) { @imagedestroy($img); return false; }
        @imagealphablending($dst, false);
        @imagesavealpha($dst, true);
        $trans = @imagecolorallocatealpha($dst, 0, 0, 0, 127);
        @imagefill($dst, 0, 0, $trans);
        @imagecopyresampled($dst, $img, 0, 0, 0, 0, $maxWidth, $nh, $w, $h);
        @imagedestroy($img);
        $img = $dst;
    }
    $ok = @imagewebp($img, $destPath, $quality);
    @imagedestroy($img);
    return $ok;
}

// ---------- 计算本地目标文件名 ----------
function localTargetName($fileName, $ext) {
    if ($ext === 'gif') return $fileName;            // gif 直接复制保留动画
    if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) return $fileName . '.webp'; // 图片压缩 → xxx.原扩展.webp
    return $fileName;                                 // md/txt 等原样复制
}

// ============================================================
// Web 鉴权 / CSRF / HTTP 方法
// ============================================================
$action = $IS_CLI ? 'cli' : (string)($_GET['action'] ?? 'status');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if (!$IS_CLI) {
    header('Content-Type: application/json; charset=utf-8');
    // JSON API 不允许任何 PHP 输出混入响应体（线上 display_errors=On 会污染 JSON）
    @ini_set('display_errors', '0');
    @ini_set('log_errors', '1');
    // GD 解码高清原图需要较多内存（4000px PNG ≈ 64MB+），尽力提高限制（共享主机可能禁止）
    @ini_set('memory_limit', '512M');

    ib_session_start();
    $authState = ib_session_validate_admin();
    if ($authState !== 'ok') {
        http_response_code(401);
        echo json_encode(['error' => '未登录或会话已过期'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!in_array($action, ['config', 'status', 'list', 'run', 'cancel'], true)) {
        http_response_code(400);
        echo json_encode(['error' => '未知 action'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (in_array($action, ['list', 'run', 'cancel'], true)) {
        if ($method !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            echo json_encode(['error' => '该操作仅支持 POST 请求'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!ib_csrf_verify()) {
            http_response_code(403);
            echo json_encode(['error' => 'CSRF 校验失败，请刷新页面重试'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        session_write_close();
    } elseif ($action === 'config') {
        if ($method === 'POST') {
            if (!ib_csrf_verify()) {
                http_response_code(403);
                echo json_encode(['error' => 'CSRF 校验失败，请刷新页面重试'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            session_write_close();
        } elseif ($method === 'GET') {
            session_write_close();
        } else {
            http_response_code(405);
            header('Allow: GET, POST');
            echo json_encode(['error' => '不支持的请求方法'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    } elseif ($action === 'status') {
        if ($method !== 'GET') {
            http_response_code(405);
            header('Allow: GET');
            echo json_encode(['error' => 'status 仅支持 GET'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        session_write_close();
    }
}

// ---------- 配置 ----------
if ($action === 'config') {
    if (!$IS_CLI && $method === 'POST') {
        $new = loadConfig();
        foreach (['whitelist', 'blacklist', 'quality', 'max_width', 'batch_size', 'deletion_policy'] as $k) {
            if (isset($_POST[$k])) $new[$k] = trim((string)$_POST[$k]);
        }
        if (!in_array($new['deletion_policy'], ['report', 'prune_manifest', 'delete_local'], true)) {
            $new['deletion_policy'] = 'report';
        }
        if (saveConfigToFile($new)) {
            $saved = loadConfig();
            echo json_encode(['ok' => true, 'config' => $saved], JSON_UNESCAPED_UNICODE);
        } else {
            echo json_encode(['error' => '配置保存失败（目录不可写？）'], JSON_UNESCAPED_UNICODE);
        }
    } else {
        echo json_encode(['ok' => true, 'config' => loadConfig()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ---------- 状态 ----------
function buildPublicState($s) {
    if (!$s) return ['phase' => 'idle', 'message' => '暂无任务'];
    $total = count($s['pending'] ?? []);
    $done  = (int)($s['done_idx'] ?? 0);
    return [
        'phase' => $s['phase'] ?? 'idle',
        'message' => $s['message'] ?? '',
        'task_id' => $s['task_id'] ?? null,
        'pending_total' => $total,
        'done_idx' => $done,
        'progress' => $total > 0 ? round($done * 100 / $total, 1) : 0,
        'stats' => $s['stats'] ?? [],
        'scanned_dirs' => (int)($s['scanned_dirs'] ?? 0),
        'full' => !empty($s['full']),
        'cancel_requested' => !empty($s['cancel_requested']),
        'started_at' => $s['started_at'] ?? null,
        'finished_at' => $s['finished_at'] ?? null,
        'reconcile' => $s['reconcile'] ?? null,
    ];
}

if ($action === 'status') {
    $s = loadState();
    if (!$s) { echo json_encode(['phase' => 'idle', 'message' => '暂无任务'], JSON_UNESCAPED_UNICODE); exit; }
    echo json_encode(buildPublicState($s), JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- 取消 ----------
if ($action === 'cancel') {
    $stateLock = ib_lock_acquire($stateLockFile, true, LOCK_EX);
    $s = loadState();
    if (!$s) {
        if ($stateLock) ib_lock_release($stateLock);
        echo json_encode(['error' => '任务不存在'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $phase = $s['phase'] ?? '';
    if ($phase === 'done' || $phase === 'cancelled') {
        if ($stateLock) ib_lock_release($stateLock);
        echo json_encode(['ok' => true, 'phase' => $phase], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $taskId = (string)($s['task_id'] ?? '');
    if ($taskId !== '') writeCancelMarker($taskId);

    // 尝试获取运行锁：拿到说明没有 worker 在跑，可直接把状态置为 cancelled
    $runLock = ib_lock_acquire($runLockFile, false, LOCK_EX);
    if ($runLock) {
        $s['phase'] = 'cancelled';
        $s['message'] = '已取消';
        $s['cancel_requested'] = true;
        $s['finished_at'] = time();
        unset($s['seen']);
        saveState($s);
        ib_lock_release($runLock);
        if ($stateLock) ib_lock_release($stateLock);
        clearCancelMarker($taskId);
        echo json_encode(['ok' => true, 'phase' => 'cancelled'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($stateLock) ib_lock_release($stateLock);
    echo json_encode(['ok' => true, 'phase' => $phase, 'message' => '取消请求已提交，等待当前批次结束'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- 创建任务状态 ----------
function createInitialState($isFull, $remoteBase) {
    $rootHref = rawurldecode(parse_url($remoteBase, PHP_URL_PATH) ?? '/');
    if (substr($rootHref, -1) !== '/') $rootHref .= '/';
    return [
        'task_id' => bin2hex(random_bytes(8)),
        'phase' => 'running',
        'message' => '扫描目录中…',
        'dir_queue' => [['href' => $rootHref, 'rel' => '']],
        'pending' => [],
        'done_idx' => 0,
        'stats' => ['success' => 0, 'skip' => 0, 'fail' => 0, 'bytes' => 0],
        'scanned_dirs' => 0,
        'started_at' => time(),
        'finished_at' => null,
        'full' => (bool)$isFull,
        'seen' => [],
        'scan_errors' => 0,
        'cancel_requested' => false,
        'reconcile' => null,
    ];
}

// ---------- 开始任务（Web list / CLI） ----------
if ($action === 'list' || $action === 'cli') {
    if ($remoteBase === '') {
        $msg = 'WEBDAV_BASE_URL 未配置';
        if ($IS_CLI) { echo $msg . "\n"; exit(1); }
        echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE); exit;
    }
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0755, true);
        if (!is_dir($cacheDir)) {
            $msg = "webp_cache 目录创建失败: $cacheDir";
            if ($IS_CLI) { echo $msg . "\n"; exit(1); }
            echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE); exit;
        }
    }
    $isFull = false;
    if ($IS_CLI) {
        $isFull = in_array('--full', $argv ?? [], true);
    } else {
        $isFull = isset($_GET['full']) && $_GET['full'] === '1';
    }

    $runLock = ib_lock_acquire($runLockFile, false, LOCK_EX);
    if (!$runLock) {
        $msg = '已有同步任务正在运行（另一个页面或 CLI？），请勿同时运行多个同步';
        if ($IS_CLI) { echo $msg . "\n"; exit(1); }
        http_response_code(409);
        echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE); exit;
    }
    $stateLock = ib_lock_acquire($stateLockFile, true, LOCK_EX);
    $existing = loadState();
    if ($existing && ($existing['phase'] ?? '') === 'running') {
        if ($stateLock) ib_lock_release($stateLock);
        ib_lock_release($runLock);
        $msg = '已有同步任务正在进行，请等待完成或先取消';
        if ($IS_CLI) { echo $msg . "\n"; exit(1); }
        http_response_code(409);
        echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE); exit;
    }
    $state = createInitialState($isFull, $remoteBase);
    clearCancelMarker(null);
    saveState($state);
    if ($stateLock) ib_lock_release($stateLock);

    if (!$IS_CLI) {
        ib_lock_release($runLock);
        echo json_encode(['ok' => true, 'phase' => 'running', 'message' => '任务已建立', 'full' => $isFull, 'task_id' => $state['task_id']], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // CLI：保持 runLock 直到循环结束
    echo "开始同步: $remoteBase" . ($isFull ? " [全量]" : " [增量]") . "\n";
    $t0 = microtime(true);
    while ($state && ($state['phase'] ?? '') === 'running') {
        $state = runBatch($state);
        saveState($state);
        $totalAll = count($state['pending'] ?? []);
        $done = (int)($state['done_idx'] ?? 0);
        $pct = $totalAll > 0 ? round($done * 100 / $totalAll, 1) : 0;
        $el = round(microtime(true) - $t0);
        printf("\r  已扫描目录 %d · 待处理 %d · 已完成 %d (%.1f%%) · 成功 %d / 跳过 %d / 失败 %d · %ds",
            $state['scanned_dirs'] ?? 0,
            $totalAll,
            $done,
            $pct,
            $state['stats']['success'] ?? 0,
            $state['stats']['skip'] ?? 0,
            $state['stats']['fail'] ?? 0,
            $el);
        if (($state['phase'] ?? '') === 'done') break;
        if (($state['phase'] ?? '') === 'cancelled') break;
    }
    echo "\n";
    if ($state) {
        echo ($state['phase'] === 'done' ? "✅ 同步完成: " : "⚠️ 同步中断: ")
            . "成功 {$state['stats']['success']} · 跳过 {$state['stats']['skip']} · 失败 {$state['stats']['fail']} · 下载 " . round(($state['stats']['bytes'] ?? 0)/1048576, 1) . " MB\n";
        clearCancelMarker($state['task_id'] ?? null);
    } else {
        echo "❌ 无任务状态\n";
    }
    ib_lock_release($runLock);
    exit(0);
}

// ---------- 处理一批（Web run 或 CLI 循环调用） ----------
function runBatch($state) {
    global $WHITELIST, $BLACKLIST, $QUALITY, $MAX_WIDTH, $BATCH_SIZE, $TIME_BUDGET, $SCAN_DIRS_PER_BATCH;
    global $cacheDir, $cacheReal, $remoteBase, $manifestFile, $reportFile, $DELETION_POLICY;

    $cacheReal = realpath($cacheDir);
    if ($cacheReal === false) $cacheReal = $cacheDir;

    $startTime = microtime(true);
    $isFull = !empty($state['full']);
    $taskId = (string)($state['task_id'] ?? '');
    $cancelled = false;
    if ($taskId !== '' && isCancelRequested($taskId)) $cancelled = true;
    if (!isset($state['seen']) || !is_array($state['seen'])) $state['seen'] = [];
    if (!isset($state['scan_errors'])) $state['scan_errors'] = 0;

    // 每批仅加载一次 manifest，批末统一原子写回（不再逐文件全量读写）
    $manifest = loadManifest();
    $manifestDirty = false;

    // 阶段 1: 扫描远程目录（每批最多 SCAN_DIRS_PER_BATCH 个）
    $scanned = 0;
    while (!$cancelled && !empty($state['dir_queue']) && $scanned < $SCAN_DIRS_PER_BATCH && (microtime(true) - $startTime) < $TIME_BUDGET) {
        if ($taskId !== '' && isCancelRequested($taskId)) { $cancelled = true; break; }
        $dir = array_shift($state['dir_queue']);
        $href = $dir['href'] ?? '';
        $rel = $dir['rel'] ?? '';
        $url = ib_encode_webdav_url($remoteBase, ltrim($rel, '/'));
        $xml = davPropfind($url);
        $state['scanned_dirs'] = ($state['scanned_dirs'] ?? 0) + 1;
        if ($xml === false) {
            // 单个目录失败不中断，记录后继续
            $state['stats']['fail'] = ($state['stats']['fail'] ?? 0) + 1;
            $state['scan_errors'] = (int)$state['scan_errors'] + 1;
            continue;
        }
        $parsed = parsePropfind($xml);
        if ($parsed === null) {
            $state['stats']['fail'] = ($state['stats']['fail'] ?? 0) + 1;
            $state['scan_errors'] = (int)$state['scan_errors'] + 1;
            continue;
        }

        // PROPFIND depth=1 会把「请求资源自身」也返回（根目录），必须跳过
        $dirSelf = hrefToPath($url);

        foreach ($parsed['dirs'] as $subHref) {
            if (hrefToPath($subHref) === $dirSelf) continue; // 跳过自身
            $subName = rawurldecode(basename(rtrim($subHref, '/')));
            if (!ib_is_safe_filename($subName)) continue;
            $subRel = ($rel === '') ? $subName : $rel . '/' . $subName;
            if (in_array($subName, $BLACKLIST, true)) continue; // 黑名单目录
            $state['dir_queue'][] = ['href' => $subHref, 'rel' => $subRel];
        }
        foreach ($parsed['files'] as $f) {
            $name = (string)($f['name'] ?? '');
            if (!ib_is_safe_filename($name)) continue;
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($ext, $WHITELIST, true)) continue;   // 白名单过滤
            if (in_array($name, $BLACKLIST, true)) continue;   // 黑名单文件
            $fileRel = ($rel === '') ? $name : $rel . '/' . $name;
            if (ib_normalize_relative_path($fileRel, false) === false) continue;
            $state['pending'][] = [
                'rel' => $fileRel,
                'name' => $name,
                'ext' => $ext,
                'mtime' => (string)($f['mtime'] ?? ''),
                'size' => (int)($f['size'] ?? 0),
            ];
            // 记录本次扫描观察到的远端文件（用于完成后的删除对账）
            $state['seen'][$fileRel] = [
                'mtime' => (string)($f['mtime'] ?? ''),
                'size' => (int)($f['size'] ?? 0),
            ];
        }
        $scanned++;
    }

    // 阶段 2: 处理待下载文件（每批最多 BATCH_SIZE 个）
    $processed = 0;
    while (!$cancelled && ($state['done_idx'] ?? 0) < count($state['pending']) && $processed < $BATCH_SIZE && (microtime(true) - $startTime) < $TIME_BUDGET) {
        if ($taskId !== '' && isCancelRequested($taskId)) { $cancelled = true; break; }
        $idx = (int)$state['done_idx'];
        $item = $state['pending'][$idx];
        $state['done_idx'] = $idx + 1;
        $processed++;

        $relNorm = ib_normalize_relative_path($item['rel'], false);
        if ($relNorm === false) { $state['stats']['fail']++; continue; }
        $relDir = dirname($relNorm);
        if ($relDir === '.') $relDir = '';

        $dirErr = null;
        $localDirReal = ib_resolve_under_root($cacheDir, $relDir, $dirErr);
        if ($localDirReal === false && $dirErr === 'not_found') {
            $targetDirPath = $cacheDir . ($relDir !== '' ? DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir) : '');
            if (@mkdir($targetDirPath, 0755, true)) {
                $localDirReal = realpath($targetDirPath);
            }
        }
        if ($localDirReal === false || !is_dir($localDirReal) || !ib_path_within_root($cacheReal, $localDirReal)) {
            $state['stats']['fail']++;
            continue;
        }

        $targetName = localTargetName($item['name'], $item['ext']);
        if (!ib_is_safe_filename($targetName)) { $state['stats']['fail']++; continue; }
        $targetPath = $localDirReal . DIRECTORY_SEPARATOR . $targetName;
        if (is_link($targetPath)) { $state['stats']['fail']++; continue; }

        // 增量跳过（全量模式忽略 manifest）
        $already = !$isFull && isset($manifest[$item['rel']]);
        $mtimeSame = $already && ((string)($manifest[$item['rel']]['mtime'] ?? '') === (string)($item['mtime'] ?? ''));
        $sizeSame = $already && (!isset($manifest[$item['rel']]['size']) || ((int)$manifest[$item['rel']]['size'] === (int)($item['size'] ?? 0)));
        if ($already && $mtimeSame && $sizeSame && file_exists($targetPath)) {
            $state['stats']['skip']++;
            continue;
        }

        $tmpDl = $localDirReal . DIRECTORY_SEPARATOR . '.sync_dl_' . bin2hex(random_bytes(6));
        $tmpOut = $localDirReal . DIRECTORY_SEPARATOR . '.sync_out_' . bin2hex(random_bytes(6));
        $url = ib_encode_webdav_url($remoteBase, ltrim($item['rel'], '/'));
        $dl = downloadFile($url, $tmpDl);
        if (!$dl['ok']) {
            @unlink($tmpDl);
            $state['stats']['fail']++;
            continue;
        }

        $bytes = (int)@filesize($tmpDl);
        $okWrite = false;
        $isImage = in_array($item['ext'], ['png', 'jpg', 'jpeg', 'webp'], true);
        if ($isImage) {
            $compressed = compressToWebp($tmpDl, $tmpOut, $QUALITY, $MAX_WIDTH);
            if ($compressed && is_file($tmpOut) && @filesize($tmpOut) > 0 && @getimagesize($tmpOut) !== false) {
                $okWrite = ib_replace_file($tmpOut, $targetPath);
            }
        } else {
            // gif / md / txt：临时文件校验后原子替换
            $okWrite = ib_replace_file($tmpDl, $targetPath);
        }
        @unlink($tmpDl);
        @unlink($tmpOut);

        if (!$okWrite) {
            $state['stats']['fail']++;
            continue;
        }

        $manifest[$item['rel']] = [
            'mtime' => (string)($item['mtime'] ?? ''),
            'size' => (int)($item['size'] ?? 0),
            'local' => $targetName,
        ];
        $manifestDirty = true;
        $state['stats']['success']++;
        $state['stats']['bytes'] += $bytes;
    }

    // 检查点：目录与文件循环结束前再确认一次取消标记
    if (!$cancelled && $taskId !== '' && isCancelRequested($taskId)) $cancelled = true;

    // 完成 / 取消判断
    if ($cancelled) {
        $state['phase'] = 'cancelled';
        $state['message'] = '已取消';
        $state['cancel_requested'] = true;
        $state['finished_at'] = time();
    } elseif (empty($state['dir_queue']) && (int)($state['done_idx'] ?? 0) >= count($state['pending'])) {
        $state['phase'] = 'done';
        $state['message'] = '同步完成';
        $state['finished_at'] = time();
    } else {
        $state['message'] = '处理中…';
    }

    if ($manifestDirty) saveManifest($manifest);

    // 仅完整成功扫描才进行远端删除对账
    if ($state['phase'] === 'done') {
        if ((int)$state['scan_errors'] === 0 && isset($state['seen']) && is_array($state['seen'])) {
            $report = ib_reconcile_manifest($manifest, $state['seen']);
            $report['generated_at'] = time();
            $report['task_id'] = $taskId;
            $report['authoritative'] = true;
            $report['deletion_policy'] = $DELETION_POLICY;

            $deleted = 0;
            $pruned = 0;
            if ($DELETION_POLICY === 'delete_local' || $DELETION_POLICY === 'prune_manifest') {
                $missing = $report['missing'] ?? [];
                if ($DELETION_POLICY === 'delete_local') {
                    foreach ($missing as $mrel) {
                        if (!isset($manifest[$mrel])) continue;
                        $entry = $manifest[$mrel];
                        $localName = (string)($entry['local'] ?? '');
                        if (!ib_is_safe_filename($localName)) continue;
                        $mDir = dirname($mrel);
                        if ($mDir === '.') $mDir = '';
                        $localRel = $mDir === '' ? $localName : $mDir . '/' . $localName;
                        $candidate = $cacheReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $localRel);
                        if (is_link($candidate)) continue;
                        $realCandidate = realpath($candidate);
                        if ($realCandidate !== false && is_file($realCandidate) && ib_path_within_root($cacheReal, $realCandidate)) {
                            if (@unlink($realCandidate)) $deleted++;
                        }
                    }
                }
                $pruned = ib_manifest_remove_missing($manifest, $missing);
                if ($pruned > 0) saveManifest($manifest);
            }
            $report['pruned'] = $pruned;
            $report['deleted_local'] = $deleted;
            ib_write_json_atomic($reportFile, $report);

            $state['reconcile'] = [
                'authoritative' => true,
                'generated_at' => $report['generated_at'],
                'policy' => $DELETION_POLICY,
                'counts' => $report['counts'],
                'pruned' => $pruned,
                'deleted_local' => $deleted,
                'report_file' => '.sync_reconcile.json',
            ];
        } else {
            $state['reconcile'] = [
                'authoritative' => false,
                'reason' => '扫描存在失败目录，未进行远端删除对账',
            ];
        }
        unset($state['seen']);
    } elseif ($state['phase'] === 'cancelled') {
        unset($state['seen']);
    }

    return $state;
}

// ---------- Web run ----------
if ($action === 'run') {
    $runLock = ib_lock_acquire($runLockFile, false, LOCK_EX);
    if (!$runLock) {
        http_response_code(409);
        echo json_encode(['error' => '另一同步批次正在运行，请勿同时打开多个同步页面'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $stateLock = ib_lock_acquire($stateLockFile, true, LOCK_EX);
    $s = loadState();
    if ($stateLock) ib_lock_release($stateLock);
    if (!$s) {
        ib_lock_release($runLock);
        http_response_code(404);
        echo json_encode(['error' => '任务不存在，请先开始同步'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $phase = $s['phase'] ?? '';
    if ($phase === 'done') {
        ib_lock_release($runLock);
        echo json_encode(buildPublicState($s), JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($phase === 'cancelled') {
        ib_lock_release($runLock);
        echo json_encode(buildPublicState($s), JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($phase !== 'running') {
        ib_lock_release($runLock);
        echo json_encode(['error' => '任务状态异常'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $s['last_run_at'] = time();
    $s = runBatch($s);
    saveState($s);
    if (in_array($s['phase'], ['done', 'cancelled'], true)) {
        clearCancelMarker($s['task_id'] ?? null);
    }
    ib_lock_release($runLock);
    echo json_encode(buildPublicState($s), JSON_UNESCAPED_UNICODE);
    exit;
}

// 未知 action（CLI 已在上方处理）
echo json_encode(['error' => '未知 action'], JSON_UNESCAPED_UNICODE);
