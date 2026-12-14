# bbs1.org 插件开发路标

> 这是路标，不是 API 手册。接口以 `index.php`、`app/optional/*.php` 等当前项目代码为准；本文只负责告诉你往哪走、哪里有坑、交付前查什么。
> AI 工作法：先侦察，再选入口，按当前项目代码实现，只写插件目录，最后自检。没查到源码就停下来读，不要凭记忆补接口。
> 阅读路径：开工读 §0–§3；写功能按需查 §4–§8；交付看 §9–§10。不要从头背到尾。

## 0. 开工前 60 秒

```bash
rg -n "^function (page|form_shell|form_token|json_response|route_url|need_login|need_admin|need_manage|h|app_db_|topic_list_|plugin_)" index.php
rg -n "hook\('[^']+'" index.php app/optional
rg -n "data-slot=" index.php app/optional
```

**只记五条**：只写插件目录且全部前缀；manifest 静态数组且版本必升；逐行 Hook 不查库；输出 `h()`、改状态 POST+CSRF、权限先查；HTTP/AI/邮件/DB/定时任务全走核心。

### 源码地图

| 要查 | 打开 |
| --- | --- |
| 插件注册、同步、缓存、路由、资源、市场、分享 | `app/optional/Plugin.php` |
| Hook 调度、页面、表单、帖子、列表、数据库助手 | `index.php` |
| 定时任务、租约、队列 | `app/optional/Cron.php` |
| AI / 邮件 / 出站 HTTP | `app/optional/Ai.php` / `Mail.php` / `Http.php` |
| 后台壳与页面 | `app/optional/Admin.php` |
| 前台公共 JS API | `app/assets/index.js` |

## 1. 先选入口

| 需求 | 用什么 | 先读 |
| --- | --- | --- |
| 导航/Tab 加一条静态链接 | manifest `links`，不写 Hook | `Plugin.php::plugin_entry_definitions()` |
| 往现有页面插 HTML/表单/按钮 | 细粒度 Hook | 本文 §4、`index.php::hook()` |
| 列表行加数据/角标 | `topic.index_data.loaded` 预载，`topic.title_suffix` / `topic.after_render` 只读缓存 | §7 |
| 独立前台页面 | manifest `routes` + `page()` | `index.php::page()` |
| 后台页面 | `admin_tabs`（内容）+ `links.admin_tabs`（入口）+ `entries.admin_tabs`（开关，未声明默认开） | `Plugin.php::admin_plugin_tab_html()` |
| 整体换模板/换肤 | `page.template*`、`topic.index_template*`、`topic.template*` | §4 |
| 定时采集/清理 | manifest `cron` | `app/optional/Cron.php` |
| 跨插件复用能力 | 提供方注册私有 Hook `id.xxx`，消费方 `hook()` 调用并传缺省值 | §2 第 2 条 |

优先级：能 `links` 就不写 Hook；能细粒度 Hook 就不整页接管；能批量预载就不逐行查库。

## 2. 硬约束

