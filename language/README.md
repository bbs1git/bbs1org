# 多语言

内核只通过 `index.php` 中的一行代码加载 `language/bootstrap.php`。

## 添加语言

新增 `language/<locale>.json`，格式参考 `en.json`。

```json
{
  "phrases": {
    "保存": "Save"
  },
  "patterns": [
    {"source": "共 {n} 条", "target": "{n} items"}
  ]
}
```

切换语言使用 `?lang=en`，语言层会写入 cookie 并在后续请求中保持。默认语言、cookie 名称、跳过翻译的标签和类名在 `config.json` 中配置。`source` 是原文语言。

被 `skip_classes` 跳过的区域里如果还包含界面操作控件，可以把控件类名加入 `translate_inside_classes`，只恢复该控件的翻译，正文仍保持原文。

顶部搜索入口后面的语言切换控件默认开启，可在 `config.json` 中把 `switcher` 设为 `false` 关闭。关闭后原文语言请求不会启动输出缓冲。

## 插件语言文件

插件自带翻译放在插件目录，随插件 ZIP 一起发布和更新。

```text
app/plugins/<插件id>/language/<locale>.json
```

站点覆盖翻译放在语言目录，插件升级不会覆盖。

```text
language/plugins/<插件id>/<locale>.json
```

插件语言文件可以只包含 `phrases` 和 `patterns`，也可以额外声明 `skip_classes`、`skip_tags`、`json_text_keys`、`json_html_keys`、`translate_attributes`。

插件通过 PHP 输出到 HTML 的界面会自动翻译。插件在邮件、定时任务等非页面输出中可以使用 `t('原文', '插件id')` 或 `bbs_t('原文', '插件id')`。插件自己的用户数据区域可以加 `data-i18n-skip`，避免被字典误翻译。
