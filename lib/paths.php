<?php
/**
 * paths.php - 统一路径校验与安全解析
 * 所有用户提供的相对路径都必须经过这里，防止目录穿越与符号链接逃逸。
 */

/**
 * 校验并规范化相对路径（不访问文件系统）
 * 拒绝：NUL、反斜杠、绝对路径、盘符路径、空段/./.. 段
 * 返回规范化后的相对路径（根目录为空字符串），非法返回 false
 */
function ib_normalize_relative_path($path, $allowEmpty = true) {
    if (!is_string($path)) return false;
    if (strpos($path, "\0") !== false) return false;
    if (strpos($path, '\\') !== false) return false;
    if ($path === '') return $allowEmpty ? '' : false;

    // 拒绝绝对路径（/foo）与 Windows 盘符（C:...）
    if ($path[0] === '/' || preg_match('#^[A-Za-z]:#', $path)) return false;

    // 对多次 percent 编码形态做同样检查，防止编码穿越
    $probe = $path;
    for ($round = 0; $round < 3; $round++) {
        if (strpos($probe, "\0") !== false || strpos($probe, '\\') !== false) return false;
        if ($probe === '' || $probe[0] === '/' || preg_match('#^[A-Za-z]:#', $probe)) return false;
        foreach (explode('/', $probe) as $pseg) {
            if ($pseg === '..') return false;
        }
        $decoded = rawurldecode($probe);
        if ($decoded === $probe) break;
        $probe = $decoded;
    }

    $segments = explode('/', $path);
    $clean = [];
    foreach ($segments as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') return false;
        // 单段解码后出现分隔符 / 穿越段也拒绝
        $decSeg = rawurldecode($seg);
        if ($decSeg === '.' || $decSeg === '..') return false;
        if (strpos($decSeg, '/') !== false || strpos($decSeg, '\\') !== false) return false;
        $clean[] = $seg;
    }
    if (!$clean) return $allowEmpty ? '' : false;
    return implode('/', $clean);
}

/** 判断 $path 是否位于 $root 内（含根本身，基于真实路径、目录边界安全） */
function ib_path_within_root($rootReal, $pathReal) {
    if ($rootReal === false || $pathReal === false) return false;
    $root = rtrim(str_replace('\\', '/', $rootReal), '/');
    $target = rtrim(str_replace('\\', '/', $pathReal), '/');
    if ($target === $root) return true;
    return strncmp($target, $root . '/', strlen($root) + 1) === 0;
}

/**
 * 将相对路径解析为 root 下的真实路径
 * $error: invalid（非法输入）/ not_found（不存在）/ outside（越界或符号链接逃逸）
 */
function ib_resolve_under_root($root, $relative, &$error = null) {
    $error = null;
    $rootReal = realpath($root);
    if ($rootReal === false || !is_dir($rootReal)) {
        $error = 'not_found';
        return false;
    }
    $norm = ib_normalize_relative_path($relative, true);
    if ($norm === false) {
        $error = 'invalid';
        return false;
    }
    $target = $norm === '' ? $rootReal : $rootReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $norm);
    $real = realpath($target);
    if ($real === false) {
        $error = 'not_found';
        return false;
    }
    if (!ib_path_within_root($rootReal, $real)) {
        $error = 'outside';
        return false;
    }
    return $real;
}

/** 校验单个文件名（同步远端元数据/本地生成名）：不得含分隔符、不得为 . / .. */
function ib_is_safe_filename($name) {
    if (!is_string($name) || $name === '' || $name === '.' || $name === '..') return false;
    if (strpos($name, "\0") !== false || strpos($name, '/') !== false || strpos($name, '\\') !== false) return false;
    return true;
}

/** 遍历目录时判断子项是否安全：跳过指向根目录外的符号链接目录 */
function ib_is_safe_traversal_dir($rootReal, $fullPath) {
    if (!is_dir($fullPath)) return false;
    $real = realpath($fullPath);
    if ($real === false || !ib_path_within_root($rootReal, $real)) return false;
    return true;
}

/** 遍历目录时判断文件/子项真实路径是否位于根目录内 */
function ib_is_safe_traversal_file($rootReal, $fullPath) {
    $real = realpath($fullPath);
    if ($real === false) return false;
    return ib_path_within_root($rootReal, $real);
}