1. **身份**：目录名与 manifest `id` 一致，只用 `[a-z0-9_-]`。PHP 函数 `id_`、常量 `ID_`、类 `Id...`、JS 函数/顶层变量 `id_`、私有 Hook `id.`、CSS 类/变量/`data-*`/事件 `id-*`、`--id-*`、`data-id-*`。自有文件、锁、缓存、Cookie、`localStorage` 键也必须带 ID。
2. **边界**：只写 `app/plugins/<id>/`。不改核心，不引入框架/Composer，不注册无前缀全局，不直接调用其他插件的函数/类/常量，不依赖其他插件的 CSS/JS。跨插件能力只能走私有 Hook：提供方未启用时 Hook 无人注册、原值返回，消费方据此降级。
3. **文件**：`plugin.php` 必须以 `<?php` 开头，并用 `if (!defined('APP_ROOT')) exit;` 做直接访问保护；上传会自动清理文件头空白与 UTF-8 BOM，保护行按 token 校验，接受 `!\defined(...)`、`defined(...) === false` 等安全等价写法，但新插件统一使用标准写法。路径用 `DATA_DIR`、`PLUGIN_DIR`、`UPLOAD_DIR`，不要硬编码部署目录。
4. **manifest**：必须写 `id`、`name`、`version`、`description`、`author`；按需声明 `assets`（多文件模式可省略）、`assets_mode`、`hooks`、`links`、`routes`、`admin_tabs`、`cron`、`install`、`uninstall`、`entries`。manifest 必须是**静态字面量数组**：顶层直接 `return [...]`；值只允许字符串、数字、布尔、`null`、嵌套数组、`__DIR__` / `__FILE__` / `__LINE__`、顶层 `const` / `define()` 的单字面量常量，以及字符串 `.` 拼接。禁止函数调用、变量、闭包（含 `static fn`）、`array_merge()`、类常量、展开运算符和条件表达式；`hooks` 回调只能是函数名字符串。核心同步用 tokenizer 静态解析，**不再 include 插件文件**；解析失败会以「插件定义必须是静态返回的数组」或「插件语法错误」自动停用插件。需要动态值就改成顶层 `const` 或命名函数。
5. **版本**：只要动过插件目录里的任何文件（`plugin.php`、`includes/`、`plugin.css` / `plugin.js`、`assets/`），manifest `version` 必须递增，至少补丁位。`description` 面向普通用户，只写可感知功能和收益，不写技术实现、依赖、版本更新点。
6. **生命周期**：新插件同步后默认停用；市场安装/更新后也会停用，再次启用时才执行当前版本 `install`。`install` 必须可重复执行，只建自己的表、列、索引；Schema 函数只能在 `install` 里调用。`uninstall` 只删插件明确拥有的数据，不碰用户内容和别人的附件。读取旧配置要补默认值并归一化布尔、枚举、长度和上下限。
7. **数据**：建表/补列/索引/删表用 `app_db_*`；普通查询用 `q()`、`one()`、`val()`，多步写入用 `tx()`。插件表前缀 `plugin_<id>_`；核心表原则上不改，确需加列必须叫 `plugin_<id>_<字段>`，用 `app_db_ensure_columns()` / `app_db_drop_column()`，禁止手拼 `ALTER TABLE`。Upsert 键必须有主键或唯一索引。
8. **N+1**：查询数随页内行数线性增长就是违规。列表、回帖、逐行 Hook 内禁止逐条查库；先收集 ID，分块 `IN (...)` 批量取，再内存映射。详情页整页只触发一次的查询不算违规。
9. **跨库**：`db_driver()` 有 `sqlite`、`mysql`、`pgsql` 三值；只写 `mysql ? A : B` 不合格。所有分支用 `match (db_driver())` 显式列全，优先用 `app_db_types()`、`app_db_upsert()`、`app_db_last_insert_id()`、`app_db_greatest()`，不要自己写方言。
10. **输出与权限**：所有外部/用户数据输出前 `h()`；URL 用 `route_url()` / `admin_url()` / `base_url()`。发帖、回帖、管理、用户数据路由必须显式 `need_login()` / `need_admin()` / `need_manage()` 或对应 `can_manage_*()`。改状态只接受 POST，调用 `require_post()`，表单带 `form_token()`。
11. **安全**：文件名和路径走白名单，拒绝 `..`、绝对路径、符号链接、可执行扩展名。上传/远程文件限制协议、主机、类型、大小，拒绝凭据 URL 和脚本。Cookie、Token、密码、密钥不得进入页面、日志、错误信息、队列键或公开文件。
12. **外部服务**：HTTP 只用 `http_request()` / `http_get()` / `http_post()` / `http_json()`；邮件只用 `mail_send()`；AI 只用 `ai_chat()` / `ai_chat_text()`。不要自己写 cURL、`file_get_contents()`、SMTP 或 API Key 配置。统一服务已带超时、大小上限、重定向限制和日志。
13. **资源**：默认多文件，固定 CSS/JS 放插件目录的 `plugin.css` / `plugin.js`，核心自动登记，manifest 不需要 `assets`；需要动态生成或特殊路径时才用 `assets` 回调或 `['file' => ...]`。资源函数无参数、返回源码、不依赖当前用户/页面/CSRF；动态值通过 `data-*` 传。只在少数页面用的重型资源声明 `assets_mode => 'ondemand'`，并在真正产出该页 HTML 的函数里 `plugin_asset_require()`。
14. **前端**：不要改 `app/assets/plugins.css` / `plugins.js`。插件 JS 由核心自动包 IIFE，异常不外溢；仍需给函数、顶层变量、全局导出、事件、存储键加前缀。导出到 `window.<id>`，不要覆盖 `window.bbs1`。选择器限定在自有根容器，不覆盖 `body`、通用标签、核心类或其他插件类。
15. **定时任务**：manifest `cron` 注册，任务名插件内唯一，`callback` 是已定义函数名。回调必须幂等，用互斥锁、唯一来源键和可重试队列；多请求任务用唯一 `queue_key`。租约 30 分钟，预计超过 5 分钟的任务要在循环里调用 `\app\optional\Cron::cron_lease_touch()`。
16. **Hook 契约**：回调是函数名字符串。普通过滤器返回修改后的值，返回 `null` 表示不修改；追加式 Hook 必须返回 `$value . 自身输出`，不能返回空串覆盖别人。私有 Hook 回调**不得抛异常**：`plugin_call()` 捕获异常会停用提供方插件；拒绝要表达为返回值。
17. **代码风格**：原生 PHP，参数类型明确，分支可读，错误信息简短。新写的代码不加注释，解释放交付说明/对话；已有注释不要动。

