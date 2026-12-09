<?php
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(403); exit; } // direct request guard
require_once __DIR__ . "/security.php";
require_once __DIR__ . "/integrity.php";
require_once __DIR__ . "/external-markdown.php";
/**
 * Tracking tags from site settings: direct code wins over an ID, and an ID builds the
 * standard Google snippets. Null means neither is set (the legacy tracking component, if any, applies).
 */
function mikanBoxTrackingSnippets(array $settings): ?array {
    $head = trim((string)($settings['tracking_head_code'] ?? ''));
    $body = trim((string)($settings['tracking_body_code'] ?? ''));
    if ($head !== '' || $body !== '') return ['head' => $head, 'body' => $body];
    $id = strtoupper(trim((string)($settings['tracking_id'] ?? '')));
    if (preg_match('/\AGTM-[A-Z0-9]{4,}\z/', $id)) {
        return [
            'head' => "<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','$id');</script>",
            'body' => '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . $id . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>',
        ];
    }
    if (preg_match('/\AG-[A-Z0-9]{4,}\z/', $id)) {
        return [
            'head' => '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $id . '"></script>'
                . "<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','$id');</script>",
            'body' => '',
        ];
    }
    return null;
}

function mikanBoxTrackingIdValid(string $id): bool {
    return $id === '' || preg_match('/\A(?:GTM|G)-[A-Z0-9]{4,}\z/', strtoupper($id)) === 1;
}

/**
 * HTML of the legacy tracking component when it can move into the head code field unchanged
 * (no component tags, JS or CSS of its own); null when there is none or it cannot.
 */
function mikanBoxTrackingLegacyHtml(array $settings): ?string {
    $id = (string)($settings['tracking_component'] ?? '');
    $component = $id !== '' ? loadData(COMPONENTS_DIR, $id) : null;
    if (!$component || !empty($component['is_ai_doc']) || !empty($component['is_wrapper'])) return null;
    $html = (string)($component['html'] ?? '');
    if (strpos($html, '{{') !== false || trim((string)($component['js'] ?? '')) !== '' || trim((string)($component['css'] ?? '')) !== '') return null;
    return $html;
}

function mikanBoxTrackingConfigured(array $settings): bool {
    return mikanBoxTrackingSnippets($settings) !== null || !empty($settings['tracking_component']);
}

// ==========================================
// mikanBox 共通ユーティリティ関数
// flat版・sqlite版で完全に同一の関数のみを集約したファイル。
// mikanBox-flat と mikanBox-sqlite の lib/functions.php から require される。
// このファイルは shared/lib/functions-common.php が正本（sync.shで同期）。
// ==========================================

/**
 * Get current system language based on settings or browser preference.
 * Defaults to 'ja' if not set and browser preference is not found.
 */
function getSystemLanguage() {
    global $mikanbox_settings;
    
    // 1. Check if language is explicitly set in settings
    $lang = $mikanbox_settings['system_lang'] ?? '';

    if ($lang !== '' && $lang !== 'auto') {
        return $lang;
    }
    
    // 2. Detect from browser (HTTP_ACCEPT_LANGUAGE)
    if (isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
        $browserLang = substr($_SERVER['HTTP_ACCEPT_LANGUAGE'], 0, 2);
        if ($browserLang === 'ja') return 'ja';
        if ($browserLang === 'en') return 'en';
    }
    
    return 'ja'; // Default fallback
}

/**
 * Translation helper function.
 * @param string $key The key for the translation string.
 * @param mixed ...$args Optional arguments for vsprintf.
 * @return string The translated string.
 */
function t($key, ...$args) {
    static $translations = null;
    
    if ($translations === null) {
        $lang = getSystemLanguage();
        $langFile = __DIR__ . "/../lang/{$lang}.json";
        
        if (!file_exists($langFile)) {
            $langFile = __DIR__ . "/../lang/ja.json"; // Fallback to ja
        }
        
        $json = file_get_contents($langFile);
        $translations = json_decode($json, true) ?: [];
    }
    
    $text = $translations[$key] ?? $key;
    
    if (!empty($args)) {
        return vsprintf($text, $args);
    }
    
    return $text;
}

/**
 * Sanitize $id and resolve it to an absolute path under $baseDir, verified via
 * realpath() containment — not a fragile str_replace('..','',...) blacklist,
 * which only strips literal ".." substrings and can't catch every traversal
 * shape. realpath() resolves the path fully (including symlinks) and confirms
 * it still lives inside $baseDir before any file is touched.
 * @param string $baseDir  Directory the resolved path must stay within
 * @param string $id       Untrusted record/file ID
 * @param string $suffix   Filename suffix, e.g. '.json'
 * @param bool   $createParent  Create the parent directory if missing (save use case)
 * @return string|false Absolute safe path, or false if $id is invalid/escapes $baseDir
 */
function resolveSafeDataPath($baseDir, $id, $suffix = '.json', $createParent = false) {
    if (!is_string($id) || $id === '' || strpos($id, "\0") !== false) return false;
    $id = ltrim($id, '/\\');
    $id = preg_replace('/[^a-zA-Z0-9_\-\/\.]/', '', $id);
    if ($id === '' || $id === '.' || $id === '..') return false;

    $realBase = realpath($baseDir);
    if ($realBase === false) return false;

    $candidate = $baseDir . '/' . $id . $suffix;
    $parentDir = dirname($candidate);
    if ($createParent && !is_dir($parentDir)) {
        // Create folders only when they would stay inside $baseDir: the nearest existing
        // folder must resolve inside it and the folders still to be made may not be "." or "..".
        $existing = $parentDir;
        $toCreate = [];
        while (!is_dir($existing)) {
            $toCreate[] = basename($existing);
            $next = dirname($existing);
            if ($next === $existing) return false;
            $existing = $next;
        }
        foreach ($toCreate as $part) {
            if ($part === '' || $part === '.' || $part === '..') return false;
        }
        $realExisting = realpath($existing);
        if ($realExisting === false || ($realExisting !== $realBase && strpos($realExisting . DIRECTORY_SEPARATOR, $realBase . DIRECTORY_SEPARATOR) !== 0)) {
            return false;
        }
        @mkdir($parentDir, 0777, true);
    }
    $realParent = realpath($parentDir);
    if ($realParent === false) return false; // 親ディレクトリが存在しない = 対象なし

    // 実パスがbaseDir配下に収まっているか確認（シンボリックリンク等での脱出も防ぐ）
    if ($realParent !== $realBase && strpos($realParent . DIRECTORY_SEPARATOR, $realBase . DIRECTORY_SEPARATOR) !== 0) {
        return false;
    }

    return $realParent . '/' . basename($candidate);
}

/**
 * Visitor input (a search word, a requested path, the Host header) shown in an HTML page:
 * HTML-escaped, and "{" "}" turned into character references so the value can never form a
 * {{TAG}} that a later step would expand (the same idea as mikanBoxExternalMarkdownText).
 */
function mikanBoxNeutralizeTags(string $html): string {
    return str_replace(['{', '}'], ['&#123;', '&#125;'], $html);
}

