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

    private static function key(string $name): string
    {
        $config = db_config();
        $identity = [APP_ROOT, defined('APP_VERSION') ? APP_VERSION : '', (string)($config['driver'] ?? ''), (string)($config['database'] ?? ''), (string)($config['path'] ?? '')];
        return 'bbs1.' . substr(hash('sha256', implode("\0", $identity)), 0, 32) . '.' . $name;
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