**以当前项目代码为准**：新插件直接使用 `index.php`、`app/optional/*.php` 等当前项目代码里已有的函数、字段与 Hook；不要凭记忆造接口。

## 3. 最小骨架（多文件，推荐）

```text
app/plugins/demo/
├── plugin.php
├── plugin.css
└── plugin.js
```

`plugin.php`：

```php
<?php
if (!defined('APP_ROOT')) exit;

const DEMO_VERSION = '1.0.0';

function demo_config(): array
{
    $raw = plugin_config('demo', []);
    return [
        'enabled' => (int)($raw['enabled'] ?? 1) === 1,
    ];
}

function demo_install(array $plugin): void
{
    $t = app_db_types();
    app_db_create_table(
        'plugin_demo_items',
        "id {$t['id']},item_key {$t['key']} NOT NULL UNIQUE,title {$t['string']} NOT NULL,created_at {$t['uint']} NOT NULL"
    );
}

function demo_footer($html, array $ctx): string
{
    if (($ctx['page_type'] ?? '') === 'admin') return (string)$html;
    return (string)$html . '<span class="demo-badge">Demo</span>';
}

function demo_page(array $plugin): void
{
    need_login();
    page('Demo', '<button type="button" class="demo-badge" data-demo-toggle>Demo</button><div class="demo-panel" data-demo-panel>内容</div>');
}

return [
    'id' => 'demo',
    'name' => 'Demo',
    'version' => DEMO_VERSION,
    'description' => '在页脚显示演示标记，并提供一个示例页面。',
    'author' => 'your-name',
    'hooks' => ['page.footer' => 'demo_footer'],
    'routes' => ['demo' => 'demo_page'],
    'install' => 'demo_install',
];
```

`plugin.css`：

```css
.demo-badge{color:var(--brand);font-size:var(--font-size-sm)}
.demo-panel{display:none}
.demo-panel.is-open{display:block}
```

`plugin.js`：

```js
document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-demo-toggle]');
    if (!button) return;
    var panel = document.querySelector('[data-demo-panel]');
    if (panel) panel.classList.toggle('is-open');
});
```

多文件是默认形态：`plugin.css` / `plugin.js` 由核心自动登记，manifest 不用写 `assets`；插件目录有 `plugin.php` 之外的文件时，分享/下载和市场安装都会按整包 ZIP 处理。逻辑变多再把 PHP 拆到 `includes/`，`plugin.php` 只保留入口、`require` 和 manifest。图片、字体、PDF 等放 `assets/`，用 `plugin_static_url()` 取地址。

## 4. Hook 地图

