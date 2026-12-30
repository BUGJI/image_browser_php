<?php
/**
 * api.php - 统一接口
 * =====================================================
 * 一个入口负责：目录树 / 图片列表 / 搜索 / README / 缩略图 / 原图。
 *
 * 动作（?action=...）：
 *   getTree   目录树（JSON，可选 &refresh=true 强制重建）
 *   getImages 文件夹图片列表（JSON，&path=相对路径）
 *   search    文件名搜索（JSON，&keyword=）
 *   readme    文件夹 README 内容（JSON，&path=）
 *   thumb     缩略图（图片二进制，&path=）—— 读取本地 webp_cache
 *   original  原图（图片二进制，&path=）—— 按 STORAGE_MODE 决定来源
 *
 * 存储模式（.env 的 STORAGE_MODE）：
 *   local  本地原图：thumb / original 都直接读 webp_cache
 *   webdav 远程拉取：thumb 读本地 webp_cache 缓存，original 代理远程 WebDAV
 */

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/lib/fs.php';
require_once __DIR__ . '/lib/paths.php';
require_once __DIR__ . '/lib/webdav.php';

$env = loadEnv();
$storageMode = strtolower(trim((string)($env['STORAGE_MODE'] ?? 'webdav')));
$isLocal = ($storageMode === 'local');

$cacheDir      = __DIR__ . '/webp_cache';
$treeCacheFile = __DIR__ . '/.folder_tree_cache.json';
$metaCacheFile = __DIR__ . '/.images_meta_cache.json';
$nameIndexFile = __DIR__ . '/.name_index_cache.json';

// 图片根目录缺失时自动创建（否则前端加载目录会一直卡在 loading）
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}
$cacheReal = realpath($cacheDir);
if ($cacheReal === false) $cacheReal = $cacheDir;

// 缓存过期时间：30 天（前端「清除缓存」/admin 可强制重建）
$treeCacheTtl = 30 * 24 * 3600;
$metaCacheTtl = 30 * 24 * 3600;

$action = isset($_GET['action']) ? (string)$_GET['action'] : '';

// ============================================================
// 公共工具
// ============================================================
function api_format_file_size($bytes) {
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
    if ($bytes >= 1048576)    return number_format($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024)       return number_format($bytes / 1024, 2) . ' KB';
    return $bytes . ' B';
}

/** 读取带时间戳的缓存文件（过期或损坏返回 null） */
function api_read_cache($cacheFile, $ttl) {
    if (!is_file($cacheFile)) return null;
    $corrupt = false;
    $data = ib_read_json($cacheFile, $corrupt);
    if (!is_array($data) || !isset($data['timestamp']) || !is_int($data['timestamp'])) return null;
    if (time() - $data['timestamp'] > $ttl) return null;
    return $data;
}

/** 原子写入带时间戳的缓存文件 */
function api_write_cache($cacheFile, $payload) {
    return ib_write_json_atomic($cacheFile, ['timestamp' => time(), 'data' => $payload]);
}

/** 图片元数据缓存（key -> ['timestamp'=>.., 'images'=>..]） */
function api_read_meta_cache($file) {
    if (!is_file($file)) return [];
    $corrupt = false;
    $data = ib_read_json($file, $corrupt);
    if (is_array($data)) return $data;
    if ($corrupt) error_log('[image_browser] meta cache corrupt, will rebuild: ' . $file);
    return [];
}
function api_write_meta_cache($file, $data) {
    return ib_write_json_atomic($file, $data);
}