function mikanBoxVisitorText(string $text): string {
    return mikanBoxNeutralizeTags(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
}

/**
 * Folder names a page ID may not start with (compared case-insensitively): the program
 * folder, the data folder (also its default name), media, api and setup-token.
 * Static files of such a page would land in a system folder.
 */
function mikanBoxReservedIdNames(): array {
    $names = ['mikanData', 'media', 'api', 'setup-token'];
    if (defined('CORE_DIR')) $names[] = basename(rtrim(CORE_DIR, '/\\'));
    if (defined('MIKANBOX_DATA_DIR_BASENAME')) $names[] = (string)MIKANBOX_DATA_DIR_BASENAME;
    if (defined('DATA_DIR') && defined('CORE_DIR') && dirname(rtrim(DATA_DIR, '/\\')) === dirname(CORE_DIR)) {
        $names[] = basename(rtrim(DATA_DIR, '/\\'));
    }
    return array_values(array_unique(array_filter(array_map('strtolower', $names), fn($n) => $n !== '')));
}

/** True when the first part of $id is a reserved folder name (any letter case). */
function mikanBoxIdIsReserved(string $id): bool {
    $first = strtolower(explode('/', ltrim($id, '/\\'), 2)[0]);
    return in_array($first, mikanBoxReservedIdNames(), true);
}

/**
 * The one check for an ID that is about to be created or given to a page or component by a
 * rename (admin screen, visual editing, MCP, imports). Returns null when the ID may be used,
 * or the message to show. Characters outside the rule are refused, never silently removed:
 * - parts of letters, digits, "-" and "_", separated by single "/" (no leading, trailing or
 *   doubled "/"); a part never starts with "." so "." and ".." cannot appear;
 * - pages: no dot at all (the extension comes from the output format) and no reserved first part;
 * - components: dots are allowed inside a part (AI documents end in ".md").
 * IDs that are already saved are not passed here, so existing pages stay readable and editable.
 */
function mikanBoxValidateNewId($id, string $kind = 'page'): ?string {
    $id = is_string($id) ? $id : '';
    $isPage = $kind !== 'component';
    if ($id === '' || strlen($id) > 200) return t($isPage ? 'err_page_id_invalid' : 'err_comp_id_invalid', $id);
    if ($isPage && strpos($id, '.') !== false) return t('err_page_id_dot', $id);
    $part = $isPage ? '[A-Za-z0-9_-]+' : '[A-Za-z0-9_-][A-Za-z0-9_.-]*';
    if (!preg_match('~\A' . $part . '(?:/' . $part . ')*\z~', $id)) {
        return t($isPage ? 'err_page_id_invalid' : 'err_comp_id_invalid', $id);
    }
    if ($isPage && mikanBoxIdIsReserved($id)) return t('err_slug_reserved', $id);
    return null;
}

/**
 * CSSスコーピング処理器
 * CSSの各セレクタの先頭に、特定のプレフィックス（例: クラス名）を付与する。
 *
 * - 通常のルールはセレクタごとにプレフィックスを付ける。:is()、:where()、:not()、属性セレクタの中や、
 *   文字列の中のカンマは区切りとして扱わない。
 * - @media / @supports / @container / @layer / @scope / @document の中は、同じ規則で再帰的にスコープ化する。
 * - @keyframes、@font-face、@page など、中身がセレクタではないルールは、そのまま通す。
 * - @import / @charset のような、ブロックのない文は、そのまま通す。
 * - :root / html / body で始まるセレクタは、そのページのスコープの要素そのものを指す（:root{--x:1} は .scope{--x:1}、
 *   body .a は .scope .a、body.dark .a は .scope.dark .a）。
 * - :global(...) でセレクタ全体を囲むと、スコープ外へ出す。部分指定は意図的にサポートしない。
 * - {{TAG}} は解析の前後で退避・復元する。コメントは取り除く（文字列の中の /* は残す）。
 *
 * @param string $css 元のCSS文字列
 * @param string $prefix セレクタの先頭につけるプレフィックス (例: '.cmp-header')
 * @return string スコープ化されたCSS文字列
 */
function scopeCss($css, $prefix) {
    if (empty(trim($css))) return '';

    // テンプレートタグ {{...}} を一時退避（中括弧がCSS解析を壊すため）
    $tagMap = [];
    $css = preg_replace_callback('/\{\{[A-Z_]+\}\}/', function($m) use (&$tagMap) {
        $placeholder = '___TAG' . count($tagMap) . '___';
        $tagMap[$placeholder] = $m[0];
        return $placeholder;
    }, $css);

    $css = str_replace(["\r\n", "\r"], "\n", $css);
    $css = mikanBoxCssStripComments($css);

    $scopedCss = trim(mikanBoxScopeCssBlock($css, $prefix, true));

    // 退避したテンプレートタグを復元
    foreach ($tagMap as $placeholder => $original) {
        $scopedCss = str_replace($placeholder, $original, $scopedCss);
    }

    return $scopedCss;
}

/** /* ... *​/ のコメントを取り除く。文字列（"..." '...'）の中は触らない。 */
function mikanBoxCssStripComments($css) {
    $out = '';
    $quote = '';
    $length = strlen($css);
    for ($i = 0; $i < $length; $i++) {
        $ch = $css[$i];
        if ($quote !== '') {
            $out .= $ch;
            if ($ch === '\\' && $i + 1 < $length) { $out .= $css[++$i]; }
            elseif ($ch === $quote) $quote = '';
            continue;
        }
        if ($ch === '"' || $ch === "'") { $quote = $ch; $out .= $ch; continue; }
        if ($ch === '/' && ($css[$i + 1] ?? '') === '*') {
            $end = strpos($css, '*/', $i + 2);
            if ($end === false) break;
            $i = $end + 1;
            continue;
        }
        $out .= $ch;
    }
    return $out;
}

/** セレクタ並びをカンマで分ける。括弧・角括弧・文字列の中のカンマは区切りにしない。 */
function mikanBoxCssSplitSelectors($source) {
    $parts = [];
    $start = 0;
    $depth = 0;
    $quote = '';
    $length = strlen($source);
    for ($i = 0; $i < $length; $i++) {
        $ch = $source[$i];
        if ($quote !== '') {
            if ($ch === '\\') $i++;
            elseif ($ch === $quote) $quote = '';
            continue;
        }
        if ($ch === '"' || $ch === "'") { $quote = $ch; continue; }
        if ($ch === '(' || $ch === '[') $depth++;
        if ($ch === ')' || $ch === ']') $depth--;
        if ($ch === ',' && $depth === 0) {
            $parts[] = substr($source, $start, $i - $start);
            $start = $i + 1;
        }
    }
    $parts[] = substr($source, $start);
    return array_values(array_filter(array_map('trim', $parts), fn($part) => $part !== ''));
}

/**
 * $start 以降で、ルールの区切りを探す。
 * $closing=false: 次の「{」または「;」の位置。 $closing=true: $start が「{」の内側にあるとして、対応する「}」の位置。
 * 文字列と括弧（url(data:...;...) など）の中は読み飛ばす。見つからなければ文字列の長さ。
 */
function mikanBoxCssDelimiter($css, $start, $closing = false) {
    $quote = '';
    $depth = $closing ? 1 : 0;
    $parens = 0;
    $length = strlen($css);
    for ($i = $start; $i < $length; $i++) {
        $ch = $css[$i];
        if ($quote !== '') {
            if ($ch === '\\') $i++;
            elseif ($ch === $quote) $quote = '';
            continue;
        }
        if ($ch === '"' || $ch === "'") { $quote = $ch; continue; }
        if ($ch === '(' || $ch === '[') $parens++;
        if ($ch === ')' || $ch === ']') $parens--;
        if ($parens > 0) continue;
        if ($closing) {
            if ($ch === '{') $depth++;
            if ($ch === '}' && --$depth === 0) return $i;
        } elseif ($ch === '{' || $ch === ';') {
            return $i;
        }
    }
    return $length;
}

function mikanBoxScopeCssBlock($css, $prefix, $topLevel) {
    $result = '';
    $position = 0;
    $length = strlen($css);
    while ($position < $length) {
        $open = mikanBoxCssDelimiter($css, $position);
        if ($open >= $length) {                      // 閉じていない残り: そのまま残す
            $result .= substr($css, $position);
            break;
        }
        $prelude = trim(substr($css, $position, $open - $position));
        if ($css[$open] === ';') {                   // @import / @charset など、ブロックのない文
            $result .= substr($css, $position, $open - $position + 1) . ($topLevel ? "\n" : '');
            $position = $open + 1;
            continue;
        }
        $end = mikanBoxCssDelimiter($css, $open + 1, true);
        $body = substr($css, $open + 1, $end - $open - 1);
        if (preg_match('/^@(?:media|supports|container|layer|scope|document)\b/i', $prelude)) {
            $result .= $prelude . ' {' . mikanBoxScopeCssBlock($body, $prefix, false) . '}';
        } elseif ($prelude !== '' && $prelude[0] === '@') {
            $result .= $prelude . ' {' . $body . '}';  // @keyframes、@font-face など
        } else {
            $scoped = [];
            foreach (mikanBoxCssSplitSelectors($prelude) as $selector) {
                if (preg_match('/^:global\((.+)\)$/s', $selector, $matches)) {
                    $scoped[] = trim($matches[1]);
                } elseif ($selector === $prefix || str_starts_with($selector, $prefix . ' ')) {
                    $scoped[] = $selector;       // すでにスコープ済み
                } elseif (preg_match('/^(:root|html|body)(?=[\s.#\[>:]|$)/', $selector, $page)) {
                    // :root / html / body はページ全体を指す。スコープの中にはないので、スコープの要素そのものに読み替える。
                    // (ページ全体に効かせたいときは :global(:root) と書く)
                    $scoped[] = $prefix . substr($selector, strlen($page[1]));
                } else {
                    $scoped[] = $prefix . ' ' . $selector;
                }
            }
            $result .= implode(', ', $scoped) . ' {' . $body . '}';
        }
        if ($topLevel) $result .= "\n";
        $position = $end + 1;
    }
    return $result;
}

/**
 * mikanBox 独自の軽量Markdownパーサー
 * シンプルな正規表現ベースで、基本的なMarkdown記法に対応します。
 */
class MikanBoxMarkdown {
    public function text($text) {
        if (empty($text)) return '';

        $text = str_replace(["\r\n", "\r"], "\n", $text);

        // Protect fenced code from everything below: the table pre-processor, the tag and inline
        // processing, and the per-line loop. A fence opens with three or more backticks or tildes;
        // it closes on a line of the same character that is at least as long, so a longer fence can
        // contain a shorter one (````md showing a ``` block). An unclosed fence runs to the end.
        // A single word after the opening fence ("```php") becomes class="language-php".
        $fences = [];
        $sourceLines = explode("\n", $text);
        $protectedLines = [];
        for ($i = 0; $i < count($sourceLines); $i++) {
            if (!preg_match('/^ {0,3}(`{3,}|~{3,})([^`~]*)$/', $sourceLines[$i], $opening)) {
                $protectedLines[] = $sourceLines[$i];
                continue;
            }
            $closing = '/^ {0,3}' . preg_quote($opening[1][0], '/') . '{' . strlen($opening[1]) . ',}\s*$/';
            $content = [];
            while (++$i < count($sourceLines) && !preg_match($closing, $sourceLines[$i])) $content[] = $sourceLines[$i];
            $language = trim($opening[2]);
            $classAttr = preg_match('/^[A-Za-z0-9_-]+$/', $language) ? ' class="language-' . $language . '"' : '';
            $placeholder = "\x05FENCE" . count($fences) . "\x05";
            $fences[$placeholder] = '<pre><code' . $classAttr . '>' . htmlspecialchars(implode("\n", $content)) . '</code></pre>';
            $protectedLines[] = $placeholder;
        }
        $text = implode("\n", $protectedLines);

        // Pre-process: Markdown table → HTML（GFM形式）
        $text = preg_replace_callback(
            '/^(\|.+)\n(\|[\s\-:|]+)\n((?:\|.+\n?)+)/m',
            function($m) {
                // One leading and one trailing pipe are only the frame; empty cells inside or at the edge stay (GFM).
                $splitRow = static function($line) {
                    $line = trim($line);
                    if ($line !== '' && $line[0] === '|') $line = substr($line, 1);
                    if ($line !== '' && substr($line, -1) === '|') $line = substr($line, 0, -1);
                    return array_map('trim', explode('|', $line));
                };
                $sepCells = $splitRow($m[2]);
                $aligns = array_map(function($s) {
                    $l = str_starts_with($s, ':'); $r = str_ends_with($s, ':');
                    if ($l && $r) return ' style="text-align:center"';
                    if ($r)       return ' style="text-align:right"';
                    if ($l)       return ' style="text-align:left"';
                    return '';
                }, $sepCells);
                $headers = $splitRow($m[1]);
                $thead = '<tr>';
                foreach ($headers as $i => $h) {
                    $thead .= '<th' . ($aligns[$i] ?? '') . '>' . $this->parseInline($h) . '</th>';
                }
                $thead .= '</tr>';
                $tbody = '';
                foreach (explode("\n", rtrim($m[3])) as $row) {
                    $row = trim($row);
                    if ($row === '' || $row[0] !== '|') continue;
                    $cells = $splitRow($row);
                    $tbody .= '<tr>';
                    foreach ($cells as $i => $cell) {
                        $tbody .= '<td' . ($aligns[$i] ?? '') . '>' . $this->parseInline($cell) . '</td>';
                    }
                    $tbody .= '</tr>';
                }
                // マッチが末尾の改行まで消費しているので復元する。
                // 復元しないと、テーブル直後の行が<table>...</table>と同一行に結合されてしまい、
                // 後続のMarkdown行（見出し等）が変換されないまま巻き込まれる。
                $trailingNewline = str_ends_with($m[3], "\n") ? "\n" : '';
                return "<table><thead>{$thead}</thead><tbody>{$tbody}</tbody></table>" . $trailingNewline;
            },
            $text
        );

        $lines = explode("\n", $text);
        $result = [];
        $currentParagraph = [];
        $inHtmlBlock = false;
        $prevWasBlank = true;               // コンテンツ先頭は「空白行の後」扱い
        $paragraphStartedAfterBlank = true; // <p> を付けるか判定する前側フラグ

        // --- 属性（.class や #id）を抽出してタグを組み立てる共通関数 ---
        $applyAttributes = function($content, $tag = 'p') {
            $idAttr = '';
            $classAttr = '';

            // 文末の {.class #id} を探す (より確実な正規表現に変更)
            if (preg_match('/\s*\{([.#][^\{\}]+)\}\s*$/', $content, $matches)) {
                $attrString = $matches[1];
                $content = preg_replace('/\s*\{[.#][^\{\}]+\}\s*$/', '', $content);

                if (preg_match_all('/\.([\w-]+)/', $attrString, $classMatches)) {
                    $classAttr = ' class="' . implode(' ', $classMatches[1]) . '"';
                }
                if (preg_match('/#([\w-]+)/', $attrString, $idMatch)) {
                    $idAttr = ' id="' . $idMatch[1] . '"';
                }
            }

            // タグが null の場合は、属性なしのコンテンツのみを返す
            if ($tag === null) return [trim($content), $idAttr, $classAttr];

            return "<{$tag}{$idAttr}{$classAttr}>" . trim($content) . "</{$tag}>";
        };

        // <p> を付けるか判定：
        //   $followedByBlank=true  → 後ろが空白行/Markdownブロック/コンテンツ末尾
        //   $followedByBlank=false → 後ろがHTMLブロック（空白行なし隣接）
        // 前後どちらかがHTMLに隣接していれば <p> なし
        $closeParagraph = function($followedByBlank = true) use (&$result, &$currentParagraph, &$paragraphStartedAfterBlank, $applyAttributes) {
            if (!empty($currentParagraph)) {
                $content = implode("\n", $currentParagraph);
                if (strpos($content, "\n") !== false) {
                    // {.class} や {#id} だけの末尾行は属性指定なので前の改行を除去して同行に結合
                    $content = preg_replace('/\n(\s*\{[.#][^\{\}]+\}\s*)$/', ' $1', $content);
                    // HTMLタグの境界（>の後、<の前）には<br>を挿入しない。
                    // parseInline() より前に行うことで、**太字**や[リンク](url)がインラインHTML
                    // （</strong>や</a>など）に変換された後の閉じタグに巻き込まれて、
                    // その後の改行への<br>挿入が誤って抑制されるのを防ぐ。
                    $content = preg_replace('/(?<!>)\n(?!<)/', "<br>\n", $content);
                }
                $content = $this->parseInline($content);
                // タグプレースホルダー（{{NAV_CARDS}}等の保護形）単独の段落は<p>で包まない。
                // ブロック要素へ展開されるタグが<p>の中に入るとinvalid HTMLになり、
                // ブラウザの自動修復で空の<p>が残ってレイアウトを乱すため。
                $isTagOnly = preg_match('/^\s*\x{200B}?<!--MKNTG[a-zA-Z0-9+\/=]+-->\x{200B}?\s*$/u', $content);
                if ($paragraphStartedAfterBlank && $followedByBlank && !$isTagOnly) {
                    $result[] = $applyAttributes($content, 'p');
                } else {
                    $result[] = trim($content);
                }
                $currentParagraph = [];
            }
        };

        // HTMLブロックとして認識するブロックレベルタグ
        $htmlBlockTags = 'a|address|article|aside|blockquote|body|button|canvas|caption|col|colgroup|dd|details|dialog|div|dl|dt|fieldset|figcaption|figure|footer|form|h[1-6]|head|header|hr|html|iframe|legend|li|link|main|menu|meta|nav|noscript|ol|optgroup|option|p|pre|script|section|select|source|span|style|summary|table|tbody|td|tfoot|th|thead|title|tr|ul|video|audio';

        foreach ($lines as $line) {
            // 保護したコードフェンスは、それ自体が1つのブロック
            if (preg_match('/^\x05FENCE\d+\x05$/', $line)) {
                $closeParagraph(true);
                $result[] = $line;
                $prevWasBlank = true;
                continue;
            }

            // HTMLブロックモード中
            if ($inHtmlBlock) {
                if (trim($line) === '') {
                    $inHtmlBlock = false;
                    $prevWasBlank = true; // 空行でHTMLブロック終了 → 次は空白行の後
                } else {
                    $result[] = $line;
                    // 単独の閉じブロックタグ（行全体が </div> などのみ）で終了
                    if (preg_match('/^\s*<\/(?:' . $htmlBlockTags . ')\s*>\s*$/i', $line)) {
                        $inHtmlBlock = false;
                        $prevWasBlank = false; // 閉じタグ = HTMLコンテンツ隣接
                    }
                }
                continue;
            }

            // 空行
            if (trim($line) === '') {
                $closeParagraph(true);
                $prevWasBlank = true;
                continue;
            }

            // HTMLブロック開始
            $isHtmlBlockLine = preg_match('/^\s*(<\/?(?:' . $htmlBlockTags . '|!--|!DOCTYPE)[\s\/>])/i', $line);
            if ($isHtmlBlockLine) {
                $closeParagraph(false); // HTML隣接 → <p> なし
                $result[] = $line;
                // 行内で完結しているHTML（閉じタグ・自己終了・コメント終端で終わる行、
                // または void 要素のみの行）はブロックモードに入らない。
                // 入ってしまうと、<div>x</div> やテーブル変換結果のような1行完結HTMLの
                // 直後に空行なしで書かれたMarkdown行が生テキストのまま巻き込まれる。
                $selfContained = preg_match('/(?:<\/(?:' . $htmlBlockTags . ')\s*>|\/>|-->)\s*$/i', $line)
                    || preg_match('/^\s*<(?:hr|link|meta|source|col)\b[^>]*>\s*$/i', $line);
                if (!$selfContained) {
                    $inHtmlBlock = true;
                }
                $prevWasBlank = false;
                continue;
            }

            // Markdownブロック要素（見出し・引用・リスト等）
            // → 前後の段落を <p> ありで閉じ、自身は境界として扱う
            if (preg_match('/^\s*>(?:\s|　)?(.*)/', $line, $matches)) {
                $closeParagraph(true);
                $result[] = $applyAttributes($this->parseInline($matches[1]), 'blockquote');
                $prevWasBlank = true;
            } elseif (preg_match('/^\s*(#{1,6})(?:\s|　)+(.*)/', $line, $matches)) {
                $closeParagraph(true);
                $level = strlen($matches[1]);
                $result[] = $applyAttributes($this->parseInline($matches[2]), "h{$level}");
                $prevWasBlank = true;
            } elseif (preg_match('/^(\-{3,}|\*{3,}|_{3,})$/', $line)) {
                $closeParagraph(true);
                $result[] = '<hr>';
                $prevWasBlank = true;
            } elseif (preg_match('/^\s*[\*\-\+](?:\s|　)+(.*)/', $line, $matches)) {
                $closeParagraph(true);
                $result[] = '<ul>' . $applyAttributes($this->parseInline($matches[1]), 'li') . '</ul>';
                $prevWasBlank = true;
            } elseif (preg_match('/^\s*\d+\.(?:\s|　)+(.*)/', $line, $matches)) {
                $closeParagraph(true);
                $result[] = '<ol>' . $applyAttributes($this->parseInline($matches[1]), 'li') . '</ol>';
                $prevWasBlank = true;
            } else {
                // テキスト段落の蓄積
                if (empty($currentParagraph)) {
                    $paragraphStartedAfterBlank = $prevWasBlank;
                }
                $currentParagraph[] = $line;
                $prevWasBlank = false;
            }
        }

        $closeParagraph(true); // コンテンツ末尾 = 境界扱い

        $output = implode("\n", $result);
        $output = preg_replace('/<\/ul>\n<ul>/', "\n", $output);
        $output = preg_replace('/<\/ol>\n<ol>/', "\n", $output);
        // 連続する引用行は1つのblockquoteに結合する（段落内の改行と同様に<br>でつなぐ）
        $output = preg_replace('/<\/blockquote>\n<blockquote>/', "<br>\n", $output);
        $output = strtr($output, $fences);

        return $output;
    }

    private function parseInline($text) {
        $map = [];

        // 1. Protect inline code
        $text = preg_replace_callback('/`(.*?)`/', function($m) use (&$map) {
            $ph = "\x02CODE" . count($map) . "\x03";
            $map[$ph] = '<code>' . htmlspecialchars($m[1]) . '</code>';
            return $ph;
        }, $text);

        // 2. Protect image/link syntax so _ inside URLs won't be parsed as italic
        // URLs and alt text go into attributes: decode, check, then encode (see mikanBoxMarkdownUrl).
        $text = preg_replace_callback('/\!\[(.*?)\]\((.*?)\)/', function($m) use (&$map) {
            $url = mikanBoxDecodeAttribute($m[2]);
            if (!preg_match('/^(?:https?:\/\/|\/|media\/)/', $url)) { $url = 'media/' . $url; }
            $ph = "\x02LINK" . count($map) . "\x03";
            $map[$ph] = '<img src="' . mikanBoxEncodeAttribute($url) . '" alt="' . mikanBoxEncodeAttribute(mikanBoxDecodeAttribute($m[1])) . '"' . mediaImgAttrs($url) . '>';
            return $ph;
        }, $text);
        $text = preg_replace_callback('/\[(.*?)\]\((.*?)\)/', function($m) use (&$map) {
            $ph = "\x02LINK" . count($map) . "\x03";
            $map[$ph] = '<a href="' . mikanBoxEncodeAttribute(mikanBoxMarkdownLinkUrl($m[2])) . '">' . $m[1] . '</a>';
            return $ph;
        }, $text);

        // 3. Process bold / italic / strikethrough
        $text = preg_replace('/\*\*(.*?)\*\*/', '<strong>$1</strong>', $text);
        $text = preg_replace('/\*(.*?)\*/', '<em>$1</em>', $text);
        $text = preg_replace('/~~(.*?)~~/', '<del>$1</del>', $text);

        // 3.5 Inline span with class/id: [text]{.class #id}
        // 入れ子対応: 内容に [ ] を含まないもの（最内側）から順にプレースホルダー化し、
        // 変化がなくなるまで反復する。プレースホルダーはブラケットを含まないため、
        // 次の周回で外側の [ ... ]{...} がマッチする。これにより
        // [[save]{.material-symbols-outlined}保存]{.m-btn .m-btn-blue} のような
        // アイコン入りボタン等の入れ子スパンが書ける。
        $prev = null;
        $guard = 0;
        while ($prev !== $text && $guard++ < 10) {
            $prev = $text;
            $text = preg_replace_callback('/\[([^\[\]]+)\]\{([^}]+)\}/', function($m) use (&$map) {
                $classAttr = '';
                $idAttr = '';
                if (preg_match_all('/\.([\w-]+)/', $m[2], $cm)) {
                    $classAttr = ' class="' . implode(' ', $cm[1]) . '"';
                }
                if (preg_match('/#([\w-]+)/', $m[2], $im)) {
                    $idAttr = ' id="' . $im[1] . '"';
                }
                $ph = "\x02SPAN" . count($map) . "\x03";
                $map[$ph] = "<span{$idAttr}{$classAttr}>{$m[1]}</span>";
                return $ph;
            }, $text);
        }

        // 4. Restore placeholders
        // 逆順で復元する: 後から作られたプレースホルダー（外側のスパン等）のHTMLの中に、
        // 先に作られたプレースホルダー（インラインコード・リンク・内側のスパン）が
        // 含まれることがあるため、外側から復元しないと生のプレースホルダーが残る。
        foreach (array_reverse($map, true) as $ph => $html) {
            $text = str_replace($ph, $html, $text);
        }

        return $text;
    }
}

/**
 * The 404 page is a normal page in the editor, but it is an error response
 * rather than content. Listing it in a sitemap or a feed asks crawlers and
 * readers to visit a page whose whole purpose is to say nothing is there.
 * renderer.php resolves a missing page to this same id.
 */
function mikanBoxIsErrorPage($pageId) {
    return $pageId === '404';
}

// ==========================================
// Page output formats (2.17.0)
// A page is HTML by default. "html_md" adds a Markdown version at /id.md,
// "md" publishes only the Markdown version, and the data formats publish the
// body as it is at /id.<extension>. Everything with an extension lives at
// /id.<extension>; the URL style setting only affects HTML.
// ==========================================

/** Output formats in the order the editor shows them. */
function mikanBoxOutputFormats(): array {
    return ['html', 'html_md', 'md', 'json', 'xml', 'csv', 'txt', 'js', 'css', 'db'];
}

/**
 * "mikanBox DB" (2.18.0): the page publishes the DATA/DATAROW data in its body as JSON at
 * /api/ID.json (static builds write that file; dynamic serving also answers the older
 * /api/ID), and nothing at /ID. It replaces the former "DB" status.
 */
function mikanBoxIsApiFormat($format): bool {
    return $format === 'db';
}

function mikanBoxAdminPageMatches(string $id, array $page, string $query): bool {
    if ($query === '') return true;
    foreach ([$id, $page['title'] ?? '', $page['content_md'] ?? '', $page['description'] ?? ''] as $field) {
        if (mb_stripos((string)$field, $query, 0, 'UTF-8') !== false) return true;
    }
    return false;
}

/** Preserve the first publication through withdrawals, renames and edits. */
function mikanBoxApplyPageDates(array $page, ?array $previous): array {
    $now = date('Y-m-d H:i:s');
    $page['updated_at'] = ($page['updated_at'] ?? '') ?: (($previous['updated_at'] ?? '') ?: $now);
    $publicStatuses = ['public_dynamic', 'public_static', 'public', 'db'];
    $firstPublished = $previous['first_published_at'] ?? '';
    if ($firstPublished === '' && in_array($previous['status'] ?? '', $publicStatuses, true)) {
        $firstPublished = ($previous['updated_at'] ?? '') ?: $now;
    }
    if ($firstPublished === '' && in_array($page['status'] ?? '', $publicStatuses, true)) {
        $page['updated_at'] = $firstPublished = $now;
    }
    if ($firstPublished !== '') $page['first_published_at'] = $firstPublished;
    return $page;
}

/**
 * Pages saved before 2.18.0 with the status "db" read as output format "db" + public.
 * Applied when pages are loaded, saved, and received over MCP.
 */
function mikanBoxNormalizeLegacyPage($data) {
    if (is_array($data) && ($data['status'] ?? '') === 'db') {
        $data['status'] = 'public_dynamic';
        $data['output_format'] = 'db';
        unset($data['expand_tags']);
    }
    return $data;
}

/**
 * A script of the admin screens, written into the page (2.19.1). They live in lib/ because every
 * updater copies lib/; a separate top-level file would be missing after an update made by an older
 * updater, and every action that needs it would silently stop working.
 */
function mikanBoxInlineAdminScript(string $name): string {
    $file = __DIR__ . '/' . basename($name);
    $code = is_file($file) ? (string)file_get_contents($file) : '';
    return '<script>' . str_ireplace('</script', '<\\/script', $code) . "</script>\n";
}

/**
 * End of an admin action (2.19.0). An ajax_request gets JSON (the message goes to the
 * bottom-right toast and the screen is not reloaded); a plain form post is redirected as before.
 * $message null = use the message the handler left in the session.
 */
function mikanBoxAdminDone(string $location, ?string $message = null, array $extra = [], bool $success = true): void {
    if (isset($_POST['ajax_request'])) {
        $text = $message ?? (string)($_SESSION['admin_message'] ?? '');
        unset($_SESSION['admin_message']);
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array_merge(['success' => $success, 'message' => $text], $extra), JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($message !== null) $_SESSION['admin_message'] = $message;
    header('Location: ' . $location);
    exit;
}

/**
 * Browser title of the admin screens: "🍊" + site name (the orange already says it is
 * mikanBox). The sign-in screen adds what it is. Returned HTML-escaped.
 */
function mikanBoxAdminTitle(array $settings, string $suffix = ''): string {
    // A site name that already starts with the orange (the default "🍊mikanBox") keeps one orange.
    $name = trim((string)preg_replace('/^\x{1F34A}\s*/u', '', trim((string)($settings['site_name'] ?? '')))) ?: 'mikanBox';
    return htmlspecialchars('🍊' . $name . ($suffix !== '' ? ' - ' . $suffix : ''), ENT_QUOTES, 'UTF-8');
}

/** Site base path (e.g. /mikanbox/), shared by the renderer and admin screens. */
function mikanBoxSiteBasePath(array $settings): string {
    // 1. Computed by index.php (the most reliable value when serving dynamically)
    if (!empty($settings['_site_base'])) return $settings['_site_base'];
    // 2. Published root URL (static site on another domain or path)
    $rootUrl = trim($settings['ssg_root_url'] ?? '');
    if ($rootUrl !== '') {
        $path = parse_url($rootUrl, PHP_URL_PATH);
        return ($path && $path !== '/') ? rtrim($path, '/') . '/' : '/';
    }
    // 3. Admin screens: derive from DOCUMENT_ROOT and the core folder
    if (defined('CORE_DIR') && isset($_SERVER['DOCUMENT_ROOT'])) {
        $docRoot = rtrim(realpath($_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT'], '/');
        $siteDir = rtrim(realpath(dirname(CORE_DIR)) ?: dirname(CORE_DIR), '/');
        if ($siteDir !== $docRoot && strpos($siteDir, $docRoot) === 0) {
            $sitePath = substr($siteDir, strlen($docRoot));
            if ($sitePath && $sitePath !== '/') return rtrim($sitePath, '/') . '/';
        }
    }
    return '/';
}

/** The site URL as it is being served right now (scheme, host and base path, no trailing slash). */
function mikanBoxDynamicSiteUrl(array $settings): string {
    unset($settings['ssg_root_url']);
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    // The Host header comes from the visitor. A real host name has no character that escaping
    // changes; anything else is shown as text and can never form a {{TAG}}.
    $host = mikanBoxVisitorText((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return $scheme . '://' . $host . rtrim(mikanBoxSiteBasePath($settings), '/');
}

/** Data formats: the body is published as it is, with no wrapper and no Markdown conversion. */
function mikanBoxDataFormats(): array {
    return ['json', 'xml', 'csv', 'txt', 'js', 'css'];
}

function mikanBoxIsDataFormat($format): bool {
    return in_array($format, mikanBoxDataFormats(), true);
}

/** The page's output format; anything unset or unknown is HTML. */
function mikanBoxPageOutputFormat($pageData): string {
    if (is_array($pageData) && ($pageData['status'] ?? '') === 'db') return 'db';
    $format = is_array($pageData) ? ($pageData['output_format'] ?? 'html') : 'html';
    return in_array($format, mikanBoxOutputFormats(), true) ? $format : 'html';
}

function mikanBoxFormatHasHtml($format): bool {
    return $format === 'html' || $format === 'html_md';
}

function mikanBoxFormatHasMarkdown($format): bool {
    return $format === 'html_md' || $format === 'md';
}

/** File extension of a data format, or "md" for the Markdown-only format. HTML has none. */
function mikanBoxFormatExtension($format): ?string {
    if (mikanBoxIsDataFormat($format)) return $format;
    if ($format === 'md') return 'md';
    return null;
}

/** Content-Type by extension (md, json, xml, csv, txt, js, css). */
function mikanBoxContentTypeForExtension($extension): string {
    return [
        'md' => 'text/markdown; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'xml' => 'application/xml; charset=utf-8',
        'csv' => 'text/csv; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
    ][$extension] ?? 'text/html; charset=utf-8';
}

/** Tags are expanded by default in JSON, XML, CSV and text, and left alone in JavaScript and CSS. */
function mikanBoxExpandTagsDefault($format): bool {
    return in_array($format, ['json', 'xml', 'csv', 'txt'], true);
}

function mikanBoxPageExpandsTags($pageData): bool {
    $format = mikanBoxPageOutputFormat($pageData);
    if (!mikanBoxIsDataFormat($format)) return true;
    $value = $pageData['expand_tags'] ?? null;
    return is_bool($value) ? $value : mikanBoxExpandTagsDefault($format);
}

/** Pages that appear in NAV lists, sitemap, RSS and visitor search: everything except data formats and mikanBox DB. */
function mikanBoxPageIsListed($pageData): bool {
    $format = mikanBoxPageOutputFormat($pageData);
    return !mikanBoxIsDataFormat($format) && !mikanBoxIsApiFormat($format);
}

/** Footer component IDs, in order: wrappers, AI documents and unknown IDs are dropped. */
function mikanBoxNormalizeFooterComponents($value): array {
    if (is_string($value)) $value = explode(',', $value);
    if (!is_array($value)) return [];
    $ids = [];
    foreach ($value as $id) {
        $id = trim((string)$id);
        if ($id === '' || !preg_match('/\A[A-Za-z0-9_-]+\z/', $id) || in_array($id, $ids, true)) continue;
        $component = loadData(COMPONENTS_DIR, $id);
        if (!$component || !empty($component['is_wrapper']) || !empty($component['is_ai_doc'])) continue;
        $ids[] = $id;
    }
    return $ids;
}

/** Components that may be chosen as Markdown footers. */
function mikanBoxFooterComponentChoices(): array {
    $ids = [];
    foreach (getFileList(COMPONENTS_DIR) as $id) {
        $component = loadData(COMPONENTS_DIR, $id);
        if (!$component || !empty($component['is_wrapper']) || !empty($component['is_ai_doc'])) continue;
        $ids[] = $id;
    }
    sort($ids);
    return $ids;
}

/** Categories: the ones starting with "_" are structural; "@" is reserved for selectors such as @same. */
function mikanBoxSplitCategories($category): array {
    return array_values(array_filter(array_map('trim', explode(',', (string)$category)), fn($c) => $c !== ''));
}

function mikanBoxIsStructuralCategory($category): bool {
    return str_starts_with((string)$category, '_');
}

function mikanBoxVisibleCategories($category): array {
    return array_values(array_filter(mikanBoxSplitCategories($category), fn($c) => !mikanBoxIsStructuralCategory($c)));
}

/**
 * Check a page before it is saved (admin screen and MCP alike).
 * Returns a translated error message, or null when the page may be saved.
 * $oldId is the ID the page had before this save ('' for a new page).
 */
function mikanBoxValidatePageSave($id, $oldId, array $data, array $settings): ?string {
    $id = (string)$id;
    $oldId = (string)$oldId;
    $isNewId = $oldId === '' || $oldId !== $id;
    // IDs never contain dots: the extension comes from the output format.
    // A legacy page with a dot keeps working as long as its ID is not changed.
    if ($isNewId && strpos($id, '.') !== false) return t('err_page_id_dot', $id);
    foreach (mikanBoxSplitCategories($data['category'] ?? '') as $category) {
        if (str_starts_with($category, '@')) return t('err_category_reserved', $category);
    }
    $format = mikanBoxPageOutputFormat($data);
    if (isset($data['output_format']) && !in_array($data['output_format'], mikanBoxOutputFormats(), true)) {
        return t('err_output_format_invalid');
    }
    if (mikanBoxIsErrorPage($id) && $format !== 'html') return t('err_output_format_404');
    $extension = mikanBoxFormatExtension($format);
    // podcast.xml is not reserved: a public XML page "podcast" replaces the built-in podcast feed.
    if ($extension !== null && in_array(strtolower($id . '.' . $extension), ['sitemap.xml', 'rss.xml'], true)) {
        return t('err_output_format_reserved', $id . '.' . $extension);
    }
    return null;
}

function mikanBoxSaveEditorPage(string $id, string $oldId, string $confirmation, bool $keepBackup, callable $prepare): array {
    return mikanBoxWithEditorPageWrite(function () use ($id, $oldId, $confirmation, $keepBackup, $prepare) {
        $source = $oldId === '' ? null : mikanBoxLoadExactPage($oldId);
        if ($oldId !== '' && $source === null) return ['message' => t('err_page_save')];
        $target = $id === $oldId ? $source : mikanBoxLoadExactPage($id);
        $backup = null;
        if ($id !== $oldId && $target !== null) {
            $token = hash('sha256', serialize([$id, $oldId, $target]));
            if (!hash_equals($token, $confirmation)) {
                return [
                    'message' => t($oldId === '' ? 'page_id_conflict_message' : 'page_id_conflict_rename', $id, $oldId),
                    'page_id_conflict' => [
                        'id' => $id,
                        'token' => $token,
                        'title' => t('page_id_conflict_title'),
                        'overwrite' => t('transfer_mode_overwrite'),
                        'change_id' => t('page_id_conflict_change'),
                        'keep_backup' => t('page_id_conflict_backup'),
                    ],
                ];
            }
            if ($keepBackup) {
                $backupId = mikanBoxEditorBackupId($id);
                if ($backupId === null) return ['message' => t('err_page_save')];
                $draft = mikanBoxNormalizeLegacyPage($target);
                $draft['status'] = 'draft';
                $backup = ['id' => $backupId, 'data' => $draft];
            }
        }
        $data = $prepare(mikanBoxNormalizeLegacyPage($source ?? $target));
        if (!mikanBoxCommitEditorPage($id, $oldId, $data, $target, $backup)) return ['message' => t('err_page_save')];
        return ['data' => $data, 'source' => mikanBoxNormalizeLegacyPage($source), 'target' => mikanBoxNormalizeLegacyPage($target), 'backup_id' => $backup['id'] ?? null];
    });
}

function mikanBoxEditorBackupId(string $id): ?string {
    for ($n = 1; $n <= 10000; $n++) {
        $suffix = $n === 1 ? '-bk' : '-bk-' . $n;
        $candidate = rtrim(substr($id, 0, 200 - strlen($suffix)), '/') . $suffix;
        if (mikanBoxIdIsReserved($candidate)) continue;
        if (!mikanBoxEditorBackupIdExists($candidate)) return $candidate;
    }
    return null;
}

/**
 * Output-format fields of a page from submitted values. $input holds
 * output_format, md_footer_comps (array or comma-separated) and expand_tags;
 * a key that is absent keeps the existing value.
 */
function mikanBoxPageFormatFields(array $input, ?array $existing = null): array {
    $format = array_key_exists('output_format', $input) ? (string)$input['output_format'] : mikanBoxPageOutputFormat($existing);
    if (!in_array($format, mikanBoxOutputFormats(), true)) $format = 'html';
    $footer = array_key_exists('md_footer_comps', $input) ? $input['md_footer_comps'] : ($existing['md_footer_comps'] ?? []);
    $fields = [
        'output_format' => $format,
        'md_footer_comps' => mikanBoxNormalizeFooterComponents($footer),
    ];
    if (mikanBoxIsDataFormat($format)) {
        if (array_key_exists('expand_tags', $input) && $input['expand_tags'] !== null) {
            $fields['expand_tags'] = (bool)$input['expand_tags'];
        } elseif (is_bool($existing['expand_tags'] ?? null) && mikanBoxPageOutputFormat($existing) === $format) {
            $fields['expand_tags'] = $existing['expand_tags'];
        } else {
            $fields['expand_tags'] = mikanBoxExpandTagsDefault($format);
        }
    }
    return $fields;
}

/**
 * The page editor's preview (relative to admin.php): the saved content as it is
 * published, for every format and status, through admin.php?page_preview=ID
 * (always UTF-8, drafts included).
 */
function mikanBoxAdminPreviewUrl($pid, $data, array $settings, $staticRelPath): string {
    return 'admin.php?page_preview=' . rawurlencode($pid);
}

/**
 * The page list's globe (relative to admin.php): the real public URL, only while the
 * page is published. Drafts and pages awaiting approval have none (null).
 * Static pages point at the built files; everything with an extension is /id.<extension>.
 */
function mikanBoxPublicPageUrl($pid, $data, array $settings, $staticRelPath): ?string {
    $status = $data['status'] ?? 'draft';
    if (!in_array($status, ['public_dynamic', 'public_static'], true)) return null;
    $root = $status === 'public_static' ? $staticRelPath : '../';
    $publicMediaUrl = $settings['media_output']['url'] ?? '';
    if ($status === 'public_static' && ($settings['ssg_mode'] ?? 'server') === 'server'
        && is_string($settings['media_output']['directory'] ?? null) && str_ends_with($publicMediaUrl, '/media/')) {
        $root = substr($publicMediaUrl, 0, -6);
    }
    $format = mikanBoxPageOutputFormat($data);
    if (mikanBoxIsApiFormat($format)) return $root . 'api/' . $pid . '.json';
    $extension = mikanBoxFormatExtension($format);
    if ($extension !== null) return $root . $pid . '.' . $extension;
    if ($pid === 'index') return $root;
    if ($status === 'public_static') {
        return $root . $pid . (($settings['ssg_structure'] ?? 'directory') === 'directory' ? '/' : '.html');
    }
    return $root . $pid;
}

/** Fingerprint of a page as saved, recorded at each full build to tell which static pages changed since. */
function mikanBoxBuildFingerprint(array $data): string {
    return substr(hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 16);
}

/** What a full build covered, kept in the settings (last_build) so the page list can tell what changed since. */
function mikanBoxBuildRecord(): array {
    $pages = [];
    foreach (getFileList(POSTS_DIR) as $pid) {
        $data = loadData(POSTS_DIR, $pid);
        if (is_array($data) && ($data['status'] ?? '') === 'public_static') $pages[$pid] = mikanBoxBuildFingerprint($data);
    }
    return ['at' => gmdate('c'), 'pages' => $pages];
}

/**
 * The build box state, as in the Cloud edition: how many static pages differ from the last full build
 * (changed, newly static, or no longer static), when it ran, and where the static site is.
 * Changes to components or settings show only once the pages are rebuilt (as in Cloud).
 */
function mikanBoxBuildStatus(array $settings): array {
    $last = is_array($settings['last_build'] ?? null) ? $settings['last_build'] : null;
    $built = is_array($last['pages'] ?? null) ? $last['pages'] : [];
    $stale = 0; $seen = [];
    foreach (getFileList(POSTS_DIR) as $pid) {
        $data = loadData(POSTS_DIR, $pid);
        if (!is_array($data) || ($data['status'] ?? '') !== 'public_static') continue;
        $seen[$pid] = true;
        if (($built[$pid] ?? null) !== mikanBoxBuildFingerprint($data)) $stale++;
    }
    foreach (array_keys($built) as $pid) if (!isset($seen[$pid])) $stale++;
    $dir = trim((string)($settings['ssg_dir'] ?? ($settings['last_ssg_dir'] ?? '')), '/');
    if (($settings['ssg_mode'] ?? 'server') === 'export') {
        $destination = ['folder' => true, 'label' => ($dir !== '' ? $dir . '/' : '/')];
    } else {
        $root = rtrim(trim((string)($settings['ssg_root_url'] ?? '')), '/');
        if ($root === '') {
            $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
            $admin = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/mikanBox/admin.php'))), '/');
            $root = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($admin), '/') . ($dir !== '' ? '/' . $dir : '');
        }
        $destination = ['folder' => false, 'label' => $root . '/'];
    }
    return ['built_at' => $last['at'] ?? null, 'stale' => $last ? $stale : null, 'destination' => $destination];
}

/** Dynamic-site URL of a page for sitemap and RSS: Markdown-only pages point at /id.md. */
function mikanBoxFeedPageUrl($siteUrl, $pageId, $data): string {
    if (mikanBoxIsApiFormat(mikanBoxPageOutputFormat($data))) return $siteUrl . '/api/' . $pageId . '.json';
    if (mikanBoxPageOutputFormat($data) === 'md') return $siteUrl . '/' . $pageId . '.md';
    return $siteUrl . '/' . ($pageId === 'index' ? '' : $pageId);
}

function generateSitemapXml($settings) {
    $renderer = new MikanBoxRenderer($settings);
    $siteUrl  = rtrim($renderer->getSiteUrl(), '/');
    $allPosts = getSortedPostIds();
    $xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
    $xml .= "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    foreach ($allPosts as $pageId) {
        if (mikanBoxIsErrorPage($pageId)) continue;
        $data = loadData(POSTS_DIR, $pageId);
        if (!in_array($data['status'] ?? '', ['public_dynamic', 'public_static'])) continue;
        if (!mikanBoxPageIsListed($data)) continue;
        $loc     = htmlspecialchars(mikanBoxFeedPageUrl($siteUrl, $pageId, $data));
        $lastmod = substr($data['updated_at'] ?? date('Y-m-d H:i:s'), 0, 10);
        $xml .= "  <url>\n    <loc>{$loc}</loc>\n    <lastmod>{$lastmod}</lastmod>\n  </url>\n";
    }
    $xml .= "</urlset>\n";
    return $xml;
}

function generateRssXml($settings) {
    $renderer  = new MikanBoxRenderer($settings);
    $siteUrl   = rtrim($renderer->getSiteUrl(), '/');
    $siteTitle = htmlspecialchars($settings['site_name'] ?? 'mikanBox');
    $siteDesc  = htmlspecialchars($settings['description'] ?? '');
    $allPosts  = getSortedPostIds();
    $items = [];
    foreach ($allPosts as $pageId) {
        if (mikanBoxIsErrorPage($pageId)) continue;
        $data = loadData(POSTS_DIR, $pageId);
        if (!in_array($data['status'] ?? '', ['public_dynamic', 'public_static'])) continue;
        if (!mikanBoxPageIsListed($data)) continue;
        $items[] = ['id' => $pageId, 'data' => $data];
    }
    usort($items, fn($a, $b) => strcmp($b['data']['updated_at'] ?? '', $a['data']['updated_at'] ?? ''));
    $items = array_slice($items, 0, 20);
    $xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rss version=\"2.0\">\n<channel>\n";
    $xml .= "  <title>{$siteTitle}</title>\n  <link>{$siteUrl}/</link>\n";
    $xml .= "  <description>{$siteDesc}</description>\n  <lastBuildDate>" . date('r') . "</lastBuildDate>\n";
    foreach ($items as $item) {
        $title   = htmlspecialchars($item['data']['title'] ?? $item['id']);
        $desc    = htmlspecialchars($item['data']['description'] ?? '');
        $link    = htmlspecialchars(mikanBoxFeedPageUrl($siteUrl, $item['id'], $item['data']));
        $pubDate = date('r', strtotime($item['data']['updated_at'] ?? date('Y-m-d H:i:s')));
        $xml .= "  <item>\n    <title>{$title}</title>\n    <link>{$link}</link>\n";
        $xml .= "    <description>{$desc}</description>\n    <pubDate>{$pubDate}</pubDate>\n";
        $xml .= "    <guid>{$link}</guid>\n  </item>\n";
    }
    $xml .= "</channel>\n</rss>\n";
    return $xml;
}

function mikanBoxConfiguredMediaUrl(): string {
    return $GLOBALS['mikanbox_media_url'] ?? (defined('MEDIA_BASE_URL') ? MEDIA_BASE_URL : '');
}

function mikanBoxMediaUrlPrefixes(): array {
    $current = mikanBoxConfiguredMediaUrl();
    $previous = $GLOBALS['mikanbox_settings']['media_output']['previous_urls'] ?? [];
    return array_values(array_filter(array_merge([$current], $previous)));
}

function mikanBoxMediaRelativeUrl(string $url): ?string {
    foreach (mikanBoxMediaUrlPrefixes() as $base) {
        $prefix = $base;
        if (str_starts_with($url, '//')) {
            $prefix = substr($base, strpos($base, ':') + 1);
        } elseif (str_starts_with($url, '/')) {
            $prefix = (string)parse_url($base, PHP_URL_PATH);
        }
        if ($prefix !== '' && str_starts_with($url, $prefix)) return substr($url, strlen($prefix));
    }
    return null;
}

function mikanBoxMediaDirectory(): string {
    return $GLOBALS['mikanbox_media_directory'] ?? MEDIA_DIR;
}

/** A public XML page with the ID "podcast" is served at /podcast.xml in place of the built-in feed. */
function mikanBoxPodcastFeedIsPage(): bool {
    $data = loadData(POSTS_DIR, 'podcast');
    return is_array($data) && mikanBoxPageOutputFormat($data) === 'xml'
        && in_array($data['status'] ?? '', ['public_dynamic', 'public_static'], true);
}

function generatePodcastXml($settings) {
    $renderer  = new MikanBoxRenderer($settings);
    $siteUrl   = rtrim($renderer->getSiteUrl(), '/');
    $mediaUrl  = $renderer->getMediaBaseUrl();
    $resolveMedia = function (string $url) use ($mediaUrl): string {
        if ($url === '') return '';
        $local = mikanBoxMediaRelativeUrl($url);
        if ($local !== null && mediaValidFilename((string)parse_url($local, PHP_URL_PATH))) return $mediaUrl . $local;
        if (preg_match('/^https?:\/\//i', $url)) return $url;
        return $mediaUrl . preg_replace('~^media/~', '', ltrim($url, '/'));
    };
    $siteTitle = htmlspecialchars($settings['site_name'] ?? 'mikanBox');
    $siteDesc  = htmlspecialchars($settings['description'] ?? '');
    $author    = $siteTitle;
    $ogpImage  = $resolveMedia($settings['ogp_image'] ?? '');
    $allPosts = getSortedPostIds();
    $items = [];
    foreach ($allPosts as $pageId) {
        $data = loadData(POSTS_DIR, $pageId);
        if (!in_array($data['status'] ?? '', ['public_dynamic', 'public_static'])) continue;
        if (!mikanBoxPageIsListed($data)) continue;
        $cats = array_filter(array_map('trim', explode(',', $data['category'] ?? '')));
        if (!in_array('podcast', $cats)) continue;
        $items[] = ['id' => $pageId, 'data' => $data];
    }
    usort($items, fn($a, $b) => strcmp($b['data']['updated_at'] ?? '', $a['data']['updated_at'] ?? ''));
    $xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
    $xml .= "<rss version=\"2.0\" xmlns:itunes=\"http://www.itunes.com/dtds/podcast-1.0.dtd\">\n<channel>\n";
    $xml .= "  <title>{$siteTitle}</title>\n  <link>{$siteUrl}/</link>\n";
    $xml .= "  <description>{$siteDesc}</description>\n  <language>ja</language>\n";
    $xml .= "  <lastBuildDate>" . date('r') . "</lastBuildDate>\n";
    $xml .= "  <itunes:author>{$author}</itunes:author>\n";
    $xml .= "  <itunes:summary>{$siteDesc}</itunes:summary>\n";
    if (!empty($ogpImage)) $xml .= "  <itunes:image href=\"" . htmlspecialchars($ogpImage) . "\"/>\n";
    $xml .= "  <itunes:explicit>false</itunes:explicit>\n";
    foreach ($items as $item) {
        $data    = $item['data'];
        $content = $data['content_md'] ?? '';
        $dataGet = function($key) use ($content) {
            preg_match('/\{\{DATA:' . $key . '(?::GHOST)?\}\}([^{]+)\{\{\/DATA\}\}/i', $content, $m);
            return trim($m[1] ?? '');
        };
        $audioFile   = $resolveMedia($dataGet('AUDIO_FILE'));
        if (empty($audioFile)) continue;
        $duration    = $dataGet('DURATION');
        $fileSize    = (int)$dataGet('FILE_SIZE');
        $episodeNum  = $dataGet('EPISODE_NUM');
        $season      = $dataGet('SEASON');
        $subtitle    = $dataGet('SUBTITLE');
        $episodeType = $dataGet('EPISODE_TYPE') ?: 'full';
        $explicit    = $dataGet('EXPLICIT') ?: 'false';
        $epImage     = $resolveMedia($dataGet('EPISODE_IMAGE'));
        $ext     = strtolower(pathinfo($audioFile, PATHINFO_EXTENSION));
        $mime    = ['mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav'][$ext] ?? 'audio/mpeg';
        $title   = htmlspecialchars($data['title'] ?? $item['id']);
        $desc    = htmlspecialchars($data['description'] ?? '');
        $link    = htmlspecialchars($siteUrl . '/' . $item['id']);
        $pubDate = date('r', strtotime($data['updated_at'] ?? date('Y-m-d H:i:s')));
        $xml .= "  <item>\n    <title>{$title}</title>\n    <link>{$link}</link>\n";
        $xml .= "    <description>{$desc}</description>\n    <pubDate>{$pubDate}</pubDate>\n";
        $xml .= "    <guid>{$link}</guid>\n";
        $xml .= "    <enclosure url=\"" . htmlspecialchars($audioFile) . "\" length=\"{$fileSize}\" type=\"{$mime}\"/>\n";
        if (!empty($duration))    $xml .= "    <itunes:duration>" . htmlspecialchars($duration) . "</itunes:duration>\n";
        if (!empty($subtitle))    $xml .= "    <itunes:subtitle>" . htmlspecialchars($subtitle) . "</itunes:subtitle>\n";
        if (!empty($episodeNum))  $xml .= "    <itunes:episode>" . htmlspecialchars($episodeNum) . "</itunes:episode>\n";
        if (!empty($season))      $xml .= "    <itunes:season>" . htmlspecialchars($season) . "</itunes:season>\n";
        if (!empty($epImage))     $xml .= "    <itunes:image href=\"" . htmlspecialchars($epImage) . "\"/>\n";
        $xml .= "    <itunes:episodeType>" . htmlspecialchars($episodeType) . "</itunes:episodeType>\n";
        $xml .= "    <itunes:explicit>" . htmlspecialchars($explicit) . "</itunes:explicit>\n";
        $xml .= "    <itunes:summary>{$desc}</itunes:summary>\n  </item>\n";
    }
    $xml .= "</channel>\n</rss>\n";
    return $xml;
}

function resolveMediaPath($url) {
    if (empty($url)) return '';
    // images/ で始まる場合は media/ に置換
    if (strpos($url, 'images/') === 0) {
        return 'media/' . substr($url, 7);
    }
    // 外部URL, 絶対パス, または既に media/ で始まる場合はそのまま
    if (preg_match('/^(?:https?:\/\/|\/|media\/)/', $url)) {
        return $url;
    }
    return 'media/' . $url;
}

/** Uploaded executable assets are UTF-8 text, at most 10 MB; never sanitize code. */
function mediaIsCodeAsset($filename): bool {
    return in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['js', 'css'], true);
}

function mediaValidFilename($filename): bool {
    return is_string($filename) && strlen($filename) <= 180
        && preg_match('/\A[A-Za-z0-9_-][A-Za-z0-9_.-]*\z/', $filename)
        && !str_contains($filename, '..')
        && !preg_match('/\.(?:php[0-9]*|phtml|phar|cgi|pl|py|sh|shtml|asp|aspx|jsp)(?:\.|$)/i', $filename)
        && in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'mp3', 'm4a', 'mp4', 'js', 'css'], true);
}

function mediaValidCodeContent($filename, $content): bool {
    return !mediaIsCodeAsset($filename) || (strlen($content) > 0 && strlen($content) <= 10000000
        && !str_contains($content, "\0") && preg_match('//u', $content) === 1);
}

/**
 * Resolves the destination filename for media uploads.
 * If a category is specified and the filename does not match ^[a-zA-Z0-9]+_ (e.g. g_, news_, blog_),
 * it prefixes the filename with the category name followed by an underscore.
 * If a file with the same name already exists in the media folder, it appends a suffix (_1, _2, etc.)
 * before the extension to avoid overwriting.
 * 
 * @param string $filename Original uploaded filename (or base name)
 * @param string $category Current active category (can be empty)
 * @return string Resolved filename
 */
function resolveMediaSaveName($filename, $category) {
    // 1. Sanitize filename (remove directory traversal etc.)
    $filename = basename($filename);
    $filename = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $filename);
    
    // Extract name and extension
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $name = pathinfo($filename, PATHINFO_FILENAME);
    if (empty($name)) {
        $name = 'upload';
    }
    
    // 2. Auto-prefix category if appropriate (No-Double-Prefix Rule: ^[a-zA-Z0-9]+_)
    if (!mediaIsCodeAsset($filename) && !empty($category) && !preg_match('/^[a-zA-Z0-9]+_/', $filename)) {
        $name = preg_replace('/[^a-zA-Z0-9_-]/', '_', $category) . '_' . $name;
    }
    
    // 3. Resolve duplicates
    $baseName = $name;
    $targetFilename = $ext !== '' ? $baseName . '.' . $ext : $baseName;
    $mediaDir = MEDIA_DIR;
    
    $counter = 1;
    while (file_exists($mediaDir . '/' . $targetFilename)) {
        $targetFilename = ($ext !== '') ? ($baseName . '_' . $counter . '.' . $ext) : ($baseName . '_' . $counter);
        $counter++;
    }
    
    return $targetFilename;
}