| Hook | 时机/用途 | 关键约束 |
| --- | --- | --- |
| `app.boot` | 每个请求启动一次 | 适合预加载，不要在这里做重活 |
| `topic.before_render` / `reply.before_render` | 主题/回帖渲染前 | 红区，零 DB 读 |
| `topic.after_render` / `reply.after_render` | 渲染后 | 循环内零 DB 读；用于改楼层 HTML |
| `topic.content_html` / `reply.content_html` | 替换正文 HTML | 只替换正文；无输出必须原样返回 `$value`；不要用 `strrpos`/正则找正文 |
| `topic.content_after` / `reply.content_after` | 正文末尾追加 | 必须返回 `$value . 自身输出`，返回空串会覆盖别人 |
| `post.ops_actions` | 主楼和每层操作条 | 逐楼红区；返回 `['html' => ..., 'placement' => 'menu' / 'left']` 数组 |
| `topic.actions` | 主题主楼操作条左侧 | 注入 HTML；`entries.topic_actions` 控制开关 |
| `topic.title_suffix` | 列表标题后 | 逐行触发，不能查库 |
| `topic.index_tabs` / `topic.toolbar_actions` | 首页/版块列表 Tab/工具栏 | `index_tabs` 与 `entries.home_tabs` 配合；`toolbar_actions` 无入口开关 |
| `topic.before_save` / `topic.after_save` | 主题保存前后 | 审核/编辑场景注意来源 |
| `reply.before_save` / `reply.after_save` | 回帖保存前后 | 同上 |
| `user.before_save` / `user.after_save` | 用户保存前后 | `before` 可返回过滤数组 |
| `topic.replies` | 主题页回帖集合 | 每页一次，适合整批预载 |
| `page.before_render` | 整页输出前 | 占位符批量回填的唯一可靠位置 |
| `page.seo` / `page.footer` | SEO/页脚 | 返回值覆盖或追加 |
| `top.menu_links` / `top.bar.actions` | 顶部版块导航/插件入口 | 每页一次；`top.bar.actions` 分 `left`、`right_before_search`、`right_after_search` |
| `sidebar.stack` / `sidebar.feature_links` | 侧栏组件/快捷功能 | `sidebar.stack` 的 value 和返回值都是数组 |
| `user.menu_links` / `user.sidebar_card.after_info` | 个人卡片/用户卡片信息区 | 注意 `self` |
| `user.profile_tabs` / `user.profile_tab_allowed` | 个人主页 Tab/可见性 | `allowed` 在渲染数据、头、尾之前判定一次 |
| `profile.settings_tabs` / `profile.settings_tab_content` / `profile.after_form` | 个人设置 Tab/内容/资料表单后 | 内容 Hook 只在非默认 Tab 触发 |
| `login.form_extra` / `register.form_extra` / `topic.form_extra` / `reply.form_extra` / `attachment.uploader` | 表单扩展 | 只输出表单扩展，不接管整页 |
| `page.head` / `page.header` | `<head>`/页头 | 页面级；可配合 `route/page_type` 判断 |
| `admin.tabs` / `admin.plugins.tabs` / `admin.plugin.actions` / `admin.plugins.view` | 后台入口/插件页/操作区/整页视图 | `admin.plugins.view` 返回整页 HTML，非字符串直接 404 |
| `notification.after_create` / `user.notifications.tabs` | 通知写入/分箱标签 | 写入后只入队，不在这里同步请求外部服务 |
| `markdown.render` / `markdown.after` | Markdown 前后 | `after` 可能逐行调用，禁止查库 |
| `page.template.before` / `page.template` | 整页拼接前后 | 前者初始 `null`，返回字符串即接管；后者改最终 HTML |
| `topic.index_template.before` / `topic.index_template` | 列表页拼接前后 | 同上 |
| `topic.template.before` / `topic.template` | 主题详情拼接前后 | 同上 |
| `topic.index_data.load` / `topic.index_data.loaded` | 列表数据加载/加载后 | `loaded` 是列表行批量预载的主入口 |
| `topic.replies_data.load` / `topic.replies_data.loaded` | 回帖数据加载/加载后 | 转发时用 `$ctx + ['新键' => ...]`，不要重建数组 |
| `topic.list_columns` / `topic.index_data.where` / `topic.index_data.order` | 列表加列/条件/排序 | 只作用于默认主题列表；SQL 片段不得拼未校验输入 |

只加列、条件或排序时不要接管整段 `topic.index_data.load`。模板 Hook 的 ctx：`page.template*` 是整页数据，`topic.index_template*` 是 `rows/total/page/forum/...`，`topic.template*` 是 `topic/forum/replies/...`；具体键以源码为准。

### ctx 只需记这几组

```text
逐楼（topic.* / reply.* / content_* / post.ops_actions）：
  topic_id, reply_id, floor, reply_position, is_reply,
  is_first_page, page, page_size, forum_id, list, row, body

页面（page.before_render / head / header / footer / seo / template*）：
  route, page_type, is_ajax, plugin_route

列表行（topic.title_suffix / 列表里的 before_render、after_render）：
  topic_id, forum_id, page, page_size, is_first_page, list=true, sort

列表查询（list_columns / index_data.where / order）：
  forum_id, user, profile_tab, query, search_field, sort, page, page_size, offset
```

- 内核分发前会补齐 `topic_id` / `forum_id`，取不到就不写空值。不要用键是否存在猜页面类型，用 `list`。
- `$ctx['route']` 是归一化后的路由，`page_type` 是粗分类（`home`/`forum`/`topic`/`user`/`search`/`admin`/`form`/`plugin`/`other`），`plugin_route` 是当前插件 ID。后台细分看 `$_GET['tab']`；不要自己解析 `$_GET['a']`。
- 页面级 Hook 的 `route/page_type/is_ajax/plugin_route` 只在调用 `page()` 的整页渲染里可靠；自渲染页面不触发这些 Hook。

## 5. `links` 与 `entries`

`links` 只负责“入口”，不提供页面内容。可数据化的入口只有 7 个：

| 入口 | 位置 | 可用 ctx（除全局 `uid`） |
| --- | --- | --- |
| `top_menu` | PC/移动端版块导航 | `user.id`、`user.username` |
| `feature_links` | 首页侧栏/移动端快捷功能 | 无 |
| `profile_card` | 个人卡片/移动端我的菜单 | `user.id`、`user.username`、`self` |
| `profile_tabs` | 个人主页 Tab | `user.id`、`user.username`、`self`、`query` |
| `profile_settings_tabs` | 个人设置 Tab | `user.id`、`user.username` |
| `home_tabs` | 首页/版块列表 Tab | `forum_id`、`query`、`page` |
| `admin_tabs` | 后台顶栏 Tab | `active` |