// ============================================================
// 目录树 / 列表 / 索引构建
// ============================================================
/** 单次遍历构建文件夹树（只含文件夹节点），同时累加图片数；跳过符号链接 */
function api_build_folder_tree($dir, $baseDir, $rootReal) {
    $children = [];
    $imageCount = 0;
    $items = @scandir($dir);
    if ($items === false) return ['children' => [], 'imageCount' => 0];

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $fullPath = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_link($fullPath)) continue; // 不跟随符号链接，防止逃逸/环路
        if (is_dir($fullPath)) {
            if (!ib_is_safe_traversal_dir($rootReal, $fullPath)) continue;
            $sub = api_build_folder_tree($fullPath, $baseDir, $rootReal);
            $imageCount += $sub['imageCount'];
            $children[] = [
                'name' => $item,
                'path' => ib_relative_path($baseDir, $fullPath),
                'type' => 'folder',
                'children' => $sub['children'],
                'imageCount' => $sub['imageCount'],
            ];
        } elseif (preg_match('/\.(webp|jpg|jpeg|png|gif)$/i', $item)) {
            if (!ib_is_safe_traversal_file($rootReal, $fullPath)) continue;
            $imageCount++;
        }
    }
    return ['children' => $children, 'imageCount' => $imageCount];
}

/** 递归检查树里是否还残留文件节点（识别旧版缓存，触发重建） */
function api_tree_has_files($nodes) {
    foreach ($nodes as $n) {
        if (isset($n['type']) && $n['type'] === 'file') return true;
        if (!empty($n['children']) && api_tree_has_files($n['children'])) return true;
    }
    return false;
}

/** 文件夹内图片完整元数据（含尺寸）；跳过符号链接 */
function api_get_all_images($dir, $baseDir, $rootReal) {
    $images = [];
    $items = @scandir($dir);
    if ($items === false) return $images;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $fullPath = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_link($fullPath)) continue;
        if (is_dir($fullPath)) {
            if (!ib_is_safe_traversal_dir($rootReal, $fullPath)) continue;
            $images = array_merge($images, api_get_all_images($fullPath, $baseDir, $rootReal));
        } elseif (preg_match('/\.(webp|jpg|jpeg|png|gif)$/i', $item)) {
            if (!ib_is_safe_traversal_file($rootReal, $fullPath)) continue;
            $info = @getimagesize($fullPath);
            list($width, $height) = $info ? $info : [false, false];
            $size = @filesize($fullPath);
            if ($size === false) $size = 0;
            $mtime = @filemtime($fullPath);
            $images[] = [
                'name' => $item,
                'path' => ib_relative_path($baseDir, $fullPath),
                'width' => $width ?: 800,
                'height' => $height ?: 600,
                'size' => $size,
                'sizeFormatted' => api_format_file_size($size),
                'format' => strtoupper(pathinfo($item, PATHINFO_EXTENSION)),
                'modified' => $mtime ?: 0,
            ];
        }
    }
    return $images;
}

/** 轻量文件名索引（搜索专用，不做 getimagesize）；跳过符号链接 */
function api_build_name_index($dir, $baseDir, $rootReal) {
    $images = [];
    $items = @scandir($dir);
    if ($items === false) return $images;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $fullPath = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_link($fullPath)) continue;
        if (is_dir($fullPath)) {
            if (!ib_is_safe_traversal_dir($rootReal, $fullPath)) continue;
            $images = array_merge($images, api_build_name_index($fullPath, $baseDir, $rootReal));
        } elseif (preg_match('/\.(webp|jpg|jpeg|png|gif)$/i', $item)) {
            if (!ib_is_safe_traversal_file($rootReal, $fullPath)) continue;
            $images[] = [
                'name' => $item,
                'path' => ib_relative_path($baseDir, $fullPath),
                'size' => @filesize($fullPath),
                'format' => strtoupper(pathinfo($item, PATHINFO_EXTENSION)),
            ];
        }
    }
    return $images;
}

/**
 * 搜索关键词匹配：支持通配符 *（任意多个字符）和 ?（单个字符）
 * 反斜杠可转义：\* 匹配星号本身，\? 匹配问号本身
 */
