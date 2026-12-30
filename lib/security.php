<?php
/**
 * security.php - 会话、CSRF、登录限流
 */

require_once __DIR__ . '/fs.php';

function ib_is_https() {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) return true;
    return false;
}

/** 统一启动会话并配置安全 Cookie 参数 */
function ib_session_start() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    @ini_set('session.use_trans_sid', '0');
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => ib_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    } else {
        session_set_cookie_params(0, '/', '', ib_is_https(), true);
    }
    @session_start();
}

/** 获取当前会话 CSRF token（不存在则生成） */
function ib_csrf_token() {
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** 校验 CSRF token（支持 POST 字段与 X-CSRF-Token 请求头） */
function ib_csrf_verify($token = null) {
    if ($token === null) {
        $token = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    }
    $expected = $_SESSION['csrf'] ?? '';
    if (!is_string($expected) || $expected === '' || !is_string($token) || $token === '') return false;
    return hash_equals($expected, $token);
}

/** 登录成功后建立受保护会话：重新生成会话 ID，轮换 CSRF，记录时间 */
function ib_session_mark_admin() {
    @session_regenerate_id(true);
    $_SESSION = [];
    $_SESSION['admin_authed'] = true;
    $_SESSION['login_at'] = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/**
 * 校验 Admin 登录态与空闲/绝对超时
 * 返回 'ok' | 'none' | 'expired'
 */
function ib_session_validate_admin($idleTimeout = 1800, $absoluteTimeout = 43200) {
    if (empty($_SESSION['admin_authed'])) return 'none';
    $now = time();
    $loginAt = (int)($_SESSION['login_at'] ?? $now);
    $last = (int)($_SESSION['last_activity'] ?? $now);
    if ($now - $last > $idleTimeout || $now - $loginAt > $absoluteTimeout) {
        $_SESSION = [];
        @session_regenerate_id(true);
        $_SESSION['_auth_expired'] = true;
        return 'expired';
    }
    $_SESSION['last_activity'] = $now;
    return 'ok';
}

/** 销毁登录会话并换用新的匿名会话 ID */
function ib_session_logout() {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        if (PHP_VERSION_ID >= 70300) {
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $p['path'] ?? '/',
                'domain' => $p['domain'] ?? '',
                'secure' => !empty($p['secure']),
                'httponly' => !empty($p['httponly']),
                'samesite' => 'Lax',
            ]);
        } else {
            setcookie(session_name(), '', time() - 42000,
                $p['path'] ?? '/', $p['domain'] ?? '',
                !empty($p['secure']), !empty($p['httponly']));
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_destroy();
    }
    // 生成新的会话 ID，后续 session_start 使用全新匿名会话
    @session_id(bin2hex(random_bytes(16)));
}

// ============================================================
// 登录限流（基于文件的滑动窗口 + 渐进延迟，状态有界）
// ============================================================
function ib_client_ip() {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    return $ip === '' ? 'unknown' : $ip;
}

/** 根据窗口内失败次数计算延迟秒数（纯函数，最多 2 秒渐进延迟） */
function ib_login_throttle_delay_for_failures($failures) {
    $failures = (int)$failures;
    if ($failures < 3) return 0.0;
    $exp = min(3, $failures - 3);
    return min(2.0, 0.25 * (2 ** $exp));
}

function ib_login_throttle_paths() {
    $base = dirname(__DIR__);
    return [
        'data' => $base . '/.login_throttle.json',
        'lock' => $base . '/.login_throttle.lock',
    ];
}

/** 清理过期记录并限制映射大小，返回清理后的数组 */
function ib_login_throttle_prune($data, $now) {
    $window = 900;      // 15 分钟窗口
    $maxEntries = 500;  // 上限，防止状态文件被恶意撑大
    if (!is_array($data)) $data = [];
    $out = [];
    foreach ($data as $key => $entry) {
        if (!is_array($entry) || !isset($entry['attempts']) || !is_array($entry['attempts'])) continue;
        $attempts = [];
        foreach ($entry['attempts'] as $ts) {
            if (is_int($ts) || is_numeric($ts)) {
                $ts = (int)$ts;
                if ($now - $ts <= $window) $attempts[] = $ts;
            }
        }
        if ($attempts) {
            $attempts = array_slice($attempts, -20);
            $out[$key] = ['attempts' => $attempts, 'last' => end($attempts)];
        }
    }
    if (count($out) > $maxEntries) {
        uasort($out, function ($a, $b) { return ($b['last'] ?? 0) <=> ($a['last'] ?? 0); });
        $out = array_slice($out, 0, $maxEntries, true);
    }
    return $out;
}

function ib_login_throttle_key($ip) {
    return hash('sha256', (string)$ip);
}

/** 检查当前 IP 的失败次数并执行渐进延迟（不产生永久锁定） */
function ib_login_throttle_delay($ip) {
    $paths = ib_login_throttle_paths();
    $lock = ib_lock_acquire($paths['lock'], true, LOCK_EX);
    $failures = 0;
    $data = ib_read_json($paths['data']);
    $now = time();
    $pruned = ib_login_throttle_prune($data, $now);
    if (is_array($data) && count($pruned) !== count($data)) {
        ib_write_json_atomic($paths['data'], $pruned);
    }
    $key = ib_login_throttle_key($ip);
    if (isset($pruned[$key]['attempts'])) $failures = count($pruned[$key]['attempts']);
    ib_lock_release($lock);

    $delay = ib_login_throttle_delay_for_failures($failures);
    if ($delay > 0) usleep((int)round($delay * 1000000));
    return $delay;
}

/** 记录一次登录失败 */
function ib_login_throttle_record_failure($ip) {
    $paths = ib_login_throttle_paths();
    $lock = ib_lock_acquire($paths['lock'], true, LOCK_EX);
    if (!$lock) { error_log('[image_browser] login throttle lock failed'); return; }
    $now = time();
    $data = ib_login_throttle_prune(ib_read_json($paths['data']), $now);
    $key = ib_login_throttle_key($ip);
    if (!isset($data[$key]['attempts'])) $data[$key]['attempts'] = [];
    $data[$key]['attempts'][] = $now;
    $data[$key]['attempts'] = array_slice($data[$key]['attempts'], -20);
    $data[$key]['last'] = $now;
    $data = ib_login_throttle_prune($data, $now);
    ib_write_json_atomic($paths['data'], $data);
    ib_lock_release($lock);
}

/** 登录成功后清除该 IP 的失败记录 */
function ib_login_throttle_clear($ip) {
    $paths = ib_login_throttle_paths();
    $lock = ib_lock_acquire($paths['lock'], true, LOCK_EX);
    if (!$lock) return;
    $now = time();
    $data = ib_login_throttle_prune(ib_read_json($paths['data']), $now);
    $key = ib_login_throttle_key($ip);
    if (isset($data[$key])) {
        unset($data[$key]);
        ib_write_json_atomic($paths['data'], $data);
    }
    ib_lock_release($lock);
}