`sidebar_cards`、`topic_actions`、`top_actions` 返回 HTML 或依赖页面数据，继续用函数 Hook。

```php
'links' => [
    'top_menu' => [
        ['text' => '演示入口', 'route' => 'demo_shop', 'when' => ['config' => ['key' => 'enabled', 'default' => true]]],
    ],
    'profile_card' => [
        ['text' => '我的记录', 'route' => 'demo_orders', 'icon' => 'pages', 'when' => ['login' => true, 'self' => true]],
    ],
],
```

- 每条至少有 `text` / `label` / `text_config` 之一；`text_config` 读 `plugin_config()` 里的键，不读独立配置表。文本最多 60 字，输出统一转义。
- `url` 或 `route` + `params` 二选一；同时写只用 `url`。`url` 拒绝控制字符和非 `http`/`https` 协议；相对地址和 `//host` 会放行，后者会出站，先确认可信。`route` 参数键只用小写字母/数字/下划线，值可用 `{uid}`、`{self}`、`{active}`、`{forum_id}`、`{query}`、`{page}`、`{user.id}`、`{user.username}`。
- Tab 类入口用 `key` 与当前 `$active` 比较高亮；只写 `url` 时必须显式给 `key`。`before` / `after` 可插到核心 Tab 前后。
- `icon` 用核心图标名；`icon_html` 只接受单个 `<svg>...</svg>` 片段（≤1600 字节、白名单标签），含 `on*`、`href`、`style`、`javascript:` 的片段会拒绝。
- `when` 全部满足才显示：`login`、`self`、`admin`、`config`、`ctx`。`config` 接受键名/条件/条件列表；`ctx` 只接受条件数组或列表。条件写错通常不报错，只会静默隐藏。`when.self` 只在 `profile_card` / `profile_tabs` 生效。
- 每个入口最多 20 条；缺文案、缺/非法 `url`/`route`、非法 `key`/`icon` 的条目整条丢弃。`params` 和 `when` 里的非法项只跳过该项，可能让条件变成无条件，页面看不出来，先核对。
- 声明 `links` 后，该入口对应的 Hook 回调不会再执行。需要动态文案、未读角标或 `plugin_asset_require()` 的入口，继续用函数 Hook。

**后台 Tab 三件套**：

```php
'admin_tabs' => ['demo' => 'demo_admin_page'],
'links' => [
    'admin_tabs' => [
        ['key' => 'demo', 'label' => '演示后台', 'route' => 'admin', 'params' => ['tab' => 'demo']],
    ],
],
```

`admin_tabs` 负责内容，`links.admin_tabs` 负责入口，`entries.admin_tabs` 是后台开关（未声明默认开）。静态入口优先用 `links.admin_tabs`；写了 `links` 后该入口的 `admin.tabs` Hook 不再执行，所以只有需要动态文案/角标、无法用 `links` 表达时才改用 `admin.tabs` Hook。`admin_tabs` 或 `links.admin_tabs` 少一个就会出现“点不进去”或“点进去空白”。

`entries` 是后台“展示位置”开关，键与 Hook 对应：

| entries | Hook |
| --- | --- |
| `feature_links` | `sidebar.feature_links` |
| `sidebar_cards` | `sidebar.stack` |
| `home_tabs` | `topic.index_tabs` |
| `profile_tabs` | `user.profile_tabs` |
| `profile_settings_tabs` | `profile.settings_tabs` |
| `profile_card` | `user.menu_links` |
| `topic_actions` | `topic.actions` |
| `admin_tabs` | `admin.tabs` |
| `top_menu` | `top.menu_links` |
| `top_actions` | `top.bar.actions` |

未声明 `entries` 默认勾选；首次同步只补缺失值，后台已有选择会保留。

## 6. 资源、前端与自渲染页

**默认多文件**：新插件从 `plugin.php` + `plugin.css` + `plugin.js` 开始，需要时再加 `includes/`、`assets/`。`plugin.css` / `plugin.js` 由核心自动发现，manifest 不用写 `assets`；插件目录有额外文件时，分享/下载和市场安装都按整包 ZIP 处理。单文件只适用于没有资源、逻辑极少的插件。

**公共还是按需**：