function api_match_search_keyword($name, $keyword) {
    if (strpbrk($keyword, '*?') === false) {
        return stripos($name, $keyword) !== false;
    }
    $pattern = '';
    $len = strlen($keyword);
    for ($i = 0; $i < $len; $i++) {
        $ch = $keyword[$i];
        if ($ch === '\\' && $i + 1 < $len && ($keyword[$i + 1] === '*' || $keyword[$i + 1] === '?')) {
            $pattern .= preg_quote($keyword[++$i], '/');
        } elseif ($ch === '*') {
            $pattern .= '.*';
        } elseif ($ch === '?') {
            $pattern .= '.';
        } else {
            $pattern .= preg_quote($ch, '/');
        }
    }
    return preg_match('/^' . $pattern . '$/iu', $name) === 1;
}

// ============================================================
// 图片输出：本地文件 / 远程 WebDAV 代理
// ============================================================
/** 直接读取 webp_cache 内的本地文件（严格路径校验 + HEAD 支持） */
function api_serve_local_image($cacheDir, $path, $allowWebpFallback = false) {
    if ($path === '') { http_response_code(400); echo 'Missing path parameter'; exit; }

    $cacheReal = realpath($cacheDir);
    if ($cacheReal === false) { http_response_code(404); exit; }

    $norm = ib_normalize_relative_path($path, false);
    if ($norm === false) { http_response_code(403); echo 'Invalid path'; exit; }

    // 原图接口路径可能被前端去掉末尾 .webp，本地原图本身可能是 .webp → 补 .webp 兜底
    $candidates = [$norm];
    if ($allowWebpFallback && substr($norm, -5) !== '.webp') $candidates[] = $norm . '.webp';

    $realPath = false;
    $hadOutside = false;
    foreach ($candidates as $c) {
        $err = null;
        $rp = ib_resolve_under_root($cacheReal, $c, $err);
        if ($rp !== false && is_file($rp)) { $realPath = $rp; break; }
        if ($err === 'outside') $hadOutside = true;
    }
    if ($realPath === false) {
        http_response_code($hadOutside ? 403 : 404);
        exit;
    }

    $mimeTypes = [
        'webp' => 'image/webp', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png', 'gif' => 'image/gif',
    ];
    $ext = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
    header('Content-Type: ' . ($mimeTypes[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($realPath));
    header('Cache-Control: public, max-age=86400');
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'HEAD') exit;
    readfile($realPath);
    exit;
}

/** webdav 模式：流式代理远程原图（支持 Range / HEAD，拒绝跨源重定向） */
function api_proxy_remote_original($path, $env) {
    $remoteBase = $env['WEBDAV_BASE_URL'] ?? '';
    $user = $env['WEBDAV_USERNAME'] ?? '';
    $pass = $env['WEBDAV_PASSWORD'] ?? '';
    if ($remoteBase === '' || $user === '' || $pass === '') {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'api.php: 缺少 WebDAV 配置，请在 .env 设置 WEBDAV_BASE_URL / WEBDAV_USERNAME / WEBDAV_PASSWORD';
        exit;
    }
    if ($path === '') { http_response_code(400); header('Content-Type: text/plain; charset=utf-8'); echo 'Missing path parameter'; exit; }

    $norm = ib_normalize_relative_path($path, false);
    if ($norm === false) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Invalid path';
        exit;
    }

    $targetUrl = ib_encode_webdav_url($remoteBase, $norm);
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $range = isset($_SERVER['HTTP_RANGE']) ? (string)$_SERVER['HTTP_RANGE'] : null;
    $result = ib_webdav_proxy_original($env, $targetUrl, $method, $range);
    if (!$result['ok'] && $result['error'] !== '') {
        error_log('[image_browser] original proxy: ' . $result['error']);
    }
    exit;
}