/**
 * Strip dangerous content from an uploaded SVG file before saving it.
 * SVG can embed <script>, event handlers, and javascript: URIs, which would
 * otherwise execute in the browser when the file is opened directly.
 */
function sanitizeSvgContent($content) {
    $content = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $content);
    $content = preg_replace('/\s+on\w+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]*)/i', '', $content);
    $content = preg_replace('/href\s*=\s*["\']javascript:[^"\']*["\']/i', 'href="#"', $content);
    return $content;
}

// ==========================================
// メディア画像の自動処理
// （アップロード時のリサイズ / WebP変換と、出力時の img 属性付与）
// ==========================================

/**
 * Convert a php.ini shorthand size ("256M", "1G") into bytes.
 */
function mediaParseIniBytes($val) {
    $val = trim((string)$val);
    if ($val === '') return 0;
    $unit = strtolower($val[strlen($val) - 1]);
    $num = (float)$val;
    switch ($unit) {
        case 'g': $num *= 1024; // fall through
        case 'm': $num *= 1024; // fall through
        case 'k': $num *= 1024;
    }
    return (int)$num;
}

/**
 * GD holds images as uncompressed bitmaps, so the memory it needs depends on
 * the pixel count, not the file size: a 10000x10000 image costs ~400MB however
 * small its JPEG happens to be. Upload limits are often set to hundreds of
 * megabytes, so such images do arrive, and loading one blindly would abort the
 * request with a fatal error. Estimate first and let the caller skip instead.
 */
