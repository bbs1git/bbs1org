<?php

declare(strict_types=1);

if (!defined('APP_ROOT')) exit;
if (defined('BBS_I18N_READY')) return;
define('BBS_I18N_READY', true);

final class BbsI18n
{
    private const DEFAULT_LOCALE = 'zh-CN';
    private const DEFAULT_COOKIE = 'bbs_lang';
    private const DEFAULT_COOKIE_TTL = 15552000;
    private const VOID_TAGS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
        'link', 'meta', 'param', 'source', 'track', 'wbr',
    ];
    private const DEFAULT_SKIP_TAGS = [
        'script', 'style', 'code', 'pre', 'textarea', 'svg', 'math', 'noscript', 'template',
    ];
    private const DEFAULT_SKIP_CLASSES = [
        'post-content', 'post-content-title', 'post-title', 'post-author',
        'user-name', 'profile-reply-excerpt', 'post-forum-badge', 'post-forum-meta',
    ];
    private const DEFAULT_TRANSLATE_ATTRIBUTES = ['placeholder', 'title', 'aria-label'];
    private const DEFAULT_TRANSLATE_INSIDE_CLASSES = [];
    private const DEFAULT_JSON_TEXT_KEYS = ['message', 'error', 'tip', 'msg', 'title'];
    private const DEFAULT_JSON_HTML_KEYS = ['html'];
    private const HTML_TOKEN_PATTERN = '~(<!--.*?-->|<!\[CDATA\[.*?\]\]>|<![^>]*>|<\?.*?\?>|<(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>|[^<]+|<)~s';

    private static ?string $locale = null;
    private static ?array $config = null;
    private static ?array $locales = null;
    private static ?array $dictionary = null;
    private static ?array $enabledPlugins = null;

    public static function boot(): void
    {
        try {
            self::config();
            $locale = self::currentLocale();
            if (PHP_SAPI === 'cli') return;
            if (self::isSourceLocale() && !self::switcherEnabled()) return;
            ob_start([self::class, 'filter']);
        } catch (\Throwable) {
            return;
        }
    }

    public static function currentLocale(): string
    {
        if (self::$locale !== null) return self::$locale;
        $config = self::config();
        $available = self::locales();
        if ($available === []) return self::$locale = self::sourceLocale();

        $cookieName = (string)$config['cookie'];
        $requested = $_GET['lang'] ?? null;
        if (is_string($requested)) {
            $match = self::matchLocale($requested, $available);
            if ($match !== null) {
                self::$locale = $match;
                $_COOKIE[$cookieName] = $match;
                self::rememberCookie($cookieName, $match, (int)$config['cookie_ttl']);
                self::applyHeaders($match, $available);
                return $match;
            }
        }

        $cookieLocale = $_COOKIE[$cookieName] ?? null;
        if (is_string($cookieLocale)) {
            $match = self::matchLocale($cookieLocale, $available);
            if ($match !== null) {
                self::$locale = $match;
                self::applyHeaders($match, $available);
                return $match;
            }
        }

        if (!empty($config['auto_accept_language'])) {
            $match = self::acceptLanguageLocale($available);
            if ($match !== null) {
                self::$locale = $match;
                self::applyHeaders($match, $available);
                return $match;
            }
        }

        $match = self::matchLocale((string)$config['default'], $available)
            ?? self::matchLocale((string)$config['source'], $available)
            ?? $available[0];
        self::$locale = $match;
        self::applyHeaders($match, $available);
        return $match;
    }

    public static function filter(string $buffer, int $phase): string
    {
        try {
            if ($buffer === '' || self::mcpActive()) return $buffer;
            $kind = self::responseKind();
            if ($kind === 'other') return $buffer;
            $source = self::isSourceLocale();
            if ($kind === 'json') {
                if ($source) return $buffer;
                $output = self::translateJson($buffer, self::dictionary());
            } else {
                $output = $source
                    ? self::rewriteHtmlLang($buffer)
                    : self::translateHtml($buffer, self::dictionary());
                $output = self::injectSwitcher($output);
            }
            if ($output !== $buffer) self::syncContentLength($output);
            return $output;
        } catch (\Throwable) {
            return $buffer;
        }
    }

    public static function translate(string $text, string $plugin = ''): string
    {
        if ($text === '' || self::isSourceLocale()) return $text;
        try {
            $dictionary = self::dictionary();
            if ($plugin !== '') {
                $domain = $dictionary['domains'][$plugin] ?? null;
                if (is_array($domain)) {
                    $match = self::lookup($text, $domain);
                    if ($match !== null) return $match;
                }
            }
            return self::lookup($text, $dictionary) ?? $text;
        } catch (\Throwable) {
            return $text;
        }
    }

    private static function languageDir(): string
    {
        return APP_ROOT . '/language';
    }

    private static function config(): array
    {
        if (self::$config !== null) return self::$config;
        $config = [
            'default' => self::DEFAULT_LOCALE,
            'source' => self::DEFAULT_LOCALE,
            'cookie' => self::DEFAULT_COOKIE,
            'cookie_ttl' => self::DEFAULT_COOKIE_TTL,
            'auto_accept_language' => true,
            'switcher' => true,
            'labels' => [],
            'json_text_keys' => self::DEFAULT_JSON_TEXT_KEYS,
            'json_html_keys' => self::DEFAULT_JSON_HTML_KEYS,
            'skip_tags' => self::DEFAULT_SKIP_TAGS,
            'skip_classes' => self::DEFAULT_SKIP_CLASSES,
            'translate_attributes' => self::DEFAULT_TRANSLATE_ATTRIBUTES,
            'translate_inside_classes' => self::DEFAULT_TRANSLATE_INSIDE_CLASSES,
        ];
        $raw = self::readJson(self::languageDir() . '/config.json');
        if ($raw !== []) {
            foreach (['default', 'source'] as $key) {
                if (is_string($raw[$key] ?? null) && self::validLocaleName($raw[$key])) {
                    $config[$key] = $raw[$key];
                }
            }
            if (is_string($raw['cookie'] ?? null) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $raw['cookie']) === 1) {
                $config['cookie'] = $raw['cookie'];
            }
            if (isset($raw['cookie_ttl']) && is_numeric($raw['cookie_ttl'])) {
                $config['cookie_ttl'] = max(0, (int)$raw['cookie_ttl']);
            }
            if (array_key_exists('auto_accept_language', $raw)) {
                $config['auto_accept_language'] = (bool)$raw['auto_accept_language'];
            }
            if (array_key_exists('switcher', $raw)) {
                $config['switcher'] = (bool)$raw['switcher'];
            }
            if (is_array($raw['labels'] ?? null)) {
                $labels = [];
                foreach ($raw['labels'] as $locale => $label) {
                    if (is_string($locale) && is_string($label) && trim($label) !== '') {
                        $labels[$locale] = trim($label);
                    }
                }
                $config['labels'] = $labels;
            }
            foreach (['json_text_keys', 'json_html_keys', 'skip_tags', 'skip_classes', 'translate_attributes', 'translate_inside_classes'] as $key) {
                if (array_key_exists($key, $raw)) {
                    $config[$key] = self::sanitizeStringList($raw[$key]);
                }
            }
        }
        return self::$config = $config;
    }

    private static function locales(): array
    {
        if (self::$locales !== null) return self::$locales;
        $locales = [];
        foreach (glob(self::languageDir() . '/*.json') ?: [] as $file) {
            $name = basename($file, '.json');
            if (strtolower($name) === 'config' || !self::validLocaleName($name)) continue;
            $locales[$name] = true;
        }
        ksort($locales, SORT_NATURAL | SORT_FLAG_CASE);
        return self::$locales = array_keys($locales);
    }

    private static function sourceLocale(): string
    {
        $config = self::config();
        $source = (string)$config['source'];
        return self::matchLocale($source, self::locales()) ?? $source;
    }

    private static function isSourceLocale(): bool
    {
        return self::normalizeLocale(self::currentLocale()) === self::normalizeLocale(self::sourceLocale());
    }

    private static function switcherEnabled(): bool
    {
        $config = self::config();
        return !empty($config['switcher']) && count(self::locales()) > 1;
    }

    private static function validLocaleName(string $name): bool
    {
        return preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*$/', $name) === 1;
    }

    private static function normalizeLocale(string $name): string
    {
        return strtolower(str_replace('_', '-', trim($name)));
    }

    private static function headerLocale(string $locale): string
    {
        return str_replace('_', '-', $locale);
    }

    private static function matchLocale(string $requested, array $available): ?string
    {
        $key = self::normalizeLocale($requested);
        if ($key === '') return null;
        $map = [];
        foreach ($available as $locale) {
            $map[self::normalizeLocale($locale)] = $locale;
        }
        if (isset($map[$key])) return $map[$key];
        $primary = explode('-', $key)[0];
        foreach ($available as $locale) {
            $normalized = self::normalizeLocale($locale);
            if (explode('-', $normalized)[0] === $primary) return $locale;
        }
        return null;
    }

    private static function acceptLanguageLocale(array $available): ?string
    {
        $header = (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
        if ($header === '') return null;
        $candidates = [];
        foreach (explode(',', $header) as $index => $part) {
            $segments = explode(';', trim($part));
            $tag = trim((string)($segments[0] ?? ''));
            if ($tag === '') continue;
            $quality = 1.0;
            foreach (array_slice($segments, 1) as $segment) {
                if (preg_match('/^\s*q\s*=\s*([0-9.]+)\s*$/i', $segment, $match) === 1) {
                    $quality = (float)$match[1];
                }
            }
            if ($quality <= 0) continue;
            $candidates[] = ['tag' => $tag, 'quality' => $quality, 'order' => $index];
        }
        usort($candidates, static function (array $a, array $b): int {
            return ($b['quality'] <=> $a['quality']) ?: ($a['order'] <=> $b['order']);
        });
        foreach ($candidates as $candidate) {
            $match = self::matchLocale((string)$candidate['tag'], $available);
            if ($match !== null) return $match;
        }
        return null;
    }

    private static function applyHeaders(string $locale, array $available): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) return;
        header('Content-Language: ' . self::headerLocale($locale));
        if (count($available) > 1) {
            self::appendVary('Accept-Language');
            self::appendVary('Cookie');
        }
    }

    private static function appendVary(string $name): void
    {
        $current = '';
        if (function_exists('headers_list')) {
            foreach (headers_list() as $header) {
                if (stripos($header, 'vary:') === 0) $current .= ' ' . strtolower(substr($header, 5));
            }
        }
        if (!str_contains($current, strtolower($name))) header('Vary: ' . $name, false);
    }

    private static function rememberCookie(string $name, string $value, int $ttl): void
    {
        if (PHP_SAPI === 'cli' || headers_sent() || self::mcpActive()) return;
        setcookie($name, $value, [
            'expires' => $ttl > 0 ? time() + $ttl : 0,
            'path' => '/',
            'secure' => self::isHttps(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    private static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    private static function mcpActive(): bool
    {
        return class_exists(\app\optional\Mcp::class, false) && \app\optional\Mcp::active();
    }

    private static function responseKind(): string
    {
        $type = '';
        $headers = function_exists('headers_list') ? headers_list() : [];
        foreach ($headers as $header) {
            $lower = strtolower($header);
            if (str_starts_with($lower, 'content-disposition:') && str_contains($lower, 'attachment')) return 'other';
            if (str_starts_with($lower, 'content-encoding:')) return 'other';
            if (str_starts_with($lower, 'content-type:')) $type = trim(substr($header, 13));
        }
        $type = strtolower(trim(explode(';', $type)[0]));
        if ($type === '') return 'html';
        if ($type === 'text/html' || $type === 'application/xhtml+xml') return 'html';
        if ($type === 'application/json' || str_ends_with($type, '+json')) return 'json';
        return 'other';
    }

    private static function syncContentLength(string $body): void
    {
        if (headers_sent() || !function_exists('headers_list')) return;
        foreach (headers_list() as $header) {
            if (stripos($header, 'content-length:') === 0) {
                header('Content-Length: ' . strlen($body), true);
                return;
            }
        }
    }

    private static function dictionary(): array
    {
        if (self::$dictionary !== null) return self::$dictionary;
        $locale = self::currentLocale();
        $enabled = self::enabledPluginIds();
        $signature = self::filesSignature(array_merge([__FILE__], self::dictionaryFiles($locale, $enabled)));
        $cacheName = 'dictionary.' . preg_replace('/[^A-Za-z0-9_-]/', '_', $locale);
        $cached = self::cacheGet($cacheName);
        if (is_array($cached) && ($cached['signature'] ?? '') === $signature && is_array($cached['dictionary'] ?? null)) {
            return self::$dictionary = $cached['dictionary'];
        }
        $dictionary = self::buildDictionary($locale, $enabled);
        self::cacheSet($cacheName, ['signature' => $signature, 'dictionary' => $dictionary]);
        return self::$dictionary = $dictionary;
    }

    private static function dictionaryFiles(string $locale, array $enabled): array
    {
        $files = [self::languageDir() . '/config.json', self::languageDir() . '/' . $locale . '.json'];
        foreach ($enabled as $id) {
            $files[] = self::pluginLanguageFile($id, $locale, false);
            $files[] = self::pluginLanguageFile($id, $locale, true);
        }
        return $files;
    }

    private static function filesSignature(array $files): string
    {
        $parts = [];
        foreach ($files as $file) {
            $stat = @stat($file);
            $parts[] = $file . ':' . ($stat ? (string)$stat['mtime'] . ':' . (string)$stat['size'] : '0');
        }
        return hash('sha256', implode('|', $parts));
    }

    private static function pluginLanguageFile(string $id, string $locale, bool $override): string
    {
        return $override
            ? self::languageDir() . '/plugins/' . $id . '/' . $locale . '.json'
            : APP_DIR . '/plugins/' . $id . '/language/' . $locale . '.json';
    }

    private static function enabledPluginIds(): array
    {
        if (self::$enabledPlugins !== null) return self::$enabledPlugins;
        $ids = [];
        try {
            $rows = null;
            if (function_exists('setting')) {
                $raw = setting('cache_plugins', '');
                if ($raw !== '') $rows = json_decode($raw, true);
            }
            if (!is_array($rows) && function_exists('q')) {
                $rows = q('SELECT id FROM app_plugins WHERE enabled=1')->fetchAll();
            }
            foreach (is_array($rows) ? $rows : [] as $row) {
                $id = is_array($row) ? (string)($row['id'] ?? '') : '';
                if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $id) === 1) $ids[$id] = true;
            }
        } catch (\Throwable) {
            $ids = [];
        }
        return self::$enabledPlugins = array_keys($ids);
    }

    private static function buildDictionary(string $locale, array $enabled): array
    {
        $config = self::config();
        $core = self::readJson(self::languageDir() . '/' . $locale . '.json');
        $phrases = self::sanitizePhrases($core['phrases'] ?? []);
        $jsonTextKeys = self::sanitizeStringList($core['json_text_keys'] ?? null, $config['json_text_keys']);
        $jsonHtmlKeys = self::sanitizeStringList($core['json_html_keys'] ?? null, $config['json_html_keys']);
        $skipTags = self::sanitizeStringList($core['skip_tags'] ?? null, $config['skip_tags']);
        $skipClasses = self::sanitizeStringList($core['skip_classes'] ?? null, $config['skip_classes']);
        $translateAttributes = self::sanitizeStringList($core['translate_attributes'] ?? null, $config['translate_attributes']);
        $translateInsideClasses = self::sanitizeStringList($core['translate_inside_classes'] ?? null, $config['translate_inside_classes']);
        $corePatterns = self::sanitizePatterns($core['patterns'] ?? []);
        $pluginPatterns = [];
        $overridePatterns = [];
        $domains = [];

        foreach ($enabled as $id) {
            $bundled = self::readJson(self::pluginLanguageFile($id, $locale, false));
            $override = self::readJson(self::pluginLanguageFile($id, $locale, true));
            $bundledPhrases = self::sanitizePhrases($bundled['phrases'] ?? []);
            $overridePhrases = self::sanitizePhrases($override['phrases'] ?? []);
            $bundledPatterns = self::sanitizePatterns($bundled['patterns'] ?? []);
            $pluginOverridePatterns = self::sanitizePatterns($override['patterns'] ?? []);

            $domains[$id] = [
                'phrases' => array_replace($bundledPhrases, $overridePhrases),
                'patterns' => self::compilePatterns(array_merge($pluginOverridePatterns, $bundledPatterns)),
            ];

            $phrases += $bundledPhrases;
            $phrases = array_replace($phrases, $overridePhrases);
            $pluginPatterns = array_merge($pluginPatterns, $bundledPatterns);
            $overridePatterns = array_merge($overridePatterns, $pluginOverridePatterns);

            $jsonTextKeys = array_values(array_unique(array_merge(
                $jsonTextKeys,
                self::sanitizeStringList($bundled['json_text_keys'] ?? null),
                self::sanitizeStringList($override['json_text_keys'] ?? null)
            )));
            $jsonHtmlKeys = array_values(array_unique(array_merge(
                $jsonHtmlKeys,
                self::sanitizeStringList($bundled['json_html_keys'] ?? null),
                self::sanitizeStringList($override['json_html_keys'] ?? null)
            )));
            $skipTags = array_values(array_unique(array_merge(
                $skipTags,
                self::sanitizeStringList($bundled['skip_tags'] ?? null),
                self::sanitizeStringList($override['skip_tags'] ?? null)
            )));
            $skipClasses = array_values(array_unique(array_merge(
                $skipClasses,
                self::sanitizeStringList($bundled['skip_classes'] ?? null),
                self::sanitizeStringList($override['skip_classes'] ?? null)
            )));
            $translateAttributes = array_values(array_unique(array_merge(
                $translateAttributes,
                self::sanitizeStringList($bundled['translate_attributes'] ?? null),
                self::sanitizeStringList($override['translate_attributes'] ?? null)
            )));
            $translateInsideClasses = array_values(array_unique(array_merge(
                $translateInsideClasses,
                self::sanitizeStringList($bundled['translate_inside_classes'] ?? null),
                self::sanitizeStringList($override['translate_inside_classes'] ?? null)
            )));
        }

        return [
            'phrases' => $phrases,
            'patterns' => self::compilePatterns(array_merge($overridePatterns, $pluginPatterns, $corePatterns)),
            'domains' => $domains,
            'json_text_keys' => $jsonTextKeys,
            'json_html_keys' => $jsonHtmlKeys,
            'skip_tags' => $skipTags,
            'skip_classes' => $skipClasses,
            'translate_attributes' => $translateAttributes,
            'translate_inside_classes' => $translateInsideClasses,
        ];
    }

    private static function sanitizePhrases(mixed $value): array
    {
        if (!is_array($value)) return [];
        $out = [];
        foreach ($value as $source => $target) {
            if (!is_string($source) || !is_string($target) || $source === '') continue;
            $out[$source] = $target;
        }
        return $out;
    }

    private static function sanitizePatterns(mixed $value): array
    {
        if (!is_array($value)) return [];
        $out = [];
        foreach ($value as $item) {
            if (!is_array($item)) continue;
            $source = $item['source'] ?? null;
            $target = $item['target'] ?? null;
            if (!is_string($source) || !is_string($target) || $source === '') continue;
            $out[] = ['source' => $source, 'target' => $target];
            if (count($out) >= 500) break;
        }
        return $out;
    }

    private static function sanitizeStringList(mixed $value, array $fallback = []): array
    {
        if (!is_array($value)) return $fallback;
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '') continue;
            $out[$item] = true;
        }
        return array_keys($out);
    }

    private static function compilePatterns(array $patterns): array
    {
        $compiled = [];
        $order = 0;
        foreach ($patterns as $pattern) {
            $source = (string)($pattern['source'] ?? '');
            $target = (string)($pattern['target'] ?? '');
            if ($source === '') continue;
            $parts = preg_split('/\{([A-Za-z_][A-Za-z0-9_]*)\}/u', $source, -1, PREG_SPLIT_DELIM_CAPTURE);
            if (!is_array($parts)) continue;
            $regex = '';
            $names = [];
            $literalLength = 0;
            foreach ($parts as $index => $part) {
                if ($index % 2 === 0) {
                    $regex .= preg_quote($part, '~');
                    $literalLength += function_exists('mb_strlen') ? mb_strlen($part, 'UTF-8') : strlen($part);
                } else {
                    $regex .= '(.+?)';
                    $names[] = $part;
                }
            }
            $regex = '~^' . $regex . '$~su';
            if (@preg_match($regex, '') === false) continue;
            $length = function_exists('mb_strlen') ? mb_strlen($source, 'UTF-8') : strlen($source);
            $compiled[] = [
                'regex' => $regex,
                'names' => $names,
                'target' => $target,
                'length' => $length,
                'literal_length' => $literalLength,
                'placeholders' => count($names),
                'order' => $order++,
            ];
        }
        usort($compiled, static function (array $a, array $b): int {
            return ($b['literal_length'] <=> $a['literal_length'])
                ?: ($a['placeholders'] <=> $b['placeholders'])
                ?: ($b['length'] <=> $a['length'])
                ?: ($a['order'] <=> $b['order']);
        });
        foreach ($compiled as &$item) {
            unset($item['placeholders'], $item['length'], $item['literal_length'], $item['order']);
        }
        unset($item);
        return $compiled;
    }

    private static function lookup(string $text, array $dictionary): ?string
    {
        if ($text === '') return null;
        $phrases = $dictionary['phrases'] ?? [];
        if (is_array($phrases) && array_key_exists($text, $phrases) && is_string($phrases[$text])) {
            return $phrases[$text];
        }
        $patterns = $dictionary['patterns'] ?? [];
        if (!is_array($patterns)) return null;
        foreach ($patterns as $pattern) {
            if (!is_array($pattern)) continue;
            $regex = (string)($pattern['regex'] ?? '');
            if ($regex === '' || @preg_match($regex, $text, $matches) !== 1) continue;
            $target = (string)($pattern['target'] ?? '');
            $names = is_array($pattern['names'] ?? null) ? $pattern['names'] : [];
            $captures = [];
            foreach ($names as $index => $name) {
                $captures[(string)$name] = (string)($matches[$index + 1] ?? '');
            }
            return preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', static function (array $match) use ($captures): string {
                return array_key_exists($match[1], $captures) ? $captures[$match[1]] : $match[0];
            }, $target) ?? $target;
        }
        return null;
    }

    private static function translateHtml(string $html, array $dictionary): string
    {
        if ($html === '') return $html;
        $matched = preg_match_all(self::HTML_TOKEN_PATTERN, $html, $matches);
        if ($matched === false || $matched < 1) return $html;
        $output = '';
        $skipStack = [];
        $titleDepth = 0;
        foreach ($matches[0] as $token) {
            if ($token === '') continue;
            if (str_starts_with($token, '<!--') || str_starts_with($token, '<!') || str_starts_with($token, '<?')) {
                $output .= $token;
                continue;
            }
            if ($token[0] === '<') {
                if (preg_match('~^<\s*(/)?\s*([a-zA-Z][a-zA-Z0-9:-]*)~', $token, $tagMatch) !== 1) {
                    $output .= $token;
                    continue;
                }
                $closing = ($tagMatch[1] ?? '') === '/';
                $tag = strtolower((string)$tagMatch[2]);
                $selfClosing = in_array($tag, self::VOID_TAGS, true) || preg_match('~/\s*>$~', $token) === 1;
                if ($closing) {
                    if ($tag === 'title' && $titleDepth > 0) $titleDepth--;
                    for ($index = count($skipStack) - 1; $index >= 0; $index--) {
                        if ($skipStack[$index]['tag'] === $tag) {
                            array_splice($skipStack, $index);
                            break;
                        }
                    }
                    $output .= $token;
                    continue;
                }
                $skipping = self::isSkipping($skipStack);
                if ($skipping) {
                    $top = $skipStack[array_key_last($skipStack)];
                    $topAllow = !empty($top['allow_inside']);
                    $allowInside = self::canTranslateInside($token, $top, $dictionary);
                    if (!$selfClosing) $skipStack[] = ['tag' => $tag, 'mode' => $allowInside ? 'allow' : 'skip', 'allow_inside' => $topAllow];
                    $output .= $allowInside ? self::translateTag($token, $tag, $dictionary) : $token;
                    continue;
                }
                $skipKind = self::skipKind($tag, $token, $dictionary);
                if ($skipKind !== 'none') {
                    $allowInside = $skipKind === 'marker'
                        && !self::isExplicitSkip($token)
                        && ($dictionary['translate_inside_classes'] ?? []) !== [];
                    if (!$selfClosing) $skipStack[] = ['tag' => $tag, 'mode' => 'skip', 'allow_inside' => $allowInside];
                    $output .= $skipKind === 'tag' ? self::translateTag($token, $tag, $dictionary) : $token;
                    continue;
                }
                if ($skipStack !== [] && !$selfClosing) $skipStack[] = ['tag' => $tag, 'mode' => 'allow', 'allow_inside' => false];
                if ($tag === 'title' && !$selfClosing) $titleDepth++;
                $output .= self::translateTag($token, $tag, $dictionary);
                continue;
            }
            if (self::isSkipping($skipStack)) {
                $output .= $token;
            } elseif ($titleDepth > 0) {
                $output .= self::translateTitleText($token, $dictionary);
            } else {
                $output .= self::translateText($token, $dictionary);
            }
        }
        return $output;
    }

    private static function isSkipping(array $skipStack): bool
    {
        if ($skipStack === []) return false;
        return $skipStack[array_key_last($skipStack)]['mode'] === 'skip';
    }

    private static function canTranslateInside(string $token, array $skipEntry, array $dictionary): bool
    {
        if (empty($skipEntry['allow_inside'])) return false;
        if (self::isExplicitSkip($token)) return false;
        return self::hasAnyClass($token, (array)($dictionary['translate_inside_classes'] ?? []));
    }

    private static function isExplicitSkip(string $token): bool
    {
        if (preg_match('~\sdata-i18n-skip(?:\s|=|/?>)~i', $token) === 1) return true;
        return preg_match('~\scontenteditable(?:\s*=|[\s/>])~i', $token) === 1;
    }

    private static function hasAnyClass(string $token, array $classes): bool
    {
        if ($classes === []) return false;
        if (preg_match('~\bclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $token, $classMatch) !== 1) return false;
        $classValue = $classMatch[1] !== '' ? $classMatch[1] : ($classMatch[2] !== '' ? $classMatch[2] : ($classMatch[3] ?? ''));
        $classValue = html_entity_decode($classValue, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $tokenClasses = preg_split('/\s+/u', trim($classValue), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_intersect($tokenClasses, $classes) !== [];
    }

    private static function skipKind(string $tag, string $token, array $dictionary): string
    {
        if (self::isExplicitSkip($token)) return 'marker';
        if (self::hasAnyClass($token, (array)$dictionary['skip_classes'])) return 'marker';
        if (in_array($tag, $dictionary['skip_tags'], true)) return 'tag';
        return 'none';
    }

    private static function translateTag(string $token, string $tag, array $dictionary): string
    {
        $output = self::translateAttributes($token, $dictionary);
        if ($tag === 'html') $output = self::setHtmlLang($output);
        return $output;
    }

    private static function translateAttributes(string $token, array $dictionary): string
    {
        $attributes = $dictionary['translate_attributes'] ?? [];
        if (!is_array($attributes) || $attributes === []) return $token;
        $names = array_map(static fn(string $name): string => preg_quote($name, '~'), $attributes);
        $pattern = '~(\s(?:' . implode('|', $names) . ')\s*=\s*)("([^"]*)"|\'([^\']*)\'|([^\s>]+))~i';
        return preg_replace_callback($pattern, static function (array $match) use ($dictionary): string {
            $full = $match[2];
            $quote = ($full[0] ?? '') === '"' || ($full[0] ?? '') === "'" ? $full[0] : '';
            $value = $quote !== '' ? substr($full, 1, -1) : $full;
            $plain = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $translated = self::lookup($plain, $dictionary);
            if ($translated === null) return $match[0];
            $encoded = htmlspecialchars($translated, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
            if ($quote !== '') return $match[1] . $quote . $encoded . $quote;
            return $match[1] . '"' . $encoded . '"';
        }, $token) ?? $token;
    }

    private static function setHtmlLang(string $token): string
    {
        $locale = htmlspecialchars(self::headerLocale(self::currentLocale()), ENT_QUOTES, 'UTF-8');
        if (preg_match('~(\s)lang\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)~i', $token) === 1) {
            return preg_replace('~(\s)lang\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)~i', '$1lang="' . $locale . '"', $token, 1) ?? $token;
        }
        return preg_replace('~(\s*/?>)$~', ' lang="' . $locale . '"$1', $token, 1) ?? $token;
    }

    private static function translateText(string $text, array $dictionary): string
    {
        if (preg_match('/^(\s*)(.*?)(\s*)$/su', $text, $match) !== 1) return $text;
        if ($match[2] === '') return $text;
        $plain = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $translated = self::lookup($plain, $dictionary);
        if ($translated === null) return $text;
        $encoded = htmlspecialchars($translated, ENT_NOQUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        return $match[1] . $encoded . $match[3];
    }

    private static function translateTitleText(string $text, array $dictionary): string
    {
        if (preg_match('/^(\s*)(.*?)(\s*)$/su', $text, $match) !== 1) return $text;
        if ($match[2] === '') return $text;
        $plain = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $translated = self::lookup($plain, $dictionary);
        if ($translated === null) {
            $parts = preg_split('/(\s+-\s+)/u', $plain, -1, PREG_SPLIT_DELIM_CAPTURE);
            if (!is_array($parts) || count($parts) < 3) return $text;
            $changed = false;
            foreach ($parts as $index => $part) {
                if ($index % 2 === 1) continue;
                $partTranslation = self::lookup($part, $dictionary);
                if ($partTranslation !== null) {
                    $parts[$index] = $partTranslation;
                    $changed = true;
                }
            }
            if (!$changed) return $text;
            $translated = implode('', $parts);
        }
        $encoded = htmlspecialchars($translated, ENT_NOQUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        return $match[1] . $encoded . $match[3];
    }

    private static function rewriteHtmlLang(string $html): string
    {
        if ($html === '' || stripos($html, '<html') === false) return $html;
        return preg_replace_callback('~<html\b[^>]*>~i', static function (array $match): string {
            return self::setHtmlLang($match[0]);
        }, $html, 1) ?? $html;
    }

    private static function injectSwitcher(string $html): string
    {
        if (!self::switcherEnabled() || $html === '' || str_contains($html, 'class="lang-switch"')) return $html;
        $switcher = self::switcherHtml();
        if ($switcher === '') return $html;
        $pattern = '~<a\b(?=[^>]*\bclass="[^"]*\bsearch-page-link\b)[^>]*>.*?</a>~is';
        $replaced = 0;
        $html = preg_replace_callback($pattern, static function (array $match) use ($switcher): string {
            return $match[0] . $switcher;
        }, $html, 1, $replaced) ?? $html;
        if ($replaced < 1) return $html;
        $html = self::injectHeadStyle($html);
        return self::injectBodyScript($html);
    }

    private static function switcherHtml(): string
    {
        $locales = self::locales();
        if (count($locales) < 2) return '';
        $current = self::currentLocale();
        $label = htmlspecialchars(self::translate('切换语言'), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $currentLabel = htmlspecialchars(self::localeLabel($current), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $ordered = [];
        foreach ($locales as $locale) {
            if (self::normalizeLocale($locale) === self::normalizeLocale($current)) $ordered[] = $locale;
        }
        foreach ($locales as $locale) {
            if (self::normalizeLocale($locale) !== self::normalizeLocale($current)) $ordered[] = $locale;
        }
        $items = '';
        foreach ($ordered as $locale) {
            $headerLocale = htmlspecialchars(self::headerLocale($locale), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
            $name = htmlspecialchars(self::localeLabel($locale), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
            $href = htmlspecialchars(self::localeUrl($locale), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
            $active = self::normalizeLocale($locale) === self::normalizeLocale($current);
            $items .= '<a class="lang-switch-item' . ($active ? ' active' : '') . '" href="' . $href . '" hreflang="' . $headerLocale . '" lang="' . $headerLocale . '"' . ($active ? ' aria-current="true"' : '') . '>' . $name . '</a>';
        }
        $icon = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.7"/><path d="M3.5 12h17M12 3.1c2.6 2.4 4 5.5 4 8.9s-1.4 6.5-4 8.9M12 3.1C9.4 5.5 8 8.6 8 12s1.4 6.5 4 8.9" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>';
        return '<details class="lang-switch"><summary aria-label="' . $label . '" title="' . $label . '"><span class="lang-switch-icon">' . $icon . '</span><span class="lang-switch-current">' . $currentLabel . '</span></summary><div class="lang-switch-menu">' . $items . '</div></details>';
    }

    private static function localeLabel(string $locale): string
    {
        $config = self::config();
        $labels = $config['labels'] ?? [];
        if (is_array($labels) && is_string($labels[$locale] ?? null) && trim($labels[$locale]) !== '') {
            return trim($labels[$locale]);
        }
        $data = self::readJson(self::languageDir() . '/' . $locale . '.json');
        $label = $data['meta']['label'] ?? '';
        if (is_string($label) && trim($label) !== '') return trim($label);
        return $locale;
    }

    private static function localeUrl(string $locale): string
    {
        $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string)(parse_url($requestUri, PHP_URL_PATH) ?: '/');
        $query = is_array($_GET) ? $_GET : [];
        unset($query['lang']);
        $query['lang'] = $locale;
        $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return $path . ($queryString !== '' ? '?' . $queryString : '');
    }

    private static function injectHeadStyle(string $html): string
    {
        if (str_contains($html, 'id="bbs-lang-switch-style"')) return $html;
        $position = stripos($html, '</head>');
        if ($position === false) return $html;
        $style = '<style id="bbs-lang-switch-style">' . self::switcherStyle() . '</style>';
        return substr_replace($html, $style, $position, 0);
    }

    private static function injectBodyScript(string $html): string
    {
        if (str_contains($html, 'id="bbs-lang-switch-script"')) return $html;
        $script = '<script id="bbs-lang-switch-script">' . self::switcherScript() . '</script>';
        $position = strripos($html, '</body>');
        if ($position === false) return $html . $script;
        return substr_replace($html, $script, $position, 0);
    }

    private static function switcherStyle(): string
    {
        return <<<'CSS'
.lang-switch {
    position: relative;
    flex: 0 0 auto;
    height: 30px
}

.lang-switch summary {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    height: 30px;
    padding: 0 8px;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: var(--panel);
    color: var(--text-subtle);
    font-size: var(--font-size-sm);
    line-height: 1;
    white-space: nowrap;
    cursor: pointer;
    list-style: none;
    user-select: none
}

.lang-switch summary::-webkit-details-marker {
    display: none
}

.lang-switch summary::marker {
    content: ""
}

.lang-switch summary:hover,
.lang-switch[open] summary {
    border-color: var(--brand);
    color: var(--text);
    box-shadow: 0 0 0 3px var(--focus-halo)
}

.lang-switch summary:focus-visible {
    outline: 2px solid var(--focus-ring);
    outline-offset: 2px
}

.lang-switch-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 16px;
    height: 16px;
    flex: 0 0 16px
}

.lang-switch-menu {
    position: absolute;
    top: calc(100% + 4px);
    right: 0;
    z-index: 60;
    min-width: 132px;
    padding: 4px;
    border: 1px solid var(--line);
    border-radius: var(--radius);
    background: var(--panel);
    box-shadow: 0 8px 24px var(--shadow-medium)
}

.lang-switch-item {
    display: block;
    padding: 6px 10px;
    border-radius: var(--radius-sm);
    color: var(--text);
    font-size: var(--font-size-sm);
    line-height: 1.4;
    white-space: nowrap
}

.lang-switch-item:hover {
    background: var(--bg);
    color: var(--text)
}

.lang-switch-item.active {
    color: var(--brand);
    font-weight: 700
}

@media(max-width:720px) {
    .lang-switch {
        height: 28px
    }

    .lang-switch summary {
        width: 28px;
        height: 28px;
        padding: 0;
        border: 0;
        border-radius: var(--radius-sm);
        background: transparent;
        color: var(--text-subtle)
    }

    .lang-switch summary:hover,
    .lang-switch[open] summary {
        background: var(--bg);
        color: var(--text);
        box-shadow: none
    }

    .lang-switch-current {
        display: none
    }

    .lang-switch-icon {
        width: 24px;
        height: 24px;
        flex-basis: 24px
    }

    .lang-switch-icon svg {
        width: 22px;
        height: 22px
    }

    .lang-switch-menu {
        top: calc(100% + 2px)
    }
}
CSS;
    }

    private static function switcherScript(): string
    {
        return <<<'JS'
(function () {
    if (window.__bbsLangSwitchReady) return;
    window.__bbsLangSwitchReady = true;
    var closeMenus = function (event) {
        document.querySelectorAll('details.lang-switch[open]').forEach(function (details) {
            if (event && details.contains(event.target)) return;
            details.open = false;
        });
    };
    document.addEventListener('click', closeMenus);
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeMenus(null);
    });
})();
JS;
    }

    private static function translateJson(string $json, array $dictionary): string
    {
        try {
            $data = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $json;
        }
        if (!is_object($data) && !is_array($data)) return $json;
        $changed = false;
        $translated = self::translateJsonValue($data, $dictionary, '', $changed);
        if (!$changed) return $json;
        return json_encode($translated, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            ?: $json;
    }

    private static function translateJsonValue(mixed $value, array $dictionary, string $key, bool &$changed): mixed
    {
        if (is_string($value)) {
            if (in_array($key, $dictionary['json_html_keys'] ?? [], true)) {
                $output = self::translateHtml($value, $dictionary);
                if ($output !== $value) $changed = true;
                return $output;
            }
            if (in_array($key, $dictionary['json_text_keys'] ?? [], true)) {
                $output = self::lookup($value, $dictionary);
                if ($output !== null && $output !== $value) {
                    $changed = true;
                    return $output;
                }
            }
            return $value;
        }
        if ($value instanceof \stdClass) {
            $copy = clone $value;
            foreach (get_object_vars($value) as $property => $propertyValue) {
                $copy->{$property} = self::translateJsonValue($propertyValue, $dictionary, (string)$property, $changed);
            }
            return $copy;
        }
        if (is_array($value)) {
            $output = [];
            foreach ($value as $index => $item) {
                $output[$index] = self::translateJsonValue($item, $dictionary, $key, $changed);
            }
            return $output;
        }
        return $value;
    }

    private static function readJson(string $file): array
    {
        if ($file === '' || !is_file($file) || !is_readable($file)) return [];
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') return [];
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }
        return is_array($data) ? $data : [];
    }

    private static function cacheGet(string $name): ?array
    {
        try {
            if (!class_exists(\app\optional\Cache::class) || !\app\optional\Cache::available()) return null;
            $value = \app\optional\Cache::get('language', $name, null);
            return is_array($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function cacheSet(string $name, array $value): void
    {
        try {
            if (!class_exists(\app\optional\Cache::class) || !\app\optional\Cache::available()) return;
            \app\optional\Cache::set('language', $name, $value, 3600);
        } catch (\Throwable) {
            return;
        }
    }
}

if (!function_exists('t')) {
    function t(string $text, string $plugin = ''): string
    {
        return BbsI18n::translate($text, $plugin);
    }
}

if (!function_exists('bbs_t')) {
    function bbs_t(string $text, string $plugin = ''): string
    {
        return BbsI18n::translate($text, $plugin);
    }
}

BbsI18n::boot();
