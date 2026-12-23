<?php

declare(strict_types=1);

namespace app\optional;

if (!defined('APP_ROOT')) exit;

final class Admin
{
    public static function flag(int $yes, bool $danger = false): string
    {
        return '<span class="admin-flag' . ($yes ? ($danger ? ' danger' : ' on') : '') . '">' . ($yes ? '是' : '否') . '</span>';
    }

    public static function clear_opcache_cache(): bool
    {
        if (!function_exists('opcache_reset')) return false;
        try {
            return (bool)opcache_reset();
        } catch (\Throwable) {
            return false;
        }
    }

    public static function opcache_refresh_route(): void
    {
        $lock_file = DATA_DIR . '/opcache-refresh.lock';
        if (!is_file($lock_file) || !self::clear_opcache_cache()) {
            http_response_code(403);
            exit('failed');
        }
        @unlink($lock_file);
        exit('ok');
    }

    public static function save_settings(): void
    {
        $site_name = post('site_name', DB_STRING_MAX_LENGTH);
        if ($site_name === '') err('网站名不能为空');
        $gid = max(1, (int)($_POST['default_group_id'] ?? 2));
        if (!group_by_id($gid)) err('默认用户组不存在');
        $values = ['site_name' => $site_name, 'site_base_url' => clean_site_base_url((string)($_POST['site_base_url'] ?? '')), 'pinned_topic_ids' => preg_replace('/[^\d,]/', '', (string)($_POST['pinned_topic_ids'] ?? '')) ?: '', 'default_group_id' => (string)$gid];
        foreach (['site_name_title', 'site_keywords'] as $key) $values[$key] = post($key, DB_STRING_MAX_LENGTH);
        $values['site_description'] = post('site_description', DB_TEXT_MAX_LENGTH);
        foreach (['site_closed', 'debug_mode', 'ignore_ssl_errors', 'pretty_url', 'allow_register'] as $key) $values[$key] = isset($_POST[$key]) ? '1' : '0';
        foreach (['pc_nav_forum_count' => [0, 20, 6], 'topics_per_page' => [1, 200, 30], 'replies_per_page' => [1, 200, 50], 'max_pagination_pages' => [1, 1000, 50], 'post_interval_seconds' => [0, 3600, 5]] as $key => [$min, $max, $default]) $values[$key] = (string)min($max, max($min, (int)($_POST[$key] ?? $default)));
        $length_fields = [
            'username' => [1, DB_STRING_MAX_LENGTH, DB_STRING_MAX_LENGTH],
            'email' => [0, DB_STRING_MAX_LENGTH, DB_STRING_MAX_LENGTH],
            'bio' => [0, DB_TEXT_MAX_LENGTH, DB_TEXT_MAX_LENGTH],
            'search' => [2, DB_STRING_MAX_LENGTH, DB_STRING_MAX_LENGTH],
            'title' => [1, DB_STRING_MAX_LENGTH, DB_STRING_MAX_LENGTH],
            'topic_body' => [1, DB_TEXT_MAX_LENGTH, DB_TEXT_MAX_LENGTH],
            'reply_body' => [1, DB_TEXT_MAX_LENGTH, DB_TEXT_MAX_LENGTH],
        ];
        foreach ($length_fields as $key => [$default_min, $default_max, $hard_max]) {
            $min = min($hard_max, max(0, (int)($_POST[$key . '_min_length'] ?? $default_min)));
            $max = min($hard_max, max($min, (int)($_POST[$key . '_max_length'] ?? $default_max)));
            $values[$key . '_min_length'] = (string)$min;
            $values[$key . '_max_length'] = (string)$max;
        }
        $values['excerpt_length'] = (string)min(DB_TEXT_MAX_LENGTH, max(0, (int)($_POST['excerpt_length'] ?? 200)));
        $values['ai_api_url'] = cut(trim((string)($_POST['ai_api_url'] ?? '')), DB_STRING_MAX_LENGTH);
        $values['ai_api_key'] = cut(trim((string)($_POST['ai_api_key'] ?? '')), DB_STRING_MAX_LENGTH);
        $values['ai_model'] = cut(trim((string)($_POST['ai_model'] ?? '')), DB_STRING_MAX_LENGTH);
        foreach (['ai_temperature' => [0, 2, '0.7'], 'ai_max_tokens' => [1, 200000, '16384'], 'ai_timeout_seconds' => [1, 300, '30']] as $key => [$min, $max, $default]) {
            $raw = trim((string)($_POST[$key] ?? ''));
            $values[$key] = $raw === '' ? $default : (string)(min($max, max($min, (float)$raw)));
        }
        $mail_host = cut(trim((string)($_POST['mail_host'] ?? '')), 190);
        if ($mail_host !== '' && preg_match('/^[A-Za-z0-9.\-\[\]:]{1,190}$/', $mail_host) !== 1) err('邮件服务器地址格式不正确');
        $mail_from = cut(trim((string)($_POST['mail_from'] ?? '')), 190);
        if ($mail_from !== '' && !filter_var($mail_from, FILTER_VALIDATE_EMAIL)) err('系统发件邮箱格式不正确');
        $mail_reply_to = cut(trim((string)($_POST['mail_reply_to'] ?? '')), 190);
        if ($mail_reply_to !== '' && !filter_var($mail_reply_to, FILTER_VALIDATE_EMAIL)) err('系统回复邮箱格式不正确');
        $values['mail_host'] = $mail_host;
        $values['mail_port'] = (string)max(1, min(65535, (int)($_POST['mail_port'] ?? 465)));
        $mail_secure = (string)($_POST['mail_secure'] ?? 'ssl');
        $values['mail_secure'] = in_array($mail_secure, ['ssl', 'tls', 'none'], true) ? $mail_secure : 'ssl';
        $values['mail_username'] = cut(trim((string)($_POST['mail_username'] ?? '')), 190);
        $values['mail_from'] = $mail_from;
        $values['mail_from_name'] = cut(trim((string)($_POST['mail_from_name'] ?? '')), 120);
        $values['mail_reply_to'] = $mail_reply_to;
        $values['mail_timeout_seconds'] = (string)max(3, min(120, (int)($_POST['mail_timeout_seconds'] ?? 15)));
        $http_log_mode = (string)($_POST['http_log_mode'] ?? 'errors');
        $values['http_log_mode'] = in_array($http_log_mode, ['errors', 'all', 'off'], true) ? $http_log_mode : 'errors';
        $mail_password = (string)($_POST['mail_password'] ?? '');
        if (isset($_POST['mail_clear_password'])) $values['mail_password'] = '';
        elseif ($mail_password !== '') $values['mail_password'] = cut($mail_password, 255);
        save_settings_values($values);
    }

    public static function save_forum(): void
    {
        $name = post('name', DB_STRING_MAX_LENGTH);
        if ($name === '') err('版块名不能为空');
        $description = post('description', DB_TEXT_MAX_LENGTH);
        $sort = (int)$_POST['sort'];
        $permissions = [];
        foreach (['allow_view_groups', 'allow_post_groups', 'allow_reply_groups'] as $field) $permissions[$field] = implode(',', array_values(array_unique(array_filter(array_map('intval', (array)($_POST[$field] ?? []))))));
        id() ? q("UPDATE app_forums SET name=?,description=?,sort=?,allow_view_groups=?,allow_post_groups=?,allow_reply_groups=? WHERE id=?", [$name, $description, $sort, ...array_values($permissions), id()]) : q("INSERT INTO app_forums(name,description,sort,allow_view_groups,allow_post_groups,allow_reply_groups) VALUES(?,?,?,?,?,?)", [$name, $description, $sort, ...array_values($permissions)]);
        forums_cache(true);
    }

    public static function forum_group_select_options(?array $forum = null, string $field = '', string $label = ''): string
    {
        $selected = [];
        if ($forum && $field !== '') $selected = forum_group_ids($forum, $field);
        $html = '<div class="grid"><span>' . h($label) . '</span><div class="forum-group-checks">';
        foreach (groups_cache() as $group) {
            $gid = (int)$group['id'];
            $html .= '<label class="check"><input type="checkbox" name="' . h($field) . '[]" value="' . $gid . '"' . (in_array($gid, $selected, true) ? ' checked' : '') . '><span>' . h($group['name']) . '</span></label>';
        }
        return $html . '</div></div>';
    }

