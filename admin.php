<?php
/**
 * admin.php - Admin 管理面板
 * 功能：
 *   1. 查看后端缓存状态（目录树 / 图片元数据 / 文件名搜索索引）
 *   2. 强制重建目录树、清空全部缓存
 *   3. webdav 模式下：WebDAV 同步任务（配置 + 增量/全量）
 *
 * 鉴权：ADMIN_TOKEN 在 .env 中配置（见 .env.example）
 * 访问：http://你的地址/admin.php
 */

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/lib/fs.php';
require_once __DIR__ . '/lib/security.php';
require_once __DIR__ . '/lib/sync.php';
require_once __DIR__ . '/lib/webdav.php';

ib_session_start();

$env = loadEnv();
$adminToken = $env['ADMIN_TOKEN'] ?? '';
$cacheDir = __DIR__ . '/webp_cache';
$manifestFile = __DIR__ . '/.sync_manifest.json';
$reportFile = __DIR__ . '/.sync_reconcile.json';
$runLockFile = __DIR__ . '/.sync_run.lock';
$manifestLockFile = __DIR__ . '/.sync_manifest.lock';

// 图片根目录缺失时自动创建
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}

// 存储模式：local=网站本地原图；webdav=远程拉取同步（默认）
$storageMode = strtolower(trim((string)($env['STORAGE_MODE'] ?? 'webdav')));
$isWebdav = ($storageMode !== 'local');

// 未配置 token 时直接拒绝（安全兜底）
if ($adminToken === '' || $adminToken === 'change_me_to_a_long_random_string') {
    $fatal = '未配置 ADMIN_TOKEN，请在 .env 中设置一个强随机口令（参考 .env.example）。';
}
$tokenConfigured = !isset($fatal);
$insecureTls = ib_webdav_insecure_enabled($env);

// ---------- 会话超时校验 ----------
$authState = ib_session_validate_admin();
$loginError = '';
if ($authState === 'expired' || !empty($_SESSION['_auth_expired'])) {
    $loginError = '会话已过期，请重新登录';
    unset($_SESSION['_auth_expired']);
}
ib_csrf_token();

// ---------- 处理登录 / 登出 ----------
$isLogin = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $postAction = (string)$_POST['action'];
    if ($postAction === 'login') {
        if (!ib_csrf_verify($_POST['csrf'] ?? '')) {
            $loginError = '页面已过期，请刷新后重试';
        } elseif (!$tokenConfigured) {
            $loginError = '后台口令未正确配置';
        } else {
            $ip = ib_client_ip();
            ib_login_throttle_delay($ip);
            if (hash_equals($adminToken, (string)($_POST['token'] ?? ''))) {
                ib_session_mark_admin();
                ib_login_throttle_clear($ip);
                $isLogin = true;
                $loginError = '';
            } else {
                ib_login_throttle_record_failure($ip);
                $loginError = '口令错误';
            }
        }
    } elseif ($postAction === 'logout') {
        if (ib_csrf_verify($_POST['csrf'] ?? '')) {
            ib_session_logout();
            ib_session_start();
            ib_csrf_token();
            $loginError = '';
        } else {
            $loginError = 'CSRF 校验失败，请刷新页面重试';
        }
    }
}

$authed = !empty($_SESSION['admin_authed']);
$csrfToken = ib_csrf_token();

// ---------- 缓存状态 ----------
$cacheFiles = [
    '.folder_tree_cache.json'   => '目录树缓存（getTree）',
    '.images_meta_cache.json'   => '图片元数据缓存（getImages）',
    '.name_index_cache.json'    => '文件名搜索索引（search）',
];

