<?php

declare(strict_types=1);

namespace app\optional;

use RuntimeException;
use ReflectionFunction;
use Throwable;
use WeakMap;
use InvalidArgumentException;
use ZipArchive;

if (!defined('APP_ROOT')) exit;

const PLUGIN_MARKET_ENDPOINT = 'https://bbs1.org/index.php';
const PLUGIN_MARKET_CACHE_TTL = 900;
const PLUGIN_MARKET_CACHE_FILE = 'plugin-market-list-cache.json';
const PLUGIN_MARKET_PAGE_SIZE = 40;
const REMOTE_HTTP_DEFAULT_MAX_BYTES = 8388608;
const PLUGIN_UPLOAD_FILE = 'plugin_upload.data';
const PLUGIN_UPLOAD_MAX = 20971520;
const PLUGIN_BUNDLE_MAX_FILES = 4096;
const PLUGIN_BUNDLE_MAX_BYTES = 20971520;
const PLUGIN_BUNDLE_MAX_EXTRACTED_BYTES = 209715200;
const PLUGIN_SHARE_BUNDLE_TTL = 1800;

final class Plugin
{
    private static array $registry_cache = [];
    private static array $asset_required = [];
    private static ?array $asset_manifest_cache = null;
    private static ?array $plugins_cache = null;
    private static bool $asset_missing_retry = false;
    private static ?array $asset_ondemand_cache = null;

    private static function plugin_runtime_cache_rows_valid(array $rows): bool
    {
        $fields = array_fill_keys(['id', 'name', 'version', 'file', 'config', 'entries', 'hooks', 'links', 'routes', 'admin_tabs', 'assets', 'assets_mode', 'multifile', 'cron'], true);
        foreach ($rows as $row) {
            if (!is_array($row) || array_diff_key($row, $fields) || array_diff_key($fields, $row)) return false;
            $id = (string)$row['id'];
            $file = str_replace('\\', '/', ltrim((string)$row['file'], '/'));
            if (!is_string($row['name']) || !is_string($row['version']) || !is_bool($row['multifile'])) return false;
            if (!self::plugin_id_valid($id) || $id === 'plugin_market' || $file !== 'app/plugins/' . $id . '/plugin.php') return false;
            foreach (['config', 'entries', 'hooks', 'links', 'routes', 'admin_tabs', 'assets', 'cron'] as $field) {
                if (!is_array($row[$field])) return false;
            }
        }
        return true;
    }

    public static function plugin_runtime_cache_rows(bool $refresh = false): array
    {
        $raw = setting('cache_plugins');
        $rows = Cache::json_read('cache_plugins', $raw, $refresh) ?? ($refresh ? null : json_decode($raw, true));
        if (is_array($rows) && self::plugin_runtime_cache_rows_valid($rows)) return $rows;
        $rows = [];
        foreach (q("SELECT id,name,version,file,manifest_json,config_json,entries_json FROM app_plugins WHERE enabled=1 ORDER BY id")->fetchAll() as $row) {
            $id = (string)($row['id'] ?? '');
            $file = str_replace('\\', '/', ltrim((string)($row['file'] ?? ''), '/'));
            $manifest = plugin_json_decode($row['manifest_json'] ?? '', null);
            if (!self::plugin_id_valid($id) || $id === 'plugin_market' || $file !== 'app/plugins/' . $id . '/plugin.php' || $manifest === null) continue;
            $rows[] = [
                'id' => $id,
                'name' => (string)($row['name'] ?? ''),
                'version' => (string)($row['version'] ?? ''),
                'file' => $file,
                'config' => plugin_json_decode($row['config_json'] ?? '') ?? [],
                'entries' => plugin_json_decode($row['entries_json'] ?? '') ?? [],
                'hooks' => is_array($manifest['hooks'] ?? null) ? $manifest['hooks'] : [],
                'links' => is_array($manifest['links'] ?? null) ? $manifest['links'] : [],
                'routes' => is_array($manifest['routes'] ?? null) ? $manifest['routes'] : [],
                'admin_tabs' => is_array($manifest['admin_tabs'] ?? null) ? $manifest['admin_tabs'] : [],
                'assets' => is_array($manifest['assets'] ?? null) ? $manifest['assets'] : [],
                'assets_mode' => self::plugin_assets_mode_normalize($manifest['assets_mode'] ?? ''),
                'multifile' => self::plugin_is_multifile($id),
                'cron' => is_array($manifest['cron'] ?? null) ? $manifest['cron'] : [],
            ];
        }
        save_settings_values(['cache_plugins' => plugin_json_encode($rows)]);
        return $rows;
    }

    public static function plugin_update_row(string $id, array $values, bool $touch_updated_at = true): void
    {
        if (!self::plugin_id_valid($id)) throw new InvalidArgumentException('插件 ID 无效');
        $allowed = array_flip(['name', 'version', 'file', 'code_hash', 'manifest_json', 'config_json', 'entries_json', 'enabled', 'status', 'disabled_reason', 'installed_at']);
        if (array_diff_key($values, $allowed)) throw new InvalidArgumentException('插件字段无效');
        foreach (['manifest_json', 'config_json', 'entries_json'] as $field) {
            if (array_key_exists($field, $values)) $values[$field] = plugin_json_encode(plugin_json_decode($values[$field]) ?? []);
        }
        if (!$values) return;
        if ($touch_updated_at) $values['updated_at'] = now();
        $fields = array_keys($values);
        q('UPDATE app_plugins SET ' . implode('=?,', $fields) . '=? WHERE id=?', array_merge(array_values($values), [$id]));
    }

    private static function plugin_registry_row(array $row): ?array
    {
        $id = (string)($row['id'] ?? '');
        $file = str_replace('\\', '/', ltrim((string)($row['file'] ?? ''), '/'));
        $manifest = plugin_json_decode($row['manifest_json'] ?? '', null);
        if (!self::plugin_id_valid($id) || $file !== 'app/plugins/' . $id . '/plugin.php' || $manifest === null) return null;
        return array_merge($manifest, [
            'id' => $id,
            'name' => (string)$row['name'],
            'version' => (string)$row['version'],
            'enabled' => (int)$row['enabled'] === 1,
            'disabled_reason' => (string)($row['disabled_reason'] ?? ''),
            'updated_at' => (int)($row['updated_at'] ?? 0),
            'file' => APP_ROOT . '/' . $file,
            'config' => plugin_json_decode($row['config_json'] ?? '') ?? [],
            'entries' => plugin_json_decode($row['entries_json'] ?? '') ?? [],
        ]);
    }

