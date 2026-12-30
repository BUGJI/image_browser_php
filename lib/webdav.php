<?php
/**
 * webdav.php - WebDAV 公共客户端（TLS / 重定向 / URL 编码 / PROPFIND / 下载 / 原图代理流式转发）
 */

/** 是否显式开启不安全的 TLS 跳过校验（默认关闭） */
function ib_webdav_insecure_enabled($env) {
    $v = strtolower(trim((string)($env['WEBDAV_INSECURE_TLS'] ?? '')));
    return in_array($v, ['1', 'true', 'yes', 'on'], true);
}

/** 统一 TLS 配置：默认校验证书与主机名；支持可选 CA bundle；开发用不安全开关需显式开启 */
function ib_webdav_tls_options($env) {
    if (ib_webdav_insecure_enabled($env)) {
        return [
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ];
    }
    $opts = [
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    $ca = trim((string)($env['WEBDAV_CA_BUNDLE'] ?? ''));
    if ($ca !== '') $opts[CURLOPT_CAINFO] = $ca;
    return $opts;
}

/** 统一 Basic Auth 配置 */
function ib_webdav_auth_options($env) {
    return [
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_USERPWD => (string)($env['WEBDAV_USERNAME'] ?? '') . ':' . (string)($env['WEBDAV_PASSWORD'] ?? ''),
    ];
}

/** URL 分段编码（基础 URL 中已含合法 %xx 时保留） */
function ib_ensure_url_encoded($seg) {
    return preg_match('/%(?:[0-9A-Fa-f]{2})/', $seg) ? $seg : rawurlencode($seg);
}

/**
 * 编码完整 WebDAV URL（仅编码路径部分，保留 scheme/host/port）
 * 基础 URL 路径允许已编码片段；额外相对路径按文件系统真实名称逐段编码
 */
function ib_encode_webdav_url($base, $extraPath = '') {
    $parts = parse_url($base);
    if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
        return rtrim($base, '/') . ($extraPath !== '' ? '/' . ltrim($extraPath, '/') : '');
    }
    $basePath = $parts['path'] ?? '';
    $segs = [];
    foreach (explode('/', $basePath) as $seg) $segs[] = ib_ensure_url_encoded($seg);
    $path = implode('/', $segs);
    if ($extraPath !== '') {
        $extraSegs = [];
        foreach (explode('/', trim($extraPath, '/')) as $seg) {
            if ($seg === '') continue;
            $extraSegs[] = rawurlencode($seg);
        }
        $path = rtrim($path, '/') . '/' . implode('/', $extraSegs);
    }
    $enc = $parts['scheme'] . '://' . $parts['host'];
    if (isset($parts['port'])) $enc .= ':' . $parts['port'];
    $enc .= $path;
    if (isset($parts['query']))    $enc .= '?' . $parts['query'];
    if (isset($parts['fragment'])) $enc .= '#' . $parts['fragment'];
    return $enc;
}

/** 解析重定向 Location（支持绝对 URL、协议相对 URL、绝对路径、相对路径） */
function ib_webdav_resolve_url($baseUrl, $location) {
    $location = trim((string)$location);
    if ($location === '') return '';
    if (preg_match('~^[A-Za-z][A-Za-z0-9+.-]*://~', $location)) return $location;

    $baseParts = parse_url($baseUrl);
    if ($baseParts === false || !isset($baseParts['scheme'], $baseParts['host'])) return '';
    $scheme = $baseParts['scheme'];
    $origin = $scheme . '://' . $baseParts['host'] . (isset($baseParts['port']) ? ':' . $baseParts['port'] : '');

    if (substr($location, 0, 2) === '//') return $scheme . ':' . $location;
    if (substr($location, 0, 1) === '/') return $origin . $location;

    $basePath = $baseParts['path'] ?? '/';
    $slashPos = strrpos($basePath, '/');
    $dir = $slashPos === false ? '/' : substr($basePath, 0, $slashPos + 1);
    $combined = $dir . $location;
    // 拆分 query/fragment，避免参与路径规范化
    $suffix = '';
    if (preg_match('~[?#].*$~', $combined, $m)) {
        $suffix = $m[0];
        $combined = substr($combined, 0, strlen($combined) - strlen($suffix));
    }
    $out = [];
    foreach (explode('/', $combined) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') { array_pop($out); continue; }
        $out[] = $seg;
    }
    $startSlash = substr($combined, 0, 1) === '/' ? '/' : '';
    return $origin . $startSlash . implode('/', $out) . $suffix;
}

function ib_url_origin($url) {
    $p = parse_url($url);
    if ($p === false || !isset($p['scheme'], $p['host'])) return null;
    $scheme = strtolower($p['scheme']);
    $host = strtolower($p['host']);
    $port = $p['port'] ?? ($scheme === 'https' ? 443 : 80);
    return ['scheme' => $scheme, 'host' => $host, 'port' => (int)$port];
}

/**
 * 判断重定向目标是否允许携带凭证：
 * 仅允许同源（同 scheme/host/port）或同主机 http→https 升级
 */