// ============================================================
// 图片动作分发（二进制输出）
// ============================================================
if ($action === 'thumb' || $action === 'original') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
    header('Access-Control-Allow-Headers: Range');
    header('Access-Control-Expose-Headers: Content-Length, Content-Range, Accept-Ranges, ETag');
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'OPTIONS') { http_response_code(200); exit; }
    if ($method !== 'GET' && $method !== 'HEAD') {
        http_response_code(405);
        header('Allow: GET, HEAD, OPTIONS');
        exit;
    }

    $path = isset($_GET['path']) ? (string)$_GET['path'] : '';

    if ($action === 'thumb') {
        // 缩略图始终来自本地 webp_cache（webdav 模式是同步生成的压缩图，local 模式是原图本身）
        api_serve_local_image($cacheDir, $path, false);
    }

    // original
    if ($isLocal) {
        api_serve_local_image($cacheDir, $path, true);
    } else {
        api_proxy_remote_original($path, $env);
    }
}

// ============================================================
// JSON 动作分发
// ============================================================
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
@ini_set('memory_limit', '512M');

if (!is_dir($cacheDir)) {
    echo json_encode(['error' => 'webp_cache directory not found']);
    exit;
}

// ---------- 目录树 ----------
if ($action === 'getTree') {
    $forceRefresh = isset($_GET['refresh']) && $_GET['refresh'] === 'true';
    if (!$forceRefresh) {
        $cached = api_read_cache($treeCacheFile, $treeCacheTtl);
        if ($cached !== null && isset($cached['data']) && is_array($cached['data']) && !api_tree_has_files($cached['data'])) {
            echo json_encode([
                'success' => true,
                'tree' => $cached['data'],
                'cached' => true,
                'timestamp' => $cached['timestamp'],
            ]);
            exit;
        }
    }

    $lock = ib_lock_acquire($treeCacheFile . '.lock', true, LOCK_EX);
    // 双重检查：若前一个并发请求刚重建完，直接复用其结果
    if ($lock && !$forceRefresh) {
        $cached = api_read_cache($treeCacheFile, $treeCacheTtl);
        if ($cached !== null && isset($cached['data']) && is_array($cached['data']) && !api_tree_has_files($cached['data'])) {
            ib_lock_release($lock);
            echo json_encode([
                'success' => true,
                'tree' => $cached['data'],
                'cached' => true,
                'timestamp' => $cached['timestamp'],
            ]);
            exit;
        }
    }
    $built = api_build_folder_tree($cacheReal, $cacheReal, $cacheReal);
    if ($lock) {
        api_write_cache($treeCacheFile, $built['children']);
        ib_lock_release($lock);
    }
    echo json_encode([
        'success' => true,
        'tree' => $built['children'],
        'cached' => false,
        'timestamp' => time(),
    ]);
    exit;
}

// ---------- 图片列表 ----------
if ($action === 'getImages') {
    $folderPath = isset($_GET['path']) ? (string)$_GET['path'] : '';
    $normFolder = ib_normalize_relative_path($folderPath, true);
    if ($normFolder === false) {
        http_response_code(403);
        echo json_encode(['error' => 'Invalid path']);
        exit;
    }
    $pathErr = null;
    $targetDir = ib_resolve_under_root($cacheReal, $normFolder, $pathErr);
    if ($targetDir === false) {
        if ($pathErr === 'invalid' || $pathErr === 'outside') {
            http_response_code(403);
            echo json_encode(['error' => 'Invalid path']);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Directory not found']);
        }
        exit;
    }
    if (!is_dir($targetDir)) {
        http_response_code(404);
        echo json_encode(['error' => 'Directory not found']);
        exit;
    }

    $cache = api_read_meta_cache($metaCacheFile);
    $key = 'imgs:' . md5($normFolder);
    if (isset($cache[$key]) && is_array($cache[$key]) && isset($cache[$key]['timestamp'], $cache[$key]['images'])
        && time() - (int)$cache[$key]['timestamp'] <= $metaCacheTtl) {
        echo json_encode([
            'success' => true,
            'images' => $cache[$key]['images'],
            'path' => $normFolder,
            'cached' => true,
            'timestamp' => $cache[$key]['timestamp'],
        ]);
        exit;
    }
    $images = api_get_all_images($targetDir, $cacheReal, $cacheReal);

    // 锁内重读再写，避免并发更新不同目录时互相覆盖
    $lock = ib_lock_acquire($metaCacheFile . '.lock', true, LOCK_EX);
    if ($lock) {
        $fresh = api_read_meta_cache($metaCacheFile);
        $fresh[$key] = ['timestamp' => time(), 'images' => $images];
        api_write_meta_cache($metaCacheFile, $fresh);
        ib_lock_release($lock);
    } else {
        error_log('[image_browser] meta cache lock failed, response served without cache update');
    }
    echo json_encode([
        'success' => true,
        'images' => $images,
        'path' => $normFolder,
        'cached' => false,
        'timestamp' => time(),
    ]);
    exit;
}

