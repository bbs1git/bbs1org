<?php

declare(strict_types=1);

namespace app\optional;

use RuntimeException;

if (!defined('APP_ROOT')) exit;

final class CoreResponse extends RuntimeException
{
    public string $kind;
    public mixed $payload;
    public int $status;
    public array $meta;

    public function __construct(string $kind, mixed $payload = null, int $status = 0, array $meta = [])
    {
        $this->kind = $kind;
        $this->payload = $payload;
        $this->status = $status;
        $this->meta = $meta;
        parent::__construct($kind === 'error' ? (string)$payload : $kind);
    }
}

final class Mcp
{
    public static function active(): bool
    {
        return !empty($GLOBALS['__mcp_capture_depth']);
    }

    public static function intercept(string $kind, mixed $payload = null, int $status = 0, array $meta = []): void
    {
        if (self::active()) throw new CoreResponse($kind, $payload, $status, $meta);
    }

    public static function fire(string $name, array $ctx, array $meta = []): void
    {
        try {
            \fire($name, $ctx);
        } catch (CoreResponse $e) {
            $e->meta += $meta;
            throw $e;
        }
    }

    public static function call(callable $fn, array $post = []): array
    {
        $savedPost = $_POST;
        $savedGet = $_GET;
        $savedCookie = $_COOKIE;
        $savedFiles = $_FILES;
        $savedHeaders = function_exists('headers_list') ? headers_list() : [];
        $savedCode = function_exists('http_response_code') ? http_response_code() : false;
        $savedServer = [];
        foreach (['REQUEST_METHOD', 'REQUEST_URI', 'QUERY_STRING', 'HTTP_X_REQUESTED_WITH'] as $key) {
            $savedServer[$key] = array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null;
        }
        $savedCacheSet = array_key_exists('__me_cache', $GLOBALS);
        $savedCache = $GLOBALS['__me_cache'] ?? null;
        $savedUidSet = array_key_exists('__request_uid', $GLOBALS);
        $savedUid = $GLOBALS['__request_uid'] ?? null;
        $savedHookStack = $GLOBALS['__hook_ctx_stack'] ?? null;
        $savedAjaxTipSet = array_key_exists('__ajax_tip', $GLOBALS);
        $savedAjaxTip = $GLOBALS['__ajax_tip'] ?? null;
        $savedPointTipSet = array_key_exists('__point_change_tip', $GLOBALS);
        $savedPointTip = $GLOBALS['__point_change_tip'] ?? null;
        $_POST = $post;
        $_GET = [];
        $_FILES = [];
        $_GET = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_URI'] = '/index.php';
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $GLOBALS['__mcp_capture_depth'] = (int)($GLOBALS['__mcp_capture_depth'] ?? 0) + 1;
        try {
            $value = $fn();
            return ['kind' => 'return', 'value' => $value, 'payload' => null, 'status' => 0, 'meta' => self::tipMeta($savedAjaxTip, $savedPointTip)];
        } catch (CoreResponse $e) {
            $e->meta += self::tipMeta($savedAjaxTip, $savedPointTip);
            return ['kind' => $e->kind, 'value' => null, 'payload' => $e->payload, 'status' => $e->status, 'meta' => $e->meta];
        } finally {
            $_POST = $savedPost;
            $_GET = $savedGet;
            $_COOKIE = $savedCookie;
            $_FILES = $savedFiles;
            if ($savedHookStack === null) unset($GLOBALS['__hook_ctx_stack']);
            else $GLOBALS['__hook_ctx_stack'] = $savedHookStack;
            if ($savedAjaxTipSet) $GLOBALS['__ajax_tip'] = $savedAjaxTip;
            else unset($GLOBALS['__ajax_tip']);
            if ($savedPointTipSet) $GLOBALS['__point_change_tip'] = $savedPointTip;
            else unset($GLOBALS['__point_change_tip']);
            if (function_exists('headers_list') && !headers_sent()) {
                $currentHeaders = headers_list();
                if ($currentHeaders !== $savedHeaders) {
                    header_remove();
                    foreach ($savedHeaders as $headerLine) header($headerLine, false);
                    if (is_int($savedCode) && $savedCode > 0) http_response_code($savedCode);
                }
            }
            foreach ($savedServer as $key => $value) {
                if ($value === null) unset($_SERVER[$key]);
                else $_SERVER[$key] = $value;
            }
            $GLOBALS['__mcp_capture_depth'] = max(0, (int)($GLOBALS['__mcp_capture_depth'] ?? 1) - 1);
            if ($savedCacheSet) $GLOBALS['__me_cache'] = $savedCache;
            else unset($GLOBALS['__me_cache']);
            if ($savedUidSet) $GLOBALS['__request_uid'] = $savedUid;
            else unset($GLOBALS['__request_uid']);
        }
    }

    private static function tipMeta(mixed $savedAjaxTip, mixed $savedPointTip): array
    {
        $meta = [];
        $tip = trim((string)($GLOBALS['__ajax_tip'] ?? ''));
        if ($tip !== '' && $tip !== (string)$savedAjaxTip) $meta['tip'] = $tip;
        $pointTip = trim((string)($GLOBALS['__point_change_tip'] ?? ''));
        if ($pointTip !== '' && $pointTip !== (string)$savedPointTip) $meta['point_tip'] = $pointTip;
        return $meta;
    }
}