- 几乎每页都要用：留在公共合集；默认的 `plugin.css` / `plugin.js` 已由核心登记。
- 只在少数路由/弹层/编辑器用：`'assets_mode' => 'ondemand'`，也可分类型 `['css' => 'common', 'js' => 'ondemand']`。
- 登记必须放在真正产出该页 HTML 的 Hook 里：`plugin_asset_require('id')`，只用到一类就传 `'css'` / `'js'`。不要在 `page.before_render`、`page.head`、`page.header`、`page.footer`、`page.seo`、`page.template*`、`top.menu_links`、`top.bar.actions`、`user.menu_links`、`sidebar.feature_links`、`sidebar.stack` 等全局 Hook 里无条件登记；确需全局时先判断 `route` / `page_type` / `plugin_route`。
- AJAX 局部 HTML 不会自动补资源；需要时把 `plugin_asset_require()` 返回的句柄并入自己的响应，前端按 `url` 补标签并按 `id` 去重。`json_response()` 也会自动带 `assets`，但核心前端不会主动注入。
- 自渲染整页（不调用 `page()`）必须自己输出资源：

```php
$css = \app\optional\Plugin::plugin_assets_html('css');
$js = \app\optional\Plugin::plugin_assets_html('js');
```

自渲染页还要在根容器上映射核心 token（`--bg`、`--panel`、`--text`、`--text-muted`、`--line`、`--brand` 等），否则复用核心组件时会没有颜色/边框。

**静态文件与多文件插件**：

- 大文件用 `plugin_static_url('id', 'assets/x.pdf')`，核心支持 `GET/HEAD`、单段 `Range`、ETag 和缓存；不要自己写下载路由。它只放行插件目录内的普通文件，拒绝 `..`、绝对路径、符号链接、点文件和 `.php` / `.phtml` / `.phar` / `.htaccess` / `.ini` / `.sh` / `.py` 等可执行/配置扩展名。
- 插件目录除 `plugin.php` 外还有文件时，后台分享/下载自动打包 ZIP；市场在线安装会校验 `plugin.php` 哈希后整包替换。单包最多 4096 个文件、原始内容 20MB。
- `['file' => '相对路径']` 只接受插件目录内文件，拒绝绝对路径、`..`、NUL 和符号链接，单文件上限 20MB。

**前端接口**：

- 核心 `data-slot` 用 `[data-slot~="hook.name"]` 定位；值以源码 `rg -n 'data-slot=' index.php app/optional` 为准。同一元素可能有多个值，列表/回帖里可能重复出现，先用 `id="post-..."`、`data-floor` 或自有根容器缩小范围。
- 公共 API 只有 `app/assets/index.js` 的 `window.bbs1`：`showToast`、`openModal`、`closeModal`、`openConfirm`、`openPrompt`、`openNotify`、`formActionUrl`、`markButtonPending`。调用前判存在；不要读写 `window.bbs1` 内部字段。
- 核心脚本 `defer` 加载，插件脚本后执行；依赖异步节点的交互用事件委托或 `MutationObserver`。内联脚本首屏调用按需资源函数要等 `DOMContentLoaded`，否则可能看不到 defer 资产。

**界面**：

- 颜色只用系统变量：`--bg`、`--panel`、`--line`、`--text`、`--text-muted`、`--brand`、`--success`、`--danger` 等；字号只用 `--font-size-xxs` 到 `--font-size-xl`，不要在 `font-size` / `font` 里写数字。
- 图标优先 `svg_icon('user')`；自带 SVG 用 `viewBox="0 0 24 24"`、`fill="none"`、`stroke="currentColor"`，主轮廓 `stroke-width="2"`，尺寸交给 CSS。
- 不要无理由 `!important`，不要覆盖 `body`、通用标签、核心通用类或其他插件类。选择器挂在自有根容器内。
- 顶部入口由服务端输出 HTML，用 `entries.top_actions` 控制开关；不要用 `slot` 属性、CSS `order` 或 `:has()` 调位置。
- 皮肤/主题 CSS 按插件 ID 字母序拼接，同特异性时后加载者胜出；主题插件不要在 `body` 上重定义 `--bg` / `--panel` 等系统变量，否则暗黑模式会静默失效。
- 前后台都要处理窄屏、长文本、空数据、失败、权限不足和交互状态。

## 7. 数据与性能

**N+1 判据**：查询数是 O(页内行数) 就违规；O(1) 合规。列表逐行、回帖逐条、同页重复触发的 Hook 是红区；详情页整页只触发一次的查询不算。

标准做法：

1. 收集整批 ID；
2. 分块 `IN (...)` 一次取回；
3. 内存建映射，渲染阶段只读映射。

逐行 Hook 拿不到整页集合时，用占位符：

```text
<!--<插件ID>-<请求内随机token>-<主键ID>-->
```

逐行 Hook 只埋占位符并把主键记入请求内存；在 `page.before_render` 用一条 `IN (...)` 批量取回，`preg_replace_callback()` 整页替换一次。最终 HTML 不得残留占位符。AJAX/局部 HTML 不走整页模板，必须就地少量查询，不能留占位符。占位符只能由插件按白名单生成，不能拼用户输入。