function mediaImageFitsInMemory($srcW, $srcH, $dstW, $dstH) {
    $limit = mediaParseIniBytes(ini_get('memory_limit'));
    if ($limit <= 0) return true; // -1 means unlimited
    $needed = (($srcW * $srcH) + ($dstW * $dstH)) * 4 * 1.2; // 4 bytes/px + GD overhead
    $available = $limit - memory_get_usage(true);
    return $needed < ($available * 0.8);
}

/**
 * Post-process a freshly uploaded image according to the upload options:
 * optionally cap its long edge, and optionally re-encode it as WebP.
 *
 * Both are opt-in and destructive - the original bytes are not kept. That is
 * deliberate: keeping variants around would multiply the files that have to be
 * backed up, synced and garbage collected, which is exactly the WordPress
 * behaviour this deliberately avoids.
 *
 * Converting to WebP changes the extension, and therefore the filename that
 * pages will reference. This is safe here only because the file has just been
 * uploaded and nothing links to it yet; never run this over existing media.
 *
 * Returns ['filename' => final name, 'skipped' => bool, 'changed' => bool].
 */
function mediaProcessUploadedImage($filename, $maxDim, $toWebp, $forceWebp = false) {
    $result = ['filename' => $filename, 'skipped' => false, 'changed' => false];

    $path = MEDIA_DIR . '/' . $filename;
    if (!file_exists($path) || !function_exists('imagecreatefromjpeg')) return $result;

    // GIF is excluded because GD reads only the first frame and cannot write
    // animated WebP, so re-encoding one would silently destroy the animation.
    // SVG is excluded because rasterising a vector is a downgrade.
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) return $result;

    $info = @getimagesize($path);
    if (!$info) return $result;
    $srcW = (int)$info[0];
    $srcH = (int)$info[1];
    $type = $info[2];
    if ($srcW < 1 || $srcH < 1) return $result;

    $toWebp = $toWebp && function_exists('imagewebp') && $type !== IMAGETYPE_WEBP;

    // Resolve the target size before the memory check so the estimate covers
    // both the source and the destination bitmap.
    $dstW = $srcW;
    $dstH = $srcH;
    if ($maxDim > 0 && max($srcW, $srcH) > $maxDim) {
        $scale = $maxDim / max($srcW, $srcH);
        $dstW = max(1, (int)round($srcW * $scale));
        $dstH = max(1, (int)round($srcH * $scale));
    }
    $needsResize = ($dstW !== $srcW || $dstH !== $srcH);
    if (!$needsResize && !$toWebp) return $result;

    if (!mediaImageFitsInMemory($srcW, $srcH, $dstW, $dstH)) {
        // Keep the upload, drop the optimisation.
        $result['skipped'] = true;
        return $result;
    }

    switch ($type) {
        case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($path); break;
        case IMAGETYPE_PNG:  $src = @imagecreatefrompng($path); break;
        case IMAGETYPE_WEBP: $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : null; break;
        default: $src = null;
    }
    if (!$src) return $result;

    $keepAlpha = ($type === IMAGETYPE_PNG || $type === IMAGETYPE_WEBP);
    if ($needsResize) {
        $dst = imagecreatetruecolor($dstW, $dstH);
        if ($keepAlpha) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
        }
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
    } else {
        $dst = $src;
        if ($keepAlpha) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
        }
    }

    $outName = $filename;
    $ok = false;
    if ($toWebp) {
        $outName = resolveMediaSaveName(pathinfo($filename, PATHINFO_FILENAME) . '.webp', '');
        $outPath = MEDIA_DIR . '/' . $outName;
        // PNG sources are usually screenshots or diagrams, where lossy
        // re-encoding smears text and thin lines, so keep those lossless.
        $quality = ($type === IMAGETYPE_PNG && defined('IMG_WEBP_LOSSLESS')) ? IMG_WEBP_LOSSLESS : 82;
        $ok = @imagewebp($dst, $outPath, $quality);
        if ($ok && !$forceWebp && !$needsResize && filesize($outPath) >= filesize($path)) {
            // A straight conversion that made the file bigger is not worth the
            // renamed file; keep the original.
            @unlink($outPath);
            $ok = false;
            $outName = $filename;
        } elseif ($ok) {
            @unlink($path);
        }
    } else {
        switch ($type) {
            case IMAGETYPE_JPEG: $ok = @imagejpeg($dst, $path, 85); break;
            case IMAGETYPE_PNG:  $ok = @imagepng($dst, $path); break;
            case IMAGETYPE_WEBP: $ok = @imagewebp($dst, $path); break;
        }
    }

    if ($ok) {
        $result['filename'] = $outName;
        $result['changed'] = true;
    }
    return $result;
}