/** 构建缓存状态数组（所有键均有默认值，避免 undefined key） */
function buildCacheStats($cacheFiles) {
    $stats = [];
    foreach ($cacheFiles as $file => $desc) {
        $path = __DIR__ . '/' . $file;
        $stat = ['file' => $file, 'desc' => $desc, 'exists' => false, 'size' => 0, 'mtime' => null, 'age' => null, 'valid' => false];
        if (is_file($path)) {
            $stat['exists'] = true;
            $stat['size'] = filesize($path);
            $stat['mtime'] = filemtime($path);
            $raw = @file_get_contents($path);
            $decoded = json_decode($raw, true);
            // 顶层带 timestamp 的是目录树/搜索索引（writeCacheFile 格式）；
            // 否则可能是元数据缓存（key => ['timestamp'=>.., 'images'=>..] 映射表），
            // 取其中最新条目的 timestamp 作为整体新鲜度，若仍取不到则回退到文件 mtime。
            $ts = null;
            if (is_array($decoded)) {
                if (isset($decoded['timestamp']) && is_int($decoded['timestamp'])) {
                    $ts = $decoded['timestamp'];
                } else {
                    foreach ($decoded as $v) {
                        if (is_array($v) && isset($v['timestamp']) && is_int($v['timestamp'])) {
                            $ts = max($ts ?? 0, $v['timestamp']);
                        }
                    }
                }
            }
            if ($ts === null) $ts = filemtime($path);
            $stat['age'] = $ts ? time() - $ts : null;
            $stat['valid'] = $ts !== null && (time() - $ts) <= 30 * 24 * 3600;
        }
        $stats[] = $stat;
    }
    return $stats;
}

$cacheStats = buildCacheStats($cacheFiles);

// ---------- 图片统计 ----------
$imageCount = 0;
if (is_dir($cacheDir)) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && preg_match('/\.(webp|jpg|jpeg|png|gif)$/i', $f->getFilename())) $imageCount++;
        if ($imageCount >= 100000) break;
    }
}

// ---------- 处理操作 ----------
$actionMsg = '';
$actionOk = false;
if ($authed && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && !in_array($_POST['action'], ['login', 'logout'], true)) {
    $act = $_POST['action'];
    if (!ib_csrf_verify($_POST['csrf'] ?? '')) {
        $actionMsg = 'CSRF 校验失败，请刷新页面重试';
    } else {
        switch ($act) {
            case 'clear_all':
                foreach (array_keys($cacheFiles) as $f) @unlink(__DIR__ . '/' . $f);
                $actionMsg = '所有缓存已清空';
                $actionOk = true;
                break;
            case 'rebuild_tree':
                // 强制重建目录树：清缓存后调 getTree&refresh=true 立即重建
                @unlink(__DIR__ . '/.folder_tree_cache.json');
                $scheme = ib_is_https() ? 'https' : 'http';
                $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
                $resp = @file_get_contents($base . '/api.php?action=getTree&refresh=true');
                $actionMsg = $resp !== false ? '目录树已强制重建' : '缓存已清空（但自动重建请求失败，请手动刷新页面触发）';
                $actionOk = $resp !== false;
                break;
            case 'cleanup_manifest':
                // 仅清理最近完整扫描报告中的孤立 manifest 条目，不删除本地图片
                $runLock = ib_lock_acquire($runLockFile, false, LOCK_EX);
                if (!$runLock) {
                    $actionMsg = '同步任务正在运行，请等待结束后再清理孤立 manifest 条目';
                } else {
                    $res = ib_cleanup_orphan_manifest($manifestFile, $reportFile, $manifestLockFile);
                    ib_lock_release($runLock);
                    if (!$res['ok']) {
                        $actionMsg = $res['error'];
                    } else {
                        $actionOk = true;
                        $actionMsg = $res['removed'] > 0
                            ? '已清理 ' . $res['removed'] . ' 条孤立 manifest 条目（未删除本地图片）'
                            : '没有需要清理的孤立 manifest 条目';
                    }
                }
                break;
        }
        // 操作后刷新状态
        $cacheStats = buildCacheStats($cacheFiles);
    }
}

$csrfToken = ib_csrf_token();

// 最近一次完整扫描对账报告（Admin 展示 / 清理依据）
$reconcileReport = null;
if ($isWebdav && is_file($reportFile)) {
    $r = ib_read_json($reportFile);
    if (is_array($r)) $reconcileReport = $r;
}