需要在“主贴正文之后、本行之内”精准落位时，用核心行尾锚点 `html_anchor('post', $topic_id)` / `html_anchor('reply', $floor_id)` 产出的 `<!--ab:...-->` 注释定位，禁止用 `</div></li>` 之类通用结构。锚点是核心契约，插件输出不得伪造或移除。

**列表行数据**：

- 核心列表页在 `attach_topic_list_users($rows)` 登记整页行集合，第一次 `topic_list_row()` 前统一派发 `topic.index_data.loaded`。写行内数据插件时，在这个 Hook 里批量预取并写 `$GLOBALS` 缓存，`after_render` / `title_suffix` 只读缓存。
- 自己拼 rows 且不经过 `attach_topic_list_users()` 时，渲染前调用 `topic_list_preload($rows)`；幂等，空数组直接返回。
- 不要在 `topic.after_render` / `topic.title_suffix` 里 `one('... WHERE topic_id=?')`，否则每个列表页都会退化成一页上百条 SQL。

**数据库**：

- 表结构用 `app_db_types()` 的 `id` / `uint` / `key` / `string` / `text`；不要写死方言类型。动态表名/列名用 `app_db_identifier()`，批量占位符用 `sql_marks()`。
- Upsert 用 `app_db_upsert()`，只防重复用 `app_db_insert_ignore()`，取刚插入主键用 `app_db_last_insert_id('表名')`。
- 多步关联写入用 `tx()`；`user_points_change()` 自带事务，不要在 `tx()` 里再包。
- 主题/回帖新增或更新后调用 `topic_fts_sync()` / `reply_fts_sync()`，不要直接写 FTS 表。
- 跨库表达式用 `match (db_driver())` 写全三分支；分页统一 `LIMIT n OFFSET m`，不要 `LIMIT m,n`。
- 用户输入长度统一用 `length_limit($type, 'min' / 'max' / 'value')`，不要写死数字；类型有 `username`、`email`、`search`、`title`、`bio`、`topic_body`、`reply_body`、`excerpt`。截断用 `cut($text, length_limit('...', 'max'))`。
- 通知分箱用 `notification_box()` / `notifications_total()` / `notifications_list()`：`inbox` 按 `recipient_id`，`outbox` 按 `sender_id AND kind='direct'`，只在 `box === 'all'` 时全部已读。

## 8. 安全、外部服务与定时任务

- 输出 `h()`；URL 先由核心函数生成再转义。POST 改状态，表单带 `form_token()`；后台入口 `need_admin()`。
- 路径白名单，上传限类型/大小，拒绝凭据 URL、脚本扩展名。插件自有文件/锁/日志/临时文件都带 ID 前缀。
- HTTP 统一 `http_*`，默认总超时 8 秒、响应 8MB、重定向 3 次；不要为“更稳”无限重试。鉴权信息只放 headers/cookies/cookie_jar，不拼 URL，不进日志。完整选项读 `app/optional/Http.php`。
- AI 统一 `ai_chat()` / `ai_chat_text()`，先 `ai_ready()`；邮件统一 `mail_send()`，先 `mail_ready()`。插件不自建 API Key、SMTP、日志和重试；参数与返回值读 `app/optional/Ai.php` / `Mail.php`。
- 外部采集、批量邮件、耗时任务放 `cron` 或队列，不在页面请求里同步跑。任务关闭时不要先请求远端再丢弃结果。
- 定时任务必须幂等：互斥锁、唯一来源键、可重试队列；失败达上限默认暂停 30 分钟，到期清零恢复。租约 30 分钟，长任务周期续租。
- 采集去重按数据性质：不可变历史按来源键存在即跳过；可刷新数据比内容指纹，变化才更新；周期归档把周期放进唯一键。

## 9. 常见坑

