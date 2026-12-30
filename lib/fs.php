<?php
/**
 * fs.php - 原子写入 / JSON 读写 / 文件锁工具
 * 供 api.php、admin.php、sync_webdav.php 共用
 */

/** 读取 JSON 文件；不存在返回 null，损坏时记录日志并返回 null（$corrupt 置 true） */
function ib_read_json($file, &$corrupt = false) {
    $corrupt = false;
    if (!is_file($file)) return null;
    $raw = @file_get_contents($file);
    if ($raw === false) return null;
    if (trim($raw) === '') {
        $corrupt = true;
        error_log('[image_browser] empty/corrupt JSON file: ' . $file);
        return null;
    }
    $data = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $corrupt = true;
        error_log('[image_browser] corrupt JSON file: ' . $file . ' (' . json_last_error_msg() . ')');
        return null;
    }
    return $data;
}

/**
 * 用临时文件原子替换目标文件（同目录 rename）
 * 失败时尽量保留旧目标文件
 */
function ib_replace_file($tmp, $target) {
    if (@rename($tmp, $target)) return true;
    // Windows 等平台覆盖已存在文件时 rename 可能失败：先备份旧文件再替换
    $hadOld = is_file($target);
    $backup = $target . '.bak.' . bin2hex(random_bytes(4));
    if ($hadOld && !@rename($target, $backup)) return false;
    if (@rename($tmp, $target)) {
        if ($hadOld) @unlink($backup);
        return true;
    }
    if ($hadOld) @rename($backup, $target);
    return false;
}

/**
 * 原子写入文件：同目录临时文件 → flush → rename 覆盖
 * 失败时清理临时文件并返回 false
 */
function ib_atomic_write_file($path, $contents) {
    $dir = dirname($path);
    if (!is_dir($dir)) return false;
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
    $fp = @fopen($tmp, 'wb');
    if ($fp === false) return false;

    $len = strlen($contents);
    $written = 0;
    $ok = true;
    while ($written < $len) {
        $n = @fwrite($fp, substr($contents, $written));
        if ($n === false || $n === 0) { $ok = false; break; }
        $written += $n;
    }
    if ($ok) {
        @fflush($fp);
        if (function_exists('fsync')) @fsync($fp);
    }
    @fclose($fp);

    if (!$ok) {
        @unlink($tmp);
        return false;
    }

    if (!ib_replace_file($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/** 原子写入 JSON 文件 */
function ib_write_json_atomic($path, $data, $flags = JSON_UNESCAPED_UNICODE) {
    $json = json_encode($data, $flags);
    if ($json === false) return false;
    return ib_atomic_write_file($path, $json);
}

/** 获取独占/共享文件锁；非阻塞失败返回 null */
function ib_lock_acquire($lockFile, $blocking = true, $operation = LOCK_EX) {
    $dir = dirname($lockFile);
    if (!is_dir($dir)) return null;
    $fp = @fopen($lockFile, 'c+');
    if ($fp === false) return null;
    $op = $operation | ($blocking ? 0 : LOCK_NB);
    if (!@flock($fp, $op)) {
        @fclose($fp);
        return null;
    }
    return $fp;
}

/** 释放文件锁 */
function ib_lock_release($fp) {
    if (is_resource($fp)) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

/** 从根目录计算相对路径（兼容 / 与 \） */
function ib_relative_path($base, $full) {
    $base = rtrim(str_replace('\\', '/', $base), '/');
    $fullNorm = str_replace('\\', '/', $full);
    if ($fullNorm === $base) return '';
    $prefix = $base . '/';
    if (strncmp($fullNorm, $prefix, strlen($prefix)) === 0) {
        return substr($fullNorm, strlen($prefix));
    }
    return ltrim($fullNorm, '/');
}