function ib_webdav_redirect_allowed($fromUrl, $toUrl) {
    $a = ib_url_origin($fromUrl);
    $b = ib_url_origin($toUrl);
    if ($a === null || $b === null) return false;
    if ($a['scheme'] !== 'https' && $a['scheme'] !== 'http') return false;
    if ($a['host'] !== $b['host']) return false;
    if ($a['scheme'] === $b['scheme'] && $a['port'] === $b['port']) return true;
    if ($a['scheme'] === 'http' && $b['scheme'] === 'https'
        && $a['port'] === 80 && $b['port'] === 443) return true;
    return false;
}

function ib_webdav_header_value($headerLines, $name) {
    $name = strtolower($name);
    $value = null;
    foreach ($headerLines as $line) {
        $p = strpos($line, ':');
        if ($p === false) continue;
        if (strtolower(trim(substr($line, 0, $p))) === $name) {
            $value = trim(substr($line, $p + 1));
        }
    }
    return $value;
}

/** PROPFIND Depth:1（手动处理重定向，拒绝跨源携带凭证） */
function ib_webdav_propfind($env, $url, &$error = null) {
    $error = null;
    $body = '<?xml version="1.0" encoding="utf-8"?>' .
        '<d:propfind xmlns:d="DAV:"><d:prop>' .
        '<d:resourcetype/><d:displayname/><d:getcontentlength/><d:getlastmodified/>' .
        '</d:prop></d:propfind>';
    $current = $url;
    for ($attempt = 0; $attempt <= 5; $attempt++) {
        $headers = [];
        $ch = curl_init();
        $opts = [
            CURLOPT_URL => $current,
            CURLOPT_CUSTOMREQUEST => 'PROPFIND',
            CURLOPT_HTTPHEADER => ['Depth: 1', 'Content-Type: application/xml; charset=utf-8'],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
                $headers[] = rtrim($line, "\r\n");
                return strlen($line);
            },
        ];
        $opts += ib_webdav_tls_options($env);
        $opts += ib_webdav_auth_options($env);
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno || $resp === false) {
            $error = 'PROPFIND curl error: ' . $err;
            return false;
        }
        if ($code === 207) return $resp;
        if ($code >= 300 && $code < 400) {
            $location = ib_webdav_header_value($headers, 'location');
            $next = $location ? ib_webdav_resolve_url($current, $location) : '';
            if ($next !== '' && ib_webdav_redirect_allowed($current, $next)) {
                $current = $next;
                continue;
            }
            $error = 'PROPFIND redirect rejected or missing Location (HTTP ' . $code . ')';
            return false;
        }
        $error = 'PROPFIND HTTP ' . $code;
        return false;
    }
    $error = 'PROPFIND too many redirects';
    return false;
}

/** 流式下载文件到本地临时路径（手动处理重定向） */
function ib_webdav_download($env, $url, $dest, &$error = null) {
    $error = null;
    $current = $url;
    for ($attempt = 0; $attempt <= 5; $attempt++) {
        $headers = [];
        $fp = @fopen($dest, 'wb');
        if ($fp === false) {
            $error = '本地临时文件创建失败';
            return false;
        }
        $ch = curl_init();
        $opts = [
            CURLOPT_URL => $current,
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 30,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
                $headers[] = rtrim($line, "\r\n");
                return strlen($line);
            },
        ];
        $opts += ib_webdav_tls_options($env);
        $opts += ib_webdav_auth_options($env);
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);

        if ($errno || $ok === false) {
            @unlink($dest);
            $error = 'HTTP ' . $code . ($err ? ' (' . $err . ')' : '');
            return false;
        }
        if ($code >= 300 && $code < 400) {
            $location = ib_webdav_header_value($headers, 'location');
            $next = $location ? ib_webdav_resolve_url($current, $location) : '';
            if ($next !== '' && ib_webdav_redirect_allowed($current, $next)) {
                @unlink($dest);
                $current = $next;
                continue;
            }
            @unlink($dest);
            $error = 'redirect rejected or missing Location (HTTP ' . $code . ')';
            return false;
        }
        if ($code < 200 || $code >= 300) {
            @unlink($dest);
            $error = 'HTTP ' . $code;
            return false;
        }
        return true;
    }
    @unlink($dest);
    $error = 'too many redirects';
    return false;
}

/** 判断响应头是否在允许转发的白名单内 */
function ib_proxy_is_safe_header($name) {
    static $safe = [
        'content-type' => true,
        'content-length' => true,
        'content-range' => true,
        'accept-ranges' => true,
        'cache-control' => true,
        'etag' => true,
        'last-modified' => true,
    ];
    return isset($safe[strtolower($name)]);
}

/**
 * 流式代理远程原图到客户端（不把整图读入 PHP 内存）
 * 返回 ['ok'=>bool, 'status'=>int, 'error'=>string]（调用方无需再输出）
 */