    public static function plugin_id_valid(string $id): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $id) === 1;
    }

    public static function plugin_is_multifile(string $id): bool
    {
        if (!self::plugin_id_valid($id)) return false;
        return is_file(self::plugin_directory_path($id) . '/plugin.php') && self::plugin_directory_has_extra_files($id);
    }

    public static function plugin_load(array $plugin): void
    {
        $file = (string)($plugin['file'] ?? '');
        if ($file === '' || array_key_exists($file, $GLOBALS['__plugin_raw'] ?? []) || !is_file($file)) return;
        $GLOBALS['__plugin_raw'][$file] = include $file;
    }

    public static function plugin_callback_exists(mixed $callback): bool
    {
        return is_string($callback) && $callback !== '' && function_exists($callback);
    }

    public static function plugin_call(array $plugin, callable $callback): mixed
    {
        try {
            self::plugin_load($plugin);
            return $callback();
        } catch (Throwable $e) {
            if (class_exists(CoreResponse::class, false) && $e instanceof CoreResponse) throw $e;
            self::plugin_disable_after_exception((string)($plugin['id'] ?? ''), $e);
            throw $e;
        }
    }

    public static function plugins(bool $refresh = false): array
    {
        if (!$refresh && self::$plugins_cache !== null) return self::$plugins_cache;
        $plugins = [];
        foreach (self::plugin_runtime_cache_rows($refresh) as $plugin) {
            $id = (string)$plugin['id'];
            $plugin['file'] = APP_ROOT . '/' . (string)$plugin['file'];
            $plugin['enabled'] = true;
            $plugins[$id] = $plugin;
        }
        plugin_runtime_cache_reset();
        return self::$plugins_cache = $plugins;
    }

    public static function plugin_enabled(array $plugin): bool
    {
        return !empty($plugin['enabled']);
    }

    public static function plugin_entry_definitions(): array
    {
        return [
            'feature_links' => ['hook' => 'sidebar.feature_links', 'label' => '快捷功能', 'links' => true],
            'sidebar_cards' => ['hook' => 'sidebar.stack', 'label' => '边栏卡片'],
            'home_tabs' => ['hook' => 'topic.index_tabs', 'label' => '首页Tab', 'links' => true],
            'profile_tabs' => ['hook' => 'user.profile_tabs', 'label' => '个人主页Tab', 'links' => true],
            'profile_settings_tabs' => ['hook' => 'profile.settings_tabs', 'label' => '个人设置Tab', 'links' => true],
            'profile_card' => ['hook' => 'user.menu_links', 'label' => '个人卡片', 'links' => true],
            'topic_actions' => ['hook' => 'topic.actions', 'label' => '主题操作'],
            'admin_tabs' => ['hook' => 'admin.tabs', 'label' => '后台Tab', 'links' => true],
            'top_menu' => ['hook' => 'top.menu_links', 'label' => '顶部菜单', 'links' => true],
            'top_actions' => ['hook' => 'top.bar.actions', 'label' => '顶部栏入口'],
        ];
    }

    public static function plugin_entry_hook_name(string $entry): string
    {
        return (string)(self::plugin_entry_definitions()[$entry]['hook'] ?? '');
    }

    public static function plugin_uses_entry(array $plugin, string $entry): bool
    {
        $hook = self::plugin_entry_hook_name($entry);
        return $hook !== '' && (isset($plugin['hooks'][$hook]) || !empty($plugin['links'][$entry]));
    }

    public static function plugin_entry_links(array $plugin, string $entry): array
    {
        $definition = self::plugin_entry_definitions()[$entry] ?? null;
        if (empty($definition['links'])) return [];
        $links = $plugin['links'][$entry] ?? null;
        return is_array($links) ? array_values($links) : [];
    }

    public static function plugin_entry_is_tab(string $entry): bool
    {
        return in_array($entry, ['admin_tabs', 'home_tabs', 'profile_tabs', 'profile_settings_tabs'], true);
    }

    public static function plugin_entry_enabled(array $plugin, string $entry): bool
    {
        if (!self::plugin_uses_entry($plugin, $entry)) return false;
        return !array_key_exists($entry, (array)($plugin['entries'] ?? [])) || !empty($plugin['entries'][$entry]);
    }

    public static function plugin_entry_links_apply(mixed $value, array $plugin, string $entry, array $ctx): array
    {
        $items = self::plugin_entry_links($plugin, $entry);
        $out = is_array($value) ? $value : [];
        if (!$items) return $out;
        $tab = self::plugin_entry_is_tab($entry);
        foreach ($items as $item) {
            if (!self::plugin_entry_link_visible($item, $plugin, $ctx)) continue;
            $text = (string)($item['text'] ?? '');
            $text_config = (string)($item['text_config'] ?? '');
            if ($text_config !== '') {
                $values = is_array($plugin['config'] ?? null) ? $plugin['config'] : [];
                $value = $values[$text_config] ?? null;
                $value = is_scalar($value) ? trim(cut(strip_tags((string)$value), 60)) : '';
                if ($value !== '') $text = $value;
            }
            if ($text === '') continue;
            $url = (string)($item['url'] ?? '');
            if ($url === '' && (string)($item['route'] ?? '') !== '') {
                $params = (array)($item['params'] ?? []);
                if ($params) {
                    $params = self::plugin_link_params_resolve($params, $ctx);
                    if ($params === null) continue;
                }
                $url = route_url((string)$item['route'], $params);
            }
            if ($url === '') continue;
            if ($tab) {
                $key = (string)($item['key'] ?? '');
                if ($key === '') continue;
                $tab_item = ['label' => h($text), 'href' => $url];
                $before = (string)($item['before'] ?? '');
                $after = (string)($item['after'] ?? '');
                if ($before !== '' && array_key_exists($before, $out)) {
                    $next = [];
                    foreach ($out as $k => $v) {
                        if ($k === $before) $next[$key] = $tab_item;
                        $next[$k] = $v;
                    }
                    $out = $next;
                } elseif ($after !== '' && array_key_exists($after, $out)) {
                    $next = [];
                    foreach ($out as $k => $v) {
                        $next[$k] = $v;
                        if ($k === $after) $next[$key] = $tab_item;
                    }
                    $out = $next;
                } else {
                    $out[$key] = $tab_item;
                }
                continue;
            }
            $row = ['text' => $text, 'url' => $url];
            if (!empty($item['icon'])) $row['icon'] = (string)$item['icon'];
            if (!empty($item['icon_html'])) $row['icon_html'] = (string)$item['icon_html'];
            if (!empty($item['badge'])) $row['badge'] = (string)$item['badge'];
            if (!empty($item['badge_dot'])) $row['badge_dot'] = true;
            $out[] = $row;
        }
        return $out;
    }

    private static function plugin_entry_link_visible(array $item, array $plugin, array $ctx): bool
    {
        $when = is_array($item['when'] ?? null) ? $item['when'] : [];
        if (!empty($when['login']) && !uid()) return false;
        if (array_key_exists('admin', $when) && (bool)can_access_admin() !== (bool)$when['admin']) return false;
        if (!empty($when['self']) && empty($ctx['self'])) return false;
        if (!self::plugin_entry_rules_pass($when['config'] ?? null, (array)($plugin['config'] ?? []))) return false;
        if (!self::plugin_entry_rules_pass($when['ctx'] ?? null, $ctx)) return false;
        return true;
    }

    private static function plugin_entry_rules_pass(mixed $raw, array $values): bool
    {
        if ($raw === null) return true;
        $rules = is_array($raw) && array_is_list($raw) ? $raw : [$raw];
        foreach ($rules as $rule) {
            if (!is_array($rule)) continue;
            $key = (string)($rule['key'] ?? '');
            if ($key === '') continue;
            $value = self::plugin_rule_value($values, $key);
            if ($value === null && !array_key_exists($key, $values)) $value = $rule['default'] ?? null;
            if (array_key_exists('equals', $rule)) {
                $equals = $rule['equals'];
                $matched = is_bool($equals) ? (bool)$value === $equals : is_scalar($value) && (string)$value === (string)$equals;
                if (!$matched) return false;
            } elseif (empty($value)) return false;
        }
        return true;
    }

    private static function plugin_rule_value(array $values, string $key): mixed
    {
        if (array_key_exists($key, $values)) return $values[$key];
        if (!str_contains($key, '.')) return null;
        $value = $values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) return null;
            $value = $value[$part];
        }
        return $value;
    }

    private static function plugin_link_params_resolve(array $params, array $ctx): ?array
    {
        $out = [];
        foreach ($params as $key => $value) {
            if (is_string($value) && preg_match('/^\{([a-z0-9_]{1,32}(?:\.[a-z0-9_]{1,32})?)\}$/', $value, $m)) {
                $resolved = self::plugin_link_ctx_value($m[1], $ctx);
                if ($resolved === null || $resolved === '') return null;
                $out[$key] = $resolved;
                continue;
            }
            $out[$key] = $value;
        }
        return $out;
    }

    private static function plugin_link_ctx_value(string $path, array $ctx): int|string|null
    {
        if ($path === 'uid') return uid() ?: null;
        if (str_starts_with($path, 'user.')) {
            $user = is_array($ctx['user'] ?? null) ? $ctx['user'] : [];
            $value = $user[substr($path, 5)] ?? null;
            return is_scalar($value) ? $value : null;
        }
        $value = $ctx[$path] ?? null;
        if (is_bool($value)) return $value ? 1 : 0;
        return is_scalar($value) ? $value : null;
    }

    public static function hook_ctx_prepare(string $name, array $ctx, array $stack = []): array
    {
        $parent = $stack[$name] ?? null;
        if (!is_array($parent)) {
            $from = $name === 'topic.index_data.loaded' ? 'topic.index_data.load' : ($name === 'topic.replies_data.loaded' ? 'topic.replies_data.load' : '');
            if ($from !== '') $parent = $stack[$from] ?? null;
        }
        if (is_array($parent)) $ctx += $parent;
        $kind = str_starts_with($name, 'topic.') ? 'topic' : (str_starts_with($name, 'reply.') ? 'reply' : '');
        if ($kind === '') return $ctx;
        $row = is_array($ctx['row'] ?? null) ? $ctx['row'] : [];
        $topic = is_array($ctx['topic'] ?? null) ? $ctx['topic'] : [];
        if ((int)($ctx['topic_id'] ?? 0) <= 0) {
            $topic_id = $kind === 'topic' ? (int)($row['id'] ?? 0) : (int)($row['topic_id'] ?? 0);
            if ($topic_id <= 0) $topic_id = (int)($topic['id'] ?? 0);
            if ($topic_id > 0) $ctx['topic_id'] = $topic_id;
        }
        if ((int)($ctx['forum_id'] ?? 0) <= 0) {
            $forum_id = (int)($row['forum_id'] ?? 0);
            if ($forum_id <= 0) $forum_id = (int)($topic['forum_id'] ?? 0);
            if ($forum_id > 0) $ctx['forum_id'] = $forum_id;
        }
        return $ctx;
    }

    public static function hook_rows_snapshot(mixed $value): array
    {
        if (!is_array($value) || !is_array($value['rows'] ?? null)) return [];
        $snapshot = [];
        foreach ($value['rows'] as $row) {
            $id = is_array($row) ? (int)($row['id'] ?? 0) : 0;
            if ($id <= 0) continue;
            $snapshot[$id] = array_intersect_key($row, ['id' => true, 'topic_id' => true, 'forum_id' => true]);
        }
        return $snapshot;
    }

    public static function hook_rows_restore(mixed $value, array $snapshot): mixed
    {
        if (!$snapshot || !is_array($value) || !is_array($value['rows'] ?? null)) return $value;
        foreach ($value['rows'] as $i => $row) {
            $id = is_array($row) ? (int)($row['id'] ?? 0) : 0;
            if ($id <= 0 || !isset($snapshot[$id])) continue;
            if (array_diff_key($snapshot[$id], $row)) $value['rows'][$i] = $row + $snapshot[$id];
        }
        return $value;
    }

    public static function plugin_registry(?string $id = null, bool $refresh = false): array
    {
        if ($id !== null && !self::plugin_id_valid($id)) return [];
        if ($refresh) self::$registry_cache = [];
        $key = $id === null ? '*' : $id;
        if (isset(self::$registry_cache[$key])) return self::$registry_cache[$key];
        if ($id !== null && isset(self::$registry_cache['*'])) {
            return isset(self::$registry_cache['*'][$id]) ? [$id => self::$registry_cache['*'][$id]] : [];
        }
        $plugins = [];
        $sql = "SELECT id,name,version,file,manifest_json,config_json,entries_json,enabled,disabled_reason,updated_at FROM app_plugins";
        $rows = q($sql . ($id === null ? ' ORDER BY id' : ' WHERE id=?'), $id === null ? [] : [$id])->fetchAll();
        foreach ($rows as $row) {
            if ((string)$row['id'] === 'plugin_market') continue;
            $plugin = self::plugin_registry_row($row);
            if ($plugin) $plugins[(string)$plugin['id']] = $plugin;
        }
        self::$registry_cache[$key] = $plugins;
        return $plugins;
    }

    public static function plugin_registry_flush(): void
    {
        self::$registry_cache = [];
    }

    public static function plugin_market_url(string $action): string
    {
        return append_url_query(PLUGIN_MARKET_ENDPOINT, ['a' => $action]);
    }

    public static function remote_http_request(string $url, int $timeout = 8, array $headers = [], ?array $post_fields = null, array $options = []): array
    {
        $options['timeout'] = max(1, $timeout);
        if ($headers) $options['headers'] = array_merge((array)($options['headers'] ?? []), $headers);
        $has_body = $post_fields !== null || array_key_exists('raw_body', $options) || array_key_exists('body', $options) || array_key_exists('form', $options) || array_key_exists('json', $options);
        if ($post_fields !== null && !array_key_exists('form', $options) && !array_key_exists('json', $options) && !array_key_exists('body', $options) && !array_key_exists('raw_body', $options)) {
            $options['form'] = $post_fields;
        }
        $method = strtoupper(trim((string)($options['method'] ?? ($has_body ? 'POST' : 'GET'))));
        unset($options['method']);
        return Http::request($method, $url, $options);
    }

    private static function plugin_market_view(string $view): string
    {
        return $view === 'beta' ? 'beta' : 'certified';
    }

    private static function plugin_market_view_param(string $market_view): ?string
    {
        return $market_view !== 'certified' ? $market_view : null;
    }

    private static function plugin_market_topic_url(string $plugin_id, int $topic_id, string $market_view): string
    {
        $market = self::plugin_market_cache_read(false, self::plugin_market_view($market_view))
            ?? self::plugin_market_cache_read(false, self::plugin_market_view($market_view) === 'beta' ? 'certified' : 'beta');
        $item = is_array($market) ? ($market['plugins'][$plugin_id] ?? null) : null;
        if (!is_array($item)) return '';
        if ($topic_id > 0 && (int)($item['topic_id'] ?? 0) > 0 && (int)$item['topic_id'] !== $topic_id) return '';
        $url = (string)($item['url'] ?? '');
        if ($url === '') return '';
        $site = parse_url(PLUGIN_MARKET_ENDPOINT);
        $target = parse_url($url);
        if (!is_array($site) || !is_array($target)) return '';
        $host = strtolower((string)($site['host'] ?? ''));
        $target_host = strtolower((string)($target['host'] ?? ''));
        if ($host === '' || ($target_host !== $host && !str_ends_with($target_host, '.' . $host))) return '';
        return $url;
    }

    private static function plugin_market_cache_file(string $market_view = 'certified'): string
    {
        return DATA_DIR . '/' . PLUGIN_MARKET_CACHE_FILE . ($market_view === 'beta' ? '-beta' : '');
    }

    private static function plugin_market_cache_read(bool $fresh, string $market_view = 'certified'): ?array
    {
        $file = self::plugin_market_cache_file($market_view);
        if (!is_file($file)) return null;
        $data = json_decode((string)@file_get_contents($file), true);
        if (!is_array($data) || !is_array($data['plugins'] ?? null) || !$data['plugins']) return null;
        $fetched_at = (int)($data['fetched_at'] ?? 0);
        if ($fetched_at < 1) return null;
        if ($fresh && now() - $fetched_at >= PLUGIN_MARKET_CACHE_TTL) return null;
        return $data;
    }

    private static function plugin_market_cache_write(array $data, string $market_view = 'certified'): void
    {
        $data['fetched_at'] = now();
        @file_put_contents(self::plugin_market_cache_file($market_view), json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX);
    }

    public static function plugin_market_fetch(bool $need_code = false, bool $force = false, string $plugin_id = '', int $topic_id = 0, string $market_view = 'certified', string $authorization_code = ''): array
    {
        $market_view = self::plugin_market_view($market_view);
        if (!$need_code && !$force) {
            $cached = self::plugin_market_cache_read(true, $market_view);
            if ($cached !== null) return $cached;
        }
        $feed_url = append_url_query(self::plugin_market_url('plugin_market_feed'), ['mode' => $need_code ? 'install' : 'list', 'market_view' => $market_view === 'beta' ? 'beta' : null]);
        if ($need_code) {
            if (!self::plugin_id_valid($plugin_id) || $topic_id < 1) return ['ok' => 0, 'message' => '插件市场参数无效', 'plugins' => []];
            $feed_url = append_url_query($feed_url, ['id' => $plugin_id, 'topic_id' => $topic_id, 'authorization_code' => trim($authorization_code) !== '' ? trim($authorization_code) : null]);
        }
        $response = self::remote_http_request($feed_url, $need_code ? 30 : 5, ['Accept: application/json']);
        if (!$response['ok']) {
            if (!$need_code) {
                $stale = self::plugin_market_cache_read(false, $market_view);
                if ($stale !== null) return $stale;
            }
            return ['ok' => 0, 'message' => '无法连接插件市场' . ((string)$response['error'] !== '' ? '：' . (string)$response['error'] : ''), 'plugins' => []];
        }
        $data = json_decode((string)$response['body'], true);
        if (!is_array($data)) return ['ok' => 0, 'message' => '插件市场返回格式错误', 'plugins' => []];
        $plugins = [];
        foreach ((array)($data['plugins'] ?? []) as $item) {
            if (!is_array($item)) continue;
            $id = (string)($item['id'] ?? '');
            $code = (string)($item['code'] ?? '');
            $price_points = max(0, (int)($item['price_points'] ?? 0));
            $online_install = !array_key_exists('online_install', $item) ? $price_points === 0 : !empty($item['online_install']);
            $item_market_view = self::plugin_market_view((string)($item['market_status'] ?? 'certified'));
            if (!self::plugin_id_valid($id) || $id === 'plugin_market' || ($need_code && $online_install && trim($code) === '')) continue;
            $plugins[$id] = [
                'id' => $id,
                'title' => (string)($item['title'] ?? ''),
                'name' => (string)($item['name'] ?? $id),
                'version' => (string)($item['version'] ?? ''),
                'assets_mode' => self::plugin_assets_mode_normalize($item['assets_mode'] ?? ''),
                'description' => (string)($item['description'] ?? ''),
                'author' => (string)($item['author'] ?? ''),
                'creator' => (string)($item['creator'] ?? ($item['username'] ?? ($item['author'] ?? ''))),
                'creator_id' => (int)($item['creator_id'] ?? 0),
                'topic_id' => (int)($item['topic_id'] ?? 0),
                'price_points' => $price_points,
                'online_install' => $online_install,
                'market_status' => $item_market_view,
                'required' => $item_market_view === 'certified' && !empty($item['required']),
                'updated_at' => (int)($item['updated_at'] ?? 0),
                'sha256' => (string)($item['sha256'] ?? hash('sha256', $code)),
                'url' => clean_site_base_url((string)($item['url'] ?? '')),
            ];
            if ($need_code && $online_install) {
                $plugins[$id]['code'] = $code;
                $pack = self::plugin_market_resource_pack($item['resource_pack'] ?? null);
                if ($pack !== null) $plugins[$id]['resource_pack'] = $pack;
            }
        }
        $result = ['ok' => (int)($data['ok'] ?? 1), 'message' => (string)($data['message'] ?? ''), 'plugins' => $plugins];
        if (!$need_code && (int)$result['ok'] === 1 && $plugins) {
            $result['fetched_at'] = now();
            self::plugin_market_cache_write($result, $market_view);
            return $result;
        }
        if (!$need_code) {
            $stale = self::plugin_market_cache_read(false, $market_view);
            if ($stale !== null) return $stale;
        }
        return $result;
    }

    private static function plugin_market_resource_pack(mixed $pack): ?array
    {
        if (!is_array($pack)) return null;
        $url = trim((string)($pack['url'] ?? ''));
        if ($url === '' || strlen($url) > 2048 || preg_match('#^https?://#i', $url) !== 1) return null;
        $site = parse_url(PLUGIN_MARKET_ENDPOINT);
        $target = parse_url($url);
        if (!is_array($site) || !is_array($target)) return null;
        $host = strtolower((string)($site['host'] ?? ''));
        $target_host = strtolower((string)($target['host'] ?? ''));
        $bare_host = static fn(string $value): string => str_starts_with($value, 'www.') ? substr($value, 4) : $value;
        $host = $bare_host($host);
        $target_host = $bare_host($target_host);
        if ($host === '' || ($target_host !== $host && !str_ends_with($target_host, '.' . $host))) return null;
        $sha256 = strtolower(trim((string)($pack['sha256'] ?? '')));
        if ($sha256 !== '' && preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1) return null;
        return ['url' => $url, 'size' => max(0, (int)($pack['size'] ?? 0)), 'sha256' => $sha256];
    }

    private static function plugin_manifest_code_id(string $code): string
    {
        $tokens = token_get_all($code);
        $return_arrays = [];
        $brace_depth = 0;
        $count = count($tokens);
        $next_code_token = static function (int $offset) use ($tokens, $count): int {
            for ($i = $offset; $i < $count; $i++) {
                if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) return $i;
            }
            return -1;
        };
        $literal_value = static function ($token): ?string {
            if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING || strlen($token[1]) < 2) return null;
            $quote = $token[1][0];
            if ($quote !== "'" && $quote !== '"') return null;
            $value = substr($token[1], 1, -1);
            return $quote === "'" ? (string)preg_replace('/\\\\([\\\\\'])/', '$1', $value) : stripcslashes($value);
        };
        $constants = [];
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $brace_depth++;
                continue;
            }
            if ($token === '}') {
                $brace_depth = max(0, $brace_depth - 1);
                continue;
            }
            if ($brace_depth === 0 && is_array($token) && $token[0] === T_CONST) {
                for ($j = $i + 1; $j < $count && $tokens[$j] !== ';'; $j++) {
                    if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) continue;
                    $equal = $next_code_token($j + 1);
                    $value = $equal >= 0 && $tokens[$equal] === '=' ? $next_code_token($equal + 1) : -1;
                    if ($value >= 0 && ($decoded = $literal_value($tokens[$value])) !== null) $constants[$tokens[$j][1]] = $decoded;
                }
                continue;
            }
            if ($brace_depth === 0 && is_array($token) && $token[0] === T_STRING && strcasecmp($token[1], 'define') === 0) {
                $open = $next_code_token($i + 1);
                $name_at = $open >= 0 && $tokens[$open] === '(' ? $next_code_token($open + 1) : -1;
                $comma = $name_at >= 0 ? $next_code_token($name_at + 1) : -1;
                $value = $comma >= 0 && $tokens[$comma] === ',' ? $next_code_token($comma + 1) : -1;
                $name = $name_at >= 0 ? $literal_value($tokens[$name_at]) : null;
                $decoded = $value >= 0 ? $literal_value($tokens[$value]) : null;
                if ($name !== null && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1 && $decoded !== null) $constants[$name] = $decoded;
            }
            if ($brace_depth !== 0 || !is_array($token) || $token[0] !== T_RETURN) continue;
            $start = $next_code_token($i + 1);
            if ($start < 0) continue;
            if ($tokens[$start] === '[') {
                $return_arrays[] = $start;
                continue;
            }
            if (is_array($tokens[$start]) && $tokens[$start][0] === T_ARRAY) {
                $open = $next_code_token($start + 1);
                if ($open >= 0 && $tokens[$open] === '(') $return_arrays[] = $open;
            }
        }
        foreach (array_reverse($return_arrays) as $start) {
            $depth = 1;
            for ($i = $start + 1; $i < $count && $depth > 0; $i++) {
                $token = $tokens[$i];
                if (in_array($token, ['[', '(', '{'], true) || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                    continue;
                }
                if (in_array($token, [']', ')', '}'], true)) {
                    $depth--;
                    continue;
                }
                if ($depth !== 1 || $literal_value($token) !== 'id') continue;
                $arrow = $next_code_token($i + 1);
                $value = $arrow >= 0 && is_array($tokens[$arrow]) && $tokens[$arrow][0] === T_DOUBLE_ARROW ? $next_code_token($arrow + 1) : -1;
                if ($value < 0) return '';
                $id = $literal_value($tokens[$value]);
                if ($id === null && is_array($tokens[$value]) && $tokens[$value][0] === T_STRING) $id = $constants[$tokens[$value][1]] ?? null;
                return is_string($id) && preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $id) === 1 ? $id : '';
            }
        }
        return '';
    }

    private static function plugin_manifest_code_asset_types(string $code): ?array
    {
        $tokens = token_get_all($code);
        $count = count($tokens);
        $next_code_token = static function (int $offset) use ($tokens, $count): int {
            for ($i = $offset; $i < $count; $i++) {
                if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) return $i;
            }
            return -1;
        };
        $literal_value = static function ($token): ?string {
            if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING || strlen($token[1]) < 2) return null;
            $quote = $token[1][0];
            if ($quote !== "'" && $quote !== '"') return null;
            $value = substr($token[1], 1, -1);
            return $quote === "'" ? (string)preg_replace('/\\\\([\\\\\'])/', '$1', $value) : stripcslashes($value);
        };
        $return_arrays = [];
        $brace_depth = 0;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $brace_depth++;
                continue;
            }
            if ($token === '}') {
                $brace_depth = max(0, $brace_depth - 1);
                continue;
            }
            if ($brace_depth !== 0 || !is_array($token) || $token[0] !== T_RETURN) continue;
            $start = $next_code_token($i + 1);
            if ($start < 0) continue;
            if ($tokens[$start] === '[') {
                $return_arrays[] = $start;
                continue;
            }
            if (is_array($tokens[$start]) && $tokens[$start][0] === T_ARRAY) {
                $open = $next_code_token($start + 1);
                if ($open >= 0 && $tokens[$open] === '(') $return_arrays[] = $open;
            }
        }
        foreach (array_reverse($return_arrays) as $start) {
            $depth = 1;
            $is_manifest = false;
            $assets_found = false;
            $assets_known = true;
            $types = [];
            for ($i = $start + 1; $i < $count && $depth > 0; $i++) {
                $token = $tokens[$i];
                if (in_array($token, ['[', '(', '{'], true) || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                    continue;
                }
                if (in_array($token, [']', ')', '}'], true)) {
                    $depth--;
                    continue;
                }
                if ($depth !== 1 || ($key = $literal_value($token)) === null) continue;
                $arrow = $next_code_token($i + 1);
                if ($arrow < 0 || !is_array($tokens[$arrow]) || $tokens[$arrow][0] !== T_DOUBLE_ARROW) continue;
                if ($key === 'id') $is_manifest = true;
                if ($key !== 'assets') continue;
                $assets_found = true;
                $assets_known = false;
                $types = [];
                $value = $next_code_token($arrow + 1);
                if ($value < 0) continue;
                if ($tokens[$value] === '[') {
                    $open = $value;
                } elseif (is_array($tokens[$value]) && $tokens[$value][0] === T_ARRAY) {
                    $open = $next_code_token($value + 1);
                    if ($open < 0 || $tokens[$open] !== '(') continue;
                } else {
                    continue;
                }
                $assets_known = true;
                $inner_depth = 1;
                for ($j = $open + 1; $j < $count && $inner_depth > 0; $j++) {
                    $item = $tokens[$j];
                    if (in_array($item, ['[', '(', '{'], true) || (is_array($item) && in_array($item[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                        $inner_depth++;
                        continue;
                    }
                    if (in_array($item, [']', ')', '}'], true)) {
                        $inner_depth--;
                        continue;
                    }
                    if ($inner_depth !== 1) continue;
                    if (is_array($item) && $item[0] === T_ELLIPSIS) {
                        $assets_known = false;
                        break;
                    }
                    $type = $literal_value($item);
                    if ($type === null || ($type !== 'css' && $type !== 'js')) continue;
                    $type_arrow = $next_code_token($j + 1);
                    if ($type_arrow >= 0 && is_array($tokens[$type_arrow]) && $tokens[$type_arrow][0] === T_DOUBLE_ARROW) $types[$type] = true;
                }
            }
            if (!$is_manifest) continue;
            if (!$assets_found) return [];
            return $assets_known ? $types : null;
        }
        return null;
    }

    private static function plugin_manifest_code_parse(string $code, string $file, ?string &$error = null): ?array
    {
        $error = '插件定义必须是静态返回的数组';
        try {
            $tokens = token_get_all($code, TOKEN_PARSE);
        } catch (Throwable $e) {
            $error = '插件语法错误：' . $e->getMessage();
            return null;
        }
        $count = count($tokens);
        $next_code_token = static function (int $offset) use ($tokens, $count): int {
            for ($i = $offset; $i < $count; $i++) {
                if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) return $i;
            }
            return -1;
        };
        $literal_string = static function ($token): ?string {
            if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING || strlen($token[1]) < 2) return null;
            $quote = $token[1][0];
            if ($quote !== "'" && $quote !== '"') return null;
            $value = substr($token[1], 1, -1);
            return $quote === "'" ? (string)preg_replace('/\\\\([\\\\\'])/', '$1', $value) : stripcslashes($value);
        };
        $literal_number = static function (string $literal): int|float {
            $literal = str_replace('_', '', $literal);
            if (preg_match('/^0[xX][0-9a-fA-F]+$/D', $literal) === 1) return (int)hexdec(substr($literal, 2));
            if (preg_match('/^0[bB][01]+$/D', $literal) === 1) return (int)bindec(substr($literal, 2));
            if (preg_match('/^0[oO][0-7]+$/D', $literal) === 1) return (int)octdec(substr($literal, 2));
            if (preg_match('/^0[0-7]+$/D', $literal) === 1) return (int)octdec($literal);
            if (str_contains($literal, '.') || stripos($literal, 'e') !== false) return (float)$literal;
            return (int)$literal;
        };
        $decode_constant = static function ($token) use ($literal_string, $literal_number) {
            if (!is_array($token)) return null;
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING) return $literal_string($token);
            if ($token[0] === T_LNUMBER) return $literal_number($token[1]);
            if ($token[0] === T_DNUMBER) return (float)str_replace('_', '', $token[1]);
            if ($token[0] === T_STRING) {
                $lower = strtolower($token[1]);
                if ($lower === 'true') return true;
                if ($lower === 'false') return false;
                if ($lower === 'null') return null;
            }
            return null;
        };
        $brace_depth = 0;
        $constants = [];
        $return_arrays = [];
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $brace_depth++;
                continue;
            }
            if ($token === '}') {
                $brace_depth = max(0, $brace_depth - 1);
                continue;
            }
            if ($brace_depth !== 0) continue;
            if (is_array($token) && $token[0] === T_CONST) {
                for ($j = $i + 1; $j < $count && $tokens[$j] !== ';'; $j++) {
                    if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) continue;
                    $equal = $next_code_token($j + 1);
                    $value_at = $equal >= 0 && $tokens[$equal] === '=' ? $next_code_token($equal + 1) : -1;
                    if ($value_at < 0) continue;
                    $after = $next_code_token($value_at + 1);
                    if ($after >= 0 && $tokens[$after] !== ';' && $tokens[$after] !== ',') continue;
                    $decoded = $decode_constant($tokens[$value_at]);
                    if ($decoded !== null) $constants[$tokens[$j][1]] = $decoded;
                }
                continue;
            }
            if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) && strcasecmp(ltrim($token[1], '\\'), 'define') === 0) {
                $open = $next_code_token($i + 1);
                $name_at = $open >= 0 && $tokens[$open] === '(' ? $next_code_token($open + 1) : -1;
                $comma = $name_at >= 0 ? $next_code_token($name_at + 1) : -1;
                $value_at = $comma >= 0 && $tokens[$comma] === ',' ? $next_code_token($comma + 1) : -1;
                $name = $name_at >= 0 ? $literal_string($tokens[$name_at]) : null;
                $decoded = $value_at >= 0 ? $decode_constant($tokens[$value_at]) : null;
                $after = $value_at >= 0 ? $next_code_token($value_at + 1) : -1;
                if ($after >= 0 && $tokens[$after] !== ',' && $tokens[$after] !== ')') $decoded = null;
                if (is_string($name) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1 && $decoded !== null) {
                    $constants[$name] = $decoded;
                }
                continue;
            }
            if (!is_array($token) || $token[0] !== T_RETURN) continue;
            $start = $next_code_token($i + 1);
            if ($start < 0) continue;
            if ($tokens[$start] === '[') {
                $return_arrays[] = $start;
            } elseif (is_array($tokens[$start]) && $tokens[$start][0] === T_ARRAY) {
                $return_arrays[] = $start;
            }
        }
        $parse_element = null;
        $parse_value = function (int &$index) use (&$parse_value, &$parse_element, $tokens, $next_code_token, $literal_string, $literal_number, $constants, $file): array {
            $index = $next_code_token($index);
            if ($index < 0) return [false, null];
            $token = $tokens[$index];
            if ($token === '[' || (is_array($token) && $token[0] === T_ARRAY)) {
                if ($token === '[') {
                    $close = ']';
                } else {
                    $open = $next_code_token($index + 1);
                    if ($open < 0 || $tokens[$open] !== '(') return [false, null];
                    $index = $open;
                    $close = ')';
                }
                $index++;
                $result = [];
                while (true) {
                    $index = $next_code_token($index);
                    if ($index < 0) return [false, null];
                    if ($tokens[$index] === $close) {
                        $index++;
                        return [true, $result];
                    }
                    if (is_array($tokens[$index]) && $tokens[$index][0] === T_ELLIPSIS) return [false, null];
                    [$first_ok, $first] = $parse_element($index);
                    if (!$first_ok) return [false, null];
                    $index = $next_code_token($index);
                    if ($index < 0) return [false, null];
                    if (is_array($tokens[$index]) && $tokens[$index][0] === T_DOUBLE_ARROW) {
                        if (!is_int($first) && !is_string($first)) return [false, null];
                        $index++;
                        [$value_ok, $value] = $parse_element($index);
                        if (!$value_ok) return [false, null];
                        $result[$first] = $value;
                    } else {
                        $result[] = $first;
                    }
                    $index = $next_code_token($index);
                    if ($index < 0) return [false, null];
                    if ($tokens[$index] === ',') {
                        $index++;
                        continue;
                    }
                    if ($tokens[$index] === $close) {
                        $index++;
                        return [true, $result];
                    }
                    return [false, null];
                }
            }
            if ($token === '-' || $token === '+') {
                $sign = $token;
                $index++;
                [$value_ok, $value] = $parse_value($index);
                if (!$value_ok || (!is_int($value) && !is_float($value))) return [false, null];
                return [true, $sign === '-' ? -$value : $value];
            }
            if (!is_array($token)) return [false, null];
            $matched = true;
            if ($token[0] === T_LNUMBER) {
                $value = $literal_number($token[1]);
            } elseif ($token[0] === T_DNUMBER) {
                $value = (float)str_replace('_', '', $token[1]);
            } elseif ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $value = $literal_string($token);
                $matched = $value !== null;
            } elseif ($token[0] === T_DIR) {
                $value = dirname($file);
            } elseif ($token[0] === T_FILE) {
                $value = $file;
            } elseif ($token[0] === T_LINE) {
                $value = (int)$token[2];
            } elseif ($token[0] === T_STRING) {
                $lower = strtolower($token[1]);
                if ($lower === 'true') {
                    $value = true;
                } elseif ($lower === 'false') {
                    $value = false;
                } elseif ($lower === 'null') {
                    $value = null;
                } elseif (array_key_exists($token[1], $constants)) {
                    $value = $constants[$token[1]];
                } elseif (defined($token[1])) {
                    $value = constant($token[1]);
                } else {
                    $matched = false;
                }
            } else {
                $matched = false;
            }
            if (!$matched) return [false, null];
            $index++;
            return [true, $value];
        };
        $parse_element = function (int &$index) use ($parse_value, $tokens, $next_code_token): array {
            [$ok, $value] = $parse_value($index);
            if (!$ok) return [false, null];
            while (true) {
                $dot = $next_code_token($index);
                if ($dot < 0 || $tokens[$dot] !== '.') break;
                $index = $dot + 1;
                [$part_ok, $part] = $parse_value($index);
                if (!$part_ok) return [false, null];
                if ((!is_string($value) && !is_int($value) && !is_float($value)) || (!is_string($part) && !is_int($part) && !is_float($part))) return [false, null];
                $value .= $part;
            }
            return [true, $value];
        };
        foreach (array_reverse($return_arrays) as $start) {
            $index = $start;
            [$ok, $value] = $parse_value($index);
            if (!$ok || !is_array($value) || !isset($value['id']) || !is_string($value['id'])) continue;
            $end = $next_code_token($index);
            if ($end >= 0 && $tokens[$end] !== ';' && !(is_array($tokens[$end]) && $tokens[$end][0] === T_CLOSE_TAG)) continue;
            return $value;
        }
        return null;
    }

    private static function plugin_prune_singlefile_assets(string $id, string $dir, string $code): array
    {
        if (!self::plugin_id_valid($id)) return [];
        $base = rtrim(str_replace('\\', '/', PLUGIN_DIR), '/');
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        if ($dir !== $base . '/' . $id || is_link($dir)) return [];
        $keep = self::plugin_manifest_code_asset_types($code);
        if ($keep === null) return [];
        $backup_root = DATA_DIR . '/plugin-backups';
        $removed = [];
        foreach (['css', 'js'] as $type) {
            if (isset($keep[$type])) continue;
            $file = $dir . '/plugin.' . $type;
            if (is_link($file) || !is_file($file)) continue;
            if (!is_dir($backup_root) && !@mkdir($backup_root, 0755, true) && !is_dir($backup_root)) {
                debug_log_write('插件旧资源备份目录不可写，已保留：' . $file);
                continue;
            }
            $backup = $backup_root . '/' . $id . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '-plugin.' . $type;
            $source_hash = @hash_file('sha256', $file);
            if (!@copy($file, $backup) || $source_hash === false || !hash_equals((string)$source_hash, (string)@hash_file('sha256', $backup))) {
                @unlink($backup);
                debug_log_write('插件旧资源备份失败，已保留：' . $file);
                continue;
            }
            if (@unlink($file)) {
                $removed[] = 'plugin.' . $type;
            } else {
                @unlink($backup);
                debug_log_write('插件旧资源清理失败：' . $file);
            }
        }
        return $removed;
    }

    public static function plugin_market_install(string $id, int $topic_id, bool $auto_enable = false, string $market_view = 'certified', string $authorization_code = ''): array
    {
        if (!self::plugin_id_valid($id)) err('插件不存在');
        if ($id === 'plugin_market') err('该插件 ID 为系统保留');
        require_writable_dir(PLUGIN_DIR, '插件目录不可写，请检查 app/plugins/ 目录权限');
        $market_view = self::plugin_market_view($market_view);
        $market = self::plugin_market_fetch(true, true, $id, $topic_id, $market_view, $authorization_code);
        $item = $market['plugins'][$id] ?? null;
        if (!is_array($item)) err((string)($market['message'] ?? '') ?: '插件市场没有返回该插件');
        if (empty($item['online_install'])) err((int)($item['price_points'] ?? 0) > 0 ? '授权码无效、已使用或已过期，请在插件页面重新获取' : '该插件暂不支持在线安装');
        $code = (string)($item['code'] ?? '');
        if ((string)$item['sha256'] !== '' && !hash_equals((string)$item['sha256'], hash('sha256', $code))) err('插件代码校验失败');
        if (self::plugin_source_validate($code) !== $id) err('插件代码 ID 与市场 ID 不一致');
        $dir = PLUGIN_DIR . '/' . $id;
        $file = $dir . '/plugin.php';
        $plugin_file_loaded = array_key_exists($file, $GLOBALS['__plugin_raw'] ?? []);
        $pack = is_array($item['resource_pack'] ?? null) ? $item['resource_pack'] : null;
        $pruned = [];
        if ($pack !== null) {
            $source = self::plugin_market_bundle_prepare($id, $pack, $code);
            try {
                self::plugin_replace_directory($id, $source);
            } finally {
                try {
                    self::plugin_remove_directory($source);
                } catch (Throwable) {
                }
            }
        } else {
            if (!is_dir($dir) && !mkdir($dir, 0755, true)) err('插件目录创建失败');
            require_writable_dir($dir, '插件目录不可写，请检查 app/plugins/ 目录权限');
            if (is_file($file)) {
                $backup_dir = DATA_DIR . '/plugin-backups';
                if (!is_dir($backup_dir) && !mkdir($backup_dir, 0755, true)) err('插件备份目录创建失败');
                if (!copy($file, $backup_dir . '/' . $id . '-' . date('YmdHis') . '.php')) err('现有插件备份失败');
            }
            $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
            if (file_put_contents($tmp, $code, LOCK_EX) === false) err('插件写入失败');
            if (!rename($tmp, $file)) {
                @unlink($tmp);
                err('插件安装失败');
            }
            $pruned = self::plugin_prune_singlefile_assets($id, $dir, $code);
        }
        if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
        $target_enabled = $auto_enable ? 1 : 0;
        self::plugin_update_row($id, ['enabled' => $target_enabled, 'status' => $target_enabled ? 'enabled' : 'disabled', 'disabled_reason' => ''], true);
        q("UPDATE app_cron_tasks SET enabled=? WHERE plugin_id=?", [$target_enabled, $id]);
        save_settings_values([
            'plugin_' . $id . '_market_sha256' => (string)$item['sha256'],
            'plugin_' . $id . '_market_topic_id' => (string)(int)$item['topic_id'],
            'plugin_sync_pending' => self::plugin_sync_pending_mark($id),
            'plugin_force_sync' => self::plugin_force_sync_mark($id),
        ]);
        self::plugin_registry_flush();
        if (!$auto_enable) return $pruned;
        if ($plugin_file_loaded) return $pruned;
        self::plugin_registry_sync([$id], true);
        self::plugin_force_sync_clear($id);
        self::plugin_set_enabled($id, true, true);
        self::plugin_assets_rebuild([$id]);
        save_settings_values(['plugin_sync_pending' => '0']);
        return $pruned;
    }

    private static function plugin_market_bundle_prepare(string $id, array $pack, string $code): string
    {
        $url = trim((string)($pack['url'] ?? ''));
        if ($url === '' || preg_match('#^https?://#i', $url) !== 1) err('插件资源包地址无效');
        require_writable_dir(DATA_DIR, 'app/data 目录不可写');
        $response = self::remote_http_request($url, 60, ['Accept: application/zip'], null, [
            'max_bytes' => PLUGIN_BUNDLE_MAX_BYTES,
            'connect_timeout' => 10,
            'max_redirects' => 2,
        ]);
        if (empty($response['ok'])) err('插件资源包下载失败' . ((string)($response['error'] ?? '') !== '' ? '：' . (string)$response['error'] : ''));
        $body = (string)($response['body'] ?? '');
        if ($body === '' || strlen($body) > PLUGIN_BUNDLE_MAX_BYTES) err('插件资源包为空或超过 20MB');
        $size = max(0, (int)($pack['size'] ?? 0));
        if ($size > 0 && strlen($body) !== $size) err('插件资源包大小校验失败');
        $sha256 = strtolower(trim((string)($pack['sha256'] ?? '')));
        if ($sha256 !== '' && !hash_equals($sha256, hash('sha256', $body))) err('插件资源包校验失败');
        $zip = DATA_DIR . '/plugin-bundle-' . bin2hex(random_bytes(6)) . '.zip';
        if (file_put_contents($zip, $body, LOCK_EX) === false) err('插件资源包保存失败');
        $temp = DATA_DIR . '/plugin-bundle-install-' . bin2hex(random_bytes(6));
        if (!mkdir($temp, 0755, true)) {
            @unlink($zip);
            err('插件资源包解压目录创建失败');
        }
        try {
            self::plugin_zip_extract($zip, $temp, false, $id);
            $installed = $temp . '/plugin.php';
            $bundle_code = is_file($installed) && !is_link($installed) ? file_get_contents($installed) : false;
            $bundle_code = is_string($bundle_code) ? self::plugin_source_normalize($bundle_code) : $bundle_code;
            $normalize = static fn(string $value): string => str_replace(["\r\n", "\r"], "\n", trim($value));
            if (!is_string($bundle_code) || !hash_equals(hash('sha256', $normalize($code)), hash('sha256', $normalize($bundle_code)))) throw new RuntimeException('压缩包内 plugin.php 与插件代码不一致');
            if (file_put_contents($installed, $code, LOCK_EX) === false) throw new RuntimeException('插件文件写入失败');
            @chmod($installed, 0644);
            return $temp;
        } catch (Throwable $e) {
            try {
                self::plugin_remove_directory($temp);
            } catch (Throwable) {
            }
            err('插件资源包安装失败：' . $e->getMessage());
        } finally {
            @unlink($zip);
        }
    }

    public static function plugin_market_install_page(): void
    {
        need_admin();
        require_post();
        $auto_enable = (string)($_POST['auto_enable'] ?? '') === '1';
        $raw_view = (string)($_POST['market_view'] ?? '');
        $market_view = self::plugin_market_view($raw_view);
        $return_view = $raw_view === 'required' ? 'required' : ($market_view === 'beta' ? 'beta' : null);
        $plugin_id = (string)($_POST['plugin_id'] ?? '');
        $topic_id = max(0, (int)($_POST['topic_id'] ?? 0));
        $authorization_code = trim((string)($_POST['authorization_code'] ?? ''));
        if ($authorization_code === '') {
            $requires_authorization = (string)($_POST['authorization_required'] ?? '') === '1';
            if (!$requires_authorization) {
                $market = self::plugin_market_fetch(false, true, '', 0, $market_view);
                $item = is_array($market['plugins'][$plugin_id] ?? null) ? $market['plugins'][$plugin_id] : null;
                $requires_authorization = is_array($item) && (int)($item['price_points'] ?? 0) > 0;
            }
            if ($requires_authorization) {
                $topic_url = self::plugin_market_topic_url($plugin_id, $topic_id, $market_view);
                $link = $topic_url !== ''
                    ? '<a class="plugin-market-authorization-link" href="' . h($topic_url) . '" target="_blank" rel="noopener">获取授权码</a>'
                    : '';
                $tip = '<p class="plugin-market-authorization-tip">' . ($link !== ''
                    ? '在新的页面里购买并点击“授权码”，复制后关闭该页面，回到这里粘贴即可。'
                    : '请在插件页面购买后点击“授权码”获取，复制后回到这里粘贴即可。') . '</p>';
                $form = '<form class="plugin-market-authorization-install-form" method="post" action="' . h(route_url('plugin_market_install')) . '" data-replace-target=".plugin-list-panel">' . form_token() . hidden_inputs(['plugin_id' => $plugin_id, 'topic_id' => $topic_id, 'market_view' => (string)$return_view]) . '<label class="grid"><span>授权码</span><input type="text" name="authorization_code" maxlength="40" autocomplete="off" spellcheck="false" placeholder="粘贴一次性授权码" required autofocus></label>' . $tip . '<label class="confirm-check"><input type="checkbox" name="auto_enable" value="1"' . ($auto_enable ? ' checked' : '') . '><span>自动启用插件</span></label>' . '<div class="confirm-actions">' . $link . '<button type="button" class="btn alt" data-modal-close>取消</button><button type="submit" class="btn plugin-enable" data-loading-text="安装中">在线' . ($auto_enable ? '安装/更新' : '安装') . '</button></div></form>';
                json_response(['ok' => 1, 'modal' => ['title' => '填写授权码', 'html' => $form]]);
            }
        }
        $pruned = self::plugin_market_install($plugin_id, $topic_id, $auto_enable, $market_view, $authorization_code);
        $message = $auto_enable ? '插件已安装或更新并启用。' : '插件已安装或更新，已停用。';
        if ($pruned) $message .= '已备份并清理旧资源 ' . implode('、', $pruned) . '；如插件仍需这些文件，请上传完整 ZIP。';
        if (ajax_request()) {
            $card = '';
            $market = self::plugin_market_fetch(false, false, '', 0, $market_view);
            $item = is_array($market['plugins'][$plugin_id] ?? null) ? $market['plugins'][$plugin_id] : null;
            if ($item) {
                $local = self::plugin_registry(null, true);
                $needs_update = isset($local[$plugin_id]) && self::plugin_market_update_available($local[$plugin_id], $item);
                $card = self::admin_plugin_market_card_html($item, $needs_update, $market_view, $local);
            }
            $payload = ['ok' => 1, 'message' => $message];
            if ($card !== '') $payload['card'] = $card;
            else $payload['refresh'] = 1;
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($payload, JSON_UNESCAPED_UNICODE);
            exit;
        }
        set_flash($message);
        go(admin_url(['tab' => 'plugins', 'view' => 'market', 'market_view' => $return_view]));
    }

    public static function plugin_market_share_page(): void
    {
        need_admin();
        require_post();
        $id = (string)($_POST['plugin_id'] ?? '');
        $target = self::plugin_id_valid($id) ? (self::plugin_registry($id)[$id] ?? null) : null;
        if (!is_array($target)) err('插件不存在');
        $file = (string)($target['file'] ?? '');
        $code = $file !== '' && is_file($file) ? file_get_contents($file) : false;
        if (!is_string($code) || trim($code) === '') err('插件文件不存在或为空');
        if (preg_match('/^\s*```\s*[\w-]*\s*$/m', $code)) err('插件代码包含独立的 Markdown 代码块标记，无法安全分享');
        $body = "```php\n" . rtrim($code) . "\n```";
        $resource_bundle = '';
        $bundle_fetch_url = '';
        if (self::plugin_is_multifile($id)) {
            $bundle_dir = DATA_DIR . '/plugin-share-bundles';
            require_writable_dir($bundle_dir, '分享压缩包目录不可写');
            self::plugin_share_bundle_cleanup($bundle_dir);
            $token = bin2hex(random_bytes(24));
            $bundle_file = $bundle_dir . '/' . $token . '.zip';
            try {
                self::plugin_zip_create_from_directory(self::plugin_directory_path($id), $bundle_file, $id);
            } catch (Throwable $e) {
                @unlink($bundle_file);
                err('插件压缩包创建失败：' . $e->getMessage());
            }
            $bundle_fetch_url = route_url('plugin_market_share_resource', ['token' => $token]);
            $resource_bundle = absolute_url($bundle_fetch_url);
        }
        $name = trim((string)($target['name'] ?? '')) ?: $id;
        $bundle_field = $resource_bundle !== '' ? '<input type="hidden" name="resource_bundle" value="' . h($resource_bundle) . '">' : '';
        $share_form = '<form class="post-action-form" method="post" action="' . h(self::plugin_market_url('plugin_share_receive')) . '" data-no-ajax="1" data-plugin-share-auto="1"' . ($bundle_fetch_url !== '' ? ' data-plugin-share-bundle="' . h($bundle_fetch_url) . '"' : '') . '>' . $bundle_field . '<input type="hidden" name="title" value="' . h('[' . $id . ']' . $name) . '"><textarea name="body" hidden>' . h($body) . '</textarea><button type="submit" class="plugin-enable">立即继续</button></form>';
        $author = trim((string)($target['author'] ?? ''));
        $head = '<div class="admin-plugin-summary"><strong>正在前往插件市场</strong><span>' . ($resource_bundle !== '' ? '插件代码和文件压缩包已准备好，请在官方站点确认后发布。' : '插件代码已准备好，请在官方站点确认后发布。') . '</span></div>';
        $row = '<li class="admin-list-item admin-object-row plugin-item"><div class="admin-row-main"><div class="plugin-title-line"><strong class="admin-content-title">' . h($name) . '</strong></div><div class="admin-inline-ops plugin-ops">' . $share_form . '</div><div class="plugin-row-detail"><div class="admin-row-meta"><span class="plugin-id">ID ' . h($id) . '</span><span>分享</span>' . ((string)($target['version'] ?? '') !== '' ? '<span>版本 ' . h((string)$target['version']) . '</span>' : '') . ($author !== '' ? '<span>插件作者 ' . h($author) . '</span>' : '') . '</div>' . self::plugin_desc_html((string)($target['description'] ?? '')) . '<div class="plugin-file">' . h($file) . '</div></div></div></li>';
        page('分享插件', shell_html('<div class="admin-list-panel plugin-list-panel">' . admin_list_head($head, '') . '<ul class="admin-manage-list plugin-list">' . $row . '</ul></div>', sidebar_stack_html([sidebar_user_card_html()])));
    }

    public static function plugin_market_share_resource_page(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, OPTIONS');
        header('Access-Control-Allow-Headers: *');
        header('Access-Control-Allow-Private-Network: true');
        header('Cache-Control: no-store');
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
        if ($method !== 'GET') {
            http_response_code(405);
            header('Allow: GET, OPTIONS');
            exit;
        }
        $token = (string)($_GET['token'] ?? '');
        if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) err('分享压缩包不存在', 404);
        self::plugin_share_bundle_cleanup(DATA_DIR . '/plugin-share-bundles');
        $file = DATA_DIR . '/plugin-share-bundles/' . $token . '.zip';
        $mtime = @filemtime($file);
        if (is_link($file) || !is_file($file) || !is_readable($file) || $mtime === false || $mtime < now() - PLUGIN_SHARE_BUNDLE_TTL) {
            if (is_file($file)) @unlink($file);
            err('分享压缩包已过期或不存在', 404);
        }
        $size = (int)filesize($file);
        header('Content-Type: application/zip');
        header('Content-Length: ' . $size);
        header('Content-Disposition: attachment; filename="plugin.zip"');
        header('X-Content-Type-Options: nosniff');
        readfile($file);
        exit;
    }

    public static function plugin_download_page(): void
    {
        need_admin();
        require_post();
        $id = (string)($_POST['plugin_id'] ?? '');
        $plugin = self::plugin_id_valid($id) ? (self::plugin_registry($id)[$id] ?? null) : null;
        if (!is_array($plugin)) err('插件不存在');
        $file = (string)($plugin['file'] ?? '');
        $expected = rtrim(str_replace('\\', '/', PLUGIN_DIR), '/') . '/' . $id . '/plugin.php';
        if (str_replace('\\', '/', $file) !== $expected || is_link($file) || !is_file($file) || !is_readable($file)) err('插件文件不存在或不可读');
        $code = file_get_contents($file);
        if (!is_string($code) || $code === '') err('插件文件不存在或为空');
        $version = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)($plugin['version'] ?? '')), '._-');
        if ($version === '') $version = 'unknown';
        if (self::plugin_is_multifile($id)) {
            require_writable_dir(DATA_DIR, 'app/data 目录不可写');
            foreach (glob(DATA_DIR . '/plugin-download-*.zip') ?: [] as $old) {
                $old_mtime = @filemtime($old);
                if (is_file($old) && $old_mtime !== false && $old_mtime < now() - 3600) @unlink($old);
            }
            $zip_file = DATA_DIR . '/plugin-download-' . bin2hex(random_bytes(6)) . '.zip';
            try {
                self::plugin_zip_create_from_directory(self::plugin_directory_path($id), $zip_file, $id);
            } catch (Throwable $e) {
                @unlink($zip_file);
                err('插件压缩包创建失败：' . $e->getMessage());
            }
            $size = (int)filesize($zip_file);
            header('Content-Type: application/zip');
            header('Content-Length: ' . $size);
            header('Content-Disposition: attachment; filename="' . $id . '_' . $version . '.zip"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store, max-age=0');
            readfile($zip_file);
            @unlink($zip_file);
            exit;
        }
        $filename = $id . '_' . $version . '.php1';
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . strlen($code));
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        echo $code;
        exit;
    }

    public static function plugin_market_update_available(array $plugin, array $item): bool
    {
        $remote = trim((string)($item['version'] ?? ''));
        $local = trim((string)($plugin['version'] ?? ''));
        return $remote !== '' && $local !== '' && version_compare($remote, $local, '>');
    }

    public static function plugin_market_search_form(string $query, string $market_view, string $scope = ''): string
    {
        $view_param = self::plugin_market_view_param($market_view);
        $hidden = hidden_inputs(['a' => 'admin', 'tab' => 'plugins', 'view' => 'market', 'market_view' => (string)$view_param]);
        $scope_options = ['title' => '标题', 'id' => 'ID', 'creator' => '作者', 'description' => '介绍'];
        $scope_sel = '<select name="market_scope" class="admin-search-scope" aria-label="搜索范围"><option value=""' . ($scope === '' ? ' selected' : '') . '>全部</option>';
        foreach ($scope_options as $key => $label) {
            $scope_sel .= '<option value="' . h($key) . '"' . ($scope === $key ? ' selected' : '') . '>' . h($label) . '</option>';
        }
        $scope_sel .= '</select>';
        return '<form class="admin-table-search plugin-market-search" method="get" action="' . h(index_url()) . '">' . $hidden . '<div class="admin-search-field">' . $scope_sel . '<input name="q" value="' . h($query) . '" placeholder="搜索插件"' . length_attributes('q') . '><button class="admin-search-submit" type="submit">搜索</button></div><button type="submit" name="refresh" value="1" class="admin-search-clear">刷新</button></form>';
    }

    public static function plugin_market_matches(array $item, string $query, string $scope = ''): bool
    {
        if ($query === '') return true;
        $keys = match ($scope) {
            'title' => ['name', 'title'],
            'id' => ['id'],
            'creator' => ['creator'],
            'description' => ['description'],
            default => ['title', 'name', 'id', 'creator', 'description'],
        };
        foreach ($keys as $key) if (stripos((string)($item[$key] ?? ''), $query) !== false) return true;
        return false;
    }

    public static function plugin_market_page_html(bool $with_tabs = true): string
    {
        $market_view = (string)($_GET['market_view'] ?? '');
        $market_view = $market_view === 'beta' ? 'beta' : ($market_view === 'required' ? 'required' : 'certified');
        $feed_view = $market_view === 'beta' ? 'beta' : 'certified';
        $force = (string)($_GET['refresh'] ?? '') === '1';
        $query = trim((string)($_GET['q'] ?? ''));
        $scope = trim((string)($_GET['market_scope'] ?? ''));
        $market = self::plugin_market_fetch(false, $force, '', 0, $feed_view);
        $items = is_array($market['plugins'] ?? null) ? $market['plugins'] : [];
        if ($query !== '') {
            $other_market = self::plugin_market_fetch(false, $force, '', 0, $feed_view === 'beta' ? 'certified' : 'beta');
            $merged = array_merge(array_values($items), array_values(is_array($other_market['plugins'] ?? null) ? $other_market['plugins'] : []));
            $items = [];
            foreach ($merged as $item) {
                if (!is_array($item)) continue;
                $key = (string)($item['id'] ?? '') . ':' . (int)($item['topic_id'] ?? 0) . ':' . (string)($item['market_status'] ?? 'certified');
                $items[$key] = $item;
            }
            if (empty($market['ok']) && !empty($other_market['ok'])) $market = $other_market;
        }
        $local = self::plugin_registry();
        $updates = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $id = (string)($item['id'] ?? '');
            if (isset($local[$id]) && self::plugin_market_update_available($local[$id], $item)) $updates[$id] = true;
        }
        $items = array_filter($items, static function ($item) use ($query, $scope, $market_view, $feed_view): bool {
            if (!is_array($item)) return false;
            $id = (string)($item['id'] ?? '');
            if (!self::plugin_id_valid($id)) return false;
            if ($market_view === 'required' && empty($item['required'])) return false;
            return ($query !== '' || (string)($item['market_status'] ?? 'certified') === $feed_view) && self::plugin_market_matches($item, $query, $scope);
        });
        uasort($items, static function (array $a, array $b) use ($updates, $local): int {
            $a_id = (string)($a['id'] ?? '');
            $b_id = (string)($b['id'] ?? '');
            $update = (int)isset($updates[$b_id]) <=> (int)isset($updates[$a_id]);
            if ($update !== 0) return $update;

            $required = static fn(array $item): int => !empty($item['required']) && !isset($local[(string)($item['id'] ?? '')]) ? 1 : 0;
            $required_sort = $required($b) <=> $required($a);
            if ($required_sort !== 0) return $required_sort;
            $updated = (int)($b['updated_at'] ?? 0) <=> (int)($a['updated_at'] ?? 0);
            if ($updated !== 0) return $updated;
            $topic = (int)($b['topic_id'] ?? 0) <=> (int)($a['topic_id'] ?? 0);
            return $topic !== 0 ? $topic : strcmp($a_id, $b_id);
        });
        $total = count($items);
        $page = max(1, (int)($_GET['p'] ?? 1));
        $pages = min(max_pagination_pages(), max(1, (int)ceil($total / PLUGIN_MARKET_PAGE_SIZE)));
        $page = min($page, $pages);
        $items = array_slice($items, ($page - 1) * PLUGIN_MARKET_PAGE_SIZE, PLUGIN_MARKET_PAGE_SIZE, true);
        $view_param = self::plugin_market_view_param($market_view);
        $url = admin_url(['tab' => 'plugins', 'view' => 'market', 'market_view' => $view_param]);
        $head = '<div class="admin-plugin-summary"><strong>插件市场</strong>' . ((int)($market['fetched_at'] ?? 0) > 0 ? '<span>列表更新于 ' . date('Y-m-d H:i', (int)$market['fetched_at']) . '。</span>' : '') . '</div>';
        $actions = '<div class="plugin-head-actions">' . self::plugin_market_search_form($query, $market_view, $scope) . '</div>';
        $market_tabs = tab_bar_html([
            'certified' => ['label' => '站长认证', 'href' => admin_url(['tab' => 'plugins', 'view' => 'market'])],
            'required' => ['label' => '必装', 'href' => admin_url(['tab' => 'plugins', 'view' => 'market', 'market_view' => 'required'])],
            'beta' => ['label' => '最新beta', 'href' => admin_url(['tab' => 'plugins', 'view' => 'market', 'market_view' => 'beta'])],
        ], $market_view, 'admin-tabs');
        $html = ($with_tabs ? self::admin_plugins_tabs_html('market') : '') . '<div class="admin-list-panel plugin-list-panel">' . admin_list_head($head, $actions) . $market_tabs . '<ul class="admin-manage-list plugin-list plugin-market-list">';
        if (!(int)($market['ok'] ?? 0)) return $html . '<li class="empty-state">' . h((string)($market['message'] ?? '插件市场暂不可用')) . '</li></ul></div>';
        foreach ($items as $item) {
            $id = (string)($item['id'] ?? '');
            $html .= self::admin_plugin_market_card_html($item, isset($updates[$id]), $market_view, $local);
        }
        if (!$items) $html .= '<li class="empty-state">' . h($query !== '' ? '没有匹配的插件。' : ($market_view === 'beta' ? '暂无待审核或忽略的插件。' : ($market_view === 'required' ? '暂无必装插件。' : '暂无已审核通过的插件。'))) . '</li>';
        $html .= '</ul></div>';
        $pagination = paginate($total, $page, PLUGIN_MARKET_PAGE_SIZE, admin_url(['tab' => 'plugins', 'view' => 'market', 'market_view' => $view_param, 'q' => $query !== '' ? $query : null, 'market_scope' => $scope !== '' ? $scope : null]));
        return $html . ($pagination !== '' ? '<div class="pagination-bar">' . $pagination . '</div>' : '');
    }

    public static function admin_plugin_market_card_html(array $item, bool $needs_update, string $market_view, array $local): string
    {
        $id = (string)($item['id'] ?? '');
        $installed = isset($local[$id]);
        $price_points = max(0, (int)($item['price_points'] ?? 0));
        $online_install = !array_key_exists('online_install', $item) ? $price_points === 0 : !empty($item['online_install']);
        $paid = $price_points > 0;
        $item_market_view = self::plugin_market_view((string)($item['market_status'] ?? 'certified'));
        $label = $installed ? ($needs_update ? '更新' : '重新安装') : '安装';
        $button_class = $installed && !$needs_update ? '' : 'plugin-enable';
        $topic_url = (string)($item['url'] ?? '');
        if ($paid) {
            $online_label = $installed ? ($needs_update ? '在线更新' : '在线重装') : '在线安装';
            $online_form = '<form class="post-action-form plugin-market-online-install-form" method="post" action="' . h(route_url('plugin_market_install')) . '">' . form_token() . hidden_inputs(['plugin_id' => $id, 'topic_id' => (int)($item['topic_id'] ?? 0), 'auto_enable' => '1', 'market_view' => ($market_view === 'required' ? 'required' : $item_market_view), 'authorization_required' => '1']) . '<button type="submit" class="plugin-enable" data-loading-text="准备中">' . h($online_label) . '</button></form>';
            $ops = $online_form;
        } elseif ($online_install) {
            $ops = '<form class="post-action-form" method="post" action="' . h(route_url('plugin_market_install')) . '" data-replace-target=".plugin-list-panel" data-plugin-market-install="1" data-plugin-market-action="' . h($label) . '" data-confirm="确定' . h($label) . '该插件？插件代码将写入本地 plugins 目录。">' . form_token() . hidden_inputs(['plugin_id' => $id, 'topic_id' => (int)($item['topic_id'] ?? 0), 'auto_enable' => '1', 'market_view' => ($market_view === 'required' ? 'required' : $item_market_view)]) . '<button type="submit" data-loading-text="安装中"' . ($button_class !== '' ? ' class="' . h($button_class) . '"' : '') . '>' . h($label) . '</button></form>';
        } else {
            $ops = $topic_url !== '' ? '<a class="btn plugin-enable" href="' . h($topic_url) . '" target="_blank" rel="noopener">下载</a>' : '';
        }
        $extra = ['card_scope' => 'market', 'market_view' => $market_view];
        $local_ops = $installed ? self::admin_plugin_local_actions_html($local[$id], $extra) : '';
        $entry_line = $installed ? self::admin_plugin_entry_line_html($local[$id], $extra) : '';
        $topic_link = $topic_url !== '' ? '<a href="' . h($topic_url) . '" target="_blank" rel="noopener">插件主题</a>' : '';
        $ops .= $local_ops . $topic_link;
        $meta = [];
        if ((string)($item['version'] ?? '') !== '') $meta[] = '版本 ' . (string)$item['version'];
        $creator = trim((string)($item['creator'] ?? ''));
        $meta[] = '插件制作者 ' . ($creator !== '' ? $creator : '未声明');
        if (!$paid) $meta[] = '免费';
        if ((int)($item['updated_at'] ?? 0) > 0) $meta[] = date('Y-m-d H:i', (int)$item['updated_at']);
        $title = h((string)($item['name'] ?? $id));
        $title = $topic_url !== '' ? '<a class="admin-content-title" href="' . h($topic_url) . '" target="_blank" rel="noopener">' . $title . '</a>' : '<strong class="admin-content-title">' . $title . '</strong>';
        $ondemand = self::plugin_assets_ondemand_any(['assets_mode' => $item['assets_mode'] ?? '']) || ($installed && self::plugin_assets_ondemand_any($local[$id] ?? []));
        $ondemand_mark = $ondemand ? self::plugin_ondemand_mark_html() : '';
        $status = [];
        if ($item_market_view === 'certified') $status[] = '站长认证';
        if (!empty($item['required'])) $status[] = '必装';
        $status[] = $installed ? ($needs_update ? '可更新' : '已安装') : '未安装';
        $price_tag = $paid ? '<span class="plugin-market-price">' . $price_points . ' 积分</span>' : '';
        $required_stamp = !empty($item['required']) ? '<span class="plugin-required-stamp" aria-hidden="true">必装</span>' : '';
        $class = ' plugin-market-entry' . ($needs_update ? ' plugin-market-update plugin-update-item' : ($installed ? ' plugin-market-installed' : ' plugin-market-available')) . ($required_stamp !== '' ? ' plugin-has-required' : '');
        return '<li class="admin-list-item admin-object-row plugin-item' . $class . '" data-plugin-id="' . h($id) . '">' . $required_stamp . '<div class="admin-row-main"><div class="plugin-title-line">' . $title . $ondemand_mark . $price_tag . '</div><div class="admin-inline-ops plugin-ops">' . $ops . '</div><div class="plugin-row-detail"><div class="admin-row-meta"><span class="plugin-id">ID ' . h($id) . '</span><span>' . h(implode(' / ', $status)) . '</span><span>' . h(implode(' / ', $meta)) . '</span></div>' . self::plugin_desc_html((string)($item['description'] ?? '')) . '<div class="plugin-file">' . h(substr((string)($item['sha256'] ?? ''), 0, 16)) . '</div></div></div>' . $entry_line . '</li>';
    }

    public static function plugin_market_admin_actions(array $plugin, array $extra = []): string
    {
        $id = (string)($plugin['id'] ?? '');
        if (!self::plugin_id_valid($id)) return '';
        $share = '<form class="post-action-form" method="post" action="' . h(route_url('plugin_market_share')) . '" target="_blank" rel="noopener" data-no-ajax="1">' . form_token() . hidden_inputs(array_merge(['plugin_id' => $id], $extra)) . '<button type="submit">分享</button></form>';
        $download = '<form class="post-action-form" method="post" action="' . h(route_url('plugin_download')) . '" data-no-ajax="1">' . form_token() . hidden_inputs(array_merge(['plugin_id' => $id], $extra)) . '<button type="submit">下载</button></form>';
        return $share . $download;
    }

    private static function plugin_ondemand_mark_html(): string
    {
        return '<span class="plugin-ondemand-mark" title="支持按需加载：插件资源在用到时才加载" aria-label="支持按需加载"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M13 2 4.5 13.5H11l-1 8.5 8.5-11.5H12z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg></span>';
    }

    public static function plugin_desc_html(string $desc): string
    {
        $desc = trim($desc);
        if ($desc === '') return '<div class="admin-content-text plugin-desc"></div>';
        return '<div class="plugin-desc-row"><div class="admin-content-text plugin-desc">' . h($desc) . '</div><button type="button" class="plugin-desc-toggle" data-plugin-desc-toggle aria-expanded="false" hidden>展开</button></div>';
    }

    public static function admin_plugin_action_form(string $id, string $action, string $label, string $class = '', string $confirm = '', array $extra = []): string
    {
        $confirm_attr = $confirm !== '' ? ' data-confirm="' . h($confirm) . '"' : '';
        $loading_attr = $action === 'enable' ? ' data-loading-text="正在启用"' : '';
        return '<form class="post-action-form" method="post" action="' . h(admin_url(['tab' => 'plugins'])) . '" data-replace-target=".plugin-list-panel"' . $confirm_attr . '>' . form_token() . hidden_inputs(array_merge(['plugin_id' => $id, 'plugin_action' => $action], $extra)) . '<button type="submit"' . ($class !== '' ? ' class="' . h($class) . '"' : '') . $loading_attr . '>' . h($label) . '</button></form>';
    }
    public static function admin_plugin_upload_form(): string
    {
        $form = '<form class="plugin-upload-form" method="post" action="' . h(admin_url(['tab' => 'plugins'])) . '" enctype="multipart/form-data">' . form_token() . hidden_inputs(['plugin_action' => 'upload']) . '<input type="file" name="plugin_file" data-plugin-upload-file required><div class="plugin-upload-note">支持插件 ZIP 或单文件 plugin.php（.php1、.txt 等后缀不限，按内容识别）。ZIP 可包含 plugin.css、plugin.js 等任意文件。⚠️ 同名插件将覆盖安装。</div><div class="confirm-actions"><button type="button" class="btn alt" data-modal-close>取消</button><button type="submit" class="plugin-enable" data-loading-text="上传中">上传</button></div></form>';
        return '<button type="button" class="plugin-head-button" data-plugin-upload-open>插件上传</button><template data-plugin-upload-template>' . $form . '</template>';
    }
    public static function admin_plugin_uninstall_form(string $id, array $extra = []): string
    {
        return '<form class="post-action-form" method="post" action="' . h(admin_url(['tab' => 'plugins'])) . '" data-plugin-uninstall="1" data-replace-target=".plugin-list-panel" data-confirm="确定卸载插件？插件目录将被永久删除。">' . form_token() . hidden_inputs(array_merge(['plugin_id' => $id, 'plugin_action' => 'uninstall', 'keep_plugin_data' => '1'], $extra)) . '<button type="submit" class="danger" data-loading-text="正在卸载">卸载</button></form>';
    }
    public static function admin_plugin_entry_toggle_form(array $plugin, string $entry, string $label, array $extra = []): string
    {
        if (!self::plugin_uses_entry($plugin, $entry)) return '';
        $id = (string)$plugin['id'];
        $checked = self::plugin_entry_enabled($plugin, $entry);
        return '<form class="post-action-form plugin-entry-form" method="post" action="' . h(admin_url(['tab' => 'plugins'])) . '" data-replace-target=".plugin-list-panel">' . form_token() . hidden_inputs(array_merge(['plugin_id' => $id, 'plugin_action' => 'entry_toggle', 'entry' => $entry, 'entry_enabled' => '0'], $extra)) . '<label class="plugin-entry-check"><input type="checkbox" name="entry_enabled" value="1" data-auto-submit' . ($checked ? ' checked' : '') . '><span>' . h($label) . '</span></label></form>';
    }
    public static function admin_plugin_entry_line_html(array $plugin, array $extra = []): string
    {
        $entry_ops = '';
        foreach (self::plugin_entry_definitions() as $entry => $definition) {
            $entry_ops .= self::admin_plugin_entry_toggle_form($plugin, $entry, (string)$definition['label'], $extra);
        }
        return $entry_ops !== '' ? '<div class="plugin-entry-line"><span class="plugin-entry-label">展示位置</span><div class="plugin-entry-options">' . $entry_ops . '</div></div>' : '';
    }
    public static function admin_plugin_local_actions_html(array $plugin, array $extra = []): string
    {
        $id = (string)$plugin['id'];
        $manage_url = self::admin_plugin_manage_url($plugin);
        $ops = $manage_url !== '' ? '<a class="plugin-manage-link" href="' . h($manage_url) . '">管理</a>' : '';
        $market_topic_id = max(0, (int)setting('plugin_' . $id . '_market_topic_id'));
        $feedback = '';
        if ($market_topic_id > 0) {
            $feedback_url = append_url_query(self::plugin_market_url('topic'), ['id' => $market_topic_id]);
            $feedback = '<a href="' . h($feedback_url) . '" target="_blank" rel="noopener" title="查看插件帖子并反馈问题">反馈</a>';
        }
        $ops .= self::plugin_enabled($plugin)
            ? self::admin_plugin_action_form($id, 'disable', '停用', 'danger', '确定停用插件？', $extra)
            : self::admin_plugin_action_form($id, 'enable', '启用', 'plugin-enable', '', $extra);
        $ops .= self::plugin_market_admin_actions($plugin, $extra);
        $ops .= (string)hook('admin.plugin.actions', '', ['plugin' => $plugin]);
        $ops .= self::admin_plugin_uninstall_form($id, $extra);
        $ops .= $feedback;
        return $ops;
    }
    public static function admin_plugins_page_html(bool $with_tabs = true): string
    {
        $plugins = self::plugin_registry();
        uasort($plugins, function (array $a, array $b): int {
            $a_time = (int)($a['updated_at'] ?? 0);
            $b_time = (int)($b['updated_at'] ?? 0);
            return ($b_time <=> $a_time) ?: strcmp((string)($a['id'] ?? ''), (string)($b['id'] ?? ''));
        });
        $head_left = self::admin_plugin_summary_html($plugins);
        $search = '<label class="admin-search-field plugin-local-search"><input type="search" placeholder="搜索本地插件" aria-label="搜索本地插件" data-plugin-local-search></label>';
        $head_right = '<div class="plugin-head-actions">' . $search . self::admin_plugin_upload_form() . self::admin_plugin_action_form('', 'sync', '同步插件', 'plugin-head-button') . '</div>';
        $html = ($with_tabs ? self::admin_plugins_tabs_html('local', $plugins) : '') . '<div class="admin-list-panel plugin-list-panel plugin-local-list-panel">' . admin_list_head($head_left, $head_right) . '<ul class="admin-manage-list plugin-list" data-plugin-local-list>';
        foreach ($plugins as $plugin) $html .= self::admin_plugin_local_card_html($plugin);
        if ($plugins) $html .= '<li class="empty-state is-hidden" data-plugin-local-empty hidden>未找到匹配插件</li>';
        else $html .= '<li class="empty-state">暂无插件，放入 app/plugins/*/plugin.php 后点击“同步插件”。</li>';
        return $html . '</ul></div>';
    }
    public static function admin_plugin_summary_html(?array $plugins = null): string
    {
        $plugins ??= self::plugin_registry();
        $enabled_count = 0;
        foreach ($plugins as $plugin) if (self::plugin_enabled($plugin)) $enabled_count++;
        $filter = '<a class="admin-plugin-summary-filter" href="#" role="button" data-plugin-local-filter="enabled" aria-pressed="false">已启用 ' . $enabled_count . ' 个</a>';
        return '<div class="admin-plugin-summary"><strong>插件</strong><span>已发现 ' . count($plugins) . ' 个，' . $filter . '</span></div>';
    }
    public static function admin_plugin_local_card_html(array $plugin): string
    {
        $id = (string)$plugin['id'];
        $enabled = self::plugin_enabled($plugin);
        $manage_url = self::admin_plugin_manage_url($plugin);
        $ops = self::admin_plugin_local_actions_html($plugin);
        $entry_line = self::admin_plugin_entry_line_html($plugin);
        $meta = [];
        if ((string)($plugin['version'] ?? '') !== '') $meta[] = '版本 ' . (string)$plugin['version'];
        if ((string)($plugin['author'] ?? '') !== '') $meta[] = (string)$plugin['author'];
        $features = [];
        if (!empty($plugin['hooks'])) $features[] = count($plugin['hooks']) . ' 个钩子';
        if (!empty($plugin['routes'])) $features[] = count($plugin['routes']) . ' 个路由';
        if (!empty($plugin['admin_tabs'])) $features[] = count($plugin['admin_tabs']) . ' 个后台页';
        $file = str_replace(APP_ROOT . '/', '', (string)($plugin['file'] ?? ''));
        $disabled_reason = !$enabled ? trim((string)($plugin['disabled_reason'] ?? '')) : '';
        $reason_line = $disabled_reason !== '' ? '<div class="plugin-disabled-reason"><strong>自动停用原因</strong><span>' . h($disabled_reason) . '</span></div>' : '';
        $local_class = $enabled ? ' plugin-local-enabled' : ' plugin-local-disabled';
        $title = $manage_url !== '' ? '<a class="admin-content-title" href="' . h($manage_url) . '">' . h((string)$plugin['name']) . '</a>' : '<strong class="admin-content-title">' . h((string)$plugin['name']) . '</strong>';
        $ondemand_mark = self::plugin_assets_ondemand_any($plugin) ? self::plugin_ondemand_mark_html() : '';
        $search_text = implode("\n", [(string)($plugin['name'] ?? ''), $id, (string)($plugin['author'] ?? ''), (string)($plugin['description'] ?? '')]);
        return '<li class="admin-list-item admin-object-row plugin-item' . $local_class . '" data-plugin-id="' . h($id) . '" data-plugin-local-search-text="' . h($search_text) . '"><div class="admin-row-main"><div class="plugin-title-line">' . $title . $ondemand_mark . '</div><div class="admin-inline-ops plugin-ops" data-slot="admin.plugin.actions">' . $ops . '</div><div class="plugin-row-detail"><div class="admin-row-meta"><span class="plugin-id">ID ' . h($id) . '</span><span>' . h($enabled ? '已启用' : '已停用') . '</span>' . ($meta ? '<span>' . h(implode(' / ', $meta)) . '</span>' : '') . ($features ? '<span>' . h(implode(' / ', $features)) . '</span>' : '') . '</div>' . self::plugin_desc_html((string)($plugin['description'] ?? '')) . '<div class="plugin-file">' . h($file) . '</div></div>' . $reason_line . '</div>' . $entry_line . '</li>';
    }
    public static function admin_plugin_manage_url(array $plugin): string
    {
        if (!self::plugin_enabled($plugin) || !is_array($plugin['admin_tabs'] ?? null)) return '';
        foreach ($plugin['admin_tabs'] as $key => $fn) {
            if (is_string($key) && $key !== '' && is_string($fn) && $fn !== '') return admin_url(['tab' => $key]);
        }
        return '';
    }
    public static function admin_plugins_tabs_html(string $active, ?array $plugins = null): string
    {
        $items = [
            'local' => ['label' => '本地插件', 'href' => admin_url(['tab' => 'plugins'])],
            'market' => ['label' => '插件市场', 'href' => admin_url(['tab' => 'plugins', 'view' => 'market'])],
        ];
        $hook_items = hook('admin.plugins.tabs', $items, ['active' => $active]);
        if (is_array($hook_items)) $items = $hook_items;
        $items['cron'] = ['label' => '计划任务日志', 'href' => admin_url(['tab' => 'plugins', 'view' => 'cron'])];
        $entry_html = '';
        if ($active === 'local') {
            $entries = [];
            foreach (($plugins ?? self::plugins()) as $plugin) {
                $url = self::admin_plugin_manage_url($plugin);
                if ($url !== '') $entries[] = '<a href="' . h($url) . '">' . h((string)($plugin['name'] ?? $plugin['id'])) . '</a>';
            }
            if ($entries) $entry_html = '<div class="admin-list-head plugin-management-entries"><strong>插件管理配置</strong><div>' . implode('', $entries) . '</div></div>';
        }
        return tab_bar_html($items, $active, 'plugin-tabs', 'admin.plugins.tabs') . $entry_html;
    }
    public static function admin_plugins_cron_logs_page_html(): string
    {
        $size = 50;
        $page = max(1, (int)($_GET['p'] ?? 1));
        $offset = ($page - 1) * $size;
        $names = [];
        foreach (self::plugin_registry() as $plugin) {
            $names[(string)$plugin['id']] = (string)($plugin['name'] ?? $plugin['id']);
        }
        $rows = q("SELECT plugin_id,task_name,status,message,started_at,finished_at FROM app_cron_logs ORDER BY started_at DESC,id DESC LIMIT ? OFFSET ?", [$size + 1, $offset])->fetchAll();
        $has_next = count($rows) > $size;
        if ($has_next) array_pop($rows);
        $labels = ['success' => '成功', 'failed' => '失败', 'running' => '运行中'];
        $html = self::admin_plugins_tabs_html('cron') . '<div class="admin-list-panel plugin-list-panel">' . admin_list_head('<div class="admin-plugin-summary"><strong>计划任务日志</strong><span>最新运行记录</span></div>', '') . '<ul class="admin-manage-list">';
        foreach ($rows as $row) {
            $status = (string)$row['status'];
            $class = $status === 'success' ? ' on' : ($status === 'failed' ? ' danger' : '');
            $started_at = (int)$row['started_at'];
            $finished_at = (int)$row['finished_at'];
            $duration = $finished_at > 0 ? max(0, $finished_at - $started_at) . ' 秒' : '进行中';
            $message = trim((string)$row['message']);
            $plugin_id = (string)$row['plugin_id'];
            $plugin_name = $names[$plugin_id] ?? $plugin_id;
            $html .= '<li class="admin-list-item"><div class="admin-row-main"><div class="plugin-title-line"><strong class="admin-content-title">' . h($plugin_name) . '</strong><span class="admin-flag' . $class . '">' . h($labels[$status] ?? $status) . '</span></div><div class="admin-row-meta"><span class="plugin-id">' . h($plugin_id) . ' / ' . h((string)$row['task_name']) . '</span><span>' . date('Y-m-d H:i:s', $started_at) . '</span><span>' . h($duration) . '</span>' . ($message !== '' ? '<span title="' . h($message) . '">' . h($message) . '</span>' : '') . '</div></div></li>';
        }
        if (!$rows) $html .= '<li class="empty-state">暂无计划任务运行记录</li>';
        $html .= '</ul></div>';
        $pagination = simple_paginate($page > 1, $has_next, $page, admin_url(['tab' => 'plugins', 'view' => 'cron']));
        return $html . ($pagination === '' ? '' : '<div class="pagination-bar">' . $pagination . '</div>');
    }
    public static function admin_plugin_tab_html(string $tab): ?string
    {
        foreach (self::plugins() as $plugin) {
            if (!self::plugin_enabled($plugin)) continue;
            $fn = $plugin['admin_tabs'][$tab] ?? null;
            if ($fn !== null) {
                $html = self::plugin_call($plugin, fn(): ?string => self::plugin_callback_exists($fn) ? (string)$fn($plugin) : null);
                if ($html !== null) return self::admin_plugin_page_html($plugin, $html);
            }
        }
        return null;
    }

    private static function admin_plugin_page_html(array $plugin, string $html): string
    {
        $id = (string)($plugin['id'] ?? 'plugin');


        $page_tabs = '';
        if (preg_match('/^\s*<div class="tab-bar[^"]*\bplugin-tabs\b[^"]*"[^>]*>.*?<\/div>\s*/s', $html, $match)) {
            $page_tabs = trim($match[0]);
            $html = substr($html, strlen($match[0]));
        }
        if (!str_contains($html, 'admin-list-panel')) {
            $registered = $id !== '' ? (self::plugin_registry($id)[$id] ?? []) : [];
            $name = trim((string)($registered['name'] ?? $plugin['name'] ?? '')) ?: $id;
            $description = trim((string)($registered['description'] ?? $plugin['description'] ?? ''));
            $head = '<div class="admin-plugin-summary"><strong>' . h($name) . '</strong>'
                . ($description !== '' ? '<span>' . h($description) . '</span>' : '') . '</div>';
            $html = '<section class="admin-list-panel plugin-manage-panel plugin-admin-legacy-panel">'
                . admin_list_head($head, '') . '<div class="plugin-panel-body plugin-admin-legacy-body">' . $html . '</div></section>';
        }
        return $page_tabs . '<div class="plugin-admin-page plugin-admin-page-' . h($id) . '" data-plugin-admin-page="' . h($id) . '">' . $html . '</div>';
    }

    public static function plugin_disable_after_exception(string $id, Throwable $e): void
    {
        if (!self::plugin_id_valid($id)) return;
        if (self::plugin_infra_exception($e)) {
            debug_log_write('插件 ' . $id . ' 遇到数据库连接异常，未自动停用', $e);
            return;
        }
        static $handled;
        $handled ??= new WeakMap();
        if (isset($handled[$e])) return;
        $handled[$e] = true;
        $message = trim((string)preg_replace('/\s+/', ' ', $e->getMessage()));
        $file = str_replace('\\', '/', $e->getFile());
        $root = rtrim(str_replace('\\', '/', APP_ROOT), '/') . '/';
        if (str_starts_with($file, $root)) $file = substr($file, strlen($root));
        $reason = date('Y-m-d H:i:s') . ' ' . get_class($e) . ($message !== '' ? ': ' . $message : '') . ($file !== '' ? ' (' . $file . ':' . $e->getLine() . ')' : '');
        try {
            self::plugin_update_row($id, ['enabled' => 0, 'status' => 'error', 'disabled_reason' => $reason]);
            q("UPDATE app_cron_tasks SET enabled=0 WHERE plugin_id=?", [$id]);
            self::plugins(true);
            self::plugin_registry_flush();
            self::plugin_assets_mark_dirty();
        } catch (Throwable $disable_error) {
            debug_log_write('插件 ' . $id . ' 自动停用失败', $disable_error);
            debug_log_write('插件 ' . $id . ' 运行异常', $e);
            return;
        }
        debug_log_write('插件 ' . $id . ' 运行异常，已自动停用', $e);
    }

    private static function plugin_infra_exception(Throwable $e): bool
    {
        if (!$e instanceof \PDOException) return false;
        $code = (int)($e->errorInfo[1] ?? 0);
        if (in_array($code, [2006, 2013], true)) return true;
        $state = (string)($e->errorInfo[0] ?? $e->getCode());
        if (str_starts_with($state, '08')) return true;
        $message = $e->getMessage();
        foreach (['server has gone away', 'Lost connection', 'no connection to the server', 'server closed the connection'] as $needle) {
            if (stripos($message, $needle) !== false) return true;
        }
        return false;
    }

    public static function plugin_manifest_validate(array $plugin, string $file): ?array
    {
        $id = (string)($plugin['id'] ?? '');
        if (!self::plugin_id_valid($id) || $id !== basename(dirname($file))) return null;
        $base = [
            'id' => $id,
            'name' => (string)($plugin['name'] ?? $id),
            'version' => (string)($plugin['version'] ?? ''),
            'description' => (string)($plugin['description'] ?? ''),
            'author' => (string)($plugin['author'] ?? ''),
            'enabled' => !empty($plugin['enabled']),
            'hooks' => is_array($plugin['hooks'] ?? null) ? $plugin['hooks'] : [],
            'links' => is_array($plugin['links'] ?? null) ? $plugin['links'] : [],
            'routes' => is_array($plugin['routes'] ?? null) ? $plugin['routes'] : [],
            'admin_tabs' => is_array($plugin['admin_tabs'] ?? null) ? $plugin['admin_tabs'] : [],
            'assets' => is_array($plugin['assets'] ?? null) ? $plugin['assets'] : [],
            'assets_mode' => self::plugin_assets_mode_normalize($plugin['assets_mode'] ?? ''),
            'cron' => is_array($plugin['cron'] ?? null) ? $plugin['cron'] : [],
            'entries' => is_array($plugin['entries'] ?? null) ? $plugin['entries'] : [],
            'install' => (string)($plugin['install'] ?? ''),
            'uninstall' => (string)($plugin['uninstall'] ?? ''),
            'file' => $file,
        ];
        foreach (['hooks', 'routes', 'admin_tabs'] as $map) {
            $items = [];
            foreach ($base[$map] as $name => $fn) if (is_string($name) && is_string($fn) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $fn)) $items[$name] = $fn;
            $base[$map] = $items;
        }
        $base['links'] = self::plugin_links_normalize($base['links']);
        $entries = [];
        foreach ($base['entries'] as $entry => $enabled) {
            $entry = (string)$entry;
            $hook = self::plugin_entry_hook_name($entry);
            if ($hook !== '' && (isset($base['hooks'][$hook]) || !empty($base['links'][$entry]))) $entries[$entry] = !empty($enabled);
        }
        $base['entries'] = $entries;
        $assets = [];
        $plugin_dir = dirname($file);
        foreach (['css', 'js'] as $type) {
            $asset = $base['assets'][$type] ?? null;
            if (is_string($asset) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $asset)) {
                $assets[$type] = $asset;
                continue;
            }
            if (is_array($asset)) {
                $path = $asset['file'] ?? null;
                if (is_string($path)) {
                    $path = trim(str_replace('\\', '/', $path));
                    if ($path !== '' && $path[0] !== '/' && preg_match('#(^|/)\.\.?(/|$)#', $path) !== 1 && !str_contains($path, "\0")) {
                        $assets[$type] = ['file' => $path];
                        continue;
                    }
                }
            }
            $conventional = 'plugin.' . $type;
            if (is_file($plugin_dir . '/' . $conventional)) $assets[$type] = ['file' => $conventional];
        }
        $base['assets'] = $assets;
        $cron = [];
        foreach ($base['cron'] as $name => $task) {
            if (!is_string($name) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $name) !== 1 || !is_array($task)) continue;
            $callback = (string)($task['callback'] ?? '');
            $interval = $task['interval'] ?? 0;
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $callback) !== 1) continue;
            if (is_string($interval) && !is_numeric($interval)) {
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $interval) !== 1) continue;
            } else {
                $interval = (int)$interval;
                if ($interval < 60) continue;
                $interval = min(31536000, $interval);
            }
            $cron[$name] = ['callback' => $callback, 'interval' => $interval];
        }
        $base['cron'] = $cron;
        foreach (['install', 'uninstall'] as $key) if ($base[$key] !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $base[$key]) !== 1) $base[$key] = '';
        return $base;
    }

    private static function plugin_link_ctx_keys(): array
    {
        return ['uid', 'self', 'active', 'forum_id', 'query', 'page', 'user.id', 'user.username'];
    }

    private static function plugin_link_url_valid(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x1f\x7f]/', $url) === 1) return false;
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) === 1 && preg_match('/^https?:/i', $url) !== 1) return false;
        return true;
    }

    private static function plugin_link_icon_html(string $html): string
    {
        $html = trim($html);
        if ($html === '' || strlen($html) > 1600) return '';
        if (str_starts_with($html, '<svg') !== true || str_ends_with($html, '</svg>') !== true) return '';
        if (preg_match('/<\s*(?!\/?\s*(?:svg|g|path|circle|ellipse|rect|line|polyline|polygon|defs|linearGradient|radialGradient|stop|clipPath|mask|title|desc|text|tspan)\b)[a-z]/i', $html) === 1) return '';
        if (preg_match('/\bon[a-z]+\s*=|javascript:|<use\b|href\s*=|xlink|style\s*=|@import/i', $html) === 1) return '';
        return $html;
    }

    private static function plugin_links_normalize(mixed $links): array
    {
        if (!is_array($links)) return [];
        $definitions = self::plugin_entry_definitions();
        $out = [];
        foreach ($links as $entry => $items) {
            $entry = (string)$entry;
            if (empty($definitions[$entry]['links']) || !is_array($items)) continue;
            $tab = self::plugin_entry_is_tab($entry);
            $rows = [];
            foreach ($items as $item) {
                if (!is_array($item) || count($rows) >= 20) continue;
                $text = $item['text'] ?? $item['label'] ?? '';
                $text = is_scalar($text) ? trim(cut(strip_tags((string)$text), 60)) : '';
                $text_config = is_scalar($item['text_config'] ?? null) ? trim((string)$item['text_config']) : '';
                if ($text_config !== '' && preg_match('/^[a-z0-9_]{1,64}$/', $text_config) !== 1) $text_config = '';
                if ($text === '' && $text_config === '') continue;
                $row = ['text' => $text];
                if ($text_config !== '') $row['text_config'] = $text_config;
                $url = is_scalar($item['url'] ?? null) ? trim((string)$item['url']) : '';
                $route = is_scalar($item['route'] ?? null) ? trim((string)$item['route']) : '';
                if ($url !== '') {
                    if (!self::plugin_link_url_valid($url)) continue;
                    $row['url'] = cut($url, 512);
                } elseif ($route !== '') {
                    if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $route) !== 1) continue;
                    $row['route'] = $route;
                    $params = [];
                    foreach ((array)($item['params'] ?? []) as $key => $value) {
                        if (!is_string($key) || preg_match('/^[a-z0-9_]{1,32}$/', $key) !== 1 || !is_scalar($value)) continue;
                        if (count($params) >= 10) break;
                        if (is_string($value) && preg_match('/^\{([a-z0-9_]{1,32}(?:\.[a-z0-9_]{1,32})?)\}$/', $value, $pm)) {
                            if (!in_array($pm[1], self::plugin_link_ctx_keys(), true)) continue;
                            $params[$key] = $value;
                            continue;
                        }
                        $params[$key] = is_bool($value) ? (int)$value : $value;
                    }
                    if ($params) $row['params'] = $params;
                } else continue;
                $key = is_scalar($item['key'] ?? null) ? trim((string)$item['key']) : '';
                if ($key === '' && $tab) $key = $route;
                if ($key !== '') {
                    if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $key) !== 1) continue;
                    $row['key'] = $key;
                } elseif ($tab) continue;
                if ($tab) {
                    foreach (['before', 'after'] as $position) {
                        $anchor = trim((string)($item[$position] ?? ''));
                        if ($anchor !== '' && preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $anchor) === 1) $row[$position] = $anchor;
                    }
                }
                $icon = is_scalar($item['icon'] ?? null) ? trim((string)$item['icon']) : '';
                if ($icon !== '') {
                    if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $icon) !== 1) continue;
                    $row['icon'] = $icon;
                }
                $icon_html = is_scalar($item['icon_html'] ?? null) ? self::plugin_link_icon_html((string)$item['icon_html']) : '';
                if ($icon_html !== '') $row['icon_html'] = $icon_html;
                $badge = trim(cut(strip_tags((string)($item['badge'] ?? '')), 20));
                if ($badge !== '') $row['badge'] = $badge;
                if (!empty($item['badge_dot'])) $row['badge_dot'] = true;
                $when = [];
                $raw_when = is_array($item['when'] ?? null) ? $item['when'] : [];
                foreach (['login', 'self'] as $flag) if (!empty($raw_when[$flag])) $when[$flag] = true;
                if (array_key_exists('admin', $raw_when)) {
                    if ($raw_when['admin'] === false) $when['admin'] = false;
                    elseif (!empty($raw_when['admin'])) $when['admin'] = true;
                }
                $rules = [];
                $raw_config = $raw_when['config'] ?? null;
                foreach (is_array($raw_config) && array_is_list($raw_config) ? $raw_config : [$raw_config] as $rule) {
                    if (is_string($rule) && preg_match('/^[a-z0-9_]{1,64}$/', $rule) === 1) {
                        $rules[] = ['key' => $rule, 'default' => false];
                        continue;
                    }
                    if (!is_array($rule)) continue;
                    $config_key = (string)($rule['key'] ?? '');
                    if (preg_match('/^[a-z0-9_]{1,64}$/', $config_key) !== 1) continue;
                    $condition = ['key' => $config_key, 'default' => !empty($rule['default'])];
                    if (array_key_exists('equals', $rule) && (is_bool($rule['equals']) || is_scalar($rule['equals']))) $condition['equals'] = $rule['equals'];
                    $rules[] = $condition;
                    if (count($rules) >= 8) break;
                }
                if ($rules) $when['config'] = $rules;
                $ctx_rules = [];
                $raw_ctx = $raw_when['ctx'] ?? null;
                foreach (is_array($raw_ctx) && array_is_list($raw_ctx) ? $raw_ctx : [$raw_ctx] as $rule) {
                    if (!is_array($rule)) continue;
                    $ctx_key = (string)($rule['key'] ?? '');
                    if (preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)?$/', $ctx_key) !== 1 || strlen($ctx_key) > 40) continue;
                    $condition = ['key' => $ctx_key, 'default' => !empty($rule['default'])];
                    if (array_key_exists('equals', $rule) && (is_bool($rule['equals']) || is_scalar($rule['equals']))) $condition['equals'] = $rule['equals'];
                    $ctx_rules[] = $condition;
                    if (count($ctx_rules) >= 8) break;
                }
                if ($ctx_rules) $when['ctx'] = $ctx_rules;
                if ($when) $row['when'] = $when;
                $rows[] = $row;
            }
            if ($rows) $out[$entry] = $rows;
        }
        return $out;
    }

    public static function plugin_files(): array
    {
        $files = glob(PLUGIN_DIR . '/*/plugin.php') ?: [];
        sort($files);
        return array_values(array_filter($files, 'is_file'));
    }

    private static function plugin_assets_source_sig(?array $plugins = null): string
    {
        $plugins ??= self::plugins();
        $parts = [];
        foreach ($plugins as $id => $plugin) {
            $plugin['assets'] = self::plugin_assets_resolve($plugin);
            $source = (string)($plugin['file'] ?? '');
            $dir = $source !== '' ? dirname($source) : PLUGIN_DIR . '/' . (string)$id;
            foreach (['css', 'js'] as $type) {
                $asset = $plugin['assets'][$type] ?? null;
                if (!is_array($asset)) continue;
                $file = trim(str_replace('\\', '/', (string)($asset['file'] ?? '')));
                $stat = $file !== '' ? @stat($dir . '/' . $file) : false;
                $parts[] = (string)$id . ':' . $type . ':' . $file . ':' . ($stat ? (int)$stat['mtime'] . ':' . (int)$stat['size'] : '0');
            }
        }
        return hash('sha256', implode('|', $parts));
    }

    public static function plugin_assets_manifest(): array
    {
        if (is_array(self::$asset_manifest_cache)) return self::$asset_manifest_cache;
        if (setting('plugin_assets_dirty', '1') === '1' || !is_file(PLUGIN_CSS_FILE) || !is_file(PLUGIN_JS_FILE)) {
            try {
                return self::$asset_manifest_cache = self::plugin_assets_rebuild();
            } catch (Throwable $e) {
                debug_log_write('插件资源生成失败', $e);
                return self::$asset_manifest_cache = [];
            }
        }
        if (self::plugin_assets_source_sig() !== (string)setting('plugin_assets_source_sig')) {
            try {
                return self::$asset_manifest_cache = self::plugin_assets_rebuild();
            } catch (Throwable $e) {
                debug_log_write('插件资源生成失败', $e);
            }
        }
        return self::$asset_manifest_cache = [
            'css' => setting('plugin_assets_css_hash'),
            'css_size' => (int)setting('plugin_assets_css_size'),
            'js' => setting('plugin_assets_js_hash'),
            'js_size' => (int)setting('plugin_assets_js_size'),
        ];
    }

    public static function plugin_assets_mark_dirty(): void
    {
        self::$asset_manifest_cache = null;
        save_settings_values(['plugin_assets_dirty' => '1']);
    }

    private static function plugin_assets_refresh(string $id): void
    {
        try {
            self::plugin_assets_rebuild([$id]);
        } catch (Throwable $e) {
            self::plugin_assets_mark_dirty();
            debug_log_write('插件资源更新失败', $e);
        }
    }

    private static function plugin_assets_resolve(array $plugin): array
    {
        $assets = is_array($plugin['assets'] ?? null) ? $plugin['assets'] : [];
        $id = (string)($plugin['id'] ?? '');
        if (!self::plugin_id_valid($id)) return $assets;
        $source = (string)($plugin['file'] ?? '');
        $dir = $source !== '' ? dirname($source) : PLUGIN_DIR . '/' . $id;
        foreach (['css', 'js'] as $type) {
            if (array_key_exists($type, $assets)) continue;
            if (is_file($dir . '/plugin.' . $type)) $assets[$type] = ['file' => 'plugin.' . $type];
        }
        return $assets;
    }

    public static function plugin_asset_write(string $file, string $content): void
    {
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
        if (is_writable(dirname($file)) && file_put_contents($tmp, $content, LOCK_EX) !== false) {
            if (@rename($tmp, $file)) return;
            @unlink($tmp);
        }
        if (file_put_contents($file, $content, LOCK_EX) === false) throw new RuntimeException('插件资源文件不可写：' . basename($file));
    }

    public static function plugin_assets_rebuild(?array $only_ids = null): array
    {
        if ($only_ids !== null) {
            $only_ids = array_values(array_unique(array_filter(array_map('strval', $only_ids), 'plugin_id_valid')));
            if ($only_ids === []) $only_ids = null;
        }
        $plugins = [];
        foreach (self::plugins() as $plugin) {
            if (!self::plugin_enabled($plugin)) continue;
            $plugin['assets'] = self::plugin_assets_resolve($plugin);
            $plugins[(string)$plugin['id']] = $plugin;
        }
        $previous = plugin_json_decode(setting('plugin_assets_ondemand'));
        $previous = is_array($previous) ? $previous : [];
        $ondemand = $only_ids === null ? [] : $previous;
        $bundle_dirty = $only_ids === null || (string)setting('plugin_assets_dirty', '0') === '1';
        $targets = $only_ids === null ? array_keys($plugins) : $only_ids;
        foreach ($targets as $id) {
            $plugin = $plugins[$id] ?? null;
            $previous_entry = is_array($previous[$id] ?? null) ? $previous[$id] : null;
            $types = [];
            if ($plugin && !empty($plugin['assets'])) {
                foreach (['css', 'js'] as $type) {
                    if (self::plugin_asset_mode($plugin, $type) === 'ondemand') $types[] = $type;
                }
            }
            if ($types) {
                $ondemand[$id] = self::plugin_asset_ondemand_write($plugin, $types);
                if (($previous_entry === null ? [] : array_keys($previous_entry)) !== $types) $bundle_dirty = true;
                continue;
            }
            if (!$plugin || !empty($plugin['assets']) || $previous_entry !== null) $bundle_dirty = true;
            if ($previous_entry !== null) {
                self::plugin_asset_remove((string)$id);
                unset($ondemand[$id]);
            }
        }
        if ($only_ids === null) {
            foreach (array_keys($previous) as $id) {
                if (isset($ondemand[$id])) continue;
                self::plugin_asset_remove((string)$id);
            }
        }
        $manifest = null;
        if ($bundle_dirty) {
            $chunks = ['css' => [], 'js' => []];
            foreach ($plugins as $plugin) {
                if (empty($plugin['assets'])) continue;
                foreach (['css', 'js'] as $type) {
                    if (self::plugin_asset_mode($plugin, $type) !== 'common') continue;
                    $chunk = self::plugin_asset_chunk($plugin, $type);
                    if ($chunk !== '') $chunks[$type][] = $chunk;
                }
            }
            $manifest = [];
            foreach (['css' => PLUGIN_CSS_FILE, 'js' => PLUGIN_JS_FILE] as $key => $file) {
                $content = implode("\n", $chunks[$key]) . ($chunks[$key] ? "\n" : '');
                self::plugin_asset_write($file, $content);
                $manifest[$key] = hash('sha256', $content);
                $manifest[$key . '_size'] = strlen($content);
            }
            save_settings_values([
                'plugin_assets_css_hash' => (string)($manifest['css'] ?? ''),
                'plugin_assets_css_size' => (string)(int)($manifest['css_size'] ?? 0),
                'plugin_assets_js_hash' => (string)($manifest['js'] ?? ''),
                'plugin_assets_js_size' => (string)(int)($manifest['js_size'] ?? 0),
            ]);
        } else {
            $manifest = [
                'css' => (string)setting('plugin_assets_css_hash'),
                'css_size' => (int)setting('plugin_assets_css_size'),
                'js' => (string)setting('plugin_assets_js_hash'),
                'js_size' => (int)setting('plugin_assets_js_size'),
            ];
        }
        save_settings_values([
            'plugin_assets_ondemand' => plugin_json_encode($ondemand),
            'plugin_assets_dirty' => '0',
            'plugin_assets_source_sig' => self::plugin_assets_source_sig($plugins),
        ]);
        return self::$asset_manifest_cache = $manifest;
    }

    private static function plugin_asset_file_content(array $plugin, string $relative): string
    {
        $id = (string)($plugin['id'] ?? '');
        if (!self::plugin_id_valid($id)) return '';
        $relative = trim(str_replace('\\', '/', $relative));
        if ($relative === '' || $relative[0] === '/' || preg_match('#(^|/)\.\.?(/|$)#', $relative) === 1 || str_contains($relative, "\0")) return '';
        $base = PLUGIN_DIR . '/' . $id;
        if (is_link($base) || is_link($base . '/' . $relative)) return '';
        $root = realpath($base);
        $file = realpath($base . '/' . $relative);
        if ($root === false || $file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) return '';
        $size = @filesize($file);
        if ($size === false || $size > PLUGIN_UPLOAD_MAX) return '';
        return (string)@file_get_contents($file);
    }

    private static function plugin_asset_chunk(array $plugin, string $type): string
    {
        $asset = $plugin['assets'][$type] ?? null;
        if (is_array($asset)) {
            $content = trim(self::plugin_asset_file_content($plugin, (string)($asset['file'] ?? '')));
        } elseif (is_string($asset)) {
            $content = trim((string)self::plugin_call($plugin, function () use ($asset): string {
                return self::plugin_callback_exists($asset) ? (string)$asset() : '';
            }));
        } else {
            return '';
        }
        if ($content === '') return '';
        $id = (string)($plugin['id'] ?? '');
        if ($type === 'js') return '/* ' . $id . " */\n(function(){try{\n" . $content . "\n}catch(_bbs1Err){console.error('[" . $id . "]',_bbs1Err)}})();";
        return '/* ' . $id . " */\n" . $content;
    }

    private static function plugin_asset_ondemand_write(array $plugin, array $types): array
    {
        $id = (string)($plugin['id'] ?? '');
        if (!is_dir(PLUGIN_ASSET_DIR) && !@mkdir(PLUGIN_ASSET_DIR, 0755, true) && !is_dir(PLUGIN_ASSET_DIR)) {
            throw new RuntimeException('插件资源目录不可写');
        }
        $entry = [];
        foreach (['css', 'js'] as $type) {
            $file = PLUGIN_ASSET_DIR . '/' . $id . '.' . $type;
            if (!in_array($type, $types, true)) {
                if (is_file($file)) @unlink($file);
                continue;
            }
            $content = self::plugin_asset_chunk($plugin, $type);
            if ($content === '') {
                if (is_file($file)) @unlink($file);
                $entry[$type] = ['hash' => '', 'size' => 0];
                continue;
            }
            self::plugin_asset_write($file, $content);
            $entry[$type] = ['hash' => hash('sha256', $content), 'size' => strlen($content)];
        }
        return $entry;
    }

    private static function plugin_asset_remove(string $id): void
    {
        if (!self::plugin_id_valid($id)) return;
        foreach (['css', 'js'] as $type) {
            $file = PLUGIN_ASSET_DIR . '/' . $id . '.' . $type;
            if (is_file($file)) @unlink($file);
        }
    }

    private static function plugin_assets_mode_normalize(mixed $mode): array|string
    {
        if (!is_array($mode)) return (string)$mode === 'ondemand' ? 'ondemand' : '';
        $ondemand = [];
        foreach (['css', 'js'] as $type) {
            if (is_string($mode[$type] ?? null) && $mode[$type] === 'ondemand') $ondemand[$type] = 'ondemand';
        }
        if (!$ondemand) return '';
        return count($ondemand) === 2 ? 'ondemand' : $ondemand;
    }

    private static function plugin_asset_mode(array $plugin, string $type): string
    {
        $mode = $plugin['assets_mode'] ?? '';
        if (is_array($mode)) $mode = $mode[$type] ?? '';
        return (string)$mode === 'ondemand' ? 'ondemand' : 'common';
    }

    private static function plugin_assets_ondemand_any(array $plugin): bool
    {
        return self::plugin_asset_mode($plugin, 'css') === 'ondemand' || self::plugin_asset_mode($plugin, 'js') === 'ondemand';
    }

    public static function plugin_asset_require(string $id, string $type = ''): array
    {
        if (!self::plugin_id_valid($id)) return [];
        $plugin = self::plugins()[$id] ?? null;
        if (!$plugin || !self::plugin_enabled($plugin)) return [];
        $plugin['assets'] = self::plugin_assets_resolve($plugin);
        if (empty($plugin['assets'])) return [];
        $types = in_array($type, ['css', 'js'], true) ? [$type] : ['css', 'js'];
        $types = array_values(array_filter($types, fn(string $item): bool => self::plugin_asset_mode($plugin, $item) === 'ondemand'));
        if (!$types) return [];
        foreach ($types as $item) self::$asset_required[$id][$item] = true;
        $handles = [];
        foreach ($types as $item) {
            foreach (self::plugin_assets_ondemand_items($item)[$item] ?? [] as $handle) {
                if ((string)($handle['id'] ?? '') === $id) $handles[$item][] = $handle;
            }
        }
        return $handles;
    }

    public static function plugin_route_owner(string $route): string
    {
        if ($route === '') return '';
        foreach (self::plugins() as $plugin) {
            if (!self::plugin_enabled($plugin)) continue;
            if (array_key_exists($route, (array)($plugin['routes'] ?? []))) return (string)($plugin['id'] ?? '');
        }
        return '';
    }

    private static function plugin_assets_ondemand_manifest(bool $refresh = false): array
    {
        if ($refresh) self::$asset_ondemand_cache = null;
        if (is_array(self::$asset_ondemand_cache)) return self::$asset_ondemand_cache;
        $decoded = plugin_json_decode(setting('plugin_assets_ondemand'));
        return self::$asset_ondemand_cache = is_array($decoded) ? $decoded : [];
    }

    public static function plugin_assets_html(string $type): string
    {
        if (!in_array($type, ['css', 'js'], true)) return '';
        return plugin_asset_tag($type) . self::plugin_assets_ondemand_html($type);
    }

    public static function plugin_assets_ondemand_html(string $type): string
    {
        if (!in_array($type, ['css', 'js'], true)) return '';
        $html = '';
        foreach (self::plugin_assets_ondemand_items($type)[$type] ?? [] as $item) {
            $url = h((string)$item['url']);
            $html .= $type === 'css'
                ? '<link rel="stylesheet" href="' . $url . '">'
                : '<script src="' . $url . '" defer></script>';
        }
        return $html;
    }

    public static function plugin_assets_handles(): array
    {
        return self::plugin_assets_ondemand_items();
    }

    public static function plugin_static_url(string $id, string $path): string
    {
        $path = ltrim(str_replace('\\', '/', trim($path)), '/');
        $file = self::plugin_static_path($id, $path);
        if ($file === '') return '';
        $params = ['id' => $id, 'f' => $path, 'v' => self::plugin_static_version($id, $path, $file)];
        if (setting('pretty_url', '0') === '1') return route_url('plugin_static', $params);
        return append_url_query(asset_url('index.php'), ['a' => 'plugin_static'] + $params);
    }

    public static function plugin_static_page(): void
    {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            http_response_code(405);
            header('Allow: GET, HEAD');
            exit;
        }
        $id = (string)($_GET['id'] ?? '');
        $path = (string)($_GET['f'] ?? '');
        $file = self::plugin_static_path($id, $path);
        if ($file === '') {
            http_response_code(404);
            exit;
        }
        $path = ltrim(str_replace('\\', '/', trim($path)), '/');
        $version = self::plugin_static_version($id, $path, $file);
        $size = (int)filesize($file);
        $etag = '"' . $version . '"';
        $mime = self::plugin_static_mime(strtolower(pathinfo($file, PATHINFO_EXTENSION)));
        $range = self::plugin_static_range((string)($_SERVER['HTTP_RANGE'] ?? ''), $size);
        $immutable = hash_equals($version, (string)($_GET['v'] ?? ''));
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        header('ETag: ' . $etag);
        header('Cache-Control: ' . ($immutable ? 'public, max-age=31536000, immutable' : 'public, max-age=3600'));
        if ($range === false) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        if ($range === null && trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            exit;
        }
        $start = 0;
        $length = $size;
        if (is_array($range)) {
            [$start, $length] = $range;
            http_response_code(206);
            header('Content-Range: bytes ' . $start . '-' . ($start + $length - 1) . '/' . $size);
        }
        header('Content-Length: ' . $length);
        if ($method === 'HEAD' || $length === 0) exit;
        while (ob_get_level() > 0) @ob_end_clean();
        $handle = @fopen($file, 'rb');
        if ($handle === false) exit;
        if ($start > 0 && fseek($handle, $start) !== 0) {
            fclose($handle);
            exit;
        }
        $remaining = $length;
        while ($remaining > 0 && !feof($handle)) {
            $chunk = fread($handle, min(262144, $remaining));
            if ($chunk === false || $chunk === '') break;
            $remaining -= strlen($chunk);
            echo $chunk;
            flush();
        }
        fclose($handle);
        exit;
    }

    private static function plugin_static_path(string $id, string $path): string
    {
        if (!self::plugin_id_valid($id)) return '';
        $path = trim(str_replace('\\', '/', $path));
        if ($path === '' || $path[0] === '/' || strlen($path) > 1024) return '';
        if (preg_match('#(^|/)\.\.?(/|$)#', $path) === 1 || preg_match('#(^|/)\.#', $path) === 1 || str_contains($path, "\0")) return '';
        if (preg_match('#\.(php|phtml|phar|pht|htaccess|htpasswd|inc|ini|conf|cfg|env|sql|sh|bash|zsh|py|pl|rb|cgi|exe|bat|cmd|com|dll|so|dylib)(/|$)#i', $path) === 1) return '';
        $base = PLUGIN_DIR . '/' . $id;
        if (is_link($base)) return '';
        $candidate = $base . '/' . $path;
        if (is_link($candidate)) return '';
        $root = realpath($base);
        $file = realpath($candidate);
        if ($root === false || $file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) return '';
        return $file;
    }

    private static function plugin_static_version(string $id, string $path, string $file): string
    {
        $stat = @stat($file);
        return substr(hash('sha256', $id . '|' . $path . '|' . ($stat ? (int)$stat['mtime'] . ':' . (int)$stat['size'] : '')), 0, 16);
    }

    private static function plugin_static_range(string $header, int $size): array|false|null
    {
        $header = trim($header);
        if ($header === '') return null;
        if (preg_match('/^bytes=(\d*)-(\d*)$/i', $header, $m) !== 1) return null;
        $start = $m[1] !== '' ? (int)$m[1] : -1;
        $end = $m[2] !== '' ? (int)$m[2] : -1;
        if ($start < 0 && $end < 0) return null;
        if ($size < 1) return false;
        if ($start < 0) {
            if ($end < 1) return false;
            $length = min($size, $end);
            $start = $size - $length;
            $end = $size - 1;
        } else {
            if ($start >= $size) return false;
            if ($end < 0 || $end >= $size) $end = $size - 1;
            if ($end < $start) return false;
        }
        return [$start, $end - $start + 1];
    }

    private static function plugin_static_mime(string $ext): string
    {
        return match ($ext) {
            'css' => 'text/css; charset=utf-8',
            'js', 'mjs' => 'text/javascript; charset=utf-8',
            'json', 'map' => 'application/json; charset=utf-8',
            'txt', 'md' => 'text/plain; charset=utf-8',
            'html', 'htm' => 'text/html; charset=utf-8',
            'xml' => 'application/xml; charset=utf-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'ico' => 'image/x-icon',
            'bmp' => 'image/bmp',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf' => 'font/ttf',
            'otf' => 'font/otf',
            'eot' => 'application/vnd.ms-fontobject',
            'pdf' => 'application/pdf',
            'wasm' => 'application/wasm',
            'zip' => 'application/zip',
            'gz' => 'application/gzip',
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'aac' => 'audio/aac',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'ogg' => 'audio/ogg',
            'wav' => 'audio/wav',
            default => 'application/octet-stream',
        };
    }

    private static function plugin_assets_ondemand_items(?string $only = null): array
    {
        $items = [];
        foreach (['css', 'js'] as $type) {
            if ($only !== null && $type !== $only) continue;
            $required = [];
            foreach (self::$asset_required as $id => $types) {
                if (!empty($types[$type])) $required[] = (string)$id;
            }
            if (!$required) continue;
            $manifest = self::plugin_assets_ondemand_manifest();
            $missing = [];
            foreach ($required as $id) {
                $entry = $manifest[$id][$type] ?? null;
                if (!is_array($entry)) {
                    $missing[] = $id;
                    continue;
                }
                if ((int)($entry['size'] ?? 0) > 0 && !is_file(PLUGIN_ASSET_DIR . '/' . $id . '.' . $type)) $missing[] = $id;
            }
            if ($missing && !self::$asset_missing_retry) {
                self::$asset_missing_retry = true;
                try {
                    self::plugin_assets_rebuild($missing);
                    $manifest = self::plugin_assets_ondemand_manifest(true);
                } catch (Throwable $e) {
                    debug_log_write('插件资源生成失败', $e);
                }
            }
            foreach ($required as $id) {
                $entry = $manifest[$id][$type] ?? null;
                if (!is_array($entry) || (int)($entry['size'] ?? 0) < 1) continue;
                $items[$type][] = [
                    'id' => $id,
                    'type' => $type,
                    'url' => asset_url('app/assets/plugins/' . $id . '.' . $type) . '?v=' . (string)($entry['hash'] ?? ''),
                ];
            }
        }
        return $items;
    }

    public static function plugin_registry_sync(?array $only_ids = null, bool $force = false): array
    {
        if ($only_ids !== null) {
            $only_ids = array_values(array_unique(array_filter(array_map('strval', $only_ids), 'plugin_id_valid')));
            if ($only_ids === []) $only_ids = null;
        }
        $only_lookup = $only_ids === null ? null : array_flip($only_ids);
        app_db_ensure_columns('app_plugins', [
            'code_size' => 'INTEGER NOT NULL DEFAULT 0',
            'code_mtime' => 'INTEGER NOT NULL DEFAULT 0',
        ]);
        $existing = [];
        foreach (q("SELECT * FROM app_plugins")->fetchAll() as $row) $existing[(string)$row['id']] = $row;
        $synced = [];
        $changed = [];
        $disable = function (string $id, string $file, string $reason) use (&$existing, &$synced, &$changed): void {
            if (!self::plugin_id_valid($id) || $id === 'plugin_market') return;
            $old = $existing[$id] ?? [];
            $stat = is_file($file) ? @stat($file) : false;
            $code_hash = is_file($file) ? (hash_file('sha256', $file) ?: '') : '';
            app_db_upsert('app_plugins', [
                'id' => $id,
                'name' => (string)($old['name'] ?? $id),
                'version' => (string)($old['version'] ?? ''),
                'file' => ltrim(str_replace(APP_ROOT, '', $file), '/'),
                'code_hash' => $code_hash,
                'code_size' => $stat ? (int)$stat['size'] : 0,
                'code_mtime' => $stat ? (int)$stat['mtime'] : 0,
                'manifest_json' => (string)($old['manifest_json'] ?? '{}'),
                'config_json' => (string)($old['config_json'] ?? '{}'),
                'entries_json' => (string)($old['entries_json'] ?? '{}'),
                'enabled' => 0,
                'status' => 'error',
                'disabled_reason' => $reason,
                'installed_at' => (int)($old['installed_at'] ?? 0) ?: now(),
                'updated_at' => (string)($old['code_hash'] ?? '') === $code_hash ? ((int)($old['updated_at'] ?? 0) ?: now()) : now(),
            ], ['id']);
            q("UPDATE app_cron_tasks SET enabled=0 WHERE plugin_id=?", [$id]);
            $synced[$id] = true;
            $changed[$id] = true;
        };
        $files = self::plugin_files();
        foreach ($files as $file) {
            $id = basename(dirname($file));
            if ($id === 'plugin_market') continue;
            if ($only_lookup !== null && !isset($only_lookup[$id])) {
                $synced[$id] = true;
                continue;
            }
            $old = $existing[$id] ?? [];
            $stat = @stat($file);
            $size = $stat ? (int)$stat['size'] : 0;
            $mtime = $stat ? (int)$stat['mtime'] : 0;
            $code_hash = (string)($old['code_hash'] ?? '');
            if ($force || $code_hash === '' || (int)($old['code_size'] ?? 0) !== $size || (int)($old['code_mtime'] ?? 0) !== $mtime) {
                $code_hash = hash_file('sha256', $file) ?: '';
            }

            if (!$force && $code_hash !== '' && (string)($old['code_hash'] ?? '') === $code_hash && self::plugin_registry_row($old)) {
                if ((int)($old['code_size'] ?? 0) !== $size || (int)($old['code_mtime'] ?? 0) !== $mtime) {
                    q('UPDATE app_plugins SET code_size=?,code_mtime=? WHERE id=?', [$size, $mtime, $id]);
                }
                $synced[$id] = true;
                continue;
            }
            if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
            $source = @file_get_contents($file);
            $parse_error = null;
            $raw = is_string($source) ? self::plugin_manifest_code_parse($source, $file, $parse_error) : null;
            if ($raw === null) {
                $disable($id, $file, is_string($source) ? (string)$parse_error : '插件文件不可读');
                continue;
            }
            if (!is_array($raw)) {
                $disable($id, $file, '插件定义格式无效');
                continue;
            }
            $plugin = self::plugin_manifest_validate($raw, $file);
            if (!$plugin) {
                $disable($id, $file, '插件定义校验失败');
                continue;
            }
            $id = (string)$plugin['id'];
            $old = $existing[$id] ?? [];
            $installed_at = (int)($old['installed_at'] ?? 0) ?: now();
            $updated_at = isset($old['updated_at']) && (string)($old['code_hash'] ?? '') === $code_hash
                ? (int)$old['updated_at']
                : now();
            $config = plugin_json_decode($old['config_json'] ?? '') ?? [];
            $entries = isset($old['entries_json']) ? plugin_json_decode($old['entries_json']) ?? [] : [];
            foreach (self::plugin_entry_definitions() as $entry => $definition) {
                if ((!isset($plugin['hooks'][$definition['hook']]) && empty($plugin['links'][$entry])) || array_key_exists($entry, $entries)) continue;
                $entries[$entry] = !array_key_exists($entry, (array)$plugin['entries']) || !empty($plugin['entries'][$entry]);
            }
            $enabled = isset($old['enabled']) ? (int)$old['enabled'] : 0;
            app_db_upsert('app_plugins', [
                'id' => $id,
                'name' => (string)$plugin['name'],
                'version' => (string)$plugin['version'],
                'file' => ltrim(str_replace(APP_ROOT, '', $file), '/'),
                'code_hash' => $code_hash,
                'code_size' => $size,
                'code_mtime' => $mtime,
                'manifest_json' => plugin_json_encode(array_intersect_key($plugin, array_flip(['description', 'author', 'hooks', 'links', 'routes', 'admin_tabs', 'assets', 'assets_mode', 'cron', 'install', 'uninstall']))),
                'config_json' => plugin_json_encode($config),
                'entries_json' => plugin_json_encode($entries),
                'enabled' => $enabled,
                'status' => $enabled ? 'enabled' : 'disabled',
                'disabled_reason' => (string)($old['disabled_reason'] ?? ''),
                'installed_at' => $installed_at,
                'updated_at' => $updated_at,
            ], ['id']);
            $synced[$id] = true;
            $changed[$id] = true;
        }
        if ($only_ids === null) {
            foreach (array_keys($existing) as $id) {
                if (isset($synced[$id])) continue;
                q("DELETE FROM app_cron_tasks WHERE plugin_id=?", [$id]);
                q("DELETE FROM app_plugins WHERE id=?", [$id]);
            }
        }
        $plugins = self::plugin_registry(null, true);
        self::plugins(true);
        foreach ($plugins as $plugin) {
            $pid = (string)($plugin['id'] ?? '');
            if ($only_ids !== null) {

                if (!isset($changed[$pid])) continue;
            } elseif (!isset($changed[$pid]) && !self::plugin_enabled($plugin)) {
                continue;
            }
            Cron::plugin_cron_sync($plugin);
        }
        return $plugins;
    }

    public static function admin_plugins_handle_post(): void
    {
        $plugin_action = (string)($_POST['plugin_action'] ?? '');
        $plugin_id = (string)($_POST['plugin_id'] ?? '');
        $message = '';
        $refresh_after_response = false;
        $redirect_after_response = false;
        $redirect_url = admin_url(['tab' => 'plugins']);
        if ($plugin_action === 'sync') {
            save_settings_values(['plugin_sync_pending' => '1']);
            $message = '插件已同步';
            $refresh_after_response = true;
        } elseif ($plugin_action === 'upload') {
            $plugin = self::plugin_upload((array)($_FILES['plugin_file'] ?? []));
            $uploaded_id = (string)$plugin['id'];
            $pruned = array_values(array_filter((array)($plugin['pruned'] ?? []), 'is_string'));
            $enable_token = hash_hmac('sha256', 'plugin-upload-enable|' . $uploaded_id, csrf_token());
            $redirect_url = admin_url([
                'tab' => 'plugins',
                'plugin_action' => 'enable_uploaded',
                'plugin_id' => $uploaded_id,
                'enable_token' => $enable_token,
            ]);
            $message = '插件 ' . $uploaded_id . ' 已上传，正在同步并启用';
            if ($pruned) $message .= '；已备份并清理旧资源 ' . implode('、', $pruned) . '，如插件仍需这些文件请改用 ZIP 上传完整包';
            $redirect_after_response = true;
        } elseif ($plugin_action === 'enable') {
            self::plugin_set_enabled($plugin_id, true);
            $message = '插件已启用';
        } elseif ($plugin_action === 'disable') {
            self::plugin_set_enabled($plugin_id, false);
            $message = '插件已停用';
        } elseif ($plugin_action === 'uninstall') {
            $keep_data = (string)($_POST['keep_plugin_data'] ?? '1') === '1';
            self::plugin_uninstall($plugin_id, $keep_data);
            $message = $keep_data ? '插件已卸载，PHP脚本已备份，数据已保留' : '插件已卸载，PHP脚本已备份，目录和数据已删除';
        } elseif ($plugin_action === 'entry_toggle') {
            self::plugin_set_entry_enabled($plugin_id, (string)($_POST['entry'] ?? ''), (string)($_POST['entry_enabled'] ?? '0') === '1');
            $message = '插件入口显示已更新';
        } else err('参数错误');
        $view = (string)($_GET['view'] ?? '');
        if (ajax_request()) {
            if ($redirect_after_response) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => 1, 'message' => $message, 'redirect' => $redirect_url], JSON_UNESCAPED_UNICODE);
                exit;
            }
            if ($refresh_after_response) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => 1, 'message' => $message, 'refresh' => 1], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $payload = ['ok' => 1, 'message' => $message];
            $card_scope = (string)($_POST['card_scope'] ?? '');
            if ($card_scope === 'market') {
                $market_view = self::plugin_market_view((string)($_POST['market_view'] ?? ''));
                $market = self::plugin_market_fetch(false, false, '', 0, $market_view);
                $item = is_array($market['plugins'][$plugin_id] ?? null) ? $market['plugins'][$plugin_id] : null;
                $plugins = self::plugin_registry(null, true);
                if ($item) {
                    $needs_update = isset($plugins[$plugin_id]) && self::plugin_market_update_available($plugins[$plugin_id], $item);
                    $payload['card'] = self::admin_plugin_market_card_html($item, $needs_update, $market_view, $plugins);
                } else {
                    $payload['refresh'] = 1;
                }
            } else {
                if ($plugin_action === 'uninstall') {
                    $payload['removed'] = 1;
                } else {
                    $plugins = self::plugin_registry(null, true);
                    $plugin = $plugins[$plugin_id] ?? null;
                    $payload['card'] = is_array($plugin) ? self::admin_plugin_local_card_html($plugin) : '';
                }
                $payload['summary'] = self::admin_plugin_summary_html($plugins ?? self::plugin_registry(null, true));
            }
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($payload, JSON_UNESCAPED_UNICODE);
            exit;
        }
        set_flash($message);
        go($redirect_after_response ? $redirect_url : admin_url(['tab' => 'plugins', 'view' => $view === 'cron' ? $view : null]));
    }

    public static function plugin_enable_uploaded_page(): void
    {
        $id = (string)($_GET['plugin_id'] ?? '');
        $token = (string)($_GET['enable_token'] ?? '');
        $expected = hash_hmac('sha256', 'plugin-upload-enable|' . $id, csrf_token());
        if (!self::plugin_id_valid($id) || !hash_equals($expected, $token)) err('插件启用参数无效');
        self::plugin_set_enabled($id, true);
        set_flash('插件 ' . $id . ' 已上传、同步并启用');
        go(admin_url(['tab' => 'plugins']));
    }


    private static function plugin_sync_pending_mark(string $id): string
    {
        $pending = (string)setting('plugin_sync_pending', '0');
        if ($pending === '1') return '1';
        $ids = [];
        if (str_starts_with($pending, 'p:')) {
            foreach (explode(',', substr($pending, 2)) as $value) {
                if (self::plugin_id_valid($value)) $ids[] = $value;
            }
        }
        $ids[] = $id;
        $ids = array_values(array_unique($ids));
        return count($ids) > 100 ? '1' : 'p:' . implode(',', $ids);
    }

    private static function plugin_force_sync_mark(string $id): string
    {
        $force = (string)setting('plugin_force_sync', '');
        if ($force === '*') return '*';
        $ids = [];
        foreach (explode(',', $force) as $value) {
            if (self::plugin_id_valid($value)) $ids[] = $value;
        }
        $ids[] = $id;
        $ids = array_values(array_unique($ids));
        return count($ids) > 100 ? '*' : implode(',', $ids);
    }

    private static function plugin_force_sync_clear(string $id): void
    {
        if ((string)setting('plugin_force_sync', '') === '*') return;
        $ids = [];
        foreach (explode(',', (string)setting('plugin_force_sync', '')) as $value) {
            if (self::plugin_id_valid($value) && $value !== $id) $ids[] = $value;
        }
        save_settings_values(['plugin_force_sync' => implode(',', $ids)]);
    }

    private static function plugin_upload(array $file): array
    {
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) err($error === UPLOAD_ERR_NO_FILE ? '请选择插件脚本文件或 ZIP' : '插件上传失败');
        $tmp = (string)($file['tmp_name'] ?? '');
        $size = (int)($file['size'] ?? 0);
        if (!is_uploaded_file($tmp) || $size <= 0) err('插件文件无效');
        if ($size > PLUGIN_UPLOAD_MAX) err('插件文件不能超过20MB');
        require_writable_dir(DATA_DIR, 'app/data 目录不可写');
        $upload_file = DATA_DIR . '/' . PLUGIN_UPLOAD_FILE;
        if (!move_uploaded_file($tmp, $upload_file)) err('插件上传失败');
        register_shutdown_function(static function () use ($upload_file): void {
            @unlink($upload_file);
        });
        $handle = @fopen($upload_file, 'rb');
        $magic = $handle ? (string)fread($handle, 4) : '';
        if ($handle) fclose($handle);
        if (in_array($magic, ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"], true)) return self::plugin_upload_zip($upload_file);
        $code = file_get_contents($upload_file);
        if (!is_string($code)) err('插件文件读取失败');
        $id = self::plugin_source_validate($code);
        $dir = rtrim(str_replace('\\', '/', PLUGIN_DIR), '/') . '/' . $id;
        if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) err('插件目录无效');
        if (is_dir($dir)) {
            $source = $dir . '/plugin.php';
            if (is_link($source) || !is_file($source)) err('同名插件目录缺少可备份的 plugin.php');
            if (!is_writable($dir)) err('插件目录不可写');
            self::plugin_backup_php_files($id, $dir);
        } else {
            require_writable_dir(PLUGIN_DIR, 'app/plugins 目录不可写');
            if (!mkdir($dir, 0755)) err('插件目录创建失败');
        }
        $target = $dir . '/plugin.php';
        $target_tmp = $target . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($target_tmp, $code, LOCK_EX) === false || !rename($target_tmp, $target)) {
            @unlink($target_tmp);
            err('插件文件写入失败');
        }
        @chmod($target, 0644);
        if (function_exists('opcache_invalidate')) @opcache_invalidate($target, true);
        $pruned = self::plugin_prune_singlefile_assets($id, $dir, $code);
        $result = self::plugin_upload_commit($id);
        $result['pruned'] = $pruned;
        return $result;
    }

    private static function plugin_upload_zip(string $upload_file): array
    {
        $temp = DATA_DIR . '/plugin-upload-' . bin2hex(random_bytes(6));
        if (!mkdir($temp, 0755, true)) err('插件解压目录创建失败');
        register_shutdown_function(static function () use ($temp): void {
            try {
                self::plugin_remove_directory($temp);
            } catch (Throwable) {
            }
        });
        try {
            self::plugin_zip_extract($upload_file, $temp);
            $root = self::plugin_zip_plugin_root($temp);
            $code = file_get_contents($root . '/plugin.php');
            if (!is_string($code) || trim($code) === '') throw new RuntimeException('插件文件不存在或为空');
            $id = self::plugin_source_validate($code);
            $source = $root . '/plugin.php';
            if (is_link($source) || file_put_contents($source, $code, LOCK_EX) === false) throw new RuntimeException('插件文件写入失败');
            @chmod($source, 0644);
            self::plugin_replace_directory($id, $root);
        } catch (Throwable $e) {
            err('插件压缩包无效：' . $e->getMessage());
        }
        return self::plugin_upload_commit($id);
    }

    private static function plugin_source_normalize(string $code): string
    {
        do {
            $code = ltrim($code, " \t\n\r\0\x0B");
            if (!str_starts_with($code, "\xEF\xBB\xBF")) break;
            $code = substr($code, 3);
        } while (true);
        return $code;
    }

    private static function plugin_source_defined_call(array $tokens, int $index, int &$end): bool
    {
        $token = $tokens[$index] ?? null;
        if (!is_array($token)) return false;
        if ($token[0] === T_STRING) {
            $name = $token[1];
        } elseif ($token[0] === T_NAME_FULLY_QUALIFIED) {
            $name = ltrim($token[1], '\\');
        } else {
            return false;
        }
        if (strcasecmp($name, 'defined') !== 0) return false;
        if (($tokens[$index + 1] ?? null) !== '(') return false;
        $argument = $tokens[$index + 2] ?? null;
        if (!is_array($argument) || $argument[0] !== T_CONSTANT_ENCAPSED_STRING || substr($argument[1], 1, -1) !== 'APP_ROOT') return false;
        if (($tokens[$index + 3] ?? null) !== ')') return false;
        $end = $index + 3;
        return true;
    }

    private static function plugin_source_guard_condition(array $tokens): bool
    {
        $normalized = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === '(' || $token === ')') continue;
            if ($token === '!') {
                $normalized[] = '!';
                continue;
            }
            $end = 0;
            if (self::plugin_source_defined_call($tokens, $i, $end)) {
                $normalized[] = 'defined';
                $i = $end;
                continue;
            }
            if (is_array($token) && $token[0] === T_STRING) {
                $literal = strtolower($token[1]);
                if ($literal === 'true' || $literal === 'false') {
                    $normalized[] = $literal;
                    continue;
                }
            }
            if (is_array($token) && in_array($token[0], [T_IS_IDENTICAL, T_IS_EQUAL, T_IS_NOT_IDENTICAL, T_IS_NOT_EQUAL], true)) {
                $normalized[] = match ($token[0]) {
                    T_IS_IDENTICAL => '===',
                    T_IS_EQUAL => '==',
                    T_IS_NOT_IDENTICAL => '!==',
                    T_IS_NOT_EQUAL => '!=',
                };
                continue;
            }
            return false;
        }
        return in_array($normalized, [
            ['!', 'defined'],
            ['defined', '===', 'false'],
            ['defined', '==', 'false'],
            ['false', '===', 'defined'],
            ['false', '==', 'defined'],
            ['defined', '!==', 'true'],
            ['defined', '!=', 'true'],
            ['true', '!==', 'defined'],
            ['true', '!=', 'defined'],
        ], true);
    }

    private static function plugin_source_guard_exit(array $tokens, int $index): bool
    {
        $token = $tokens[$index] ?? null;
        if (is_array($token) && $token[0] === T_EXIT) return true;
        if ($token !== '{') return false;
        $next = $tokens[$index + 1] ?? null;
        return is_array($next) && $next[0] === T_EXIT;
    }

    private static function plugin_source_guard_valid(string $code): bool
    {
        $tokens = [];
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
            $tokens[] = $token;
        }
        $depth = 0;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
                continue;
            }
            if ($token === '}') {
                $depth = max(0, $depth - 1);
                continue;
            }
            if ($depth !== 0) continue;
            if (is_array($token) && $token[0] === T_RETURN) return false;
            if (!is_array($token) || $token[0] !== T_IF || ($tokens[$i + 1] ?? null) !== '(') continue;
            $condition = [];
            $paren_depth = 1;
            $j = $i + 2;
            for (; $j < $count; $j++) {
                $item = $tokens[$j];
                if ($item === '(') {
                    $paren_depth++;
                    $condition[] = $item;
                    continue;
                }
                if ($item === ')') {
                    $paren_depth--;
                    if ($paren_depth === 0) break;
                    $condition[] = $item;
                    continue;
                }
                $condition[] = $item;
            }
            if ($paren_depth !== 0 || !self::plugin_source_guard_condition($condition)) continue;
            if (self::plugin_source_guard_exit($tokens, $j + 1)) return true;
        }
        return false;
    }

    private static function plugin_source_validate(string &$code): string
    {
        $code = self::plugin_source_normalize($code);
        if (str_starts_with($code, "\xFE\xFF") || str_starts_with($code, "\xFF\xFE") || str_starts_with($code, "\x00\x00\xFE\xFF")) err('插件文件必须保存为 UTF-8 编码');
        if (preg_match('/^<\?php(?:\s|$)/i', $code) !== 1) {
            $prefix = substr($code, 0, 4);
            err('插件文件必须以 <?php 开头' . ($prefix !== '' ? '（首字节 ' . bin2hex($prefix) . '）' : ''));
        }
        $manifest_error = null;
        $manifest = self::plugin_manifest_code_parse($code, PLUGIN_DIR . '/plugin.php', $manifest_error);
        if ($manifest === null) err((string)$manifest_error);
        foreach (['name', 'version', 'description', 'author'] as $key) {
            if (!array_key_exists($key, $manifest) || !is_string($manifest[$key])) err('插件 manifest 缺少 ' . $key);
        }
        $id = (string)($manifest['id'] ?? '');
        if (!self::plugin_id_valid($id) || $id === 'plugin_market') err('插件 ID 无效');
        if (!self::plugin_source_guard_valid($code)) err('插件缺少 APP_ROOT 直接访问保护');
        return $id;
    }

    private static function plugin_upload_commit(string $id): array
    {
        q("UPDATE app_plugins SET enabled=0,status='disabled',disabled_reason='' WHERE id=?", [$id]);
        q("UPDATE app_cron_tasks SET enabled=0 WHERE plugin_id=?", [$id]);
        save_settings_values(['plugin_sync_pending' => self::plugin_sync_pending_mark($id), 'plugin_force_sync' => self::plugin_force_sync_mark($id)]);
        self::plugin_registry_flush();
        return ['id' => $id];
    }

    private static function plugin_zip_extract(string $zip_file, string $target, bool $skip_plugin_php = false, string $strip_root = ''): void
    {
        $archive = self::plugin_zip_open($zip_file);
        try {
            $count = count($archive['entries']);
            if ($count < 1 || $count > PLUGIN_BUNDLE_MAX_FILES) throw new RuntimeException('ZIP 文件数量无效');
            $target = rtrim(str_replace('\\', '/', $target), '/');
            if (!is_dir($target) && !mkdir($target, 0755, true)) throw new RuntimeException('插件目录创建失败');
            $total = 0;
            foreach ($archive['entries'] as $entry) {
                $name = (string)$entry['name'];
                $relative = self::plugin_zip_relative_path($name);
                if ($relative === '' || self::plugin_zip_ignored($relative)) continue;
                if ($strip_root !== '') {
                    if ($relative === $strip_root) continue;
                    if (!str_starts_with($relative, $strip_root . '/')) throw new RuntimeException('ZIP 根目录与插件 ID 不一致');
                    $relative = substr($relative, strlen($strip_root) + 1);
                }
                if ($relative === '') continue;
                if ($skip_plugin_php && ($relative === 'plugin.php' || str_starts_with($relative, 'plugin.php/'))) continue;
                if ($entry['link']) throw new RuntimeException('ZIP 内含符号链接');
                if (str_ends_with($name, '/') || str_ends_with($name, '\\')) {
                    if (!is_dir($target . '/' . $relative) && !mkdir($target . '/' . $relative, 0755, true)) throw new RuntimeException('插件目录创建失败');
                    continue;
                }
                $size = max(0, (int)$entry['size']);
                $total += $size;
                if ($total > PLUGIN_BUNDLE_MAX_EXTRACTED_BYTES) throw new RuntimeException('ZIP 解压后体积过大');
                $dest = $target . '/' . $relative;
                $parent = dirname($dest);
                if (!is_dir($parent) && !mkdir($parent, 0755, true)) throw new RuntimeException('插件目录创建失败');
                $tmp_dest = $dest . '.tmp.' . bin2hex(random_bytes(4));
                self::plugin_zip_copy_entry($archive, $entry, $tmp_dest);
                if (!rename($tmp_dest, $dest)) {
                    @unlink($tmp_dest);
                    throw new RuntimeException('插件文件写入失败');
                }
                @chmod($dest, 0644);
                if (str_ends_with(strtolower($dest), '.php') && function_exists('opcache_invalidate')) @opcache_invalidate($dest, true);
            }
        } finally {
            self::plugin_zip_close($archive);
        }
    }

    private static function plugin_zip_open(string $zip_file): array
    {
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($zip_file) !== true) throw new RuntimeException('ZIP 文件格式无效');
            if ($zip->numFiles < 1 || $zip->numFiles > PLUGIN_BUNDLE_MAX_FILES) {
                $zip->close();
                throw new RuntimeException('ZIP 文件数量无效');
            }
            $entries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    $zip->close();
                    throw new RuntimeException('ZIP 条目无效');
                }
                $link = false;
                if (method_exists($zip, 'getExternalAttributesIndex')) {
                    $opsys = 0;
                    $attributes = 0;
                    if ($zip->getExternalAttributesIndex($i, $opsys, $attributes)) $link = (($attributes >> 16) & 0170000) === 0120000;
                }
                $entries[] = [
                    'name' => (string)($stat['name'] ?? ''),
                    'size' => max(0, (int)($stat['size'] ?? 0)),
                    'link' => $link,
                    'crc' => '',
                    'method' => 0,
                    'csize' => 0,
                    'offset' => 0,
                ];
            }
            return ['native' => $zip, 'handle' => null, 'size' => 0, 'entries' => $entries];
        }
        $size = @filesize($zip_file);
        $handle = @fopen($zip_file, 'rb');
        if ($size === false || $size < 22 || !$handle) {
            if ($handle) fclose($handle);
            throw new RuntimeException('ZIP 文件格式无效');
        }
        try {
            $scan = (int)min($size, 22 + 65535);
            if (fseek($handle, $size - $scan) !== 0) throw new RuntimeException('ZIP 文件格式无效');
            $tail = fread($handle, $scan);
            if ($tail === false || strlen($tail) !== $scan) throw new RuntimeException('ZIP 文件格式无效');
            $eocd = null;
            $end = strlen($tail);
            while ($end > 0) {
                $pos = strrpos(substr($tail, 0, $end), "PK\x05\x06");
                if ($pos === false) break;
                $end = $pos;
                if ($pos + 22 > strlen($tail)) continue;
                $candidate = unpack('vdisk/vcddisk/vdiskcount/vcount/Vcdsize/Vcdoffset/vcomment', substr($tail, $pos + 4, 18));
                if (!is_array($candidate) || (int)$candidate['comment'] !== strlen($tail) - $pos - 22) continue;
                $eocd = $candidate;
                break;
            }
            if ($eocd === null || (int)$eocd['count'] < 1) throw new RuntimeException('ZIP 文件格式无效');
            if ((int)$eocd['disk'] !== 0 || (int)$eocd['cddisk'] !== 0) throw new RuntimeException('ZIP 文件格式无效');
            if ((int)$eocd['count'] > PLUGIN_BUNDLE_MAX_FILES) throw new RuntimeException('ZIP 文件数量无效');
            if ((int)$eocd['cdsize'] === 0xFFFFFFFF || (int)$eocd['cdoffset'] === 0xFFFFFFFF) throw new RuntimeException('ZIP 文件过大');
            if ((int)$eocd['cdsize'] > 16777216) throw new RuntimeException('ZIP 文件数量过多');
            if ((int)$eocd['cdoffset'] + (int)$eocd['cdsize'] > $size) throw new RuntimeException('ZIP 文件格式无效');
            if (fseek($handle, (int)$eocd['cdoffset']) !== 0) throw new RuntimeException('ZIP 文件格式无效');
            $cd = fread($handle, (int)$eocd['cdsize']);
            if ($cd === false || strlen($cd) !== (int)$eocd['cdsize']) throw new RuntimeException('ZIP 文件格式无效');
            $entries = [];
            $length = strlen($cd);
            $p = 0;
            for ($i = 0; $i < (int)$eocd['count']; $i++) {
                if ($p + 46 > $length || substr($cd, $p, 4) !== "PK\x01\x02") throw new RuntimeException('ZIP 文件格式无效');
                $h = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/vxlen/vclen/vdisk/vintattr/Vextattr/Voffset', substr($cd, $p + 4, 42));
                if (!is_array($h)) throw new RuntimeException('ZIP 文件格式无效');
                $nlen = (int)$h['nlen'];
                if ($p + 46 + $nlen + (int)$h['xlen'] + (int)$h['clen'] > $length) throw new RuntimeException('ZIP 文件格式无效');
                $name = substr($cd, $p + 46, $nlen);
                if (strlen($name) !== $nlen) throw new RuntimeException('ZIP 文件格式无效');
                $crc = strrev(substr($cd, $p + 16, 4));
                $p += 46 + $nlen + (int)$h['xlen'] + (int)$h['clen'];
                if (((int)$h['flags'] & 0x0001) !== 0) throw new RuntimeException('ZIP 文件已加密');
                $method = (int)$h['method'];
                if ($method !== 0 && $method !== 8) throw new RuntimeException('ZIP 压缩方式不支持');
                if ((int)$h['csize'] === 0xFFFFFFFF || (int)$h['usize'] === 0xFFFFFFFF || (int)$h['offset'] === 0xFFFFFFFF) throw new RuntimeException('ZIP 文件过大');
                $entries[] = [
                    'name' => $name,
                    'size' => max(0, (int)$h['usize']),
                    'link' => ((((int)$h['extattr']) >> 16) & 0170000) === 0120000,
                    'crc' => $crc,
                    'method' => $method,
                    'csize' => (int)$h['csize'],
                    'offset' => (int)$h['offset'],
                ];
            }
            return ['native' => null, 'handle' => $handle, 'size' => $size, 'entries' => $entries];
        } catch (Throwable $e) {
            fclose($handle);
            throw $e instanceof RuntimeException ? $e : new RuntimeException('ZIP 文件格式无效');
        }
    }

    private static function plugin_zip_copy_entry(array $archive, array $entry, string $dest): void
    {
        $size = max(0, (int)$entry['size']);
        if ($size === 0) {
            if (file_put_contents($dest, '') === false) throw new RuntimeException('ZIP 条目写入失败');
            return;
        }
        if ($archive['native'] instanceof ZipArchive) {
            $input = $archive['native']->getStream((string)$entry['name']);
            if (!is_resource($input)) throw new RuntimeException('ZIP 条目读取失败');
            $output = @fopen($dest, 'wb');
            if (!$output) {
                fclose($input);
                throw new RuntimeException('插件文件写入失败');
            }
            $copied = stream_copy_to_stream($input, $output, $size + 1);
            fclose($input);
            fclose($output);
            if ($copied !== $size) {
                @unlink($dest);
                throw new RuntimeException('ZIP 条目损坏');
            }
            return;
        }
        $handle = $archive['handle'];
        if (!is_resource($handle)) throw new RuntimeException('ZIP 文件格式无效');
        $offset = (int)$entry['offset'];
        if ($offset < 0 || fseek($handle, $offset) !== 0) throw new RuntimeException('ZIP 文件格式无效');
        $local = fread($handle, 30);
        if ($local === false || strlen($local) !== 30 || substr($local, 0, 4) !== "PK\x03\x04") throw new RuntimeException('ZIP 文件格式无效');
        $l = unpack('vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/vxlen', substr($local, 4, 26));
        if (!is_array($l)) throw new RuntimeException('ZIP 文件格式无效');
        $data_offset = $offset + 30 + (int)$l['nlen'] + (int)$l['xlen'];
        $csize = max(0, (int)$entry['csize']);
        if ($data_offset + $csize > (int)$archive['size']) throw new RuntimeException('ZIP 文件格式无效');
        if (fseek($handle, $data_offset) !== 0) throw new RuntimeException('ZIP 文件格式无效');
        $deflate = (int)$entry['method'] === 8;
        $ctx = null;
        if ($deflate) {
            if (!function_exists('inflate_init') || !function_exists('inflate_add')) throw new RuntimeException('服务器未启用 zlib 扩展，无法解压 deflate 压缩的 ZIP；请启用 zlib，或改用仅存储的 ZIP');
            $ctx = @inflate_init(ZLIB_ENCODING_RAW);
            if ($ctx === false) throw new RuntimeException('ZIP 条目解压失败');
        }
        $output = @fopen($dest, 'wb');
        if (!$output) throw new RuntimeException('插件文件写入失败');
        $hash = hash_init('crc32b');
        $remaining = $csize;
        $written = 0;
        try {
            while ($remaining > 0) {
                $chunk = fread($handle, min(65536, $remaining));
                if ($chunk === false || $chunk === '') throw new RuntimeException('ZIP 条目损坏');
                $remaining -= strlen($chunk);
                $data = $deflate ? @inflate_add($ctx, $chunk, ZLIB_SYNC_FLUSH) : $chunk;
                if ($data === false) throw new RuntimeException('ZIP 条目解压失败');
                if ($data === '') continue;
                $written += strlen($data);
                if ($written > $size) throw new RuntimeException('ZIP 解压后体积异常');
                hash_update($hash, $data);
                if (fwrite($output, $data) !== strlen($data)) throw new RuntimeException('插件文件写入失败');
            }
            if ($deflate) {
                $data = @inflate_add($ctx, '', ZLIB_FINISH);
                if ($data === false) throw new RuntimeException('ZIP 条目解压失败');
                if ($data !== '') {
                    $written += strlen($data);
                    if ($written > $size) throw new RuntimeException('ZIP 解压后体积异常');
                    hash_update($hash, $data);
                    if (fwrite($output, $data) !== strlen($data)) throw new RuntimeException('插件文件写入失败');
                }
            }
            if ($written !== $size) throw new RuntimeException('ZIP 条目损坏');
            if (!hash_equals((string)$entry['crc'], hash_final($hash, true))) throw new RuntimeException('ZIP 条目校验失败');
        } catch (Throwable $e) {
            fclose($output);
            @unlink($dest);
            throw $e instanceof RuntimeException ? $e : new RuntimeException('ZIP 条目解压失败');
        }
        fclose($output);
    }

    private static function plugin_zip_close(array $archive): void
    {
        if ($archive['native'] instanceof ZipArchive) {
            @$archive['native']->close();
            return;
        }
        if (is_resource($archive['handle'])) fclose($archive['handle']);
    }

    private static function plugin_zip_relative_path(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = ltrim($name, '/');
        if ($name === '' || strlen($name) > 1024 || str_contains($name, "\0")) throw new RuntimeException('ZIP 路径无效');
        $parts = explode('/', $name);
        $clean = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') continue;
            if ($part === '..' || preg_match('/^[A-Za-z]:$/D', $part) === 1) throw new RuntimeException('ZIP 路径无效');
            $clean[] = $part;
        }
        return implode('/', $clean);
    }

    private static function plugin_zip_ignored(string $relative): bool
    {
        return $relative === '.DS_Store' || str_ends_with($relative, '/.DS_Store') || $relative === '__MACOSX' || str_starts_with($relative, '__MACOSX/') || $relative === '.git' || str_starts_with($relative, '.git/') || preg_match('#(^|/)\._#', $relative) === 1;
    }

    private static function plugin_zip_plugin_root(string $dir): string
    {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        $entry = $dir . '/plugin.php';
        if (is_file($entry) && !is_link($entry)) return $dir;
        if (is_link($entry)) throw new RuntimeException('plugin.php 不能是符号链接');
        $candidates = [];
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..' || $item === '__MACOSX' || $item === '.git') continue;
            $path = $dir . '/' . $item;
            if (!is_dir($path) || is_link($path)) continue;
            $entry = $path . '/plugin.php';
            if (is_link($entry)) throw new RuntimeException('plugin.php 不能是符号链接');
            if (is_file($entry)) $candidates[] = $path;
        }
        if (count($candidates) !== 1) throw new RuntimeException('ZIP 根目录或唯一一级目录中必须包含 plugin.php');
        return $candidates[0];
    }

    private static function plugin_directory_path(string $id): string
    {
        return rtrim(str_replace('\\', '/', PLUGIN_DIR), '/') . '/' . $id;
    }

    private static function plugin_directory_has_extra_files(string $id): bool
    {
        $dir = self::plugin_directory_path($id);
        if (!is_dir($dir) || is_link($dir)) return false;
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..' || $item === 'plugin.php' || $item[0] === '.') continue;
            return true;
        }
        return false;
    }

    private static function plugin_share_bundle_cleanup(string $dir): void
    {
        foreach (glob($dir . '/*.zip') ?: [] as $file) {
            $mtime = @filemtime($file);
            if (is_file($file) && $mtime !== false && $mtime < now() - PLUGIN_SHARE_BUNDLE_TTL) @unlink($file);
        }
    }

    private static function plugin_zip_create_from_directory(string $dir, string $zip_file, string $root = ''): void
    {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        $root = trim(str_replace('\\', '/', $root), '/');
        if (!is_dir($dir) || is_link($dir)) throw new RuntimeException('插件目录不存在');
        @unlink($zip_file);
        $prefix = static function (string $relative) use ($root): string {
            return $root === '' ? $relative : ($relative === '' ? $root : $root . '/' . $relative);
        };
        $files = [];
        $dirs = [];
        $count = 0;
        $total = 0;
        $add = static function (string $path, string $relative) use (&$add, &$files, &$dirs, &$count, &$total, $prefix): void {
            if (is_link($path)) throw new RuntimeException('插件目录内含符号链接');
            if (is_dir($path)) {
                $count++;
                if ($count > PLUGIN_BUNDLE_MAX_FILES) throw new RuntimeException('插件文件数量过多');
                $entry = $prefix($relative);
                if ($entry !== '') $dirs[] = $entry;
                $items = scandir($path);
                if ($items === false) throw new RuntimeException('插件目录读取失败');
                foreach ($items as $item) {
                    if ($item === '.' || $item === '..' || $item === '' || $item[0] === '.') continue;
                    $add($path . '/' . $item, $relative === '' ? $item : $relative . '/' . $item);
                }
                return;
            }
            if (!is_file($path)) return;
            $count++;
            if ($count > PLUGIN_BUNDLE_MAX_FILES) throw new RuntimeException('插件文件数量过多');
            $size = max(0, (int)filesize($path));
            $total += $size;
            if ($total > PLUGIN_BUNDLE_MAX_BYTES) throw new RuntimeException('插件目录超过 20MB');
            $files[$path] = $prefix($relative);
        };
        $add($dir, '');
        if (!class_exists('ZipArchive')) {
            self::plugin_zip_write($zip_file, $files);
            self::plugin_zip_size_check($zip_file);
            return;
        }
        $zip = new ZipArchive();
        if ($zip->open($zip_file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('插件压缩包创建失败');
        try {
            foreach ($dirs as $entry) $zip->addEmptyDir($entry);
            foreach ($files as $path => $name) {
                if (!$zip->addFile($path, $name)) throw new RuntimeException('插件文件写入压缩包失败');
            }
        } catch (Throwable $e) {
            $zip->close();
            @unlink($zip_file);
            throw $e;
        }
        if (!$zip->close()) {
            @unlink($zip_file);
            throw new RuntimeException('插件压缩包创建失败');
        }
        self::plugin_zip_size_check($zip_file);
    }

    private static function plugin_zip_size_check(string $zip_file): void
    {
        $size = @filesize($zip_file);
        if ($size === false || $size < 1 || $size > PLUGIN_BUNDLE_MAX_BYTES) {
            @unlink($zip_file);
            throw new RuntimeException('插件压缩包创建失败或超过 20MB');
        }
    }

    private static function plugin_zip_write(string $zip_file, array $files): void
    {
        $handle = @fopen($zip_file, 'wb');
        if (!$handle) throw new RuntimeException('插件压缩包创建失败');
        $now = getdate();
        $time = ((int)$now['hours'] << 11) | ((int)$now['minutes'] << 5) | intdiv((int)$now['seconds'], 2);
        $date = ((max(1980, (int)$now['year']) - 1980) << 9) | ((int)$now['mon'] << 5) | (int)$now['mday'];
        $deflate = function_exists('deflate_init') && function_exists('deflate_add');
        $entries = [];
        $offset = 0;
        $input = null;
        try {
            foreach ($files as $source => $name) {
                $name = ltrim(str_replace('\\', '/', (string)$name), '/');
                if ($name === '' || strlen($name) > 65535) continue;
                $input = @fopen($source, 'rb');
                if (!$input) throw new RuntimeException('插件文件读取失败');
                $method = $deflate ? 8 : 0;
                $flags = 0x0008 | 0x0800;
                $local_offset = $offset;
                $header = "PK\x03\x04" . pack('vvvvvVVVvv', 20, $flags, $method, $time, $date, 0, 0, 0, strlen($name), 0) . $name;
                if (fwrite($handle, $header) !== strlen($header)) throw new RuntimeException('插件压缩包创建失败');
                $offset += strlen($header);
                $hash = hash_init('crc32b');
                $ctx = $deflate ? @deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]) : null;
                if ($deflate && $ctx === false) throw new RuntimeException('插件压缩包创建失败');
                $csize = 0;
                $usize = 0;
                while (!feof($input)) {
                    $chunk = fread($input, 65536);
                    if ($chunk === false) throw new RuntimeException('插件文件读取失败');
                    if ($chunk === '') break;
                    $usize += strlen($chunk);
                    hash_update($hash, $chunk);
                    $data = $ctx ? @deflate_add($ctx, $chunk, ZLIB_NO_FLUSH) : $chunk;
                    if ($data === false) throw new RuntimeException('插件压缩包创建失败');
                    if ($data === '') continue;
                    if (fwrite($handle, $data) !== strlen($data)) throw new RuntimeException('插件压缩包创建失败');
                    $csize += strlen($data);
                    $offset += strlen($data);
                }
                fclose($input);
                $input = null;
                if ($ctx) {
                    $data = @deflate_add($ctx, '', ZLIB_FINISH);
                    if ($data === false) throw new RuntimeException('插件压缩包创建失败');
                    if ($data !== '') {
                        if (fwrite($handle, $data) !== strlen($data)) throw new RuntimeException('插件压缩包创建失败');
                        $csize += strlen($data);
                        $offset += strlen($data);
                    }
                }
                $crc = strrev(hash_final($hash, true));
                $descriptor = pack('V', 0x08074b50) . $crc . pack('VV', $csize, $usize);
                if (fwrite($handle, $descriptor) !== strlen($descriptor)) throw new RuntimeException('插件压缩包创建失败');
                $offset += strlen($descriptor);
                $entries[] = [$name, $flags, $method, $crc, $csize, $usize, $local_offset];
            }
            $cd_offset = $offset;
            foreach ($entries as [$name, $flags, $method, $crc, $csize, $usize, $local_offset]) {
                $central = "PK\x01\x02" . pack('vvvvvv', 0x0314, 20, $flags, $method, $time, $date) . $crc . pack('VVvvvvv', $csize, $usize, strlen($name), 0, 0, 0, 0) . pack('vv', 0, 0100644) . pack('V', $local_offset) . $name;
                if (fwrite($handle, $central) !== strlen($central)) throw new RuntimeException('插件压缩包创建失败');
                $offset += strlen($central);
            }
            $eocd = "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($entries), count($entries), $offset - $cd_offset, $cd_offset, 0);
            if (fwrite($handle, $eocd) !== strlen($eocd)) throw new RuntimeException('插件压缩包创建失败');
            if (!fflush($handle)) throw new RuntimeException('插件压缩包创建失败');
            fclose($handle);
        } catch (Throwable $e) {
            if (is_resource($input)) fclose($input);
            fclose($handle);
            @unlink($zip_file);
            throw $e instanceof RuntimeException ? $e : new RuntimeException('插件压缩包创建失败');
        }
    }

    private static function plugin_replace_directory(string $id, string $source): void
    {
        $source = rtrim(str_replace('\\', '/', $source), '/');
        $dir = self::plugin_directory_path($id);
        if (!is_dir($source) || is_link($source) || !is_file($source . '/plugin.php')) throw new RuntimeException('插件目录不完整');
        if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) throw new RuntimeException('插件目录无效');
        $backup = '';
        if (is_dir($dir)) {
            require_writable_dir(dirname($dir), 'app/plugins 目录不可写');
            self::plugin_backup_php_files($id, $dir);
            $backup_root = DATA_DIR . '/plugin-backups';
            require_writable_dir($backup_root, '插件备份目录不可写');
            $backup = $backup_root . '/' . $id . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '-dir';
            if (!self::plugin_move_directory($dir, $backup)) throw new RuntimeException('原插件目录备份失败');
        } else {
            require_writable_dir(PLUGIN_DIR, 'app/plugins 目录不可写');
        }
        if (!self::plugin_move_directory($source, $dir)) {
            if (is_dir($dir)) {
                try {
                    self::plugin_remove_directory($dir);
                } catch (Throwable) {
                }
            }
            if ($backup !== '') self::plugin_move_directory($backup, $dir);
            throw new RuntimeException('插件目录写入失败');
        }
        @chmod($dir . '/plugin.php', 0644);
        if (function_exists('opcache_invalidate')) @opcache_invalidate($dir . '/plugin.php', true);
        if ($backup !== '') {
            try {
                self::plugin_remove_directory($backup);
            } catch (Throwable) {
            }
        }
    }

    private static function plugin_move_directory(string $source, string $dest): bool
    {
        if (@rename($source, $dest)) return true;
        if (!self::plugin_copy_directory($source, $dest)) {
            if (is_dir($dest)) {
                try {
                    self::plugin_remove_directory($dest);
                } catch (Throwable) {
                }
            }
            return false;
        }
        try {
            self::plugin_remove_directory($source);
        } catch (Throwable) {
        }
        return true;
    }

    private static function plugin_copy_directory(string $source, string $dest): bool
    {
        if (!is_dir($source) || is_link($source)) return false;
        if (!is_dir($dest) && !@mkdir($dest, 0755, true)) return false;
        $items = scandir($source);
        if ($items === false) return false;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $from = $source . '/' . $item;
            $to = $dest . '/' . $item;
            if (is_link($from)) return false;
            if (is_dir($from)) {
                if (!self::plugin_copy_directory($from, $to)) return false;
                continue;
            }
            if (!is_file($from) || !@copy($from, $to)) return false;
            @chmod($to, 0644);
        }
        return true;
    }

    public static function plugin_set_entry_enabled(string $id, string $entry, bool $enabled): void
    {
        if (!self::plugin_id_valid($id) || self::plugin_entry_hook_name($entry) === '') err('参数错误');
        $plugin = self::plugin_registry($id)[$id] ?? null;
        if (!$plugin || !self::plugin_uses_entry($plugin, $entry)) err('插件未使用该入口');
        $entries = (array)($plugin['entries'] ?? []);
        $entries[$entry] = $enabled;
        self::plugin_update_row($id, ['entries_json' => $entries], false);
        self::plugins(true);
        self::plugin_registry_flush();
    }

    public static function plugin_set_enabled(string $id, bool $enabled, bool $run_install = false): void
    {
        if (!self::plugin_id_valid($id)) err('插件不存在');
        $plugin = self::plugin_registry($id)[$id] ?? null;
        if (!$plugin) err('插件不存在');
        if ($enabled) {
            self::plugin_call($plugin, function () use ($plugin, $run_install): void {
                if (($run_install || !self::plugin_enabled($plugin)) && self::plugin_callback_exists($plugin['install'] ?? null)) {
                    call_user_func((string)$plugin['install'], $plugin);
                }
            });
        }
        self::plugin_update_row($id, ['enabled' => $enabled ? 1 : 0, 'status' => $enabled ? 'enabled' : 'disabled', 'disabled_reason' => ''], false);
        q("UPDATE app_cron_tasks SET enabled=? WHERE plugin_id=?", [$enabled ? 1 : 0, $id]);
        $runtime_plugins = self::plugins(true);
        if ($enabled && isset($runtime_plugins[$id])) Cron::plugin_cron_sync($runtime_plugins[$id]);
        self::plugin_assets_refresh($id);
        self::plugin_registry_flush();
    }

    public static function plugin_uninstall(string $id, bool $keep_data = true): void
    {
        if (!self::plugin_id_valid($id)) err('插件不存在');
        $plugin = self::plugin_registry($id)[$id] ?? null;
        if (!$plugin) err('插件不存在');
        $dir = rtrim(str_replace('\\', '/', PLUGIN_DIR), '/') . '/' . $id;
        if (str_replace('\\', '/', (string)($plugin['file'] ?? '')) !== $dir . '/plugin.php') err('插件目录无效');
        if (!self::plugin_directory_removable($dir)) err('插件目录不可删除，请检查目录权限');
        self::plugin_backup_php_files($id, $dir);
        self::plugin_call($plugin, function () use ($plugin, $id, $keep_data): void {
            $fn = (string)($plugin['uninstall'] ?? '');
            if (!self::plugin_callback_exists($fn)) $fn = str_replace('-', '_', $id) . '_uninstall';
            if (!self::plugin_callback_exists($fn)) return;
            $accepts_keep_data = (new ReflectionFunction($fn))->getNumberOfParameters() >= 2;
            if ($keep_data && !$accepts_keep_data) return;
            if ($accepts_keep_data) call_user_func($fn, $plugin, $keep_data);
            else call_user_func($fn, $plugin);
        });
        self::plugin_remove_directory($dir);
        q("DELETE FROM app_cron_tasks WHERE plugin_id=?", [$id]);
        q("DELETE FROM app_plugins WHERE id=?", [$id]);
        self::plugins(true);
        plugin_runtime_cache_reset();
        self::plugin_assets_refresh($id);
        self::plugin_registry_flush();
    }

    private static function plugin_backup_php_files(string $id, string $dir): void
    {
        if (is_link($dir)) throw new RuntimeException('插件目录不可备份');
        $backup_root = DATA_DIR . '/plugin-backups';
        require_writable_dir($backup_root, '插件备份目录不可写，请检查 app/data/plugin-backups 目录权限');
        $source = $dir . '/plugin.php';
        if (is_link($source) || !is_file($source)) throw new RuntimeException('插件入口脚本不可备份');
        $backup_file = $backup_root . '/' . $id . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.php';
        if (!copy($source, $backup_file) || !hash_equals((string)hash_file('sha256', $source), (string)hash_file('sha256', $backup_file))) {
            @unlink($backup_file);
            throw new RuntimeException('插件 PHP 脚本备份失败');
        }
    }

    private static function plugin_directory_removable(string $dir): bool
    {
        if (!file_exists($dir) && !is_link($dir)) return true;
        if (is_link($dir)) return is_writable(dirname($dir));
        if (!is_dir($dir)) return false;
        if (!is_readable($dir) || !is_writable($dir)) return false;
        $items = scandir($dir);
        if ($items === false) return false;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path) && !self::plugin_directory_removable($path)) return false;
        }
        return is_writable(dirname($dir));
    }

    private static function plugin_remove_directory(string $dir): void
    {
        if (is_link($dir)) {
            if (!unlink($dir)) throw new RuntimeException('无法删除插件目录');
            return;
        }
        if (!is_dir($dir)) return;
        $items = scandir($dir);
        if ($items === false) throw new RuntimeException('无法读取插件目录');
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                self::plugin_remove_directory($path);
            } elseif (!unlink($path)) {
                throw new RuntimeException('无法删除插件文件：' . $item);
            }
        }
        if (!rmdir($dir)) throw new RuntimeException('无法删除插件目录');
    }
}