| 现象 | 规则 |
| --- | --- |
| 改了 `plugin.php`，站点还是旧行为 | 运行时读 `app_plugins` 里的 manifest；重新保存/同步插件后生效 |
| 改了表结构但查询报旧表 | 保存不会跑 `install`；停用再启用 |
| 启用/停用插件后列表没变 | 启用列表缓存在 `cache_plugins`，触发一次同步 |
| 提供方插件突然被停用 | 私有 Hook 回调抛了异常；拒绝改成返回值 |
| 判断列是否存在永远为真 | `app_db_columns()` 返回映射，用 `isset`，不要 `in_array` |
| 加了列守卫后数据全空 | 守卫用的列没进 `SELECT`；连 SELECT 一起改 |
| 插件 JS 拼参数 404 | `route_url()` 返回值可能已带 `?`，拼接前判断 |
| GET 参数被莫名改写 | 内核会夹 `p` / `*_p` 到分页范围，插件参数换个名字 |
| 插件 CSS 压不过皮肤 | 皮肤按插件 ID 字母序后加载，同特异性会赢；组件挂自有根容器 |
| 暗黑模式失效 | 皮肤不要在 `body` 上重定义 `--bg` / `--panel` 等系统变量 |
| 反色按钮文字隐形 | 内核全局 `a/button` 颜色会压过单类选择器，补高特异性 |
| `hidden` 按钮又出现了 | 核心 `.btn, button{display:inline-flex}` 压过 `[hidden]`，自己写 `[hidden]{display:none}` |
| `(int)one(...)` 永远是 1 | `one()` 返回整行；取单值用 `val()` 或 `fetchColumn()` |
| 列表行加的内容被整行重建丢掉 | 不要改行数据后重建整行；用 `title_suffix` 或行内缓存 |
| 游客/后台页面样式裸奔 | 按需 CSS 的 `require` 要放进真正产出该分支 HTML 的函数 |
| 自渲染页组件没颜色 | 没有调用 `page()`，核心 token 和按需资源都不会自动出现 |
| 服务器上图片函数 fatal | 线上可能没有 GD；`image*` 前用 `function_exists` 兜底 |
| MySQL 报 1064 | MySQL 8 里 `AS empty` 是保留字；`SET` 求值顺序也和 SQLite 不同 |
| 插件所有路由 404 | 先查 `enabled` / `status` / `disabled_reason`；fatal 后插件会被自动停用 |
| 批量更新跳过你的插件 | 市场只认版本号；改了代码必须升 `version` |
| 上传提示“必须以 <?php 开头” | 文件头仍有非空白不可见字节；用 `xxd -l 16` 查首字节，保存为 UTF-8 无 BOM |
| 上传提示“缺少 APP_ROOT 直接访问保护” | 补标准的 `if (!defined('APP_ROOT')) exit;`，旧插件也要补 |
| 两个主题同时启用后样式错乱 | 主题插件会静默合并，ID 字母序靠后的赢；换主题先停旧主题 |
| 主仓库看不到插件改动 | `app/` 通常被主仓库忽略；`app/plugins` 在自己的仓库单独提交 |
| 直接 SQL 启用插件后定时任务不跑 | 同步不会自动开 `app_cron_tasks`；到后台确认任务为启用状态 |

## 10. 交付前自检

- [ ] 全面优化插件项目质量、确保界面精致、细节完美，以提升 100 倍为目标完成，而不是只满足“能用”。
- [ ] 使用多文件结构：`plugin.php` + `plugin.css` / `plugin.js`；资源由核心自动登记，没有重复声明 `assets`。
- [ ] `php -l` 检查插件目录下所有 PHP 文件通过，`git diff --check` 无输出。
- [ ] manifest 是静态字面量数组；`hooks` 回调全是函数名字符串；`version` 已递增；`description` 仍准确。
- [ ] 后台同步后 `app_plugins.status` 不是 `error`；启用后入口、页面、表单都能打开。
- [ ] 列表/回帖逐行路径没有逐条查库；批量预载或占位符路径最终 HTML 无残留占位符。
- [ ] 所有 `db_driver()` 分支显式覆盖 `pgsql`；没有 `LIMIT m,n`、`AUTOINCREMENT`、`date(x,'unixepoch')` 这类单库写法。
- [ ] 所有输出经 `h()`；改状态的路由是 POST + CSRF；权限检查在业务逻辑之前。
- [ ] 外部请求有超时/大小/重试上限；AI/邮件走核心服务；密钥没有出现在页面、日志、URL。
- [ ] 按需资源只在实际使用页面登记，且只出现一次；全局 Hook 没有无条件 `plugin_asset_require()`。
- [ ] 自渲染页已输出 `plugin_assets_html()`，并映射核心 CSS token。
- [ ] 窄屏、长文本、空数据、失败、权限不足都有可用界面。
- [ ] 交付说明列出行为变化、迁移影响、验证结果和未执行的外部副作用。

**发布**：后台“插件 → 本地插件列表 → 分享”，设置售价（0 为免费）、更新日志和协作者权限，提交审核。后续每次修改都要升版本、重测、重新分享。

**给 AI 的最小提示**：

```text
先读 PLUGIN.md，再读核心源码。
在 app/plugins/<id>/ 下用多文件结构开发（plugin.php + plugin.css / plugin.js），只用插件目录。
需求：<功能、入口、设置项、权限、数据归属>。
不熟悉的接口先 rg 查源码，不要猜；跨插件能力用私有 Hook。
完成后升 version，跑 php -l 和 git diff --check，按 §10 自检。
```

**源码**：https://github.com/bbs1git/bbs1org