function ib_webdav_proxy_original($env, $url, $method, $rangeHeader = null) {
    $method = strtoupper($method) === 'HEAD' ? 'HEAD' : 'GET';
    $rangeHeader = $rangeHeader === null ? '' : trim((string)$rangeHeader);
    if ($rangeHeader !== '' && preg_match('/[\r\n]/', $rangeHeader)) $rangeHeader = '';

    $current = $url;
    for ($attempt = 0; $attempt <= 5; $attempt++) {
        $capturedHeaders = [];
        $statusCode = 0;
        $headersEmitted = false;
        $lastErr = '';

        $ch = curl_init();
        $headerCb = function ($ch, $line) use (&$capturedHeaders, &$statusCode) {
            $trim = rtrim($line, "\r\n");
            if ($trim === '') return strlen($line);
            if (preg_match('~^HTTP/\S+\s+(\d{3})~i', $trim, $m)) {
                $statusCode = (int)$m[1];
                $capturedHeaders = [];
                return strlen($line);
            }
            $capturedHeaders[] = $trim;
            return strlen($line);
        };

        $writeCb = function ($ch, $data) use (&$statusCode, &$capturedHeaders, &$headersEmitted) {
            $len = strlen($data);
            if ($statusCode >= 300 && $statusCode < 400) return $len; // 丢弃重定向响应体
            if (!in_array($statusCode, [200, 206, 404, 416], true)) {
                return $len; // 丢弃不转发的上游错误体
            }
            if (!$headersEmitted) {
                http_response_code($statusCode);
                $sent = [];
                foreach ($capturedHeaders as $h) {
                    $p = strpos($h, ':');
                    if ($p === false) continue;
                    $name = trim(substr($h, 0, $p));
                    $lower = strtolower($name);
                    if (!ib_proxy_is_safe_header($lower) || isset($sent[$lower])) continue;
                    $value = trim(substr($h, $p + 1));
                    if (preg_match('/[\r\n]/', $value)) continue;
                    header($name . ': ' . $value, true);
                    $sent[$lower] = true;
                }
                $headersEmitted = true;
            }
            if (connection_aborted()) return 0; // 中止上游传输
            echo $data;
            return $len;
        };

        $curlHeaders = ['Accept-Encoding: identity'];
        if ($rangeHeader !== '') $curlHeaders[] = 'Range: ' . $rangeHeader;

        $opts = [
            CURLOPT_URL => $current,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 30,
            CURLOPT_HEADERFUNCTION => $headerCb,
            CURLOPT_WRITEFUNCTION => $writeCb,
            CURLOPT_HTTPHEADER => $curlHeaders,
        ];
        if ($method === 'HEAD') $opts[CURLOPT_NOBODY] = true;
        $opts += ib_webdav_tls_options($env);
        $opts += ib_webdav_auth_options($env);
        curl_setopt_array($ch, $opts);

        curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno) {
            if ($headersEmitted || connection_aborted()) {
                // 响应头已发出，无法改写状态码；安静结束，避免污染输出
                return ['ok' => false, 'status' => $code, 'error' => 'client aborted or upstream interrupted'];
            }
            if ($errno === CURLE_WRITE_ERROR || connection_aborted()) {
                return ['ok' => false, 'status' => 499, 'error' => 'client disconnected'];
            }
            $lastErr = $err ? $err : ('curl error ' . $errno);
            if ($code >= 300 && $code < 400) { /* fallthrough redirect check impossible */ }
            http_response_code(502);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Upstream image proxy error';
            return ['ok' => false, 'status' => 502, 'error' => $lastErr];
        }

        if ($code >= 300 && $code < 400) {
            $location = ib_webdav_header_value($capturedHeaders, 'location');
            $next = $location ? ib_webdav_resolve_url($current, $location) : '';
            if ($next !== '' && ib_webdav_redirect_allowed($current, $next)) {
                $current = $next;
                continue;
            }
            http_response_code(502);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Upstream redirect rejected';
            return ['ok' => false, 'status' => 502, 'error' => 'redirect rejected or missing Location'];
        }

        if (!in_array($code, [200, 206, 404, 416], true)) {
            http_response_code(502);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Upstream image proxy error';
            return ['ok' => false, 'status' => 502, 'error' => 'upstream HTTP ' . $code];
        }

        // HEAD 或无响应体（Content-Length: 0）时 write 回调未触发，需要在此补发响应头
        if (!$headersEmitted) {
            http_response_code($code);
            $sent = [];
            foreach ($capturedHeaders as $h) {
                $p = strpos($h, ':');
                if ($p === false) continue;
                $name = trim(substr($h, 0, $p));
                $lower = strtolower($name);
                if (!ib_proxy_is_safe_header($lower) || isset($sent[$lower])) continue;
                $value = trim(substr($h, $p + 1));
                if (preg_match('/[\r\n]/', $value)) continue;
                header($name . ': ' . $value, true);
                $sent[$lower] = true;
            }
        }
        return ['ok' => true, 'status' => $code, 'error' => ''];
    }
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Upstream too many redirects';
    return ['ok' => false, 'status' => 502, 'error' => 'too many redirects'];
}