    public static function save_group(): void
    {
        $name = post('name', DB_STRING_MAX_LENGTH);
        if ($name === '') err('组名不能为空');
        $allow_manage = isset($_POST['allow_manage']) ? 1 : 0;
        $allow_admin = isset($_POST['allow_admin']) ? 1 : 0;
        id() ? q("UPDATE app_groups SET name=?,allow_manage=?,allow_admin=? WHERE id=?", [$name, $allow_manage, $allow_admin, id()]) : q("INSERT INTO app_groups(name,allow_manage,allow_admin) VALUES(?,?,?)", [$name, $allow_manage, $allow_admin]);
        groups_cache(true);
    }

    public static function deletable_post_row(string $type, int $id): ?array
    {
        if ($type === 'topics') return row('app_topics', 'id', $id);
        if ($type === 'replies') return row('app_replies', 'id', $id);
        return null;
    }

    public static function can_delete(string $type, int $id): bool
    {
        if ($type === 'users') return can_manage() && $id !== uid() && ($id !== 1 || is_super_user());
        if (in_array($type, ['groups', 'forums'], true)) return can_manage() && is_super_user();
        $row = self::deletable_post_row($type, $id);
        if ($type === 'topics') return $row && can_manage_topic($row);
        if ($type === 'replies') return $row && can_manage_reply($row);
        return false;
    }

    public static function layout(string $tab, string $body): string
    {
        return shell_html(admin_tabs($tab) . $body, sidebar_stack_html([sidebar_user_card_html()], ['is_admin' => true, 'admin_tab' => $tab]));
    }

    public static function settings_handle_post(): never
    {
        if ((string)($_POST['debug_log_action'] ?? '') === 'clear') {
            if (!is_dir(dirname(DEBUG_LOG_FILE))) mkdir(dirname(DEBUG_LOG_FILE), 0755, true);
            file_put_contents(DEBUG_LOG_FILE, '', LOCK_EX);
            set_flash('Debug日志已清空');
            go(admin_url(['tab' => 'settings']));
        }
        if ((string)($_POST['ai_log_action'] ?? '') === 'clear') {
            q("DELETE FROM app_ai_logs");
            set_flash('AI 调用日志已清空');
            go(admin_url(['tab' => 'settings'] + ((string)($_POST['ai_log_return'] ?? '') === 'view' ? ['ai_log' => 'view'] : [])));
        }
        if ((string)($_POST['mail_log_action'] ?? '') === 'clear') {
            try {
                q("DELETE FROM app_mail_logs");
            } catch (\Throwable) {
            }
            set_flash('邮件发送日志已清空');
            go(admin_url(['tab' => 'settings'] + ((string)($_POST['mail_log_return'] ?? '') === 'view' ? ['mail_log' => 'view'] : [])));
        }
        if ((string)($_POST['http_log_action'] ?? '') === 'clear') {
            try {
                q("DELETE FROM app_http_logs");
            } catch (\Throwable) {
            }
            set_flash('HTTP 请求日志已清空');
            go(admin_url(['tab' => 'settings'] + ((string)($_POST['http_log_return'] ?? '') === 'view' ? ['http_log' => 'view'] : [])));
        }
        if (isset($_POST['clear_opcache'])) {
            self::clear_opcache_cache();
            set_flash('OPcache已清理');
            go(admin_url(['tab' => 'settings']));
        }
        if (isset($_POST['apcu_action'])) {
            Cache::set_enabled((string)$_POST['apcu_action'] === 'enable');
            set_flash((string)$_POST['apcu_action'] === 'enable' ? 'APCu已启用' : 'APCu已停用');
            go(admin_url(['tab' => 'settings']));
        }
        self::save_settings();
        go(admin_url(['tab' => 'settings']));
    }

