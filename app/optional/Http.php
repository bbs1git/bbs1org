<?php

declare(strict_types=1);

namespace app\optional;

use Throwable;

if (!defined('APP_ROOT')) exit;

final class Http
{
    public const DEFAULT_MAX_BYTES = 8388608;
    public const DEFAULT_TIMEOUT = 8;
    public const DEFAULT_CONNECT_TIMEOUT = 4;
    public const DEFAULT_MAX_REDIRECTS = 3;
    public const LOG_RETENTION_SECONDS = 604800;

    public static function request(string $method, string $url, array $options = []): array
    {
        $started = microtime(true);
        $method = strtoupper(trim($method));
        $plugin = cut(trim((string)($options['plugin_id'] ?? self::caller_plugin())), 191);
        $user_id = array_key_exists('user_id', $options) ? max(0, (int)$options['user_id']) : (function_exists('uid') ? (int)uid() : 0);
        $timeout = max(1, min(300, (int)($options['timeout'] ?? self::DEFAULT_TIMEOUT)));
        $connect_timeout = max(1, min($timeout, (int)($options['connect_timeout'] ?? min(self::DEFAULT_CONNECT_TIMEOUT, $timeout))));
        $max_bytes = max(0, (int)($options['max_bytes'] ?? self::DEFAULT_MAX_BYTES));
        $max_redirects = max(0, min(10, (int)($options['max_redirects'] ?? self::DEFAULT_MAX_REDIRECTS)));
        $follow = !array_key_exists('follow_redirects', $options) || (bool)$options['follow_redirects'];
        $ssrf_guard = array_key_exists('ssrf_guard', $options) ? (bool)$options['ssrf_guard'] : false;
        $retries = max(0, min(5, (int)($options['retries'] ?? 0)));
        $retry_methods = array_values(array_unique(array_map('strtoupper', (array)($options['retry_methods'] ?? ['GET', 'HEAD', 'OPTIONS']))));
        if (!empty($options['retry_post'])) $retry_methods[] = $method;
        $retry_delay_ms = max(0, min(5000, (int)($options['retry_delay_ms'] ?? 200)));
        $user_agent = trim((string)($options['user_agent'] ?? '')) ?: 'bbs1org/' . (defined('APP_VERSION') ? APP_VERSION : 'dev');
        $headers = self::normalize_headers($options['headers'] ?? []);
        if (!self::has_header($headers, 'user-agent')) $headers[] = 'User-Agent: ' . $user_agent;
        if (!self::has_header($headers, 'accept')) $headers[] = 'Accept: */*';
        $cookies = self::cookie_header($options['cookies'] ?? ($options['cookie'] ?? ''));
        if ($cookies !== '') $headers[] = 'Cookie: ' . $cookies;
        $cookie_jar = trim((string)($options['cookie_jar'] ?? ''));
        $body = null;
        if (array_key_exists('json', $options)) {
            $json = json_encode($options['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) return self::finish([
                'status' => 0,
                'body' => '',
                'error' => 'JSON 编码失败',
                'error_type' => 'json_encode_error',
                'headers' => [],
            ], $started, $method, $url, $plugin, $user_id, 0, [], $options, 0);
            $body = $json;
            if (!self::has_header($headers, 'content-type')) $headers[] = 'Content-Type: application/json';
        } elseif (array_key_exists('form', $options)) {
            $body = is_array($options['form']) ? http_build_query($options['form']) : (string)$options['form'];
            if (!self::has_header($headers, 'content-type')) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        } elseif (array_key_exists('body', $options)) {
            $body = is_string($options['body']) ? $options['body'] : (string)$options['body'];
        } elseif (array_key_exists('raw_body', $options)) {
            $body = is_string($options['raw_body']) ? $options['raw_body'] : (string)$options['raw_body'];
        }
        if (isset($options['query']) && is_array($options['query'])) $url = self::append_query($url, $options['query']);
        if (!in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], true)) {
            return self::finish([
                'status' => 0,
                'body' => '',
                'error' => '不支持的 HTTP 方法',
                'error_type' => 'unsupported_method',
                'headers' => [],
            ], $started, $method, $url, $plugin, $user_id, 0, [], $options, 0);
        }
        $attempts = 0;
        $redirects = [];
        $final = null;
        for ($attempt = 0; $attempt <= $retries; $attempt++) {
            $attempts++;
            $current_url = $url;
            $current_method = $method;
            $current_body = $body;
            $current_headers = $headers;
            $attempt_redirects = [];
            $response = null;
            $redirect_count = 0;
            while (true) {
                $target = self::validate_url($current_url, $ssrf_guard);
                if (!$target['ok']) {
                    $response = [
                        'status' => 0,
                        'body' => '',
                        'error' => (string)$target['error'],
                        'error_type' => (string)$target['error_type'],
                        'headers' => [],
                    ];
                    break;
                }
                $response = self::curl_once($current_method, $current_url, $current_headers, $current_body, $timeout, $connect_timeout, $max_bytes, $target, $cookie_jar);
                if (!$follow || !in_array((int)$response['status'], [301, 302, 303, 307, 308], true)) break;
                $location = self::header_value((array)$response['headers'], 'location');
                if ($location === '') break;
                if ($redirect_count >= $max_redirects) {
                    $response = [
                        'status' => (int)$response['status'],
                        'body' => '',
                        'error' => '重定向次数过多',
                        'error_type' => 'too_many_redirects',
                        'headers' => (array)$response['headers'],
                    ];
                    break;
                }
                $next_url = self::resolve_url($current_url, $location);
                if ($next_url === '') {
                    $response = [
                        'status' => (int)$response['status'],
                        'body' => '',
                        'error' => '重定向地址无效',
                        'error_type' => 'invalid_redirect',
                        'headers' => (array)$response['headers'],
                    ];
                    break;
                }
                $attempt_redirects[] = [
                    'from' => self::safe_url($current_url),
                    'to' => self::safe_url($next_url),
                    'status' => (int)$response['status'],
                ];
                $redirect_count++;
                $current_host = strtolower((string)(parse_url($current_url, PHP_URL_HOST) ?: ''));
                $next_host = strtolower((string)(parse_url($next_url, PHP_URL_HOST) ?: ''));
                if ($current_host !== $next_host) {
                    $current_headers = self::remove_header($current_headers, ['authorization', 'cookie', 'proxy-authorization']);
                }
                $status = (int)$response['status'];
                if ($status === 303 || (($status === 301 || $status === 302) && $current_method === 'POST')) {
                    $current_method = 'GET';
                    $current_body = null;
                    $current_headers = self::remove_header($current_headers, ['content-type', 'content-length']);
                }
                $current_url = $next_url;
            }
            $redirects = $attempt_redirects;
            $final = $response;
            if (!self::should_retry($final, $attempt, $retries, $method, $retry_methods)) break;
            $delay_ms = self::retry_delay_ms($final, $attempt, $retry_delay_ms);
            if ($delay_ms > 0) usleep($delay_ms * 1000);
        }
        return self::finish($final ?? [
            'status' => 0,
            'body' => '',
            'error' => '请求失败',
            'error_type' => 'curl_error',
            'headers' => [],
        ], $started, $method, $url, $plugin, $user_id, $attempts, $redirects, $options, $body === null ? 0 : strlen($body));
    }

    public static function get(string $url, array $options = []): array
    {
        return self::request('GET', $url, $options);
    }

    public static function download(string $url, string $dest, array $options = []): array
    {
        $timeout = max(1, min(300, (int)($options['timeout'] ?? 60)));
        $connect_timeout = max(1, min($timeout, (int)($options['connect_timeout'] ?? min(self::DEFAULT_CONNECT_TIMEOUT, $timeout))));
        $max_bytes = max(0, (int)($options['max_bytes'] ?? self::DEFAULT_MAX_BYTES));
        $max_redirects = max(0, min(10, (int)($options['max_redirects'] ?? self::DEFAULT_MAX_REDIRECTS)));
        $follow = !array_key_exists('follow_redirects', $options) || (bool)$options['follow_redirects'];
        $ssrf_guard = array_key_exists('ssrf_guard', $options) ? (bool)$options['ssrf_guard'] : false;
        $user_agent = trim((string)($options['user_agent'] ?? '')) ?: 'bbs1org/' . (defined('APP_VERSION') ? APP_VERSION : 'dev');
        $headers = self::normalize_headers($options['headers'] ?? []);
        if (!self::has_header($headers, 'user-agent')) $headers[] = 'User-Agent: ' . $user_agent;
        if (!self::has_header($headers, 'accept')) $headers[] = 'Accept: */*';
        $handle = @fopen($dest, 'wb');
        if (!$handle) return ['status' => 0, 'error' => '无法写入下载文件', 'error_type' => 'file_error', 'headers' => [], 'bytes' => 0];
        $current_url = $url;
        $response = null;
        for ($redirect = 0; $redirect <= $max_redirects; $redirect++) {
            $target = self::validate_url($current_url, $ssrf_guard);
            if (!$target['ok']) {
                $response = ['status' => 0, 'error' => (string)$target['error'], 'error_type' => (string)$target['error_type'], 'headers' => [], 'bytes' => 0];
                break;
            }
            ftruncate($handle, 0);
            rewind($handle);
            $response = self::curl_download_once($current_url, $headers, $timeout, $connect_timeout, $max_bytes, $target, $handle);
            if (!$follow || !in_array((int)$response['status'], [301, 302, 303, 307, 308], true)) break;
            $location = self::header_value((array)$response['headers'], 'location');
            if ($location === '') break;
            if ($redirect >= $max_redirects) {
                $response = ['status' => (int)$response['status'], 'error' => '重定向次数过多', 'error_type' => 'too_many_redirects', 'headers' => (array)$response['headers'], 'bytes' => 0];
                break;
            }
            $next_url = self::resolve_url($current_url, $location);
            if ($next_url === '') {
                $response = ['status' => (int)$response['status'], 'error' => '重定向地址无效', 'error_type' => 'invalid_redirect', 'headers' => (array)$response['headers'], 'bytes' => 0];
                break;
            }
            $current_host = strtolower((string)(parse_url($current_url, PHP_URL_HOST) ?: ''));
            $next_host = strtolower((string)(parse_url($next_url, PHP_URL_HOST) ?: ''));
            if ($current_host !== $next_host) $headers = self::remove_header($headers, ['authorization', 'cookie', 'proxy-authorization']);
            $current_url = $next_url;
        }
        fclose($handle);
        if ($response === null) $response = ['status' => 0, 'error' => '请求失败', 'error_type' => 'curl_error', 'headers' => [], 'bytes' => 0];
        $status = (int)($response['status'] ?? 0);
        if ($response['error'] === '' && ($status < 200 || $status >= 300)) {
            $response['error'] = 'HTTP ' . $status;
            $response['error_type'] = 'http_status';
        }
        if ($response['error'] !== '') {
            @unlink($dest);
            return $response;
        }
        $size = @filesize($dest);
        $response['bytes'] = is_int($size) ? $size : 0;
        return $response;
    }

    public static function post(string $url, mixed $body = null, array $options = []): array
    {
        if ($body !== null && !array_key_exists('body', $options) && !array_key_exists('raw_body', $options) && !array_key_exists('form', $options) && !array_key_exists('json', $options)) {
            if (is_array($body)) $options['form'] = $body;
            else $options['body'] = (string)$body;
        }
        return self::request('POST', $url, $options);
    }

    public static function json(string $url, mixed $data = null, array $options = []): array
    {
        $method = strtoupper(trim((string)($options['method'] ?? ($data === null ? 'GET' : 'POST'))));
        if ($data !== null) $options['json'] = $data;
        return self::request($method, $url, $options);
    }

    public static function log_write(array $entry): int
    {
        try {
            q("INSERT INTO app_http_logs(plugin_id,user_id,method,url,host,status,ok,error_type,error,request_bytes,response_bytes,duration_ms,attempts,redirects,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)", [
                cut((string)($entry['plugin_id'] ?? ''), 191),
                max(0, (int)($entry['user_id'] ?? 0)),
                cut((string)($entry['method'] ?? ''), 16),
                cut((string)($entry['url'] ?? ''), 2048),
                cut((string)($entry['host'] ?? ''), 191),
                max(0, (int)($entry['status'] ?? 0)),
                !empty($entry['ok']) ? 1 : 0,
                cut((string)($entry['error_type'] ?? ''), 64),
                cut((string)($entry['error'] ?? ''), 2000),
                max(0, (int)($entry['request_bytes'] ?? 0)),
                max(0, (int)($entry['response_bytes'] ?? 0)),
                max(0, (int)($entry['duration_ms'] ?? 0)),
                max(0, (int)($entry['attempts'] ?? 0)),
                max(0, (int)($entry['redirects'] ?? 0)),
                max(0, (int)($entry['created_at'] ?? time())),
            ]);
            $id = app_db_last_insert_id('app_http_logs');
            self::log_prune();
            return $id;
        } catch (Throwable) {
            return 0;
        }
    }

    private static function finish(array $raw, float $started, string $method, string $url, string $plugin, int $user_id, int $attempts, array $redirects, array $options, int $request_bytes): array
    {
        $duration_ms = (int)round((microtime(true) - $started) * 1000);
        $status = max(0, (int)($raw['status'] ?? 0));
        $body = (string)($raw['body'] ?? '');
        $headers = is_array($raw['headers'] ?? null) ? $raw['headers'] : [];
        $error = (string)($raw['error'] ?? '');
        $error_type = (string)($raw['error_type'] ?? '');
        if ($error === '' && ($status < 200 || $status >= 300)) {
            $error = 'HTTP ' . $status;
            $error_type = 'http_error';
        }
        $ok = $error === '' && $status >= 200 && $status < 300;
        $result = [
            'ok' => $ok,
            'status' => $status,
            'body' => $body,
            'error' => $error,
            'error_type' => $error_type,
            'headers' => $headers,
            'json' => self::decode_json($body, $headers),
            'duration_ms' => $duration_ms,
            'attempts' => $attempts,
            'redirects' => $redirects,
            'url' => self::safe_url($url),
            'method' => $method,
            'log_id' => 0,
        ];
        if (self::should_log($result, $options)) {
            $result['log_id'] = self::log_write([
                'plugin_id' => $plugin,
                'user_id' => $user_id,
                'method' => $method,
                'url' => $result['url'],
                'host' => (string)(parse_url($url, PHP_URL_HOST) ?: ''),
                'status' => $status,
                'ok' => $ok,
                'error_type' => $error_type,
                'error' => $error,
                'request_bytes' => $request_bytes,
                'response_bytes' => strlen($body),
                'duration_ms' => $duration_ms,
                'attempts' => $attempts,
                'redirects' => count($redirects),
            ]);
        }
        if (!$ok && function_exists('debug_mode_enabled') && debug_mode_enabled() && function_exists('debug_log_write')) {
            debug_log_write('http[' . ($plugin !== '' ? $plugin : 'core') . '] ' . $method . ' ' . $result['url'] . ': ' . $error);
        }
        return $result;
    }

    private static function curl_once(string $method, string $url, array $headers, ?string $body, int $timeout, int $connect_timeout, int $max_bytes, array $target, string $cookie_jar): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => '服务器未启用 cURL', 'error_type' => 'curl_missing', 'headers' => []];
        }
        $ch = curl_init($url);
        if (!$ch) {
            return ['status' => 0, 'body' => '', 'error' => '无法初始化请求', 'error_type' => 'curl_error', 'headers' => []];
        }
        $response_body = '';
        $response_headers = [];
        $status = 0;
        $too_large = false;
        $header_fn = static function ($handle, string $line) use (&$response_headers, &$status): int {
            $length = strlen($line);
            $trimmed = trim($line);
            if ($trimmed === '') return $length;
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trimmed, $match)) {
                $status = (int)$match[1];
                $response_headers = [];
                return $length;
            }
            $colon = strpos($trimmed, ':');
            if ($colon === false) return $length;
            $name = strtolower(trim(substr($trimmed, 0, $colon)));
            $value = trim(substr($trimmed, $colon + 1));
            if ($name === '') return $length;
            if (isset($response_headers[$name])) {
                $response_headers[$name] = (string)$response_headers[$name] . ', ' . $value;
            } else {
                $response_headers[$name] = $value;
            }
            return $length;
        };
        $write_fn = static function ($handle, string $chunk) use (&$response_body, &$too_large, $max_bytes): int {
            if ($max_bytes > 0 && strlen($response_body) + strlen($chunk) > $max_bytes) {
                $too_large = true;
                return 0;
            }
            $response_body .= $chunk;
            return strlen($chunk);
        };
        $curl_options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_HEADERFUNCTION => $header_fn,
            CURLOPT_WRITEFUNCTION => $write_fn,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => $connect_timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($method === 'HEAD') $curl_options[CURLOPT_NOBODY] = true;
        if ($body !== null) $curl_options[CURLOPT_POSTFIELDS] = $body;
        if (!empty($target['resolve'])) $curl_options[CURLOPT_RESOLVE] = $target['resolve'];
        if ($cookie_jar !== '' && !preg_match('/[\r\n\0]/', $cookie_jar)) {
            if (is_file($cookie_jar)) $curl_options[CURLOPT_COOKIEFILE] = $cookie_jar;
            $curl_options[CURLOPT_COOKIEJAR] = $cookie_jar;
        }
        if (function_exists('setting') && setting('ignore_ssl_errors') === '1') {
            $curl_options[CURLOPT_SSL_VERIFYPEER] = false;
            $curl_options[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) $curl_options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) $curl_options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        curl_setopt_array($ch, $curl_options);
        $exec = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = (string)curl_error($ch);
        if ($status === 0) $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($too_large) {
            return ['status' => $status, 'body' => '', 'error' => '响应内容过大', 'error_type' => 'response_too_large', 'headers' => $response_headers];
        }
        if ($exec === false) {
            $error_type = defined('CURLE_OPERATION_TIMEDOUT') && $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'curl_error';
            return ['status' => $status, 'body' => '', 'error' => $error !== '' ? $error : '请求失败', 'error_type' => $error_type, 'headers' => $response_headers];
        }
        return ['status' => $status, 'body' => $response_body, 'error' => '', 'error_type' => '', 'headers' => $response_headers];
    }

    private static function curl_download_once(string $url, array $headers, int $timeout, int $connect_timeout, int $max_bytes, array $target, $handle): array
    {
        $ch = curl_init($url);
        if ($ch === false) return ['status' => 0, 'error' => '请求初始化失败', 'error_type' => 'curl_error', 'headers' => [], 'bytes' => 0];
        $status = 0;
        $response_headers = [];
        $written = 0;
        $too_large = false;
        $header_fn = static function ($ch, string $line) use (&$status, &$response_headers): int {
            $length = strlen($line);
            $trimmed = trim($line);
            if ($trimmed === '') return $length;
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trimmed, $match)) {
                $status = (int)$match[1];
                $response_headers = [];
                return $length;
            }
            $colon = strpos($trimmed, ':');
            if ($colon === false) return $length;
            $name = strtolower(trim(substr($trimmed, 0, $colon)));
            $value = trim(substr($trimmed, $colon + 1));
            if ($name === '') return $length;
            if (isset($response_headers[$name])) {
                $response_headers[$name] = (string)$response_headers[$name] . ', ' . $value;
            } else {
                $response_headers[$name] = $value;
            }
            return $length;
        };
        $write_fn = static function ($ch, string $chunk) use (&$written, &$too_large, $max_bytes, $handle): int {
            if ($max_bytes > 0 && $written + strlen($chunk) > $max_bytes) {
                $too_large = true;
                return 0;
            }
            $n = fwrite($handle, $chunk);
            if ($n === false) return 0;
            $written += $n;
            return $n;
        };
        $curl_options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_HEADERFUNCTION => $header_fn,
            CURLOPT_WRITEFUNCTION => $write_fn,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => $connect_timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => $headers,
        ];
        if (!empty($target['resolve'])) $curl_options[CURLOPT_RESOLVE] = $target['resolve'];
        if (function_exists('setting') && setting('ignore_ssl_errors') === '1') {
            $curl_options[CURLOPT_SSL_VERIFYPEER] = false;
            $curl_options[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) $curl_options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) $curl_options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        curl_setopt_array($ch, $curl_options);
        $exec = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = (string)curl_error($ch);
        if ($status === 0) $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($too_large) {
            return ['status' => $status, 'error' => '响应内容过大', 'error_type' => 'response_too_large', 'headers' => $response_headers, 'bytes' => $written];
        }
        if ($exec === false) {
            $error_type = defined('CURLE_OPERATION_TIMEDOUT') && $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'curl_error';
            return ['status' => $status, 'error' => $error !== '' ? $error : '请求失败', 'error_type' => $error_type, 'headers' => $response_headers, 'bytes' => $written];
        }
        return ['status' => $status, 'error' => '', 'error_type' => '', 'headers' => $response_headers, 'bytes' => $written];
    }

    private static function validate_url(string $url, bool $guard): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 8192) return ['ok' => false, 'error' => 'URL 无效', 'error_type' => 'invalid_url'];
        $parts = parse_url($url);
        if (!is_array($parts)) return ['ok' => false, 'error' => 'URL 无效', 'error_type' => 'invalid_url'];
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) return ['ok' => false, 'error' => '只允许 http/https 地址', 'error_type' => 'invalid_url'];
        if (isset($parts['user']) || isset($parts['pass'])) return ['ok' => false, 'error' => 'URL 不允许包含凭据', 'error_type' => 'invalid_url'];
        $host = trim((string)($parts['host'] ?? ''), '[]');
        if ($host === '') return ['ok' => false, 'error' => 'URL 缺少主机名', 'error_type' => 'invalid_url'];
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1 || $port > 65535) return ['ok' => false, 'error' => 'URL 端口无效', 'error_type' => 'invalid_url'];
        if (!$guard) return ['ok' => true, 'host' => $host, 'port' => $port, 'resolve' => [], 'ips' => []];
        $host_key = strtolower($host);
        if (function_exists('idn_to_ascii') && preg_match('/[^\x00-\x7F]/', $host_key)) {
            $ascii = idn_to_ascii($host_key, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') $host_key = strtolower($ascii);
        }
        if (in_array($host_key, ['localhost', 'localhost.localdomain', 'metadata.google.internal', 'metadata'], true)
            || str_ends_with($host_key, '.localhost')
            || str_ends_with($host_key, '.local')
            || str_ends_with($host_key, '.internal')) {
            return ['ok' => false, 'error' => '禁止访问本机或内网地址', 'error_type' => 'ssrf_blocked'];
        }
        if (filter_var($host_key, FILTER_VALIDATE_IP)) {
            if (!self::is_public_ip($host_key)) return ['ok' => false, 'error' => '禁止访问内网地址', 'error_type' => 'ssrf_blocked'];
            return ['ok' => true, 'host' => $host_key, 'port' => $port, 'resolve' => [], 'ips' => [$host_key]];
        }
        $ips = self::resolve_ips($host_key);
        if (!$ips) return ['ok' => false, 'error' => '无法解析主机', 'error_type' => 'dns_error'];
        $public = [];
        foreach ($ips as $ip) {
            if (self::is_public_ip($ip)) $public[] = $ip;
        }
        if (!$public) return ['ok' => false, 'error' => '禁止访问内网地址', 'error_type' => 'ssrf_blocked'];
        $resolve = [];
        foreach ($public as $ip) $resolve[] = $host_key . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip);
        return ['ok' => true, 'host' => $host_key, 'port' => $port, 'resolve' => $resolve, 'ips' => $public];
    }

    private static function resolve_ips(string $host): array
    {
        $ips = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ip'])) $ips[] = (string)$record['ip'];
                    elseif (!empty($record['ipv6'])) $ips[] = (string)$record['ipv6'];
                }
            }
        }
        if (!$ips && function_exists('gethostbynamel')) {
            $ipv4 = @gethostbynamel($host);
            if (is_array($ipv4)) $ips = array_merge($ips, $ipv4);
        }
        $ips = array_values(array_unique(array_filter($ips, static fn(string $ip): bool => trim($ip) !== '')));
        return array_slice($ips, 0, 16);
    }

    private static function is_public_ip(string $ip): bool
    {
        $ip = trim($ip, "[] \t\n\r\0\x0B");
        if ($ip === '') return false;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long === false) return false;
            $long = (int)sprintf('%u', $long);
            $ranges = [
                ['0.0.0.0', '0.255.255.255'],
                ['10.0.0.0', '10.255.255.255'],
                ['100.64.0.0', '100.127.255.255'],
                ['127.0.0.0', '127.255.255.255'],
                ['169.254.0.0', '169.254.255.255'],
                ['172.16.0.0', '172.31.255.255'],
                ['192.0.0.0', '192.0.2.255'],
                ['192.168.0.0', '192.168.255.255'],
                ['198.18.0.0', '198.19.255.255'],
                ['198.51.100.0', '198.51.100.255'],
                ['203.0.113.0', '203.0.113.255'],
                ['224.0.0.0', '255.255.255.255'],
            ];
            foreach ($ranges as [$start, $end]) {
                $start_long = ip2long($start);
                $end_long = ip2long($end);
                if ($start_long === false || $end_long === false) continue;
                if ($long >= (int)sprintf('%u', $start_long) && $long <= (int)sprintf('%u', $end_long)) return false;
            }
            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bin = inet_pton($ip);
            if ($bin === false || strlen($bin) !== 16) return false;
            if ($bin === inet_pton('::1') || $bin === inet_pton('::')) return false;
            if (substr($bin, 0, 12) === str_repeat("\0", 12)) return false;
            if (substr($bin, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
                $mapped = @inet_ntop(substr($bin, 12, 4));
                return is_string($mapped) && self::is_public_ip($mapped);
            }
            if (substr($bin, 0, 6) === "\x00\x64\xff\x9b\x00\x01") return false;
            $first = ord($bin[0]);
            if (($first & 0xFE) === 0xFC) return false;
            if ($first === 0xFE && (ord($bin[1]) & 0xC0) === 0x80) return false;
            if ($first === 0xFF) return false;
            if (substr($bin, 0, 4) === "\x20\x01\x0d\xb8") return false;
            if (substr($bin, 0, 4) === "\x20\x01\x00\x00") return false;
            if (substr($bin, 0, 2) === "\x20\x02") {
                $mapped = @inet_ntop(substr($bin, 2, 4));
                return is_string($mapped) && self::is_public_ip($mapped);
            }
            if (substr($bin, 0, 10) === str_repeat("\0", 10) && substr($bin, 10, 2) === "\xFF\xFF") {
                $mapped = @inet_ntop(substr($bin, 12, 4));
                return is_string($mapped) && self::is_public_ip($mapped);
            }
            return true;
        }
        return false;
    }

    private static function should_retry(array $response, int $attempt, int $retries, string $method, array $retry_methods): bool
    {
        if ($attempt >= $retries) return false;
        if (!in_array($method, $retry_methods, true)) return false;
        if (in_array((string)($response['error_type'] ?? ''), ['ssrf_blocked', 'invalid_url', 'dns_error', 'json_encode_error', 'unsupported_method', 'response_too_large', 'too_many_redirects', 'invalid_redirect', 'curl_missing'], true)) return false;
        $status = (int)($response['status'] ?? 0);
        if ($status === 0) return true;
        return in_array($status, [408, 425, 429, 500, 502, 503, 504], true);
    }

    private static function retry_delay_ms(array $response, int $attempt, int $base_ms): int
    {
        $status = (int)($response['status'] ?? 0);
        if ($status === 429 || $status === 503) {
            $retry_after = trim((string)self::header_value((array)($response['headers'] ?? []), 'retry-after'));
            if ($retry_after !== '') {
                if (ctype_digit($retry_after)) return min(60000, max(0, (int)$retry_after * 1000));
                $timestamp = strtotime($retry_after);
                if ($timestamp !== false) return min(60000, max(0, ($timestamp - time()) * 1000));
            }
        }
        if ($base_ms <= 0) return 0;
        return min(5000, $base_ms * (2 ** min(6, $attempt)));
    }

    private static function normalize_headers(mixed $headers): array
    {
        $out = [];
        foreach ((array)$headers as $key => $value) {
            if (is_int($key)) {
                $line = trim(str_replace(["\r", "\n"], '', (string)$value));
                if ($line !== '') $out[] = $line;
                continue;
            }
            $name = trim(str_replace(["\r", "\n"], '', (string)$key));
            $val = trim(str_replace(["\r", "\n"], '', (string)$value));
            if ($name !== '') $out[] = $name . ': ' . $val;
        }
        return $out;
    }

    private static function has_header(array $headers, string $name): bool
    {
        $name = strtolower($name);
        foreach ($headers as $header) {
            $colon = strpos((string)$header, ':');
            if ($colon !== false && strtolower(trim(substr((string)$header, 0, $colon))) === $name) return true;
        }
        return false;
    }

    private static function remove_header(array $headers, array $names): array
    {
        $names = array_map('strtolower', $names);
        return array_values(array_filter($headers, static function ($header) use ($names): bool {
            $colon = strpos((string)$header, ':');
            if ($colon === false) return true;
            return !in_array(strtolower(trim(substr((string)$header, 0, $colon))), $names, true);
        }));
    }

    private static function header_value(array $headers, string $name): string
    {
        $value = $headers[strtolower($name)] ?? '';
        return is_array($value) ? (string)end($value) : (string)$value;
    }

    private static function cookie_header(mixed $cookies): string
    {
        if (is_string($cookies)) return trim(str_replace(["\r", "\n"], '', $cookies));
        if (!is_array($cookies)) return '';
        $parts = [];
        foreach ($cookies as $key => $value) {
            if (is_int($key)) {
                $line = trim(str_replace(["\r", "\n"], '', (string)$value));
                if ($line !== '') $parts[] = $line;
                continue;
            }
            $name = trim(str_replace(["\r", "\n", ';', '='], '', (string)$key));
            if ($name === '') continue;
            $parts[] = $name . '=' . str_replace(["\r", "\n", ';'], '', (string)$value);
        }
        return implode('; ', $parts);
    }

    private static function append_query(string $url, array $query): string
    {
        if (!$query) return $url;
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) return $url;
        $params = [];
        if (!empty($parts['query'])) parse_str((string)$parts['query'], $params);
        foreach ($query as $key => $value) {
            if ($value === null) unset($params[$key]);
            else $params[$key] = $value;
        }
        $out = (string)($parts['scheme'] ?? 'http') . '://' . (string)$parts['host'];
        if (isset($parts['port'])) $out .= ':' . (int)$parts['port'];
        $out .= (string)($parts['path'] ?? '');
        $qs = http_build_query($params);
        if ($qs !== '') $out .= '?' . $qs;
        return $out;
    }

    private static function resolve_url(string $base, string $location): string
    {
        $location = trim(str_replace(["\r", "\n"], '', $location));
        if ($location === '') return '';
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) return $location;
        $base_parts = parse_url($base);
        if (!is_array($base_parts) || empty($base_parts['scheme']) || empty($base_parts['host'])) return '';
        $scheme = (string)$base_parts['scheme'];
        $authority = (string)$base_parts['host'];
        if (isset($base_parts['port'])) $authority .= ':' . (int)$base_parts['port'];
        if (str_starts_with($location, '//')) return $scheme . ':' . $location;
        if (str_starts_with($location, '/')) return $scheme . '://' . $authority . $location;
        if (str_starts_with($location, '?')) return $scheme . '://' . $authority . (string)($base_parts['path'] ?? '/') . $location;
        $loc = parse_url($location);
        $loc_path = is_array($loc) ? (string)($loc['path'] ?? '') : $location;
        $loc_query = is_array($loc) && isset($loc['query']) ? '?' . (string)$loc['query'] : '';
        $base_path = (string)($base_parts['path'] ?? '/');
        $dir = substr($base_path, 0, (int)strrpos($base_path, '/') + 1);
        if ($dir === '') $dir = '/';
        $merged = $dir . $loc_path;
        $segments = [];
        foreach (explode('/', $merged) as $segment) {
            if ($segment === '' || $segment === '.') continue;
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }
        $path = '/' . implode('/', $segments);
        if (str_ends_with($merged, '/') && !str_ends_with($path, '/')) $path .= '/';
        return $scheme . '://' . $authority . $path . $loc_query;
    }

    private static function decode_json(string $body, array $headers): mixed
    {
        if ($body === '') return null;
        $content_type = self::header_value($headers, 'content-type');
        if (stripos($content_type, 'json') === false && !preg_match('/^\s*[\[{]/', $body)) return null;
        $decoded = json_decode($body, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    private static function should_log(array $result, array $options): bool
    {
        $mode = $options['log'] ?? (function_exists('setting') ? setting('http_log_mode', 'errors') : 'errors');
        if (is_bool($mode)) return $mode;
        $mode = strtolower(trim((string)$mode));
        if (in_array($mode, ['0', 'off', 'none', 'false'], true)) return false;
        if (in_array($mode, ['1', 'all', 'true'], true)) return true;
        return empty($result['ok']);
    }

    private static function log_prune(): void
    {
        $now = time();
        try {
            $last = function_exists('setting') ? (int)setting('http_logs_pruned_at', '0') : 0;
            if ($now - $last < 86400) return;
            q("DELETE FROM app_http_logs WHERE created_at<?", [$now - self::LOG_RETENTION_SECONDS]);
            if (function_exists('save_settings_values')) save_settings_values(['http_logs_pruned_at' => (string)$now]);
        } catch (Throwable) {
        }
    }

    private static function caller_plugin(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20) as $frame) {
            $file = str_replace('\\', '/', (string)($frame['file'] ?? ''));
            if ($file !== '' && defined('PLUGIN_DIR') && str_starts_with($file, rtrim(str_replace('\\', '/', PLUGIN_DIR), '/') . '/')) return basename(dirname($file));
        }
        return '';
    }

    private static function safe_url(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) return cut($url, 2048);
        $out = (string)($parts['scheme'] ?? '') . '://' . (string)($parts['host'] ?? '');
        if (isset($parts['port'])) $out .= ':' . (int)$parts['port'];
        $path = (string)($parts['path'] ?? '');
        $path = preg_replace('#/bot[^/]+#i', '/bot***', $path) ?? $path;
        $path = preg_replace('#(/api/webhooks/\d+/)[^/]+#i', '$1***', $path) ?? $path;
        $path = preg_replace('#(/services/[^/]+/[^/]+/)[^/]+#i', '$1***', $path) ?? $path;
        $out .= $path;
        if (!empty($parts['query'])) {
            parse_str((string)$parts['query'], $query);
            foreach ($query as $key => $value) {
                if (preg_match('/token|key|secret|pass|auth|code|sig|credential/i', (string)$key)) $query[$key] = '***';
            }
            $qs = http_build_query($query);
            if ($qs !== '') $out .= '?' . $qs;
        }
        return cut($out, 2048);
    }
}
