<?php

declare(strict_types=1);

namespace app\optional;

if (!defined('APP_ROOT')) exit;

final class Mail
{
    public static function ready(): bool
    {
        return self::config()['host'] !== '';
    }

    public static function config(): array
    {
        $secure = (string)setting('mail_secure', 'ssl');
        return [
            'host' => trim((string)setting('mail_host', '')),
            'port' => max(1, min(65535, (int)setting('mail_port', '465'))),
            'secure' => in_array($secure, ['ssl', 'tls', 'none'], true) ? $secure : 'ssl',
            'username' => trim((string)setting('mail_username', '')),
            'password' => (string)setting('mail_password', ''),
            'from' => trim((string)setting('mail_from', '')),
            'from_name' => trim((string)setting('mail_from_name', '')),
            'reply_to' => trim((string)setting('mail_reply_to', '')),
            'timeout' => max(3, min(120, (int)setting('mail_timeout_seconds', '15'))),
        ];
    }

    public static function send(string $to, string $subject, string $body, array $options = []): array
    {
        $started = microtime(true);
        $plugin = cut(trim((string)($options['plugin_id'] ?? self::caller_plugin())), 191);
        $user_id = array_key_exists('user_id', $options) ? max(0, (int)$options['user_id']) : uid();
        $to = trim($to);
        $subject = trim(str_replace(["\r", "\n"], ' ', $subject));
        if ($subject === '') $subject = '(无主题)';
        $trace = [];
        $auth_step = 0;
        $fail = static function (string $error) use (&$trace, $plugin, $user_id, $to, $subject, $started): array {
            $duration_ms = (int)round((microtime(true) - $started) * 1000);
            $log_id = self::log_write([
                'plugin_id' => $plugin,
                'user_id' => $user_id,
                'to_email' => $to,
                'subject' => $subject,
                'status' => 'error',
                'error' => $error,
                'smtp_trace' => implode("\n", $trace),
                'duration_ms' => $duration_ms,
            ]);
            if (debug_mode_enabled()) debug_log_write('mail_send[' . ($plugin !== '' ? $plugin : 'core') . ']: ' . $error);
            return ['ok' => false, 'error' => $error, 'duration_ms' => $duration_ms, 'log_id' => $log_id];
        };
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return $fail('收件邮箱无效');
        $config = self::config();
        if ($config['host'] === '') return $fail('邮件服务未配置：请在后台设置中填写 SMTP 服务器');
        $from = self::from_email($config);
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) return $fail('发件邮箱格式不正确');
        $from_name = $config['from_name'] !== '' ? $config['from_name'] : (trim((string)setting('site_name', '')) ?: '论坛');
        $ehlo = self::ehlo_host();
        $trace[] = '开始发送，加密 ' . $config['secure'] . '，服务器 ' . $config['host'] . ':' . $config['port'] . '，发件人 ' . $from;
        $trace[] = '邮件主题：' . $subject;
        $html = isset($options['html']) ? (string)$options['html'] : '';
        $trace[] = '邮件正文：' . strlen($body) . ' 字节' . ($html !== '' ? '，HTML ' . strlen($html) . ' 字节' : '');
        $requested_attachments = $options['attachments'] ?? [];
        $attachments = self::attachments($requested_attachments);
        if ($requested_attachments !== [] && (!is_array($requested_attachments) || count($attachments) !== count($requested_attachments))) {
            return $fail('邮件附件读取失败');
        }
        $message = self::build_message($body, $html, $attachments);
        if ($attachments !== []) $trace[] = '附件：' . count($attachments) . ' 个，共 ' . $message['attachment_bytes'] . ' 字节';
        $ssl = [
            'peer_name' => $config['host'],
            'SNI_enabled' => true,
            'verify_peer' => (string)setting('ignore_ssl_errors', '0') !== '1',
            'verify_peer_name' => (string)setting('ignore_ssl_errors', '0') !== '1',
            'allow_self_signed' => (string)setting('ignore_ssl_errors', '0') === '1',
        ];
        $context = stream_context_create(['ssl' => $ssl]);
        $remote = ($config['secure'] === 'ssl' ? 'ssl://' : '') . $config['host'];
        $fp = @stream_socket_client($remote . ':' . $config['port'], $errno, $errstr, $config['timeout'], STREAM_CLIENT_CONNECT, $context);
        if (!$fp) {
            $trace[] = '连接失败：' . cut(trim((string)$errstr), 160) . '（errno ' . (int)$errno . '）';
            return $fail('无法连接邮件服务器：' . cut(trim((string)$errstr), 160));
        }
        stream_set_timeout($fp, $config['timeout']);
        try {
            $greeting = self::smtp_read($fp);
            $trace[] = '建立连接 << ' . self::response_text($greeting);
            if ((int)substr($greeting, 0, 3) !== 220) throw new RuntimeException('SMTP错误：' . trim($greeting));
            self::smtp_cmd($fp, 'EHLO ' . $ehlo, [250], 'SMTP 握手', $trace, $auth_step);
            if ($config['secure'] === 'tls') {
                self::smtp_cmd($fp, 'STARTTLS', [220], '启用 STARTTLS', $trace, $auth_step);
                if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('邮件服务器 TLS 握手失败');
                $trace[] = 'TLS 加密已建立';
                self::smtp_cmd($fp, 'EHLO ' . $ehlo, [250], 'TLS 后握手', $trace, $auth_step);
            }
            if ($config['username'] !== '') {
                self::smtp_cmd($fp, 'AUTH LOGIN', [334], 'SMTP 认证', $trace, $auth_step);
                self::smtp_cmd($fp, base64_encode($config['username']), [334], 'SMTP 用户名', $trace, $auth_step);
                self::smtp_cmd($fp, base64_encode($config['password']), [235], 'SMTP 密码', $trace, $auth_step);
            }
            self::smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', [250], '设置发件人', $trace, $auth_step);
            self::smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251, 252], '设置收件人', $trace, $auth_step);
            self::smtp_cmd($fp, 'DATA', [354], '准备正文', $trace, $auth_step);
            $headers = [
                'Date: ' . date('r'),
                'MIME-Version: 1.0',
                'From: ' . self::header_value($from_name) . ' <' . $from . '>',
                'To: <' . $to . '>',
                'Subject: ' . self::header_value($subject),
            ];
            if (filter_var($config['reply_to'], FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: <' . $config['reply_to'] . '>';
            foreach (self::custom_headers($options['headers'] ?? []) as $header) $headers[] = $header;
            $data = implode("\r\n", array_merge($headers, $message['headers'])) . "\r\n\r\n" . $message['body'] . "\r\n.";
            self::smtp_cmd($fp, $data, [250], '投递邮件', $trace, $auth_step);
            self::smtp_cmd($fp, 'QUIT', [221], '退出', $trace, $auth_step);
        } catch (\Throwable $e) {
            $trace[] = '发送失败，原因：' . $e->getMessage();
            return $fail($e->getMessage());
        } finally {
            if (is_resource($fp)) fclose($fp);
        }
        $duration_ms = (int)round((microtime(true) - $started) * 1000);
        $trace[] = '发送成功，耗时 ' . number_format($duration_ms / 1000, 2) . ' 秒';
        $log_id = self::log_write([
            'plugin_id' => $plugin,
            'user_id' => $user_id,
            'to_email' => $to,
            'subject' => $subject,
            'status' => 'ok',
            'error' => '',
            'smtp_trace' => implode("\n", $trace),
            'duration_ms' => $duration_ms,
        ]);
        return ['ok' => true, 'error' => '', 'duration_ms' => $duration_ms, 'log_id' => $log_id];
    }

    public static function test(string $to, string $subject = '', string $body = ''): array
    {
        $site = trim((string)setting('site_name', '')) ?: '论坛';
        $config = self::config();
        if ($subject === '') $subject = '【' . $site . '】邮件服务测试';
        if ($body === '') {
            $body = "这是一封来自 {$site} 的邮件服务测试邮件。\n\n"
                . "如果你收到这封邮件，说明站点统一邮件发送服务已配置成功。\n\n"
                . "SMTP 服务器：{$config['host']}:{$config['port']}\n"
                . '加密方式：' . strtoupper($config['secure']) . "\n"
                . '发送时间：' . date('Y-m-d H:i:s');
        }
        return self::send($to, $subject, $body, ['plugin_id' => '', 'user_id' => uid()]);
    }

    public static function log_write(array $entry): int
    {
        try {
            q("INSERT INTO app_mail_logs(plugin_id,user_id,to_email,subject,status,error,smtp_trace,duration_ms,created_at) VALUES(?,?,?,?,?,?,?,?,?)", [
                cut((string)($entry['plugin_id'] ?? ''), 191),
                max(0, (int)($entry['user_id'] ?? 0)),
                cut((string)($entry['to_email'] ?? ''), 191),
                cut((string)($entry['subject'] ?? ''), 191),
                cut((string)($entry['status'] ?? ''), 191),
                cut((string)($entry['error'] ?? ''), DB_TEXT_MAX_LENGTH),
                cut((string)($entry['smtp_trace'] ?? ''), 20000),
                max(0, (int)($entry['duration_ms'] ?? 0)),
                now(),
            ]);
            return (int)db()->lastInsertId();
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function caller_plugin(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20) as $frame) {
            $file = str_replace('\\', '/', (string)($frame['file'] ?? ''));
            if ($file !== '' && str_starts_with($file, rtrim(str_replace('\\', '/', PLUGIN_DIR), '/') . '/')) return basename(dirname($file));
        }
        return '';
    }

    private static function from_email(array $config): string
    {
        foreach ([$config['from'], $config['username']] as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_EMAIL)) return $candidate;
        }
        $host = (string)(parse_url(clean_site_base_url((string)setting('site_base_url', '')), PHP_URL_HOST) ?: '');
        if ($host === '') $host = (string)(parse_url(base_url(), PHP_URL_HOST) ?: '');
        if ($host === '') $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        $host = strtolower(trim((string)preg_replace('/:\d+$/', '', $host), ' .'));
        $host = (string)preg_replace('/[^a-z0-9.-]/', '', $host);
        if ($host === '' || !str_contains($host, '.')) $host = 'localhost.localdomain';
        return 'no-reply@' . $host;
    }

    private static function ehlo_host(): string
    {
        $host = (string)(parse_url(base_url(), PHP_URL_HOST) ?: ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $host = strtolower((string)preg_replace('/:\d+$/', '', $host));
        $host = (string)preg_replace('/[^a-z0-9.-]/', '', $host);
        return trim($host, '.') !== '' ? trim($host, '.') : 'localhost';
    }

    private static function header_value(string $value): string
    {
        return '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], '', $value)) . '?=';
    }

    private static function custom_headers(mixed $headers): array
    {
        if (!is_array($headers)) return [];
        $result = [];
        $reserved = ['date', 'mime-version', 'from', 'to', 'subject', 'content-type', 'content-transfer-encoding'];
        foreach ($headers as $name => $value) {
            if (is_int($name)) {
                $line = trim((string)$value);
                if (!str_contains($line, ':')) continue;
                [$name, $value] = explode(':', $line, 2);
            }
            $name = trim((string)$name);
            $value = trim(str_replace(["\r", "\n"], ' ', (string)$value));
            if ($value === '' || preg_match('/^[A-Za-z0-9-]{1,80}$/', $name) !== 1) continue;
            if (in_array(strtolower($name), $reserved, true)) continue;
            $result[] = $name . ': ' . (preg_match('/[^\x20-\x7E]/', $value) === 1 ? self::header_value($value) : $value);
        }
        return $result;
    }

    private static function attachments(mixed $items): array
    {
        if (!is_array($items)) return [];
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $content = $item['content'] ?? null;
            if (!is_string($content)) {
                $path = (string)($item['path'] ?? '');
                if ($path === '' || !is_file($path) || !is_readable($path)) continue;
                $content = @file_get_contents($path);
                if (!is_string($content)) continue;
                if (!isset($item['name'])) $item['name'] = basename($path);
            }
            $name = trim(str_replace(["\r", "\n", '\\', '/'], '', (string)($item['name'] ?? $item['filename'] ?? 'attachment')));
            if ($name === '') $name = 'attachment';
            $mime = strtolower(trim((string)($item['mime'] ?? 'application/octet-stream')));
            if (preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $mime) !== 1) $mime = 'application/octet-stream';
            $result[] = ['name' => cut($name, 180), 'mime' => $mime, 'content' => $content];
        }
        return $result;
    }

    private static function build_message(string $text, string $html, array $attachments): array
    {
        $headers = [];
        $body = self::base64_lines($text);
        if ($html !== '') {
            $alternative = 'bbs1-alt-' . bin2hex(random_bytes(12));
            $body = "This is a multi-part message in MIME format.\r\n\r\n"
                . '--' . $alternative . "\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . self::base64_lines($text) . "\r\n"
                . '--' . $alternative . "\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . self::base64_lines($html) . "\r\n"
                . '--' . $alternative . "--";
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $alternative . '"';
        } else {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: base64';
            $body = self::base64_lines($text);
        }
        $attachment_bytes = 0;
        if ($attachments !== []) {
            $mixed = 'bbs1-mixed-' . bin2hex(random_bytes(12));
            $plain_headers = $headers;
            $body = "This is a multi-part message in MIME format.\r\n\r\n"
                . '--' . $mixed . "\r\n"
                . implode("\r\n", $plain_headers) . "\r\n\r\n"
                . $body . "\r\n";
            foreach ($attachments as $attachment) {
                $attachment_bytes += strlen($attachment['content']);
                $ascii_name = (string)preg_replace('/[^A-Za-z0-9._-]/', '_', $attachment['name']);
                if ($ascii_name === '') $ascii_name = 'attachment';
                $body .= '--' . $mixed . "\r\n"
                    . 'Content-Type: ' . $attachment['mime'] . "; name=\"" . $ascii_name . "\"\r\n"
                    . "Content-Transfer-Encoding: base64\r\n"
                    . 'Content-Disposition: attachment; filename="' . $ascii_name . '"; filename*=UTF-8\'\'' . rawurlencode($attachment['name']) . "\r\n\r\n"
                    . self::base64_lines($attachment['content']) . "\r\n";
            }
            $body .= '--' . $mixed . "--";
            $headers = ['Content-Type: multipart/mixed; boundary="' . $mixed . '"'];
        }
        return ['headers' => $headers, 'body' => $body, 'attachment_bytes' => $attachment_bytes];
    }

    private static function base64_lines(string $content): string
    {
        return rtrim(chunk_split(base64_encode($content), 76, "\r\n"), "\r\n");
    }

    private static function response_text(string $response): string
    {
        $text = trim((string)preg_replace('/\s+/', ' ', $response));
        return cut($text !== '' ? $text : '（无响应）', 320);
    }

    private static function command_label(string $command, int &$auth_step): string
    {
        if (str_contains($command, "\n")) return '邮件头部与正文（' . strlen($command) . ' 字节）';
        if ($auth_step > 0) {
            $auth_step--;
            return '（认证凭据已隐藏）';
        }
        if (strcasecmp(trim($command), 'AUTH LOGIN') === 0) $auth_step = 2;
        return cut($command, 200);
    }

    private static function smtp_read($fp): string
    {
        $response = '';
        while (is_resource($fp) && !feof($fp)) {
            $line = fgets($fp, 2048);
            if ($line === false) break;
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        return $response;
    }

    private static function smtp_write($fp, string $data): void
    {
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $chunk = fwrite($fp, substr($data, $written));
            if ($chunk === false || $chunk === 0) throw new \RuntimeException('写入邮件服务器失败');
            $written += $chunk;
        }
    }

    private static function smtp_cmd($fp, string $command, array $codes, string $stage, array &$trace, int &$auth_step): string
    {
        $prefix = $stage !== '' ? $stage . ' ' : '';
        $trace[] = $prefix . '>> ' . self::command_label($command, $auth_step);
        self::smtp_write($fp, $command . "\r\n");
        $response = self::smtp_read($fp);
        $trace[] = $prefix . '<< ' . self::response_text($response);
        $code = (int)substr($response, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new \RuntimeException(($stage !== '' ? $stage . '：' : '') . 'SMTP错误：' . trim($response));
        }
        return $response;
    }
}