    public static function settings_html(): string
    {
        $notice_state = Setup::update_state_data();
        $pending_notice = is_array($notice_state['update_notice'] ?? null) ? $notice_state['update_notice'] : [];
        $notice_sha = (string)($pending_notice['sha'] ?? ($notice_state['update_notice_sent_sha'] ?? ''));
        Setup::deliver_update_notice();
        $settings = settings_cache();
        $fields = [
            'site_name' => ['label' => '网站名', 'required' => true],
            'site_name_title' => ['label' => '网站名title', 'help' => '为空时使用网站名。'],
            'site_base_url' => ['label' => '网站固定地址', 'type' => 'url', 'help' => '填写以 https:// 开头的网站域名。'],
            'site_keywords' => ['label' => '关键字'],
            'site_description' => ['label' => '网站介绍', 'type' => 'textarea'],
            'pinned_topic_ids' => ['label' => '置顶主题ID'],
            'pc_nav_forum_count' => ['label' => 'PC顶部版块数量', 'type' => 'number', 'min' => 0, 'max' => 20, 'help' => 'PC端顶部默认展示的版块数量，默认6个；设为0仅显示“全部版块”。'],
            'topics_per_page' => ['label' => '列表单页数量', 'type' => 'number', 'min' => 1, 'max' => 200],
            'replies_per_page' => ['label' => '回帖单页数量', 'type' => 'number', 'min' => 1, 'max' => 200],
            'max_pagination_pages' => ['label' => '最大分页数', 'type' => 'number', 'min' => 1, 'max' => 1000, 'help' => '限制除主题回帖外的所有分页，默认50。'],
            'username_min_length' => ['label' => '用户名最小长度', 'type' => 'number', 'min' => 0, 'max' => DB_STRING_MAX_LENGTH],
            'username_max_length' => ['label' => '用户名最大长度', 'type' => 'number', 'min' => 1, 'max' => DB_STRING_MAX_LENGTH],
            'email_min_length' => ['label' => '邮箱最小长度', 'type' => 'number', 'min' => 0, 'max' => DB_STRING_MAX_LENGTH],
            'email_max_length' => ['label' => '邮箱最大长度', 'type' => 'number', 'min' => 0, 'max' => DB_STRING_MAX_LENGTH],
            'bio_min_length' => ['label' => '个人简介最小长度', 'type' => 'number', 'min' => 0, 'max' => DB_TEXT_MAX_LENGTH],
            'bio_max_length' => ['label' => '个人简介最大长度', 'type' => 'number', 'min' => 0, 'max' => DB_TEXT_MAX_LENGTH],
            'search_min_length' => ['label' => '搜索关键词最小长度', 'type' => 'number', 'min' => 0, 'max' => DB_STRING_MAX_LENGTH],
            'search_max_length' => ['label' => '搜索关键词最大长度', 'type' => 'number', 'min' => 0, 'max' => DB_STRING_MAX_LENGTH],
            'title_min_length' => ['label' => '标题最小长度', 'type' => 'number', 'min' => 0, 'max' => DB_STRING_MAX_LENGTH],
            'title_max_length' => ['label' => '标题最大长度', 'type' => 'number', 'min' => 0, 'max' => DB_STRING_MAX_LENGTH],
            'topic_body_min_length' => ['label' => '主题内容最小长度', 'type' => 'number', 'min' => 0, 'max' => DB_TEXT_MAX_LENGTH],
            'topic_body_max_length' => ['label' => '主题内容最大长度', 'type' => 'number', 'min' => 0, 'max' => DB_TEXT_MAX_LENGTH],
            'reply_body_min_length' => ['label' => '回帖内容最小长度', 'type' => 'number', 'min' => 0, 'max' => DB_TEXT_MAX_LENGTH],
            'reply_body_max_length' => ['label' => '回帖内容最大长度', 'type' => 'number', 'min' => 0, 'max' => DB_TEXT_MAX_LENGTH],
            'excerpt_length' => ['label' => '摘要长度', 'type' => 'number', 'min' => 0, 'max' => DB_TEXT_MAX_LENGTH],
            'pretty_url' => ['label' => '是否开启rewrite', 'type' => 'checkbox'],
            'site_closed' => ['label' => '是否关闭站点进行维护', 'type' => 'checkbox'],
            'debug_mode' => ['label' => 'Debug模式', 'type' => 'checkbox'],
            'ignore_ssl_errors' => ['label' => '忽略 SSL 证书错误', 'type' => 'checkbox', 'help' => '警示篡改风险'],
            'http_log_mode' => ['label' => 'HTTP 请求日志', 'type' => 'select', 'options' => ['errors' => '仅记录失败请求', 'all' => '记录全部请求', 'off' => '关闭日志'], 'help' => '统一出站 HTTP 服务的日志级别；全部记录会明显增加数据库写入。'],
            'allow_register' => ['label' => '是否允许注册', 'type' => 'checkbox'],
            'default_group_id' => ['label' => '新用户默认用户组', 'type' => 'select', 'options' => array_column(groups_cache(), 'name', 'id')],
            'post_interval_seconds' => ['label' => '发帖/回复间隔（秒）', 'type' => 'number', 'min' => 0, 'max' => 3600, 'help' => '发帖/回复间隔设置为 0 可关闭限制，默认 5 秒一次。'],
            'ai_api_url' => ['label' => 'AI 接口地址', 'help' => 'OpenAI 兼容接口基础地址，如 https://api.deepseek.com/v1。配置后内核统一向插件提供 AI 能力（ai_chat）。'],
            'ai_api_key' => ['label' => 'AI API Key', 'type' => 'password', 'help' => '地址、Key、模型三项都填写后内核 AI 服务可用。'],
            'ai_model' => ['label' => 'AI 模型', 'help' => '如 gpt-4o-mini、deepseek-chat、qwen-plus。'],
            'ai_temperature' => ['label' => 'AI 温度', 'type' => 'number', 'min' => 0, 'max' => 2, 'step' => 'any', 'required' => false, 'help' => '默认 0.7。控制回答的随机性：越低越稳定精准，越高越发散有创意。'],
            'ai_max_tokens' => ['label' => 'AI 单次最大输出', 'type' => 'number', 'min' => 1, 'max' => 200000, 'required' => false, 'help' => '默认 16384，只限制上限不增加费用；超过所用模型上限时部分接口会报错，可按模型调整。'],
            'ai_timeout_seconds' => ['label' => 'AI 请求超时（秒）', 'type' => 'number', 'min' => 1, 'max' => 300, 'required' => false, 'help' => '默认 30 秒。'],
            'mail_host' => ['label' => '邮件 SMTP 服务器', 'help' => '如 smtp.qq.com、smtp.163.com。填写后站点统一邮件服务可用，插件邮件也统一从这里发送。'],
            'mail_port' => ['label' => '邮件 SMTP 端口', 'type' => 'number', 'min' => 1, 'max' => 65535, 'help' => 'SSL 常用 465，STARTTLS 常用 587。'],
            'mail_secure' => ['label' => '邮件加密方式', 'type' => 'select', 'options' => ['ssl' => 'SSL（一般用 465 端口）', 'tls' => 'STARTTLS（一般用 587 端口）', 'none' => '不加密']],
            'mail_username' => ['label' => '邮件 SMTP 用户名', 'help' => '通常为完整邮箱地址；不需要认证时留空。'],
            'mail_password' => ['label' => '邮件 SMTP 密码 / 授权码', 'type' => 'password', 'required' => false, 'value' => '', 'help' => '已保存时留空表示不修改；可使用下方选项清除。'],
            'mail_clear_password' => ['label' => '清除已保存的邮件 SMTP 密码', 'type' => 'checkbox'],
            'mail_from' => ['label' => '系统发件邮箱', 'type' => 'email', 'required' => false, 'help' => '留空时优先使用 SMTP 用户名；都未填写时使用站点域名生成 no-reply 地址。'],
            'mail_from_name' => ['label' => '系统发件人名称', 'required' => false, 'help' => '留空时使用站点名称。'],
            'mail_reply_to' => ['label' => '系统回复邮箱', 'type' => 'email', 'required' => false, 'help' => '收件人点击回复时使用的地址；留空则不额外设置。'],
            'mail_timeout_seconds' => ['label' => '邮件连接超时（秒）', 'type' => 'number', 'min' => 3, 'max' => 120, 'help' => '默认 15 秒。'],
        ];
        $maintenance_tools = '<div class="settings-tool-card"><div><strong>清理 OPcache</strong><span>刷新已编译脚本缓存，适合代码更新后手动触发。</span><span>' . h(Cache::usage_summary('opcache')) . '</span></div>' . post_action_form(admin_url(['tab' => 'settings']), '清理', ['clear_opcache' => '1'], 'settings-tool-action') . '</div>';
        $apcu_supported = Cache::supported();
        $apcu_enabled = Cache::available();
        $apcu_status = $apcu_enabled ? '当前已启用' : ($apcu_supported ? '当前已停用' : 'PHP环境未提供 APCu');
        $apcu_action = $apcu_supported ? post_action_form(admin_url(['tab' => 'settings']), $apcu_enabled ? '停用' : '启用', ['apcu_action' => $apcu_enabled ? 'disable' : 'enable'], 'settings-tool-action') : '';
        $maintenance_tools .= '<div class="settings-tool-card"><div><strong>APCu缓存</strong><span>' . h($apcu_status) . '，用于缓存站点设置及常用元数据。</span><span>' . h(Cache::usage_summary('apcu')) . '</span></div>' . $apcu_action . '</div>';
        if ((string)($settings['debug_mode'] ?? '0') === '1') $maintenance_tools .= '<div class="settings-tool-card"><div><strong>Debug 日志</strong><span>' . h(DEBUG_LOG_FILE) . '</span></div><div class="settings-tool-actions">' . post_action_form(admin_url(['tab' => 'settings']), '清空', ['debug_log_action' => 'clear'], 'settings-tool-action', '确定清空Debug日志？') . '<a class="settings-tool-action" href="' . h(admin_url(['tab' => 'settings', 'debug_log' => 'view'])) . '" target="_blank">查看</a></div></div>';
        $update_state = is_file(UPDATE_STATE_FILE) ? json_decode((string)file_get_contents(UPDATE_STATE_FILE), true) : [];
        $update_sha = is_array($update_state) ? (string)($update_state['sha'] ?? '') : '';
        $update_time = is_array($update_state) ? (string)($update_state['updated_at'] ?? '') : '';
        $update_meta = $update_sha !== '' ? '当前版本 ' . $update_sha . ($update_time !== '' ? ' / ' . $update_time : '') : '尚无在线升级记录';
        $update_action = is_file(APP_DIR . '/optional/Setup.php') ? '<a class="settings-tool-action" href="' . h(route_url('update')) . '">升级</a>' : '<button class="settings-tool-action" type="button" disabled>升级</button>';
        $update_dot = preg_match('/^[a-f0-9]{64}$/', $notice_sha) === 1 ? '<i class="settings-update-dot" title="发现新版本" aria-label="发现新版本"></i>' : '';
        $maintenance_tools .= '<div class="settings-tool-card"><div><strong class="settings-tool-title" data-update-tool-title>系统升级' . $update_dot . '</strong><span>' . h($update_meta) . '</span></div>' . $update_action . '</div>';
        $ai_tools = self::ai_log_card() . self::ai_debug_card();
        $mail_tools = self::mail_log_card() . self::mail_debug_card();
        $http_tools = self::http_log_card();
        $sections = [
            ['id' => 'settings-site', 'title' => '站点信息', 'desc' => '站点名称、固定访问地址与搜索引擎展示信息。', 'fields' => ['site_name', 'site_name_title', 'site_base_url', 'site_keywords', 'site_description']],
            ['id' => 'settings-register', 'title' => '注册与用户', 'desc' => '注册开关、默认用户组与账号资料的长度限制。', 'fields' => ['allow_register', 'default_group_id', 'username_min_length', 'username_max_length', 'email_min_length', 'email_max_length', 'bio_min_length', 'bio_max_length']],
            ['id' => 'settings-content', 'title' => '内容与互动', 'desc' => '置顶主题、发帖频率、搜索与正文长度限制。', 'fields' => ['pinned_topic_ids', 'post_interval_seconds', 'search_min_length', 'search_max_length', 'title_min_length', 'title_max_length', 'topic_body_min_length', 'topic_body_max_length', 'reply_body_min_length', 'reply_body_max_length', 'excerpt_length']],
            ['id' => 'settings-display', 'title' => '展示与分页', 'desc' => '顶部导航、列表数量、分页上限与网址格式。', 'fields' => ['pc_nav_forum_count', 'topics_per_page', 'replies_per_page', 'max_pagination_pages', 'pretty_url']],
            ['id' => 'settings-runtime', 'title' => '运行与安全', 'desc' => '维护模式、调试日志、HTTP 日志与 SSL 证书校验策略。', 'fields' => ['site_closed', 'debug_mode', 'ignore_ssl_errors', 'http_log_mode']],
            ['id' => 'settings-ai', 'title' => 'AI 服务', 'desc' => '统一配置插件可调用的 AI 接口、模型与请求参数。', 'fields' => ['ai_api_url', 'ai_api_key', 'ai_model', 'ai_temperature', 'ai_max_tokens', 'ai_timeout_seconds']],
            ['id' => 'settings-mail', 'title' => '邮件服务', 'desc' => '统一配置 SMTP、发件人与超时，插件邮件均从这里发送。', 'fields' => ['mail_host', 'mail_port', 'mail_secure', 'mail_username', 'mail_password', 'mail_clear_password', 'mail_from', 'mail_from_name', 'mail_reply_to', 'mail_timeout_seconds']],
        ];
        $section_html = '';
        foreach ($sections as $index => $section) {
            $section_id = (string)$section['id'];
            $section_fields = [];
            foreach ((array)$section['fields'] as $name) {
                if (isset($fields[$name])) $section_fields[$name] = $fields[$name];
            }
            $section_html .= '<section class="settings-section" id="' . h($section_id) . '" aria-labelledby="' . h($section_id) . '-title">'
                . '<div class="settings-section-head"><span class="settings-section-index">' . str_pad((string)($index + 1), 2, '0', STR_PAD_LEFT) . '</span><div><h2 id="' . h($section_id) . '-title">' . h((string)$section['title']) . '</h2><p>' . h((string)$section['desc']) . '</p></div></div>'
                . '<div class="settings-fields">' . render_form_fields($section_fields, $settings) . '</div>'
                . '</section>';
        }
        return '<span hidden data-settings-update-check-url="' . h(route_url('update', ['notice_check' => 1])) . '"></span>'
            . '<div class="settings-page">'
            . '<div class="settings-content"><form id="site-settings-form" class="settings-form settings-main-form" method="post">' . form_token() . $section_html
            . '<div class="settings-savebar"><span>共 ' . count($sections) . ' 个设置分区，保存后立即生效。</span><button type="submit">保存全部设置</button></div></form>'
            . '<section class="settings-section settings-section-tools" id="settings-tools" aria-labelledby="settings-tools-title"><div class="settings-section-head"><span class="settings-section-index">' . str_pad((string)(count($sections) + 1), 2, '0', STR_PAD_LEFT) . '</span><div><h2 id="settings-tools-title">维护与日志</h2><p>查看服务状态、执行测试、清理缓存与升级系统。</p></div></div>'
            . '<div class="settings-tool-grid">'
            . '<h3 class="settings-tool-group-title">系统维护</h3>' . $maintenance_tools
            . '<h3 class="settings-tool-group-title">AI 服务工具</h3>' . $ai_tools
            . '<h3 class="settings-tool-group-title">邮件服务工具</h3>' . $mail_tools
            . '<h3 class="settings-tool-group-title">HTTP 服务工具</h3>' . $http_tools
            . '</div>'
            . '</section></div></div>';
    }