/** Convert an existing JPEG/PNG and update current page/component references. */
function mediaConvertExistingToWebp(string $filename): array {
    if ($filename !== basename($filename) || !preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]*\.(?:jpe?g|png)\z/i', $filename)) throw new RuntimeException(t('err_webp_source'));
    if (!function_exists('imagewebp')) throw new RuntimeException(t('err_webp_unavailable'));
    return mediaChangeExisting($filename, pathinfo($filename, PATHINFO_FILENAME) . '.webp', true, true);
}

/** Count records whose current references match the complete filename. */
function mediaReferenceCount(string $filename): int {
    $pattern = '/(^|[^A-Za-z0-9_.-])' . preg_quote($filename, '/') . '(?=$|[^A-Za-z0-9_.-])/';
    $count = 0;
    foreach ([POSTS_DIR => ['content_md','css','js','ogp_image'], COMPONENTS_DIR => ['html','css','js']] as $directory => $fields) {
        foreach (getFileList($directory) as $id) {
            $data = loadData($directory, $id);
            foreach ($fields as $field) if (is_string($data[$field] ?? null) && preg_match($pattern, $data[$field])) { $count++; break; }
        }
    }
    $settings = loadSettings();
    if (is_string($settings['ogp_image'] ?? null) && preg_match($pattern, $settings['ogp_image'])) $count++;
    return $count;
}

