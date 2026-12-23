<?php

declare(strict_types=1);

namespace app\optional;

if (!defined('APP_ROOT')) exit;

final class Cache
{
    private const SETTINGS_TTL = 300;

    private static function available_impl(): bool
    {
        if (is_file(DATA_DIR . '/apcu.disabled')) return false;
        return self::supported();
    }

    public static function supported(): bool
    {
        return extension_loaded('apcu')
            && function_exists('apcu_fetch')
            && function_exists('apcu_store')
            && function_exists('apcu_delete')
            && (!function_exists('apcu_enabled') || (bool)@apcu_enabled());
    }

    public static function available(): bool
    {
        return self::available_impl();
    }

    public static function usage_summary(string $type): string
    {
        try {
            if ($type === 'opcache') {
                if (!function_exists('opcache_get_status')) return 'OPcache 统计不可用';
                $info = @opcache_get_status(false);
                if (!is_array($info)) return 'OPcache 统计不可用，请检查当前 PHP 环境配置';
                $memory = $info['memory_usage'] ?? [];
                $used = (float)($memory['used_memory'] ?? 0) + (float)($memory['wasted_memory'] ?? 0);
                $total = $used + (float)($memory['free_memory'] ?? 0);
                $stats = $info['opcache_statistics'] ?? [];
                $hits = (float)($stats['hits'] ?? 0);
                $misses = (float)($stats['misses'] ?? 0);
            } elseif ($type === 'apcu') {
                if (!self::supported() || !function_exists('apcu_cache_info') || !function_exists('apcu_sma_info')) return 'APCu 统计不可用';
                $info = @apcu_cache_info(true);
                $memory = @apcu_sma_info(true);
                if (!is_array($info) || !is_array($memory)) return 'APCu 统计不可用';
                $total = (float)($memory['num_seg'] ?? 0) * (float)($memory['seg_size'] ?? 0);
                $used = max(0, $total - (float)($memory['avail_mem'] ?? 0));
                $hits = (float)($info['num_hits'] ?? 0);
                $misses = (float)($info['num_misses'] ?? 0);
            } else {
                return '';
            }
            $memory_text = $total > 0
                ? '内存 ' . number_format($used / 1048576, 2) . ' / ' . number_format($total / 1048576, 2) . ' MB，使用率 ' . number_format($used / $total * 100, 1) . '%'
                : '内存统计不可用';
            $requests = $hits + $misses;
            $hit_text = $requests > 0 ? '命中率 ' . number_format($hits / $requests * 100, 1) . '%' : '命中率暂无数据';
            return $memory_text . ' · ' . $hit_text;
        } catch (\Throwable) {
            return '缓存统计暂不可用';
        }
    }

    private static function key(string $name): string
    {
        $config = db_config();
        $identity = [APP_ROOT, defined('APP_VERSION') ? APP_VERSION : '', (string)($config['driver'] ?? ''), (string)($config['database'] ?? ''), (string)($config['path'] ?? '')];
        return 'bbs1.' . substr(hash('sha256', implode("\0", $identity)), 0, 32) . '.' . $name;
    }

    private static function custom_key(string $namespace, string $name): string
    {
        $namespace = preg_replace('/[^a-zA-Z0-9_.-]/', '_', trim($namespace)) ?: 'custom';
        $name = preg_replace('/[^a-zA-Z0-9_.:-]/', '_', trim($name)) ?: 'value';
        return self::key('custom.' . $namespace . '.' . $name);
    }

    public static function get(string $namespace, string $name, mixed $default = null): mixed
    {
        if (!self::available_impl()) return $default;
        $success = false;
        $value = @apcu_fetch(self::custom_key($namespace, $name), $success);
        return $success ? $value : $default;
    }

    public static function set(string $namespace, string $name, mixed $value, int $ttl = 300): bool
    {
        if (!self::available_impl()) return false;
        return (bool)@apcu_store(self::custom_key($namespace, $name), $value, max(0, $ttl));
    }

    public static function delete(string $namespace, string $name): bool
    {
        if (!self::available_impl()) return false;
        return (bool)@apcu_delete(self::custom_key($namespace, $name));
    }

    public static function settings_read(): ?array
    {
        if (!self::available_impl()) return null;
        $success = false;
        $value = @apcu_fetch(self::key('settings'), $success);
        return $success && is_array($value) ? $value : null;
    }

    public static function settings_sync(array $values, ?array $current): void
    {
        if (!self::available_impl()) return;
        if ($current === null) {
            @apcu_delete(self::key('settings'));
            foreach (array_keys($values) as $name) @apcu_delete(self::key('json.' . (string)$name));
            return;
        }
        foreach ($values as $name => $value) $current[(string)$name] = (string)$value;
        @apcu_store(self::key('settings'), $current, self::SETTINGS_TTL);
        foreach (array_keys($values) as $name) @apcu_delete(self::key('json.' . (string)$name));
    }

    public static function settings_store(array $settings): void
    {
        if (self::available_impl()) @apcu_store(self::key('settings'), $settings, self::SETTINGS_TTL);
    }

    public static function settings_clear(): void
    {
        if (!self::available_impl()) return;
        @apcu_delete(self::key('settings'));
        foreach (['cache_forums', 'cache_groups', 'cache_plugins', 'plugin_assets_ondemand'] as $name) @apcu_delete(self::key('json.' . $name));
    }

    public static function set_enabled(bool $enabled): void
    {
        $marker = DATA_DIR . '/apcu.disabled';
        if ($enabled) {
            if (is_file($marker)) @unlink($marker);
            self::settings_clear();
            return;
        }
        self::settings_clear();
        if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
        @file_put_contents($marker, '', LOCK_EX);
    }

    public static function json_read(string $name, string $raw, bool $refresh = false): ?array
    {
        if (!self::available_impl()) return null;
        $key = self::key('json.' . $name);
        $signature = hash('sha256', $raw);
        if ($refresh) {
            @apcu_delete($key);
            return null;
        }
        $success = false;
        $entry = @apcu_fetch($key, $success);
        if ($success && is_array($entry) && ($entry['signature'] ?? '') === $signature && is_array($entry['value'] ?? null)) return $entry['value'];
        $value = json_decode($raw, true);
        if (!is_array($value)) return null;
        @apcu_store($key, ['signature' => $signature, 'value' => $value], self::SETTINGS_TTL);
        return $value;
    }

}