// ---------- 工具函数 ----------
function fmtSize($b) {
    if ($b >= 1048576) return number_format($b / 1048576, 2) . ' MB';
    if ($b >= 1024) return number_format($b / 1024, 1) . ' KB';
    return $b . ' B';
}
function fmtAge($sec) {
    if ($sec === null) return '--';
    if ($sec < 60) return $sec . ' 秒前';
    if ($sec < 3600) return floor($sec / 60) . ' 分钟前';
    if ($sec < 86400) return floor($sec / 3600) . ' 小时前';
    return floor($sec / 86400) . ' 天前';
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="<?= h($csrfToken) ?>">
<title>Admin · 图片浏览器</title>
<style>
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:#0f172a;color:#e2e8f0;margin:0;padding:24px;min-height:100vh;}
h1{font-size:22px;margin:0 0 8px;}
.sub{color:#94a3b8;font-size:14px;margin-bottom:24px;}
.card{background:#1e293b;border:1px solid #334155;border-radius:12px;padding:20px;max-width:860px;margin-bottom:16px;}
.card h2{font-size:16px;margin:0 0 16px;color:#f1f5f9;}
table{width:100%;border-collapse:collapse;font-size:13px;}
th,td{text-align:left;padding:10px 8px;border-bottom:1px solid #334155;vertical-align:middle;}
th{color:#94a3b8;font-weight:600;font-size:12px;}
.badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;font-weight:600;}
.badge.ok{background:#14532d;color:#86efac;}
.badge.expired{background:#7f1d1d;color:#fca5a5;}
.badge.none{background:#334155;color:#cbd5e1;}
.btn{display:inline-block;padding:8px 14px;border-radius:8px;border:none;cursor:pointer;font-size:13px;font-weight:600;text-decoration:none;margin:4px 6px 4px 0;}
.btn-primary{background:#2563eb;color:#fff;}
.btn-danger{background:#dc2626;color:#fff;}
.btn-ghost{background:#334155;color:#e2e8f0;}
.btn:hover{opacity:.85;}
.msg{padding:10px 14px;border-radius:8px;margin-bottom:16px;font-size:14px;}
.msg.ok{background:#14532d;color:#86efac;}
.msg.err{background:#7f1d1d;color:#fca5a5;}
.msg.warn{background:#78350f;color:#fcd34d;}
.login-box{max-width:360px;margin:80px auto;background:#1e293b;border-radius:12px;padding:28px;}
.login-box h2{margin:0 0 16px;font-size:18px;}
.login-box input{width:100%;box-sizing:border-box;padding:10px;border-radius:8px;border:1px solid #475569;background:#0f172a;color:#e2e8f0;margin-bottom:12px;font-size:14px;}
.login-box button{width:100%;padding:10px;border-radius:8px;border:none;background:#2563eb;color:#fff;font-size:14px;font-weight:600;cursor:pointer;}
.muted{color:#64748b;font-size:12px;margin-top:8px;}
.stat-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;margin-bottom:8px;}
.stat-box{background:#0f172a;border-radius:10px;padding:14px;text-align:center;}
.stat-box .num{font-size:22px;font-weight:700;color:#60a5fa;}
.stat-box .lbl{font-size:12px;color:#94a3b8;margin-top:4px;}
.tip{background:#1e3a5f;border-radius:8px;padding:12px 14px;font-size:13px;color:#93c5fd;margin-top:14px;line-height:1.6;}
/* ---- WebDAV 同步卡片 ---- */
.sync-progress{background:#0f172a;border-radius:10px;padding:14px;margin:10px 0;}
.sync-bar{height:10px;background:#334155;border-radius:999px;overflow:hidden;margin:8px 0;}
.sync-bar>div{height:100%;background:linear-gradient(90deg,#2563eb,#22c55e);width:0%;transition:width .3s;}
.sync-stats{display:flex;gap:18px;flex-wrap:wrap;font-size:13px;color:#94a3b8;margin-top:8px;}
.sync-stats b{color:#e2e8f0;}
.sync-form label{display:block;font-size:13px;color:#94a3b8;margin:10px 0 4px;}
.sync-form input[type=text],.sync-form select{width:100%;box-sizing:border-box;padding:8px 10px;border-radius:8px;border:1px solid #475569;background:#0f172a;color:#e2e8f0;font-size:13px;font-family:monospace;}
.sync-form .row2{display:flex;gap:12px;}
.sync-form .row2>div{flex:1;}
.sync-log{background:#0f172a;border-radius:8px;padding:10px 12px;font-size:12px;font-family:monospace;color:#94a3b8;margin-top:10px;max-height:160px;overflow-y:auto;white-space:pre-wrap;word-break:break-all;}
.sync-msg{display:none;padding:10px 14px;border-radius:8px;font-size:14px;margin-top:10px;}
.sync-msg.show{display:block;}
/* ---- 卡片式仪表盘 ---- */
.dashboard{display:grid;grid-template-columns:repeat(12,1fr);gap:16px;max-width:1100px;margin:0 auto;align-items:start;}
.dashboard .card{margin-bottom:0;max-width:none;}
.dashboard .msg{margin-bottom:0;}
.col-6{grid-column:span 6;}
.col-12{grid-column:span 12;}
.page-head{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;grid-column:span 12;}
.page-head h1{margin:0;font-size:20px;}
.page-head .sub{margin:4px 0 0;}
.head-actions{display:flex;align-items:center;gap:10px;}
.head-actions .badge{font-size:12px;}
@media(max-width:820px){.col-6{grid-column:span 12;}}
</style>
</head>
<body>

<?php if (isset($fatal)): ?>
<div class="card" style="max-width:560px;margin:80px auto;">
    <h2>⚠️ 配置不完整</h2>
    <p><?= h($fatal) ?></p>
    <p class="muted">在 .env 中设置 ADMIN_TOKEN 后刷新本页即可。</p>
</div>

<?php elseif (!$authed): ?>
<div class="login-box">
    <h2>🔒 Admin 登录</h2>
    <?php if ($loginError): ?><div class="msg err"><?= h($loginError) ?></div><?php endif; ?>
    <form method="post">
        <input type="hidden" name="action" value="login">
        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
        <input type="password" name="token" placeholder="管理口令" autofocus>
        <button type="submit">登 录</button>
    </form>
    <div class="muted">口令配置在 .env 的 ADMIN_TOKEN</div>
</div>

<?php else: ?>

<div class="dashboard">

<header class="card page-head">
    <div>
        <h1>🛠️ Admin 面板</h1>
        <div class="sub">图片浏览器 · 缓存管理 &amp; <?= $isWebdav ? 'WebDAV 同步' : '本地原图模式' ?></div>
    </div>
    <div class="head-actions">
        <span class="badge <?= $isWebdav ? 'ok' : 'none' ?>"><?= $isWebdav ? 'WebDAV' : '本地原图' ?></span>
        <form method="post" style="display:inline">
            <input type="hidden" name="action" value="logout">
            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
            <button type="submit" class="btn btn-ghost">退出登录</button>
        </form>
    </div>
</header>

<?php if ($actionMsg): ?>
<div class="msg <?= $actionOk ? 'ok' : 'err' ?> col-12"><?= h($actionMsg) ?></div>
<?php endif; ?>

<div class="card col-6">
    <h2>📊 状态总览</h2>
    <div class="stat-grid">
        <div class="stat-box"><div class="num" style="font-size:16px;"><?= $isWebdav ? 'WebDAV' : '本地原图' ?></div><div class="lbl">存储模式</div></div>
        <div class="stat-box"><div class="num"><?= number_format($imageCount) ?></div><div class="lbl">图片总数</div></div>
        <div class="stat-box"><div class="num"><?= PHP_VERSION ?></div><div class="lbl">PHP 版本</div></div>
    </div>
</div>

<div class="card col-6">
    <h2>⚙️ 缓存操作</h2>
    <form method="post" style="display:inline" onsubmit="return confirm('确定强制重建目录树？')">
        <input type="hidden" name="action" value="rebuild_tree">
        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
        <button type="submit" class="btn btn-primary">🔄 强制重建目录树</button>
    </form>
    <form method="post" style="display:inline" onsubmit="return confirm('确定清空全部缓存？')">
        <input type="hidden" name="action" value="clear_all">
        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
        <button type="submit" class="btn btn-danger">🧹 清空全部</button>
    </form>
</div>

<div class="card col-12">
    <h2>🗃️ 缓存状态</h2>
    <table>
        <tr><th>缓存</th><th>状态</th><th>大小</th><th>更新时间</th></tr>
        <?php foreach ($cacheStats as $s): ?>
        <tr>
            <td><strong><?= h($s['file']) ?></strong><br><span class="muted"><?= h($s['desc']) ?></span></td>
            <td>
                <?php if (!$s['exists']): ?>
                    <span class="badge none">未生成</span>
                <?php elseif ($s['valid']): ?>
                    <span class="badge ok">有效</span>
                <?php else: ?>
                    <span class="badge expired">已过期</span>
                <?php endif; ?>
            </td>
            <td><?= $s['exists'] ? fmtSize($s['size']) : '--' ?></td>
            <td><?= fmtAge($s['age']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <div class="tip">
        💡 <strong>缓存机制：</strong>浏览器「清除缓存」只清本地存储，服务端缓存默认 30 天 TTL。
        当你修改/增删了 webp_cache 里的图片后，用上方「🔄 强制重建目录树」即可立即生效。
    </div>
</div>

<?php if ($isWebdav): ?>
<div class="card col-12">
    <h2>🔄 WebDAV 同步任务</h2>
    <div class="muted" style="margin-bottom:10px;">
        从远程 WebDAV（<code><?= h($env['WEBDAV_BASE_URL'] ?? '(未配置)') ?></code>）拉取图片 → 等比缩放 → 压缩 webp 存入 <code>webp_cache</code>。
        图片命名 <code>xxx.png.webp</code>（原文件名+后缀+.webp），gif/md/txt 原样复制。
    </div>
    <?php if ($insecureTls): ?>
    <div class="msg warn" style="display:block;margin-bottom:12px;">
        ⚠️ 已开启 <code>WEBDAV_INSECURE_TLS</code>：当前会跳过 WebDAV TLS 证书校验，仅建议在受控的开发/自签证书环境中临时使用，生产环境请关闭。
    </div>
    <?php endif; ?>

    <div class="sync-form">
        <div class="row2">
            <div>
                <label>白名单扩展名（逗号分隔）</label>
                <input type="text" id="sync_whitelist" placeholder="png,jpg,jpeg,webp,gif,md,txt">
            </div>
            <div>
                <label>黑名单目录/文件（逗号分隔）</label>
                <input type="text" id="sync_blacklist" placeholder=".seekMeta,.seekTrash,@eaDir,#recycle,.thumbnails,Thumbs.db,.DS_Store">
            </div>
        </div>
        <div class="row2">
            <div>
                <label>压缩质量 (1-100)</label>
                <input type="text" id="sync_quality" placeholder="30">
            </div>
            <div>
                <label>最大宽度 px（超出等比缩放）</label>
                <input type="text" id="sync_max_width" placeholder="300">
            </div>
        </div>
        <div class="row2">
            <div>
                <label>远端删除处理策略（默认仅报告，不删除本地文件）</label>
                <select id="sync_deletion_policy">
                    <option value="report">仅报告（推荐，不改动本地与 manifest）</option>
                    <option value="prune_manifest">自动清理 manifest 条目（保留本地图片）</option>
                    <option value="delete_local">清理 manifest 并删除本地图片（危险）</option>
                </select>
            </div>
            <div></div>
        </div>
        <div style="margin-top:12px;">
            <button class="btn btn-primary" id="btn_save_cfg">💾 保存配置</button>
            <button class="btn btn-primary" id="btn_start">▶ 增量同步</button>
            <button class="btn btn-danger" id="btn_full">⏺ 全量同步</button>
            <button class="btn btn-danger" id="btn_cancel" style="display:none;">⏹ 取消</button>
            <form method="post" style="display:inline" onsubmit="return confirm('仅从同步 manifest 中移除远端已不存在的条目，不会删除本地图片。确定清理？')">
                <input type="hidden" name="action" value="cleanup_manifest">
                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                <button type="submit" class="btn btn-ghost">🧹 清理孤立 manifest 条目</button>
            </form>
        </div>
    </div>

    <?php if (is_array($reconcileReport)): ?>
    <div class="tip" style="margin-top:12px;">
        💡 <strong>最近一次完整扫描对账</strong>
        <?php if (!empty($reconcileReport['generated_at'])): ?>（<?= h(date('Y-m-d H:i:s', (int)$reconcileReport['generated_at'])) ?>）<?php endif; ?>：
        新增 <b><?= (int)($reconcileReport['counts']['new'] ?? 0) ?></b> ·
        变化 <b><?= (int)($reconcileReport['counts']['changed'] ?? 0) ?></b> ·
        远端缺失 <b><?= (int)($reconcileReport['counts']['missing'] ?? 0) ?></b> ·
        未变 <b><?= (int)($reconcileReport['counts']['unchanged'] ?? 0) ?></b>
        <?php if (!empty($reconcileReport['last_pruned_at'])): ?>
            · 已清理孤立条目 <b><?= (int)($reconcileReport['pruned_missing_total'] ?? 0) ?></b>
        <?php endif; ?>
        <?php if (!empty($reconcileReport['missing']) && is_array($reconcileReport['missing'])): ?>
            <div style="margin-top:8px;color:#fcd34d;">远端已不存在（默认仅报告，不自动删除本地文件）：</div>
            <div class="sync-log" style="max-height:120px;"><?php
                $missingPreview = array_slice($reconcileReport['missing'], 0, 50);
                foreach ($missingPreview as $mp) echo h($mp) . "\n";
                if (count($reconcileReport['missing']) > 50) echo '… 其余 ' . (count($reconcileReport['missing']) - 50) . " 条\n";
            ?></div>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="tip" style="margin-top:12px;">
        💡 完成一次<strong>完整扫描且无扫描失败目录</strong>的同步后，会在这里显示新增 / 变化 / 远端缺失 / 未变对账报告。
    </div>
    <?php endif; ?>

    <div class="sync-msg" id="sync_msg"></div>

    <div class="sync-progress" id="sync_progress" style="display:none;">
        <div style="display:flex;justify-content:space-between;font-size:13px;color:#94a3b8;">
            <span id="sync_phase">初始化…</span>
            <span id="sync_pct">0%</span>
        </div>
        <div class="sync-bar"><div id="sync_bar"></div></div>
        <div class="sync-stats">
            <span>📁 已扫目录 <b id="sync_dirs">0</b></span>
            <span>✅ 成功 <b id="sync_ok">0</b></span>
            <span>⏭️ 跳过 <b id="sync_skip">0</b></span>
            <span>❌ 失败 <b id="sync_fail">0</b></span>
            <span>📦 已下载 <b id="sync_bytes">0</b></span>
        </div>
        <div class="sync-log" id="sync_log"></div>
    </div>

    <div class="tip">
        💡 <strong>同步说明：</strong>同步采用<strong>前端分批轮询</strong>方式（受限于服务器环境），
        <strong>转换期间请勿关闭本页面</strong>。中途刷新/关闭可稍后重新打开本页点「▶ 增量同步」继续（自动断点续传）。
        <br>🔹 <strong>增量同步</strong>：只拉取新增/变化的文件（推荐日常使用）。
        <br>🔹 <strong>全量同步</strong>：忽略已同步记录，重新下载压缩全部文件（首次部署或想重压时用，耗时最长）。
        <br>🔹 也可 SSH 执行 <code>php sync_webdav.php</code>（增量）或 <code>php sync_webdav.php --full</code>（全量）一次性跑完。
    </div>
</div>

<script>
(function () {
    const $ = id => document.getElementById(id);
    const CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    let running = false, timer = null;

    function apiFetch(url, options = {}) {
        const method = (options.method || 'GET').toUpperCase();
        const headers = Object.assign({ 'Accept': 'application/json' }, options.headers || {});
        if (method !== 'GET' && method !== 'HEAD') headers['X-CSRF-Token'] = CSRF;
        return fetch(url, Object.assign({}, options, { method, headers }));
    }

    // ---- 加载配置 & 初始状态 ----
    apiFetch('sync_webdav.php?action=config').then(r => r.json()).then(d => {
        if (!d.error && d.config) {
            $('sync_whitelist').value = d.config.whitelist || '';
            $('sync_blacklist').value = d.config.blacklist || '';
            $('sync_quality').value = d.config.quality || '30';
            $('sync_max_width').value = d.config.max_width || '300';
            $('sync_deletion_policy').value = d.config.deletion_policy || 'report';
        }
    }).catch(() => {});
    refreshStatus();

    function setMsg(text, ok) {
        const el = $('sync_msg');
        el.textContent = text;
        el.className = 'sync-msg show ' + (ok ? 'msg ok' : 'msg err');
    }

    function logLine(text) {
        const el = $('sync_log');
        el.textContent = new Date().toLocaleTimeString() + '  ' + text + '\n' + el.textContent;
    }

    function fmtBytes(b) {
        if (b >= 1048576) return (b/1048576).toFixed(1) + ' MB';
        if (b >= 1024) return (b/1024).toFixed(1) + ' KB';
        return b + ' B';
    }

    // ---- 保存配置 ----
    $('btn_save_cfg').addEventListener('click', () => {
        const policy = $('sync_deletion_policy').value;
        if (policy === 'delete_local' && !confirm('⚠️ 已选择「清理 manifest 并删除本地图片」：完整扫描后远端已删除的文件会被自动删除本地副本。确定保存？')) return;
        const body = new URLSearchParams();
        body.append('whitelist', $('sync_whitelist').value);
        body.append('blacklist', $('sync_blacklist').value);
        body.append('quality', $('sync_quality').value);
        body.append('max_width', $('sync_max_width').value);
        body.append('deletion_policy', policy);
        apiFetch('sync_webdav.php?action=config', {method: 'POST', body})
            .then(r => r.json()).then(d => {
                if (d.ok) { setMsg('✅ 配置已保存', true); logLine('配置已保存'); }
                else setMsg('❌ ' + (d.error || '保存失败'), false);
            }).catch(() => setMsg('❌ 保存失败', false));
    });

    // ---- 开始 / 继续 ----
    function startSync(full) {
        if (running) return;
        running = true;
        $('btn_start').disabled = true;
        $('btn_full').disabled = true;
        $('btn_cancel').style.display = '';
        $('sync_progress').style.display = '';
        $('sync_log').textContent = '';
        logLine((full ? '全量同步' : '增量同步') + '任务启动…');
        apiFetch('sync_webdav.php?action=list' + (full ? '&full=1' : ''), {method: 'POST'})
            .then(r => r.json()).then(d => {
                if (d.error) { setMsg('❌ ' + d.error, false); stop(); return; }
                logLine('任务已建立，开始处理');
                pump();
            }).catch(() => { setMsg('❌ 启动请求失败', false); stop(); });
    }

    $('btn_start').addEventListener('click', () => startSync(false));
    $('btn_full').addEventListener('click', () => {
        if (running) return;
        if (!confirm('⚠️ 全量同步会忽略已同步记录，重新下载压缩全部文件（3 万图预计 30~90 分钟）。\n确定继续吗？')) return;
        startSync(true);
    });

    $('btn_cancel').addEventListener('click', () => {
        apiFetch('sync_webdav.php?action=cancel', {method: 'POST'}).then(r => r.json()).then(d => {
            logLine(d && d.ok ? '已请求取消，等待当前批次结束…' : '取消请求失败');
            setTimeout(() => { if (timer) { clearTimeout(timer); timer = null; } refreshStatus(); }, 2000);
        }).catch(() => logLine('取消请求失败'));
    });

    // ---- 分批轮询 ----
    function pump() {
        if (!running) return;
        apiFetch('sync_webdav.php?action=run', {method: 'POST'})
            .then(r => r.json()).then(d => {
                if (d.error) { setMsg('❌ ' + d.error, false); stop(); return; }
                updateUI(d);
                if (d.phase === 'done') {
                    setMsg('✅ 同步完成！建议点击上方「🔄 强制重建目录树」刷新网站缓存', true);
                    logLine('同步完成');
                    stop();
                    refreshStatus();
                    return;
                }
                if (d.phase === 'cancelled') {
                    setMsg('⏹ 已取消', false);
                    stop();
                    refreshStatus();
                    return;
                }
                timer = setTimeout(pump, 400);
            }).catch(() => {
                logLine('请求失败，3 秒后重试…');
                timer = setTimeout(pump, 3000);
            });
    }

    function updateUI(d) {
        $('sync_phase').textContent = d.phase === 'done' ? '完成' : (d.message || '处理中…');
        $('sync_pct').textContent = (d.progress || 0) + '%';
        $('sync_bar').style.width = (d.progress || 0) + '%';
        $('sync_dirs').textContent = d.scanned_dirs || 0;
        $('sync_ok').textContent = (d.stats && d.stats.success) || 0;
        $('sync_skip').textContent = (d.stats && d.stats.skip) || 0;
        $('sync_fail').textContent = (d.stats && d.stats.fail) || 0;
        $('sync_bytes').textContent = fmtBytes((d.stats && d.stats.bytes) || 0);
        if (d.pending_total > 0 && d.done_idx > 0 && d.done_idx % 20 === 0) {
            logLine('进度 ' + d.done_idx + '/' + d.pending_total);
        }
    }

    function refreshStatus() {
        apiFetch('sync_webdav.php?action=status').then(r => r.json()).then(d => {
            if (!d.error && d.phase && d.phase !== 'idle') {
                $('sync_progress').style.display = '';
                updateUI(d);
                if (d.phase === 'running') {
                    // 页面刷新后发现任务还在跑：接续
                    if (!running) { running = true; $('btn_start').disabled = true; $('btn_full').disabled = true; $('btn_cancel').style.display = ''; pump(); }
                } else if (d.phase === 'done') {
                    $('btn_start').disabled = false; $('btn_full').disabled = false; $('btn_cancel').style.display = 'none';
                } else if (d.phase === 'cancelled') {
                    $('btn_start').disabled = false; $('btn_full').disabled = false; $('btn_cancel').style.display = 'none';
                }
            }
        });
    }

    function stop() {
        running = false;
        $('btn_start').disabled = false;
        $('btn_full').disabled = false;
        $('btn_cancel').style.display = 'none';
        if (timer) { clearTimeout(timer); timer = null; }
    }

})();
</script>
<?php else: ?>
<div class="card col-12">
    <h2>📁 本地原图模式</h2>
    <div class="muted" style="margin-bottom:10px;">
        当前 <code>STORAGE_MODE=local</code>：网站直接展示 <code>webp_cache/</code> 中的原图，不从远程 WebDAV 拉取，也不启用同步任务。
    </div>
    <div class="tip">
        💡 先在 <code>webp_cache/</code> 下<strong>新建一个子文件夹</strong>，再把原图（png / jpg / jpeg / webp / gif）和 <code>README.md</code> 放进去即可展示（根目录文件不会被列出）；
        增删图片后点上方「🔄 强制重建目录树」立即生效。
        <br>🔹 如需切回 WebDAV 同步模式：在 <code>.env</code> 中设置 <code>STORAGE_MODE=webdav</code>，刷新本页即可。
    </div>
</div>
<?php endif; ?>

</div><!-- /dashboard -->
<?php endif; ?>
</body>
</html>