function mediaRenameExisting(string $filename, string $targetName, bool $updateReferences): array {
    if (!mediaValidFilename($filename) || !mediaValidFilename($targetName) || strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== strtolower(pathinfo($targetName, PATHINFO_EXTENSION))) throw new RuntimeException(t('err_media_extension_change'));
    return mediaChangeExisting($filename, $targetName, false, $updateReferences);
}

/** Stage the replacement and commit reference updates before removing the source. */
function mediaChangeExisting(string $filename, string $targetName, bool $convert, bool $updateReferences): array {
    $source = MEDIA_DIR . '/' . $filename;
    if (!is_file($source)) throw new RuntimeException(t('err_original_file_not_found'));
    $target = MEDIA_DIR . '/' . $targetName;
    if (file_exists($target)) throw new RuntimeException(sprintf(t('err_rename_target_exists'), $targetName));
    $sourceHash = hash_file('sha256', $source);
    $stagedName = '_webp_stage_' . bin2hex(random_bytes(8)) . '.' . pathinfo($filename, PATHINFO_EXTENSION);
    $stage = MEDIA_DIR . '/' . $stagedName;
    $stagedOutput = $stage;
    $createdTarget = false; $transaction = false; $written = []; $changes = []; $db = null; $settingsWritten = false; $siteBefore = null; $siteAfter = null;
    try {
        if (!copy($source, $stage)) throw new RuntimeException(t('err_save_failed'));
        if ($convert) {
            $converted = mediaProcessUploadedImage($stagedName, 0, true, true);
            $stagedOutput = MEDIA_DIR . '/' . $converted['filename'];
            if (!$converted['changed'] || strtolower(pathinfo($stagedOutput, PATHINFO_EXTENSION)) !== 'webp') throw new RuntimeException(t('err_webp_failed'));
        }
        foreach ($updateReferences ? [POSTS_DIR => ['content_md','css','js','ogp_image'], COMPONENTS_DIR => ['html','css','js']] : [] as $directory => $fields) {
            foreach (getFileList($directory) as $id) {
                $original = loadData($directory, $id);
                if (!$original) continue;
                $updated = $original;
                foreach ($fields as $field) if (isset($original[$field]) && is_string($original[$field])) $updated[$field] = preg_replace('/(^|[^A-Za-z0-9_.-])' . preg_quote($filename, '/') . '(?=$|[^A-Za-z0-9_.-])/', '${1}' . $targetName, $original[$field]);
                if ($updated !== $original) $changes[] = ['dir'=>$directory,'id'=>$id,'before'=>$original,'after'=>$updated];
            }
        }
        $siteBefore = loadSettings();
        $siteAfter = $siteBefore;
        if ($updateReferences && is_string($siteBefore['ogp_image'] ?? null)) $siteAfter['ogp_image'] = preg_replace('/(^|[^A-Za-z0-9_.-])' . preg_quote($filename, '/') . '(?=$|[^A-Za-z0-9_.-])/', '${1}' . $targetName, $siteBefore['ogp_image']);
        if (function_exists('getDb')) {
            $db = getDb();
            if (!$db->exec('BEGIN IMMEDIATE')) throw new RuntimeException(t('err_save_failed'));
            $transaction = true;
            foreach ($changes as $change) {
                $stmt = $db->prepare('SELECT 1 FROM locks WHERE item_type=:type AND item_id=:id AND expires_at>:now LIMIT 1');
                $stmt->bindValue(':type', $change['dir'] === POSTS_DIR ? 'page' : 'design', SQLITE3_TEXT);
                $stmt->bindValue(':id', $change['id'], SQLITE3_TEXT);
                $stmt->bindValue(':now', time(), SQLITE3_INTEGER);
                if ($stmt->execute()->fetchArray(SQLITE3_ASSOC)) throw new RuntimeException(t('err_media_edit_conflict'));
            }
        }
        if ($siteAfter !== $siteBefore && loadSettings() !== $siteBefore) throw new RuntimeException(t('err_media_edit_conflict'));
        if (!hash_equals($sourceHash, hash_file('sha256', $source))) throw new RuntimeException(t('err_media_edit_conflict'));
        foreach ($changes as $change) if (loadData($change['dir'], $change['id']) !== $change['before']) throw new RuntimeException(t('err_media_edit_conflict'));
        $handle = @fopen($target, 'xb');
        if (!$handle) throw new RuntimeException(sprintf(t('err_rename_target_exists'), $targetName));
        $createdTarget = true;
        $bytes = file_get_contents($stagedOutput);
        $ok = $bytes !== false && fwrite($handle, $bytes) === strlen($bytes);
        fclose($handle);
        if (!$ok) throw new RuntimeException(t('err_save_failed'));
        foreach ($changes as $change) {
            if (function_exists('createRevision') && $change['dir'] === POSTS_DIR) createRevision($change['id'], $_SESSION['admin_username'] ?? 'admin');
            if (!saveData($change['dir'], $change['id'], $change['after'])) throw new RuntimeException(t('err_save_failed'));
            $written[] = $change;
        }
        if ($siteAfter !== $siteBefore) {
            if ($db) {
                $stmt = $db->prepare('INSERT OR REPLACE INTO settings(key,value) VALUES(:key,:value)');
                $stmt->bindValue(':key', 'ogp_image', SQLITE3_TEXT);
                $stmt->bindValue(':value', json_encode($siteAfter['ogp_image'], JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
                if (!$stmt->execute()) throw new RuntimeException(t('err_save_failed'));
            } elseif (!saveSettings($siteAfter)) throw new RuntimeException(t('err_save_failed'));
            $settingsWritten = true;
        }
        if ($transaction && !$db->exec('COMMIT')) throw new RuntimeException(t('err_save_failed'));
        $transaction = false;
        if ($settingsWritten) $GLOBALS['mikanbox_settings'] = $siteAfter;
        // References and the replacement are committed before withdrawing the old image.
        @unlink($source);
        mikanBoxAuditMedia('media_changed', $targetName, $sourceHash, $filename);
        return ['filename'=>$targetName,'updated'=>count($changes)];
    } catch (Throwable $error) {
        if ($transaction) $db->exec('ROLLBACK');
        elseif (!$db) foreach (array_reverse($written) as $change) saveData($change['dir'], $change['id'], $change['before']);
        if (!$db && $settingsWritten) saveSettings($siteBefore);
        if ($createdTarget) @unlink($target);
        throw $error;
    } finally {
        @unlink($stage);
        if ($stagedOutput !== $stage) @unlink($stagedOutput);
    }
}

/**
 * Reset the per-page image state. Called once per rendered page so that the
 * "first image" rule below is scoped to the page, not to the whole build.
 */
function mediaResetImageFlow() {
    $GLOBALS['mikanbox_img_large_seen'] = false;
}

/**
 * Resolve an image URL used in page content to a readable local media file,
 * or null when it is remote, missing, or a format with no pixel dimensions.
 */
function mediaLocalPathForUrl($url) {
    if (preg_match('#^(?:https?:)?//#i', $url)) {
        $url = mikanBoxMediaRelativeUrl($url);
        if ($url === null) return null;
        if (!mediaValidFilename((string)parse_url($url, PHP_URL_PATH))) return null;
    }
    $name = basename((string)parse_url($url, PHP_URL_PATH));
    if ($name === '' || strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'svg') return null;
    $path = MEDIA_DIR . '/' . $name;
    return file_exists($path) ? $path : null;
}

/**
 * Extra <img> attributes for a media URL.
 *
 * width/height are the intrinsic pixel size: the browser can then reserve the
 * right box before the bytes arrive, which removes the layout shift as images
 * pop in.
 *
 * The loading hint is deliberately not uniform. Lazy-loading the first large
 * image would delay the one most likely to be the LCP element, since lazy
 * images are skipped by the preload scanner - so the first one is fetched
 * eagerly and only later ones are deferred. Small images (logos, icons,
 * dividers) get no hint at all: deferring a few KB saves nothing and only adds
 * a render delay.
 */
// ==========================================
// Markdown links and images: URLs end up in attributes
// ==========================================
// A URL is decoded first (so "&#106;avascript:" is seen for what it is), checked, and only then
// encoded for the attribute. Encoding it as written would leave entities for the browser to
// decode after the check, and a quote in it would end the attribute.

function mikanBoxDecodeAttribute($value) {
    return html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function mikanBoxEncodeAttribute($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * The URL of a Markdown link, decoded. A scheme other than http, https, mailto or tel
 * (javascript:, data:, vbscript:, ...) becomes "#". Relative URLs, page IDs, anchors and
 * protocol-relative URLs pass. Browsers ignore tabs, line breaks and leading control
 * characters inside a scheme, so "java\tscript:" is checked as "javascript:".
 */
function mikanBoxMarkdownLinkUrl($raw) {
    $url = mikanBoxDecodeAttribute($raw);
    $probe = ltrim(str_replace(["\t", "\n", "\r", "\0"], '', $url), "\x00..\x20");
    if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $probe, $scheme)
        && !in_array(strtolower($scheme[1]), ['http', 'https', 'mailto', 'tel'], true)) {
        return '#';
    }
    return $url;
}

function mediaImgAttrs($url) {
    $path = mediaLocalPathForUrl($url);
    if ($path === null) return '';
    $info = @getimagesize($path);
    if (!$info) return '';

    $w = (int)$info[0];
    $h = (int)$info[1];
    if ($w < 1 || $h < 1) return '';

    $attrs = ' width="' . $w . '" height="' . $h . '"';
    if ($w < 200 && $h < 200) return $attrs;

    if (empty($GLOBALS['mikanbox_img_large_seen'])) {
        $GLOBALS['mikanbox_img_large_seen'] = true;
        $attrs .= ' fetchpriority="high"';
    } else {
        $attrs .= ' loading="lazy" decoding="async"';
    }
    return $attrs;
}

// ==========================================
// ログイン・パスワードリセットのブルートフォース対策
// （試行回数制限。data/login_attempts.json にIP単位で記録、flockで排他制御）
// ==========================================
const LOGIN_MAX_ATTEMPTS       = 10;   // この回数失敗するとロック
const LOGIN_LOCKOUT_SECONDS    = 900;  // ロック時間（15分）
const LOGIN_ATTEMPT_WINDOW_SEC = 1800; // この時間失敗がなければカウントをリセット（30分）
const LOGIN_ATTEMPTS_MAX_ENTRIES = 2000; // 記録の上限（古いものから消す）

function loginAttemptsFilePath() {
    return DATA_DIR . '/login_attempts.json';
}

function readLoginAttempts() {
    $file = loginAttemptsFilePath();
    if (!file_exists($file)) return [];
    $fp = @fopen($file, 'r');
    if (!$fp) return [];
    flock($fp, LOCK_SH);
    $data = json_decode(stream_get_contents($fp), true) ?: [];
    flock($fp, LOCK_UN);
    fclose($fp);
    return is_array($data) ? $data : [];
}

/**
 * Read, change and write the attempt records under one exclusive lock, so that parallel requests
 * can neither slip past the check nor overwrite each other's counts. Old entries are dropped and
 * the file is capped, so many addresses cannot make it grow without bound.
 */
function mikanBoxLoginAttemptsUpdate(callable $change) {
    $fp = @fopen(loginAttemptsFilePath(), 'c+');
    if (!$fp) return null;
    try {
        if (!flock($fp, LOCK_EX)) return null;
        $data = json_decode(stream_get_contents($fp), true);
        if (!is_array($data)) $data = [];
        $result = $change($data);
        $now = time();
        foreach ($data as $key => $entry) {
            $locked = (int)($entry['locked_at'] ?? 0);
            $first = (int)($entry['first_at'] ?? 0);
            if (!is_array($entry) || ($locked && $now > $locked + LOGIN_LOCKOUT_SECONDS) || (!$locked && $now - $first > LOGIN_ATTEMPT_WINDOW_SEC)) unset($data[$key]);
        }
        if (count($data) > LOGIN_ATTEMPTS_MAX_ENTRIES) {
            uasort($data, fn($a, $b) => max((int)($b['locked_at'] ?? 0), (int)($b['first_at'] ?? 0)) <=> max((int)($a['locked_at'] ?? 0), (int)($a['first_at'] ?? 0)));
            $data = array_slice($data, 0, LOGIN_ATTEMPTS_MAX_ENTRIES, true);
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data, JSON_PRETTY_PRINT));
        fflush($fp);
        return $result;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

/** Records are kept under a hash of the identifier, never the raw address. */
function mikanBoxLoginAttemptKey($identifier): string {
    return substr(hash('sha256', (string)$identifier), 0, 32);
}

/** Seconds left while the identifier is locked, otherwise 0 (reads only; used to show the message early). */
function checkLoginRateLimit($identifier) {
    $entry = readLoginAttempts()[mikanBoxLoginAttemptKey($identifier)] ?? null;
    if (is_array($entry) && !empty($entry['locked_at'])) {
        $remain = ((int)$entry['locked_at'] + LOGIN_LOCKOUT_SECONDS) - time();
        if ($remain > 0) return $remain;
    }
    return 0;
}

/**
 * Call right before a password, setup token or code is checked: under one exclusive lock it
 * returns the seconds left when locked, otherwise counts this attempt and returns 0. Counting
 * before the check means parallel requests cannot run more than LOGIN_MAX_ATTEMPTS checks; the
 * attempt that reaches the limit still runs and starts the lock. A success calls clearLoginAttempts().
 * $identifier は用途ごとに分ける（例: IP + "|login" / IP + "|device"）。
 */
function mikanBoxLoginAttemptStart($identifier): int {
    $key = mikanBoxLoginAttemptKey($identifier);
    $remain = mikanBoxLoginAttemptsUpdate(function (array &$data) use ($key) {
        $now = time();
        $entry = $data[$key] ?? null;
        if (is_array($entry) && !empty($entry['locked_at'])) {
            $left = ((int)$entry['locked_at'] + LOGIN_LOCKOUT_SECONDS) - $now;
            if ($left > 0) return $left;
            $entry = null;
        }
        if (!is_array($entry) || $now - (int)($entry['first_at'] ?? 0) > LOGIN_ATTEMPT_WINDOW_SEC) $entry = ['count' => 0, 'first_at' => $now, 'locked_at' => 0];
        $entry['count'] = (int)$entry['count'] + 1;
        if ($entry['count'] >= LOGIN_MAX_ATTEMPTS) $entry['locked_at'] = $now;
        $data[$key] = $entry;
        return 0;
    });
    return is_int($remain) ? $remain : 0;
}

/** A failed attempt (already counted by mikanBoxLoginAttemptStart) is recorded in the activity log. */
function recordLoginFailure($identifier) {
    mikanBoxAudit("login_failed");
}

/** ログイン・登録の成功時に呼び、その識別子の試行回数を消す。 */
function clearLoginAttempts($identifier) {
    $key = mikanBoxLoginAttemptKey($identifier);
    if (!is_file(loginAttemptsFilePath())) return;
    mikanBoxLoginAttemptsUpdate(function (array &$data) use ($key) { unset($data[$key]); return true; });
}

/** The address attempts are counted by: IPv4 as is, IPv6 by its /64 network (one host usually holds a whole /64). */
function getClientIp() {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        return inet_ntop(substr(inet_pton($ip), 0, 8) . str_repeat("\0", 8)) . '/64';
    }
    return $ip !== '' ? $ip : 'unknown';
}
