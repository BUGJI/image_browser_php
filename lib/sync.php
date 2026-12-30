<?php
/**
 * sync.php - 同步对账纯函数与 manifest 清理
 */

require_once __DIR__ . '/fs.php';

/**
 * 对比 manifest 与一次完整扫描观察到的远端文件集合
 * $manifest: [rel => ['mtime'=>..., 'size'=>..., 'local'=>...]]
 * $seen:     [rel => ['mtime'=>..., 'size'=>...]] 或 [rel, ...]
 * 返回按路径排序的确定性结果
 */
function ib_reconcile_manifest($manifest, $seen) {
    if (!is_array($manifest)) $manifest = [];
    if (!is_array($seen)) $seen = [];

    $seenMap = [];
    foreach ($seen as $k => $v) {
        if (is_int($k) && is_string($v)) {
            $seenMap[$v] = [];
        } elseif (is_string($k)) {
            $seenMap[$k] = is_array($v) ? $v : [];
        }
    }

    $new = [];
    $changed = [];
    $missing = [];
    $unchanged = 0;

    foreach ($seenMap as $rel => $remote) {
        if (!array_key_exists($rel, $manifest)) {
            $new[] = (string)$rel;
            continue;
        }
        $entry = is_array($manifest[$rel]) ? $manifest[$rel] : [];
        $mtimeDiff = (string)($entry['mtime'] ?? '') !== (string)($remote['mtime'] ?? '');
        $sizeDiff = false;
        if (isset($entry['size'], $remote['size']) && $remote['size'] !== '') {
            $sizeDiff = (int)$entry['size'] !== (int)$remote['size'];
        }
        if ($mtimeDiff || $sizeDiff) $changed[] = (string)$rel;
        else $unchanged++;
    }

    foreach ($manifest as $rel => $entry) {
        if (!array_key_exists($rel, $seenMap)) $missing[] = (string)$rel;
    }

    sort($new, SORT_STRING);
    sort($changed, SORT_STRING);
    sort($missing, SORT_STRING);

    return [
        'new' => $new,
        'changed' => $changed,
        'missing' => $missing,
        'unchanged_count' => $unchanged,
        'counts' => [
            'new' => count($new),
            'changed' => count($changed),
            'missing' => count($missing),
            'unchanged' => $unchanged,
        ],
    ];
}

/** 从 manifest 数组移除指定孤立路径，返回移除数量 */
function ib_manifest_remove_missing(&$manifest, $missing) {
    $removed = 0;
    if (!is_array($manifest) || !is_array($missing)) return 0;
    foreach ($missing as $rel) {
        if (!is_string($rel)) continue;
        if (array_key_exists($rel, $manifest)) {
            unset($manifest[$rel]);
            $removed++;
        }
    }
    return $removed;
}

/**
 * Admin「清理孤立 manifest 条目」：仅从 manifest 移除最近完整扫描报告中的远端缺失项，不删除本地图片
 * 返回 ['ok'=>bool, 'removed'=>int, 'error'=>string]
 */
function ib_cleanup_orphan_manifest($manifestFile, $reportFile, $manifestLockFile) {
    $lock = ib_lock_acquire($manifestLockFile, true, LOCK_EX);
    if (!$lock) return ['ok' => false, 'removed' => 0, 'error' => '无法获取 manifest 锁'];
    try {
        $manifest = ib_read_json($manifestFile);
        if (!is_array($manifest)) $manifest = [];
        $report = ib_read_json($reportFile);
        if (!is_array($report) || !isset($report['missing']) || !is_array($report['missing'])) {
            return ['ok' => false, 'removed' => 0, 'error' => '暂无完整扫描对账报告，请先完成一次同步扫描'];
        }
        $removed = ib_manifest_remove_missing($manifest, $report['missing']);
        if ($removed > 0) {
            if (!ib_write_json_atomic($manifestFile, $manifest)) {
                return ['ok' => false, 'removed' => 0, 'error' => 'manifest 写入失败'];
            }
            $report['last_pruned_at'] = time();
            $report['pruned_missing_total'] = (int)($report['pruned_missing_total'] ?? 0) + $removed;
            ib_write_json_atomic($reportFile, $report);
        }
        return ['ok' => true, 'removed' => $removed, 'error' => ''];
    } finally {
        ib_lock_release($lock);
    }
}