    public static function http_log_table_ready(): bool
    {
        try {
            val('SELECT 1 FROM app_http_logs LIMIT 1');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function http_log_card(): string
    {
        if (!self::http_log_table_ready()) {
            return '<div class="settings-tool-card"><div><strong>HTTP 请求日志</strong><span>日志表尚未初始化，请先在系统升级页同步数据库结构。</span></div></div>';
        }
        $row = one("SELECT COUNT(*) AS total, SUM(CASE WHEN ok=0 THEN 1 ELSE 0 END) AS fails FROM app_http_logs");
        $total = (int)($row['total'] ?? 0);
        $fails = (int)($row['fails'] ?? 0);
        $desc = $total > 0 ? '累计 ' . $total . ' 次请求，失败 ' . $fails . ' 次。' : '统一 HTTP 服务暂无请求记录。';
        $actions = post_action_form(admin_url(['tab' => 'settings']), '清空', ['http_log_action' => 'clear'], 'settings-tool-action', '确定清空 HTTP 请求日志？');
        if ($total > 0) $actions .= '<a class="settings-tool-action" href="' . h(admin_url(['tab' => 'settings', 'http_log' => 'view'])) . '">查看</a>';
        return '<div class="settings-tool-card"><div><strong>HTTP 请求日志</strong><span>' . h($desc) . '</span></div><div class="settings-tool-actions">' . $actions . '</div></div>';
    }

    public static function http_log_page(): void
    {
        need_admin();
        if (!self::http_log_table_ready()) {
            $html = '<div class="ai-log"><div class="ai-log-empty">HTTP 日志表尚未初始化，请先在系统升级页同步数据库结构。</div></div>';
            page('HTTP 请求日志', shell_html($html, sidebar_stack_html([sidebar_user_card_html()], ['is_admin' => true, 'admin_tab' => 'settings'])));
            return;
        }
        $plugin = cut(trim((string)($_GET['http_plugin'] ?? '')), 191);
        $status = trim((string)($_GET['http_status'] ?? ''));
        if (!in_array($status, ['ok', 'error'], true)) $status = '';
        $where = [];
        $args = [];
        if ($plugin === '__core__') {
            $where[] = "plugin_id=''";
        } elseif ($plugin !== '') {
            $where[] = 'plugin_id=?';
            $args[] = $plugin;
        }
        if ($status === 'ok') {
            $where[] = 'ok=1';
        } elseif ($status === 'error') {
            $where[] = 'ok=0';
        }
        $where_sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = (int)val("SELECT COUNT(*) FROM app_http_logs" . $where_sql, $args);
        $per_page = 30;
        $pages = max(1, (int)ceil($total / $per_page));
        $page = min($pages, max(1, (int)($_GET['p'] ?? 1)));
        $rows = q("SELECT * FROM app_http_logs" . $where_sql . " ORDER BY id DESC LIMIT " . $per_page . " OFFSET " . (($page - 1) * $per_page), $args)->fetchAll();
        $plugins = q("SELECT DISTINCT plugin_id FROM app_http_logs ORDER BY plugin_id")->fetchAll(\PDO::FETCH_COLUMN);
        $hidden = hidden_inputs(['a' => 'admin', 'tab' => 'settings', 'http_log' => 'view']);
        $plugin_sel = '<select name="http_plugin"><option value="">全部插件</option>';
        foreach ($plugins as $pid) {
            $pid = (string)$pid;
            $value = $pid === '' ? '__core__' : $pid;
            $plugin_sel .= '<option value="' . h($value) . '"' . ($plugin === $value ? ' selected' : '') . '>' . h($pid !== '' ? $pid : '内核') . '</option>';
        }
        $plugin_sel .= '</select>';
        $status_sel = '<select name="http_status"><option value="">全部状态</option><option value="ok"' . ($status === 'ok' ? ' selected' : '') . '>成功</option><option value="error"' . ($status === 'error' ? ' selected' : '') . '>失败</option></select>';
        $filters = '<form class="ai-log-filters" method="get" action="' . h(index_url()) . '">' . $hidden . $plugin_sel . $status_sel . '<button type="submit" class="ai-log-filter-apply">确定</button>' . ($plugin !== '' || $status !== '' ? '<a class="ai-log-filter-clear" href="' . h(admin_url(['tab' => 'settings', 'http_log' => 'view'])) . '">重置</a>' : '') . '</form>';
        $clear = post_action_form(admin_url(['tab' => 'settings']), '清空日志', ['http_log_action' => 'clear', 'http_log_return' => 'view'], 'settings-tool-action', '确定清空全部 HTTP 请求日志？');
        $summary = '共 ' . $total . ' 条记录' . ($plugin !== '' ? ' · 插件 ' . h($plugin === '__core__' ? '内核' : $plugin) : '') . ($status === 'error' ? ' · 仅失败' : ($status === 'ok' ? ' · 仅成功' : ''));
        $body_rows = '';
        foreach ($rows as $r) {
            $ok = (int)$r['ok'] === 1;
            $detail = trim((string)$r['url']);
            if (!$ok && trim((string)$r['error']) !== '') $detail .= "\n\n" . trim((string)$r['error']);
            $collapsible = mb_strlen($detail, 'UTF-8') > 140 || substr_count($detail, "\n") > 2;
            $detail_html = $collapsible
                ? '<details class="ai-log-detail"><summary><span class="ai-log-detail-preview">' . h($detail) . '</span><span class="ai-log-detail-toggle"></span></summary></details>'
                : '<div class="ai-log-detail">' . h($detail !== '' ? $detail : '-') . '</div>';
            $body_rows .= '<div class="ai-log-row' . ($ok ? ' is-ok' : ' is-error') . '">'
                . '<div class="ai-log-meta">'
                . '<span class="ai-log-time" data-label="时间">' . h(date('m-d H:i', (int)$r['created_at'])) . '</span>'
                . '<span class="ai-log-plugin" data-label="插件">' . h((string)$r['plugin_id'] !== '' ? (string)$r['plugin_id'] : '内核') . '</span>'
                . '<span class="ai-log-user" data-label="方法">' . h((string)$r['method']) . '</span>'
                . '<span class="ai-log-model" data-label="主机">' . h((string)$r['host']) . '</span>'
                . '<span class="ai-log-duration" data-label="状态码">' . (int)$r['status'] . '</span>'
                . '<span class="ai-log-duration" data-label="耗时">' . (int)$r['duration_ms'] . 'ms</span>'
                . '<span class="ai-log-user" data-label="尝试">' . (int)$r['attempts'] . ' 次</span>'
                . '<span class="ai-log-status" data-label="结果">' . ($ok ? '成功' : '失败') . '</span>'
                . '</div>'
                . $detail_html
                . '</div>';
        }
        $list = '<div class="ai-log-list">'
            . ($body_rows !== '' ? $body_rows : '<div class="ai-log-empty">没有匹配的日志记录。</div>')
            . '</div>';
        $pagination = paginate($total, $page, $per_page, admin_url(array_filter(['tab' => 'settings', 'http_log' => 'view', 'http_plugin' => $plugin !== '' ? $plugin : null, 'http_status' => $status !== '' ? $status : null])));
        $html = '<div class="ai-log"><div class="ai-log-head"><div><strong>HTTP 请求日志</strong><span>' . $summary . '</span></div>' . $clear . '</div>' . $filters . $list . ($pagination !== '' ? '<div class="pagination-bar">' . $pagination . '</div>' : '') . '</div>';
        page('HTTP 请求日志', shell_html($html, sidebar_stack_html([sidebar_user_card_html()], ['is_admin' => true, 'admin_tab' => 'settings'])));
    }

    public static function mail_log_table_ready(): bool
    {
        try {
            val('SELECT 1 FROM app_mail_logs LIMIT 1');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function mail_log_card(): string
    {
        if (!self::mail_log_table_ready()) {
            return '<div class="settings-tool-card"><div><strong>邮件发送日志</strong><span>日志表尚未初始化，请先在系统升级页同步数据库结构。</span></div></div>';
        }
        $row = one("SELECT COUNT(*) AS total, SUM(CASE WHEN status<>'ok' THEN 1 ELSE 0 END) AS fails FROM app_mail_logs");
        $total = (int)($row['total'] ?? 0);
        $fails = (int)($row['fails'] ?? 0);
        $desc = $total > 0 ? '累计 ' . $total . ' 封邮件，失败 ' . $fails . ' 封。' : '统一邮件服务暂无发送记录。';
        $actions = post_action_form(admin_url(['tab' => 'settings']), '清空', ['mail_log_action' => 'clear'], 'settings-tool-action', '确定清空邮件发送日志？');
        if ($total > 0) $actions .= '<a class="settings-tool-action" href="' . h(admin_url(['tab' => 'settings', 'mail_log' => 'view'])) . '">查看</a>';
        return '<div class="settings-tool-card"><div><strong>邮件发送日志</strong><span>' . h($desc) . '</span></div><div class="settings-tool-actions">' . $actions . '</div></div>';
    }

    public static function mail_log_page(): void
    {
        need_admin();
        if (!self::mail_log_table_ready()) {
            $html = '<div class="ai-log"><div class="ai-log-empty">邮件日志表尚未初始化，请先在系统升级页同步数据库结构。</div></div>';
            page('邮件发送日志', shell_html($html, sidebar_stack_html([sidebar_user_card_html()], ['is_admin' => true, 'admin_tab' => 'settings'])));
            return;
        }
        $plugin = cut(trim((string)($_GET['mail_plugin'] ?? '')), 255);
        $status = trim((string)($_GET['mail_status'] ?? ''));
        if (!in_array($status, ['ok', 'error'], true)) $status = '';
        $where = [];
        $args = [];
        if ($plugin === '__core__') {
            $where[] = "plugin_id=''";
        } elseif ($plugin !== '') {
            $where[] = 'plugin_id=?';
            $args[] = $plugin;
        }
        if ($status === 'ok') {
            $where[] = "status='ok'";
        } elseif ($status === 'error') {
            $where[] = "status<>'ok'";
        }
        $where_sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = (int)val("SELECT COUNT(*) FROM app_mail_logs" . $where_sql, $args);
        $per_page = 30;
        $pages = max(1, (int)ceil($total / $per_page));
        $page = min($pages, max(1, (int)($_GET['p'] ?? 1)));
        $rows = q("SELECT * FROM app_mail_logs" . $where_sql . " ORDER BY id DESC LIMIT " . $per_page . " OFFSET " . (($page - 1) * $per_page), $args)->fetchAll();
        $user_ids = array_values(array_filter(array_unique(array_map(static fn(array $r): int => (int)$r['user_id'], $rows))));
        $names = [];
        if ($user_ids) {
            foreach (q("SELECT id,username FROM app_users WHERE id IN (" . sql_marks(count($user_ids)) . ")", $user_ids)->fetchAll() as $u) $names[(int)$u['id']] = (string)$u['username'];
        }
        $plugins = q("SELECT DISTINCT plugin_id FROM app_mail_logs ORDER BY plugin_id")->fetchAll(\PDO::FETCH_COLUMN);
        $hidden = hidden_inputs(['a' => 'admin', 'tab' => 'settings', 'mail_log' => 'view']);
        $plugin_sel = '<select name="mail_plugin"><option value="">全部插件</option>';
        foreach ($plugins as $pid) {
            $pid = (string)$pid;
            $value = $pid === '' ? '__core__' : $pid;
            $plugin_sel .= '<option value="' . h($value) . '"' . ($plugin === $value ? ' selected' : '') . '>' . h($pid !== '' ? $pid : '内核') . '</option>';
        }
        $plugin_sel .= '</select>';
        $status_sel = '<select name="mail_status"><option value="">全部状态</option><option value="ok"' . ($status === 'ok' ? ' selected' : '') . '>成功</option><option value="error"' . ($status === 'error' ? ' selected' : '') . '>失败</option></select>';
        $filters = '<form class="ai-log-filters" method="get" action="' . h(index_url()) . '">' . $hidden . $plugin_sel . $status_sel . '<button type="submit" class="ai-log-filter-apply">确定</button>' . ($plugin !== '' || $status !== '' ? '<a class="ai-log-filter-clear" href="' . h(admin_url(['tab' => 'settings', 'mail_log' => 'view'])) . '">重置</a>' : '') . '</form>';
        $clear = post_action_form(admin_url(['tab' => 'settings']), '清空日志', ['mail_log_action' => 'clear', 'mail_log_return' => 'view'], 'settings-tool-action', '确定清空全部邮件发送日志？');
        $summary = '共 ' . $total . ' 条记录' . ($plugin !== '' ? ' · 插件 ' . h($plugin === '__core__' ? '内核' : $plugin) : '') . ($status === 'error' ? ' · 仅失败' : ($status === 'ok' ? ' · 仅成功' : ''));
        $body_rows = '';
        foreach ($rows as $r) {
            $ok = (string)$r['status'] === 'ok';
            $detail = trim((string)$r['smtp_trace']);
            if (!$ok && trim((string)$r['error']) !== '') $detail = trim((string)$r['error']) . ($detail !== '' ? "\n\n" . $detail : '');
            $user = $names[(int)$r['user_id']] ?? ((int)$r['user_id'] > 0 ? 'UID ' . (int)$r['user_id'] : '系统');
            $collapsible = mb_strlen($detail, 'UTF-8') > 140 || substr_count($detail, "\n") > 2;
            $detail_html = $collapsible
                ? '<details class="ai-log-detail"><summary><span class="ai-log-detail-preview">' . h($detail) . '</span><span class="ai-log-detail-toggle"></span></summary></details>'
                : '<div class="ai-log-detail">' . h($detail !== '' ? $detail : '-') . '</div>';
            $body_rows .= '<div class="ai-log-row' . ($ok ? ' is-ok' : ' is-error') . '">'
                . '<div class="ai-log-meta">'
                . '<span class="ai-log-time" data-label="时间">' . h(date('m-d H:i', (int)$r['created_at'])) . '</span>'
                . '<span class="ai-log-plugin" data-label="插件">' . h((string)$r['plugin_id'] !== '' ? (string)$r['plugin_id'] : '内核') . '</span>'
                . '<span class="ai-log-user" data-label="用户">' . h($user) . '</span>'
                . '<span class="ai-log-user" data-label="收件人">' . h((string)$r['to_email']) . '</span>'
                . '<span class="ai-log-model" data-label="主题">' . h((string)$r['subject']) . '</span>'
                . '<span class="ai-log-duration" data-label="耗时">' . (int)$r['duration_ms'] . 'ms</span>'
                . '<span class="ai-log-status" data-label="状态">' . ($ok ? '成功' : '失败') . '</span>'
                . '</div>'
                . $detail_html
                . '</div>';
        }
        $list = '<div class="ai-log-list">'
            . ($body_rows !== '' ? $body_rows : '<div class="ai-log-empty">没有匹配的日志记录。</div>')
            . '</div>';
        $pagination = paginate($total, $page, $per_page, admin_url(array_filter(['tab' => 'settings', 'mail_log' => 'view', 'mail_plugin' => $plugin !== '' ? $plugin : null, 'mail_status' => $status !== '' ? $status : null])));
        $html = '<div class="ai-log"><div class="ai-log-head"><div><strong>邮件发送日志</strong><span>' . $summary . '</span></div>' . $clear . '</div>' . $filters . $list . ($pagination !== '' ? '<div class="pagination-bar">' . $pagination . '</div>' : '') . '</div>';
        page('邮件发送日志', shell_html($html, sidebar_stack_html([sidebar_user_card_html()], ['is_admin' => true, 'admin_tab' => 'settings'])));
    }

    public static function mail_debug_card(): string
    {
        $config = Mail::config();
        $desc = Mail::ready()
            ? '服务器 ' . $config['host'] . ':' . $config['port'] . ' · ' . strtoupper($config['secure']) . '。发送一封测试邮件，验证配置与投递。'
            : '邮件服务未配置，填写 SMTP 服务器等参数后即可测试。';
        return '<div class="settings-tool-card"><div><strong>邮件服务测试</strong><span>' . h($desc) . '</span></div><a class="settings-tool-action" href="' . h(admin_url(['tab' => 'settings', 'mail_debug' => 'view'])) . '">测试</a></div>';
    }

    public static function mail_debug_page(): void
    {
        need_admin();
        $default_to = trim((string)(me()['email'] ?? ''));
        $values = ['mail_debug_to' => $default_to, 'mail_debug_subject' => '', 'mail_debug_body' => ''];
        $result = null;
        if (is_post_request()) {
            require_post();
            $values['mail_debug_to'] = trim(post('mail_debug_to', 191));
            $values['mail_debug_subject'] = trim(post('mail_debug_subject', 191));
            $values['mail_debug_body'] = trim(post('mail_debug_body', 20000));
            if (!filter_var($values['mail_debug_to'], FILTER_VALIDATE_EMAIL)) err('请输入有效的测试收件邮箱');
            try {
                $result = Mail::test($values['mail_debug_to'], $values['mail_debug_subject'], $values['mail_debug_body']);
            } catch (\Throwable $e) {
                $result = ['ok' => false, 'error' => $e->getMessage(), 'duration_ms' => 0, 'log_id' => 0];
            }
        }
        $result_html = '';
        if (is_array($result)) {
            $ok = !empty($result['ok']);
            $result_html = '<div class="ai-debug-result' . ($ok ? ' is-ok' : ' is-error') . '"><div class="ai-log-meta">'
                . '<span class="ai-log-status" data-label="结果">' . ($ok ? '发送成功' : '发送失败') . '</span>'
                . '<span class="ai-log-duration" data-label="耗时">' . (int)($result['duration_ms'] ?? 0) . 'ms</span>'
                . ((int)($result['log_id'] ?? 0) > 0 ? '<a class="ai-debug-log-link" href="' . h(admin_url(['tab' => 'settings', 'mail_log' => 'view'])) . '">已写入发送日志</a>' : '')
                . '</div>'
                . ($ok
                    ? '<pre class="ai-debug-output">测试邮件已提交给 SMTP 服务器，请检查收件箱和垃圾邮件箱。实际投递结果以收件方服务器为准。</pre>'
                    : '<div class="ai-debug-error">' . h((string)($result['error'] ?? '未知错误')) . '</div>')
                . '</div>';
        }
        $config = Mail::config();
        $fields = [
            'mail_debug_to' => ['label' => '测试收件邮箱', 'type' => 'email', 'required' => true],
            'mail_debug_subject' => ['label' => '测试邮件主题', 'required' => false, 'help' => '留空使用系统默认测试主题。'],
            'mail_debug_body' => ['label' => '测试邮件正文', 'type' => 'textarea', 'required' => false, 'help' => '留空使用系统默认测试正文。'],
        ];
        $summary = Mail::ready()
            ? '当前服务器 ' . $config['host'] . ':' . $config['port'] . '，加密 ' . strtoupper($config['secure']) . '。每次测试都会真实发送并写入统一日志。'
            : '邮件服务未配置，请先在后台设置中填写 SMTP 服务器等参数。';
        $html = '<div class="ai-debug"><div class="ai-log-head"><div><strong>邮件服务测试</strong><span>' . h($summary) . '</span></div></div>'
            . ($result_html !== '' ? $result_html : '')
            . '<div class="form-panel settings-form"><form method="post">' . form_token() . render_form_fields($fields, $values) . '<div class="row settings-actions"><button type="submit">发送测试</button><a class="btn alt" href="' . h(admin_url(['tab' => 'settings'])) . '">返回设置</a></div></form></div>'
            . '</div>';
        page('邮件服务测试', shell_html($html, sidebar_stack_html([sidebar_user_card_html()], ['is_admin' => true, 'admin_tab' => 'settings'])));
    }

    public static function ai_log_card(): string
    {
        $row = one("SELECT COUNT(*) AS total, SUM(CASE WHEN status<>'ok' THEN 1 ELSE 0 END) AS fails FROM app_ai_logs");
        $total = (int)($row['total'] ?? 0);
        $fails = (int)($row['fails'] ?? 0);
        $desc = $total > 0 ? '累计 ' . $total . ' 次调用，失败 ' . $fails . ' 次。' : '内核 AI 服务暂无调用记录。';
        $actions = post_action_form(admin_url(['tab' => 'settings']), '清空', ['ai_log_action' => 'clear'], 'settings-tool-action', '确定清空 AI 调用日志？');
        if ($total > 0) $actions .= '<a class="settings-tool-action" href="' . h(admin_url(['tab' => 'settings', 'ai_log' => 'view'])) . '">查看</a>';
        return '<div class="settings-tool-card"><div><strong>AI 调用日志</strong><span>' . h($desc) . '</span></div><div class="settings-tool-actions">' . $actions . '</div></div>';
    }

    public static function ai_log_page(): void
    {
        need_admin();
        $plugin = cut(trim((string)($_GET['ai_plugin'] ?? '')), 255);
        $status = trim((string)($_GET['ai_status'] ?? ''));
        if (!in_array($status, ['ok', 'error'], true)) $status = '';
        $where = [];
        $args = [];
        if ($plugin === '__core__') {
            $where[] = "plugin_id=''";
        } elseif ($plugin !== '') {
            $where[] = 'plugin_id=?';
            $args[] = $plugin;
        }
        if ($status === 'ok') {
            $where[] = "status='ok'";
        } elseif ($status === 'error') {
            $where[] = "status<>'ok'";
        }
        $where_sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = (int)val("SELECT COUNT(*) FROM app_ai_logs" . $where_sql, $args);
        $per_page = 30;
        $pages = max(1, (int)ceil($total / $per_page));
        $page = min($pages, max(1, (int)($_GET['p'] ?? 1)));
        $rows = q("SELECT * FROM app_ai_logs" . $where_sql . " ORDER BY id DESC LIMIT " . $per_page . " OFFSET " . (($page - 1) * $per_page), $args)->fetchAll();
        $user_ids = array_values(array_filter(array_unique(array_map(static fn(array $r): int => (int)$r['user_id'], $rows))));
        $names = [];
        if ($user_ids) {
            foreach (q("SELECT id,username FROM app_users WHERE id IN (" . sql_marks(count($user_ids)) . ")", $user_ids)->fetchAll() as $u) $names[(int)$u['id']] = (string)$u['username'];
        }
        $plugins = q("SELECT DISTINCT plugin_id FROM app_ai_logs ORDER BY plugin_id")->fetchAll(\PDO::FETCH_COLUMN);
        $hidden = hidden_inputs(['a' => 'admin', 'tab' => 'settings', 'ai_log' => 'view']);
        $plugin_sel = '<select name="ai_plugin"><option value="">全部插件</option>';
        foreach ($plugins as $pid) {
            $pid = (string)$pid;
            $value = $pid === '' ? '__core__' : $pid;
            $plugin_sel .= '<option value="' . h($value) . '"' . ($plugin === $value ? ' selected' : '') . '>' . h($pid !== '' ? $pid : '内核') . '</option>';
        }
        $plugin_sel .= '</select>';
        $status_sel = '<select name="ai_status"><option value="">全部状态</option><option value="ok"' . ($status === 'ok' ? ' selected' : '') . '>成功</option><option value="error"' . ($status === 'error' ? ' selected' : '') . '>失败</option></select>';
        $filters = '<form class="ai-log-filters" method="get" action="' . h(index_url()) . '">' . $hidden . $plugin_sel . $status_sel . '<button type="submit" class="ai-log-filter-apply">确定</button>' . ($plugin !== '' || $status !== '' ? '<a class="ai-log-filter-clear" href="' . h(admin_url(['tab' => 'settings', 'ai_log' => 'view'])) . '">重置</a>' : '') . '</form>';
        $clear = post_action_form(admin_url(['tab' => 'settings']), '清空日志', ['ai_log_action' => 'clear', 'ai_log_return' => 'view'], 'settings-tool-action', '确定清空全部 AI 调用日志？');
        $summary = '共 ' . $total . ' 条记录' . ($plugin !== '' ? ' · 插件 ' . h($plugin === '__core__' ? '内核' : $plugin) : '') . ($status === 'error' ? ' · 仅失败' : ($status === 'ok' ? ' · 仅成功' : ''));
        $body_rows = '';
        foreach ($rows as $r) {
            $ok = (string)$r['status'] === 'ok';
            $detail = $ok ? trim((string)$r['response_excerpt']) : trim((string)$r['error']);
            $tokens = ((int)$r['prompt_tokens'] > 0 || (int)$r['completion_tokens'] > 0) ? (int)$r['prompt_tokens'] . ' + ' . (int)$r['completion_tokens'] : '-';
            $user = $names[(int)$r['user_id']] ?? ((int)$r['user_id'] > 0 ? 'UID ' . (int)$r['user_id'] : '系统');
            $collapsible = mb_strlen($detail, 'UTF-8') > 140 || substr_count($detail, "\n") > 2;
            $detail_html = $collapsible
                ? '<details class="ai-log-detail"><summary><span class="ai-log-detail-preview">' . h($detail) . '</span><span class="ai-log-detail-toggle"></span></summary></details>'
                : '<div class="ai-log-detail">' . h($detail) . '</div>';
            $body_rows .= '<div class="ai-log-row' . ($ok ? ' is-ok' : ' is-error') . '">'
                . '<div class="ai-log-meta">'
                . '<span class="ai-log-time" data-label="时间">' . h(date('m-d H:i', (int)$r['created_at'])) . '</span>'
                . '<span class="ai-log-plugin" data-label="插件">' . h((string)$r['plugin_id'] !== '' ? (string)$r['plugin_id'] : '内核') . '</span>'
                . '<span class="ai-log-user" data-label="用户">' . h($user) . '</span>'
                . '<span class="ai-log-model" data-label="模型">' . h((string)$r['model']) . '</span>'
                . '<span class="ai-log-tokens" data-label="Token">' . h($tokens) . '</span>'
                . '<span class="ai-log-duration" data-label="耗时">' . (int)$r['duration_ms'] . 'ms</span>'
                . '<span class="ai-log-status" data-label="状态">' . ($ok ? '成功' : '失败') . '</span>'
                . '</div>'
                . $detail_html
                . '</div>';
        }
        $list = '<div class="ai-log-list">'
            . ($body_rows !== '' ? $body_rows : '<div class="ai-log-empty">没有匹配的日志记录。</div>')
            . '</div>';
        $pagination = paginate($total, $page, $per_page, admin_url(array_filter(['tab' => 'settings', 'ai_log' => 'view', 'ai_plugin' => $plugin !== '' ? $plugin : null, 'ai_status' => $status !== '' ? $status : null])));
        $html = '<div class="ai-log"><div class="ai-log-head"><div><strong>AI 调用日志</strong><span>' . $summary . '</span></div>' . $clear . '</div>' . $filters . $list . ($pagination !== '' ? '<div class="pagination-bar">' . $pagination . '</div>' : '') . '</div>';
        page('AI 调用日志', shell_html($html, sidebar_stack_html([sidebar_user_card_html()], ['is_admin' => true, 'admin_tab' => 'settings'])));
    }

    public static function ai_debug_card(): string
    {
        $desc = Ai::ready()
            ? '模型 ' . (string)setting('ai_model', '') . ' · 温度 ' . (float)setting('ai_temperature', '0.7') . ' · 最大输出 ' . (int)setting('ai_max_tokens', '16384') . '。发送一条测试消息，验证接口与参数。'
            : 'AI 服务未配置，填写接口地址、Key 和模型后即可测试。';
        return '<div class="settings-tool-card"><div><strong>AI 调用调试</strong><span>' . h($desc) . '</span></div><a class="settings-tool-action" href="' . h(admin_url(['tab' => 'settings', 'ai_debug' => 'view'])) . '">调试</a></div>';
    }

    public static function ai_debug_page(): void
    {
        need_admin();
        $default_prompt = '你好，请用一句话介绍你自己。';
        $values = ['ai_debug_prompt' => $default_prompt, 'ai_debug_system' => '', 'ai_debug_temperature' => '', 'ai_debug_max_tokens' => '', 'ai_debug_json' => '0'];
        $result = null;
        if (is_post_request()) {
            require_post();
            $values['ai_debug_prompt'] = trim(post('ai_debug_prompt', DB_TEXT_MAX_LENGTH));
            if ($values['ai_debug_prompt'] === '') $values['ai_debug_prompt'] = $default_prompt;
            $values['ai_debug_system'] = trim(post('ai_debug_system', DB_TEXT_MAX_LENGTH));
            $values['ai_debug_temperature'] = trim((string)($_POST['ai_debug_temperature'] ?? ''));
            $values['ai_debug_max_tokens'] = trim((string)($_POST['ai_debug_max_tokens'] ?? ''));
            $values['ai_debug_json'] = isset($_POST['ai_debug_json']) ? '1' : '0';
            $options = [];
            if ($values['ai_debug_temperature'] !== '') $options['temperature'] = min(2, max(0, (float)$values['ai_debug_temperature']));
            if ($values['ai_debug_max_tokens'] !== '') $options['max_tokens'] = min(200000, max(1, (int)$values['ai_debug_max_tokens']));
            if ($values['ai_debug_json'] === '1') $options['json'] = true;
            try {
                $result = Ai::chat_text($values['ai_debug_system'], $values['ai_debug_prompt'], $options);
            } catch (\Throwable $e) {
                $result = ['ok' => false, 'content' => '', 'error' => $e->getMessage(), 'model' => (string)setting('ai_model', ''), 'duration_ms' => 0, 'log_id' => 0, 'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0]];
            }
        }
        $result_html = '';
        if (is_array($result)) {
            $ok = !empty($result['ok']);
            $usage = (array)($result['usage'] ?? []);
            $result_html = '<div class="ai-debug-result' . ($ok ? ' is-ok' : ' is-error') . '"><div class="ai-log-meta">'
                . '<span class="ai-log-status" data-label="结果">' . ($ok ? '成功' : '失败') . '</span>'
                . '<span class="ai-log-model" data-label="模型">' . h((string)($result['model'] ?? '')) . '</span>'
                . '<span class="ai-log-duration" data-label="耗时">' . (int)($result['duration_ms'] ?? 0) . 'ms</span>'
                . '<span class="ai-log-tokens" data-label="Token">' . (int)($usage['prompt_tokens'] ?? 0) . ' + ' . (int)($usage['completion_tokens'] ?? 0) . '</span>'
                . ((int)($result['log_id'] ?? 0) > 0 ? '<a class="ai-debug-log-link" href="' . h(admin_url(['tab' => 'settings', 'ai_log' => 'view'])) . '">已写入调用日志</a>' : '')
                . '</div>'
                . ($ok
                    ? '<pre class="ai-debug-output">' . h((string)$result['content']) . '</pre>'
                    : '<div class="ai-debug-error">' . h((string)($result['error'] ?? '未知错误')) . '</div>')
                . '</div>';
        }
        $settings = settings_cache();
        $fields = [
            'ai_debug_prompt' => ['label' => '提示词', 'type' => 'textarea', 'required' => true, 'help' => '作为用户消息发送给 AI。'],
            'ai_debug_system' => ['label' => '系统提示词', 'type' => 'textarea', 'required' => false, 'help' => '可选，留空则只发送用户消息。'],
            'ai_debug_temperature' => ['label' => '温度', 'type' => 'number', 'min' => 0, 'max' => 2, 'step' => 'any', 'required' => false, 'help' => '留空使用后台设置的值（' . (float)($settings['ai_temperature'] ?? '0.7') . '）。'],
            'ai_debug_max_tokens' => ['label' => '最大输出', 'type' => 'number', 'min' => 1, 'max' => 200000, 'required' => false, 'help' => '留空使用后台设置的值（' . (int)($settings['ai_max_tokens'] ?? '16384') . '）。'],
            'ai_debug_json' => ['label' => 'JSON 模式', 'type' => 'checkbox', 'help' => '要求接口返回 JSON 对象。'],
        ];
        $summary = Ai::ready()
            ? '当前模型 ' . (string)($settings['ai_model'] ?? '') . '，接口 ' . (string)($settings['ai_api_url'] ?? '') . '。每次测试都会真实调用一次并写入调用日志。'
            : 'AI 服务未配置，请先在后台设置中填写接口地址、Key 和模型。';
        $html = '<div class="ai-debug"><div class="ai-log-head"><div><strong>AI 调用调试</strong><span>' . h($summary) . '</span></div></div>'
            . ($result_html !== '' ? $result_html : '')
            . '<div class="form-panel settings-form"><form method="post">' . form_token() . render_form_fields($fields, $values) . '<div class="row settings-actions"><button type="submit">发送测试</button><a class="btn alt" href="' . h(admin_url(['tab' => 'settings'])) . '">返回设置</a></div></form></div>'
            . '</div>';
        page('AI 调用调试', shell_html($html, sidebar_stack_html([sidebar_user_card_html()], ['is_admin' => true, 'admin_tab' => 'settings'])));
    }

    public static function groups_html(): string
    {
        $html = '<table class="list admin-bulk-list"><tr><th>名称</th><th>用户和内容管理</th><th>后台管理</th><th><a class="admin-head-add" href="' . h(admin_url(['do' => 'edit', 'type' => 'group', 'id' => 0])) . '">添加</a></th></tr>';
        foreach (groups_cache() as $group) $html .= '<tr><td><strong class="admin-name">' . h($group['name']) . '</strong></td><td>' . self::flag((int)($group['allow_manage'] ?? 0)) . '</td><td>' . self::flag((int)($group['allow_admin'] ?? 0)) . '</td><td class="ops"><a href="' . h(admin_url(['do' => 'edit', 'type' => 'group', 'id' => (int)$group['id']])) . '">编辑</a>' . post_action_form(admin_url(['do' => 'delete']), '删除', ['type' => 'groups', 'id' => (int)$group['id'], 'tab' => 'groups'], 'danger', '确定删除？') . '</td></tr>';
        return $html . '</table>';
    }

    public static function forums_html(): string
    {
        $html = '<table class="list admin-bulk-list"><tr><th>名称</th><th>排序</th><th>权限</th><th><a class="admin-head-add" href="' . h(admin_url(['do' => 'edit', 'type' => 'forum', 'id' => 0])) . '">添加</a></th></tr>';
        foreach (forums_cache() as $forum) {
            $permissions = [];
            foreach (['allow_view_groups' => '浏览', 'allow_post_groups' => '发帖', 'allow_reply_groups' => '回帖'] as $field => $label) {
                $count = count(forum_group_ids($forum, $field));
                $permissions[] = $label . ':' . ($count ? $count . '组' : '不限');
            }
            $html .= '<tr><td><strong class="admin-name">' . h($forum['name']) . '</strong></td><td><span class="admin-group-pill">' . (int)$forum['sort'] . '</span></td><td>' . h(implode(' / ', $permissions)) . '</td><td class="ops"><a href="' . h(admin_url(['do' => 'edit', 'type' => 'forum', 'id' => (int)$forum['id']])) . '">编辑</a>' . post_action_form(admin_url(['do' => 'delete']), '删除', ['type' => 'forums', 'id' => (int)$forum['id'], 'tab' => 'forums'], 'danger', '确定删除？') . '</td></tr>';
        }
        return $html . '</table>';
    }

    public static function page(): void
    {
        need_admin();
        $tab = (string)($_GET['tab'] ?? 'settings');
        if ($tab === 'settings' && (string)($_GET['debug_log'] ?? '') === 'view') {
            header('Content-Type: text/plain; charset=utf-8');
            echo is_file(DEBUG_LOG_FILE) ? (string)file_get_contents(DEBUG_LOG_FILE) : '';
            exit;
        }
        if ($tab === 'plugins' && is_post_request()) Plugin::admin_plugins_handle_post();
        if ($tab === 'plugins' && (string)($_GET['plugin_action'] ?? '') === 'enable_uploaded') Plugin::plugin_enable_uploaded_page();
        if ($tab === 'settings' && (string)($_GET['ai_log'] ?? '') === 'view') {
            self::ai_log_page();
            return;
        }
        if ($tab === 'settings' && (string)($_GET['ai_debug'] ?? '') === 'view') {
            self::ai_debug_page();
            return;
        }
        if ($tab === 'settings' && (string)($_GET['mail_log'] ?? '') === 'view') {
            self::mail_log_page();
            return;
        }
        if ($tab === 'settings' && (string)($_GET['http_log'] ?? '') === 'view') {
            self::http_log_page();
            return;
        }
        if ($tab === 'settings' && (string)($_GET['mail_debug'] ?? '') === 'view') {
            self::mail_debug_page();
            return;
        }
        if ($tab === 'settings' && is_post_request()) self::settings_handle_post();
        $html = match ($tab) {
            'settings' => self::settings_html(),
            'groups' => self::groups_html(),
            'forums' => self::forums_html(),
            'plugins' => admin_plugins_html(),
            default => Plugin::admin_plugin_tab_html($tab)
        };
        if ($html === null) err('你访问的页面不存在', 404);
        page('后台', self::layout($tab, $html));
    }

    public static function edit_page(): void
    {
        need_admin();
        $type = $_GET['type'] ?? $_POST['type'] ?? '';
        if (is_post_request()) {
            if ($type === 'group') self::save_group();
            elseif ($type === 'forum') self::save_forum();
            else err('参数错误');
            go(admin_url(['tab' => $type . 's']));
        }
        if ($type === 'group') {
            $g = id() ? (group_by_id(id()) ?: err('用户组不存在')) : ['id' => 0, 'name' => '', 'allow_manage' => 0, 'allow_admin' => 0];
            $tab = 'groups';
            $body = input('名称', 'name', $g['name'], 'text', true) . checkbox('允许用户和内容管理', 'allow_manage', (bool)(int)($g['allow_manage'] ?? 0)) . checkbox('允许后台管理', 'allow_admin', (bool)(int)($g['allow_admin'] ?? 0));
        } elseif ($type === 'forum') {
            $f = id() ? forum_by_id(id()) : ['id' => 0, 'name' => '', 'description' => '', 'sort' => 0, 'allow_view_groups' => '', 'allow_post_groups' => '', 'allow_reply_groups' => ''];
            if (!$f) err('版块不存在');
            $tab = 'forums';
            $body = input('名称', 'name', $f['name'], 'text', true) . number_input('排序', 'sort', $f['sort']) . textarea('描述', 'description', $f['description']) . self::forum_group_select_options($f, 'allow_view_groups', '允许浏览用户组') . self::forum_group_select_options($f, 'allow_post_groups', '允许发帖用户组') . self::forum_group_select_options($f, 'allow_reply_groups', '允许回帖用户组');
        } else err('参数错误');
        $is_new = id() === 0;
        $label = $type === 'group' ? '用户组' : '版块';
        $title = ($is_new ? '添加' : '编辑') . $label;
        $summary = '<div class="admin-plugin-summary"><strong>' . h($title) . '</strong><span>' . h($is_new
            ? '填写后保存，返回列表即可看到新的' . $label . '。'
            : ($type === 'group' ? '修改名称与管理权限，保存后立即生效。' : '修改名称、排序与访问权限，保存后立即生效。')) . '</span></div>';
        page($title, self::layout($tab, '<div class="form-panel admin-form-panel"><div class="admin-form-head">' . $summary . '</div><form method="post">' . form_token() . '<input type="hidden" name="type" value="' . h($type) . '"><input type="hidden" name="id" value="' . id() . '">' . $body . '<button>保存</button></form></div>'));
    }

    public static function route(): void
    {
        $do = (string)($_GET['do'] ?? '');
        if ($do === 'edit') {
            self::edit_page();
            return;
        }
        if ($do === '') {
            self::page();
            return;
        }
        if ($do !== 'delete') err('你访问的页面不存在', 404);
        require_post();
        need_admin();
        $type = ['group' => 'groups', 'groups' => 'groups', 'forum' => 'forums', 'forums' => 'forums'][$_POST['type'] ?? ''] ?? '';
        if (!in_array($type, ['groups', 'forums'], true)) err('参数错误');
        if (!self::can_delete($type, id())) err('无权限');
        del($type, id());
        go(admin_url(['tab' => $type]));
    }
}