// ---------- 文件名搜索 ----------
if ($action === 'search') {
    $keyword = isset($_GET['keyword']) ? (string)$_GET['keyword'] : '';
    $cached = api_read_cache($nameIndexFile, $metaCacheTtl);
    $allImages = null;
    if ($cached !== null && isset($cached['data']) && is_array($cached['data'])) {
        $allImages = $cached['data'];
    }
    if ($allImages === null) {
        $lock = ib_lock_acquire($nameIndexFile . '.lock', true, LOCK_EX);
        if ($lock) {
            // 双重检查，避免并发重复构建大型索引
            $cached = api_read_cache($nameIndexFile, $metaCacheTtl);
            if ($cached !== null && isset($cached['data']) && is_array($cached['data'])) {
                $allImages = $cached['data'];
            } else {
                $allImages = api_build_name_index($cacheReal, $cacheReal, $cacheReal);
                api_write_cache($nameIndexFile, $allImages);
            }
            ib_lock_release($lock);
        } else {
            $allImages = api_build_name_index($cacheReal, $cacheReal, $cacheReal);
        }
    }
    if ($keyword !== '') {
        $allImages = array_values(array_filter($allImages, function ($img) use ($keyword) {
            return isset($img['name']) && api_match_search_keyword($img['name'], $keyword);
        }));
    }
    echo json_encode(['success' => true, 'images' => $allImages]);
    exit;
}

// ---------- README ----------
if ($action === 'readme') {
    $requestPath = isset($_GET['path']) ? (string)$_GET['path'] : '';
    if ($requestPath === '') { http_response_code(400); echo json_encode(['error' => 'Missing path parameter']); exit; }

    $norm = ib_normalize_relative_path($requestPath, false);
    if ($norm === false) {
        http_response_code(403);
        echo json_encode(['error' => 'Path traversal not allowed']);
        exit;
    }
    $pathErr = null;
    $targetDir = ib_resolve_under_root($cacheReal, $norm, $pathErr);
    if ($targetDir === false) {
        if ($pathErr === 'invalid' || $pathErr === 'outside') {
            http_response_code(403);
            echo json_encode(['error' => 'Path traversal not allowed']);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Folder not found']);
        }
        exit;
    }
    if (!is_dir($targetDir)) {
        http_response_code(404);
        echo json_encode(['error' => 'Folder not found']);
        exit;
    }

    $readmeFiles = ['README.md', 'readme.md', 'README.txt', 'readme.txt', 'README', 'readme'];
    foreach ($readmeFiles as $file) {
        $filePath = $targetDir . DIRECTORY_SEPARATOR . $file;
        $realFile = realpath($filePath);
        if ($realFile === false || !ib_path_within_root($cacheReal, $realFile) || !is_file($realFile)) continue;
        $type = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if ($type === '') $type = 'txt';
        echo json_encode([
            'hasReadme' => true,
            'type' => $type,
            'content' => file_get_contents($realFile),
            'file' => $file,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['hasReadme' => false]);
    exit;
}

echo json_encode(['error' => 'Invalid action']);
