<?php
declare(strict_types=1);
// 7.6.0: the renderer of comments and messages (website/lib/richtext.php), BBCode and Markdown, without a database.
// Nothing a text holds runs or leaves its frame: only the renderer's own tags and attributes, links only to http(s)
// and the site's own profiles, crossed tags never close or wrap the page around a text (checked with the HTML5 parser
// of PHP 8.4 when there is one, on a fixed corpus and a seeded fuzz of both formats). Then the rules: links, links of a
// new account as words, code, quotes, tables, the words of both languages, mentions, the limits of a text, excerpts,
// and the time of a long text and of hostile ones.
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';

function cfg(string $key, $fallback = null) { return $key === 'public_base_url' ? 'https://stats.example.org' : $fallback; }
class CommunityRefusal extends RuntimeException
{
    public function __construct(public int $status, string $message, public int $retry = 0) { parent::__construct($message); }
}
function community_set(string $key)
{
    return ['rt_formats' => 'both', 'rt_default' => 'bbcode', 'cmt_max' => 1000, 'cmt_lines' => 20, 'cmt_links' => 3, 'pm_max' => 4000, 'pm_links' => 10][$key] ?? null;
}
// the members of the mentions: 5 is Alice, 9 a deleted account; the name Twin belongs to two members
function people_card(int $id): array { return ['name' => $id === 5 ? 'Alice' : 'Name' . $id, 'gone' => $id === 9]; }
function rows(string $sql, array $args = []): array { return ['Alice' => [['id' => 5]], 'Twin' => [['id' => 1], ['id' => 2]]][$args[0] ?? ''] ?? []; }
require __DIR__ . '/../../website/lib/richtext.php';

$names = static fn(array $ids): array => array_combine($ids, array_map(static fn(int $i): array =>
    ['name' => $i === 6 ? '<b>x</b>' : 'Player' . $i, 'href' => '/index.php?p=player&id=' . $i, 'gone' => $i === 9], $ids));
$html = static fn(string $text, string $format, bool $plain = false): string => rt_html($text, $format, $plain, $names);

// ---- only the renderer's own tags and attributes, every tag written strictly
const ALLOWED_TAGS = ['div', 'p', 'br', 'strong', 'em', 'u', 's', 'sub', 'sup', 'span', 'mark', 'blockquote', 'cite', 'details', 'summary',
    'ul', 'ol', 'li', 'table', 'tr', 'th', 'td', 'a', 'code', 'pre', 'hr', 'h4', 'h5', 'h6', 'kbd'];
const ALLOWED_ATTRS = ['class', 'href', 'rel', 'target', 'data-external', 'data-member', 'dir', 'start'];
function safe_html(string $out, string $what): void
{
    check(!preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $out), $what . ': a control character in the HTML');
    if (!preg_match_all('/<[^>]*>?/', $out, $m)) return;
    foreach ($m[0] as $tag) {
        check((bool) preg_match('/^<\/?([a-z][a-z0-9]*)((?:\s[a-z-]+="[^"<>]*")*)>$/D', $tag, $t), $what . ': not a strict tag: ' . $tag);
        check(in_array($t[1], ALLOWED_TAGS, true), $what . ': tag ' . $t[1]);
        preg_match_all('/\s([a-z-]+)="([^"]*)"/', $t[2], $a, PREG_SET_ORDER);
        foreach ($a as [, $name, $value]) {
            check(in_array($name, ALLOWED_ATTRS, true), $what . ': attribute ' . $name);
            if ($name === 'href') {
                $url = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                check((bool) preg_match('~^(https?://[^\s/@]+(?:[/?#]|$)|/index\.php\?)~i', $url), $what . ': href ' . $value);
            }
        }
    }
}
$hostile = [
    '<script>alert(1)</script>', '<img src=x onerror=alert(1)>', '"><svg onload=alert(1)>', "'><a href=javascript:alert(1)>x</a>",
    '[url=javascript:alert(1)]x[/url]', '[url]javascript:alert(1)[/url]', '[url=JaVaScRiPt:alert(1)]x[/url]', '[url=data:text/html;base64,PHNjcmlwdD4=]x[/url]',
    '[url=https://a.com" onmouseover="alert(1)]x[/url]', '[url=https://a.com"onmouseover="alert(1)]x[/url]', '[url=https://a.com&quot; onclick=&quot;x]x[/url]',
    '[url= https://a.com]x[/url]', '[url=https://a.com/ x]x[/url]', '[url=https://user:pw@evil.com]x[/url]', '[url=//evil.com]x[/url]',
    "[url=https://exa\u{202E}mple.com]x[/url]", '[url]&#106;avascript:alert(1)[/url]', 'https://google.com@evil.com/',
    '[x](javascript:alert(1))', '[x](JAVASCRIPT:alert(1))', '[x](<javascript:alert(1)>)', '<javascript:alert(1)>', '[x](data:text/html,<script>)',
    '[x](https://a.com "t" onclick="x")', '![x](https://a.com/i.png)', '[img]https://a.com/i.png[/img]', '[img]javascript:alert(1)[/img]',
    '[color=red;background:url(javascript:alert(1))]x[/color]', '[color=expression(alert(1))]x[/color]', '[size=99999]x[/size]',
    '[font=Arial;}body{display:none]x[/font]', '[quote=Bob" onclick="x]hi[/quote]', '[spoiler=<img src=x onerror=alert(1)>]x[/spoiler]',
    '<kbd onclick=x>y</kbd>', '<mark style="x">m</mark>', '<a href="javascript:x">x</a>', '&lt;script&gt;', "a\x050\x05b\x04" . "1\x04c\x02d",
    '@#m6 @#m9 @#m5', '[url=https://a.com]@#m5[/url]', '`<b>` [code]<script>[/code]', "```\n</code></pre><script>x</script>\n```",
    // a block rebuilt from its parts must not drop the </a> of a link it cuts: an <a> left open would put its address in
    // reach of the bare-address rule, a link inside the href, and the rest of the address read as attributes
    '[url=https://a.com/x/onmouseover=alert(1)//]a[table][tr][/url][td]b[/td][/tr][/table]',
    '[url=https://a.com/x/style=position:fixed;inset:0//]a[table][tr][/url][td]b[/td][/tr][/table]',
    '[url=https://a.com/x/onfocus=alert(1)/autofocus//]a[list][*][/url]b[/list]',
    '[url]https://c.com/z/onfocus=alert(2)//https://e.com/v/onmouseover=alert(4)// [/code][tr][/list][/code][list][/center][/th][tr][i][/url][/code][/list][/i][code]',
];
foreach ($hostile as $text) {
    foreach (['bbcode', 'markdown'] as $f) {
        $out = $html($text, $f);
        safe_html($out, $f . ' ' . json_encode($text, JSON_UNESCAPED_UNICODE));
        check(stripos($out, 'javascript') === false || !preg_match('/href="[^"]*javascript/i', $out), 'no script address: ' . $text);
        check(!preg_match('/<(script|img|svg|iframe|object|embed|style|form|input)\b/i', $out), 'no foreign element: ' . $text);
    }
}
$out = $html('@#m6', 'bbcode');
check(str_contains($out, '@&lt;b&gt;x&lt;/b&gt;') && !str_contains($out, '<b>'), 'a mention shows its name as words');
check(str_contains($html("a\x050\x05b", 'bbcode'), 'a0b'), 'the renderer\'s own markers cannot be written');

// ---- crossed tags never leave their frame: the HTML5 parser builds exactly the tree written
$frame = static function (string $body): ?string {
    if (!class_exists('Dom\HTMLDocument')) {
        // without the HTML5 parser (PHP before 8.4): at least every closing tag closes the last open one
        $stack = [];
        preg_match_all('/<(\/?)([a-z][a-z0-9]*)\b[^>]*>/', $body, $m, PREG_SET_ORDER);
        foreach ($m as [, $close, $name]) {
            if (in_array($name, ['br', 'hr'], true)) continue;
            if ($close === '') $stack[] = $name;
            elseif (array_pop($stack) !== $name) return 'crossed </' . $name . '>';
        }
        return $stack ? 'left open: ' . implode(' ', $stack) : null;
    }
    $page = '<!DOCTYPE html><html><body><main id="main"><ul id="thread"><li id="cmt"><div id="cbody">' . $body
        . '</div><div id="acts">acts</div></li><li id="next">next</li></ul><footer id="foot">foot</footer></main></body></html>';
    $doc = Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR);
    $acts = $doc->getElementById('acts');
    if (!$acts || $acts->parentNode->getAttribute('id') !== 'cmt') return 'the parts after the text left the comment';
    if ($acts->firstElementChild !== null) return 'the page after the text is wrapped';
    if ($doc->getElementById('next')?->parentNode->getAttribute('id') !== 'thread') return 'the next comment left the thread';
    if ($doc->getElementById('foot')?->parentNode->getAttribute('id') !== 'main') return 'the foot moved';
    preg_match_all('/<([a-z][a-z0-9]*)\b/', $body, $m);
    $built = [];
    $walk = static function ($node) use (&$walk, &$built): void {
        foreach ($node->childNodes as $c) {
            if (!$c instanceof Dom\Element) continue;
            if (strtolower($c->localName) !== 'tbody') $built[] = strtolower($c->localName);
            $walk($c);
        }
    };
    $walk($doc->getElementById('cbody'));
    return $m[1] === $built ? null : 'the parser built another tree';
};
$crossed = [
    ['bbcode', '[quote]a[center]b[/quote]c[/center]'], ['bbcode', '[quote][list][*]a[/quote][*]b[/list]'],
    ['bbcode', '[list][*]a[quote][*]b[/list][/quote]'], ['bbcode', '[table][tr][td]a[quote]b[/td][/tr][/table]c[/quote]'],
    ['bbcode', '[b]a[center]b[/b]c[/center]'], ['bbcode', '[b]unclosed [i]tags and [/b] stray [/i] [/quote]'],
    ['bbcode', '[spoiler=x]a[quote]b[/spoiler]c[/quote][/spoiler]'], ['bbcode', '[url=https://a.com]x[quote]y[/url]z[/quote]'],
    ['bbcode', '[url=https://evil.example]x[table][tr][td]y[/url]z[/td][/tr][/table]'], ['bbcode', "[color=red]a\n\nb[/color]"],
    ['bbcode', '[url=https://a.com]@#m5 [url=https://b.com]in[/url] link[/url]'], ['markdown', "> a **b\n\nc** d"],
    ['markdown', "||a **b|| c**"], ['markdown', "[x](https://evil.example) **a\n\n| A |\n|---|\n| b** |"],
    ['bbcode', str_repeat('[table][center][tr][td]x[/td][/tr][/table][/center]', 19) . '[size=5][color=red]out[/color][/size]'],
    ['bbcode', '[url=https://a.com]a[table][tr][/url][td]b[/td][/tr][/table]'], ['bbcode', '[table]words[tr][td]x[/td][/tr][/table]'],
];
foreach ($crossed as [$f, $text]) {
    $why = $frame('<div class="rt-body">' . $html($text, $f) . '</div>');
    check($why === null, $f . ' ' . json_encode($text) . ': ' . $why);
}
// a table with anything but rows and cells in it (a tag another rule opened there, or words) is no table: its text
// stays, the tags of the other rules stay whole
$t = $html('[table][center][tr][td]x[/td][/tr][/table][/center]', 'bbcode');
check(!str_contains($t, '<table') && substr_count($t, '<div') === substr_count($t, '</div>'), 'a table around the start of a centred block stays text: ' . $t);
$t = $html('[table]words[tr][td]x[/td][/tr][/table]', 'bbcode');
check(!str_contains($t, '<table') && str_contains($t, 'words'), 'the words of a table outside its rows stay: ' . $t);
$t = $html("[table]\n[tr]\n[th]A[/th] [th]B[/th]\n[/tr]\n[tr][/tr]\n[tr][td]1[/td][td]2[/td][/tr]\n[/table]", 'bbcode');
check(str_contains($t, '<table class="rt-table"><tr><th>A</th><th>B</th></tr><tr><td>1</td><td>2</td></tr></table>'), 'a table with blank space between rows and cells: ' . $t);
// an address with a host of other characters is no link
check(!str_contains($html('[url=https://a.com"onmouseover=x]y[/url] https://b.com<x>/', 'bbcode'), 'href="https://a.com&quot;'), 'a host with a quote is no link');
$tokens = ['[b]', '[/b]', '[i]', '[/i]', '[quote]', '[/quote]', '[quote=Bob]', '[center]', '[/center]', '[list]', '[list=1]', '[*]', '[/list]',
    '[table]', '[tr]', '[td]', '[th]', '[/td]', '[/th]', '[/tr]', '[/table]', '[url=https://a.com/x]', '[url]https://b.org[/url]', '[/url]', '[spoiler]',
    '[spoiler=T]', '[/spoiler]', '[color=red]', '[/color]', '[size=5]', '[/size]', '[code]', '[/code]', '[hr]', '[sub]', '[/sub]', '[s]', '[/s]',
    '**', '*', '__', '~~', '==', '||', '`', '```', '> ', '>! ', '- ', '1. ', '| ', '|---|', '# ', '[link](https://c.net)', '<https://d.io>',
    '@#m7', ':fire:', 'https://e.com/a_b', 'word ', 'słowo ', "\n", "\n\n", '[!NOTE]', '- [x] ', '\\*', '&', '<b>', '"',
    '[url=https://f.com/y/onmouseover=alert(1)//]', 'https://g.com/v/onfocus=alert(2)// '];
mt_srand(7600);
for ($i = 0; $i < 1500; $i++) {
    $text = '';
    for ($j = mt_rand(3, 40); $j > 0; $j--) $text .= $tokens[mt_rand(0, count($tokens) - 1)];
    foreach (['bbcode', 'markdown'] as $f) {
        $out = $html($text, $f);
        safe_html($out, 'fuzz ' . $f . ' ' . json_encode($text, JSON_UNESCAPED_UNICODE));
        $why = $frame('<div class="rt-body">' . $out . '</div>');
        check($why === null, 'fuzz ' . $f . ' ' . json_encode($text, JSON_UNESCAPED_UNICODE) . ': ' . $why);
    }
}

// ---- the rules
check($html('[b]bold[/b] [i]it[/i] [s]s[/s] H[sub]2[/sub]O', 'bbcode') === '<p><strong>bold</strong> <em>it</em> <s>s</s> H<sub>2</sub>O</p>', 'BBCode styles');
check($html('**bold** *it* ~~s~~ ==m==', 'markdown') === '<p><strong>bold</strong> <em>it</em> <s>s</s> <mark class="rt-mark rt-mark-yellow">m</mark></p>', 'Markdown styles');
$out = $html('see https://example.com/path_(x)_y.', 'bbcode');
check(str_contains($out, 'href="https://example.com/path_(x)_y"') && str_contains($out, '</a>.</p>') && str_contains($out, 'data-external="1"'), 'a bare address: ' . $out);
$out = $html('see https://example.com/a*b*c and https://example.com/~user/x', 'markdown');
check(str_contains($out, 'href="https://example.com/a*b*c"') && str_contains($out, 'href="https://example.com/~user/x"') && !str_contains($out, '<em>'), 'stars and tildes in addresses: ' . $out);
check(!str_contains($html('https://stats.example.org/index.php?p=maps', 'bbcode'), 'data-external'), 'a link to the site itself opens without the question');
$out = $html('[url=https://example.com]words[/url] https://example.org', 'bbcode', true);
check(!str_contains($out, '<a ') && str_contains($out, 'words') && str_contains($out, 'https://example.org'), 'a new account\'s links are words: ' . $out);
check($html('`<b>` and [code]x[/code]', 'markdown') === '<p><code class="rt-inline">&lt;b&gt;</code> and [code]x[/code]</p>', 'Markdown code');
check(str_contains($html('[code][b]x[/b][/code]', 'bbcode'), '<code class="rt-inline">[b]x[/b]</code>'), 'BBCode code keeps its words');
check($html('[quote=Bob]a[quote]b[/quote][/quote]', 'bbcode')
    === '<blockquote class="rt-quote"><cite class="rt-cite">Bob</cite>a<blockquote class="rt-quote">b</blockquote></blockquote>', 'a quote in a quote');
$table = '<div class="rt-table-wrap"><table class="rt-table"><tr><th>A</th><th>B</th></tr><tr><td>1</td><td>2</td></tr></table></div>';
check($html("| A | B |\n|---|---|\n| 1 | 2 |", 'markdown') === $table, 'a Markdown table');
check($html('[table][tr][th]A[/th][th]B[/th][/tr][tr][td]1[/td][td]2[/td][/tr][/table]', 'bbcode') === $table, 'a BBCode table');
check(str_contains($html("[list]\n[*] one\n[*] two\n[/list]", 'bbcode'), '<ul class="rt-list"><li>one</li><li>two</li></ul>'), 'a list');
$callouts = "> [!NOTE]\n> x\n\n> [!TIP]\n> y";
check(str_contains($html($callouts, 'markdown'), '<div class="rt-callout-k">Note</div>') && str_contains($html($callouts, 'markdown'), '>Tip</div>'), 'English words');
$GLOBALS['ZS_LANG'] = 'pl';
check(str_contains($html($callouts, 'markdown'), '<div class="rt-callout-k">Uwaga</div>') && str_contains($html($callouts, 'markdown'), '>Wskazówka</div>'), 'Polish words');
check(str_contains(rt_excerpt('[spoiler]x[/spoiler]', 'bbcode'), 'Spoiler'), 'Polish excerpt');
$GLOBALS['ZS_LANG'] = 'en';
check(rt_excerpt('[b]Hello[/b] [spoiler]secret[/spoiler] world', 'bbcode') === 'Hello [Spoiler] world', 'an excerpt hides a spoiler');

// ---- mentions: saved canonical, at most five, never in code, never a deleted account or an unclear name
check(rt_mentions_canonical('@"Ala"#m5 hi @Alice', 'markdown') === '@#m5 hi @#m5', 'a mention of the editor and a unique name');
check(rt_mentions_canonical('@"X"#m9 and @Twin and `@Alice`', 'markdown') === '@X and @Twin and `@Alice`', 'a deleted account, an unclear name, code');
check(rt_mentions_canonical('@#m1 @#m2 @#m3 @#m4 @#m5 @#m6 @#m7', 'bbcode') === '@#m1 @#m2 @#m3 @#m4 @#m5 @Name6 @Name7', 'five mentions at most');
check(rt_mention_ids('@#m1 `@#m2` @#m3 @#m4 @#m5 @#m6 @#m7 @#m8', 'markdown') === [1, 3, 4, 5, 6], 'the members to tell');
$out = $html('@#m5 [url=https://a.com]@#m5[/url] @#m9', 'bbcode');
check(str_contains($out, '<a class="rt-mention" href="/index.php?p=player&amp;id=5" data-member="5">@Player5</a>')
    && str_contains($out, '<span class="rt-mention" data-member="5">@Player5</span>') && str_contains($out, 'rt-mention-gone'), 'drawn mentions: ' . $out);

// ---- the limits, counted on the source; the links on the HTML (every way of writing one)
check(rt_problem('', 'bbcode', 'comment') !== null, 'an empty text');
check(rt_problem(str_repeat('a', 1000), 'bbcode', 'comment') === null && rt_problem(str_repeat('a', 1001), 'bbcode', 'comment') !== null, 'the length of a comment');
check(rt_problem(rtrim(str_repeat("a\n", 20)), 'bbcode', 'comment') === null && rt_problem(rtrim(str_repeat("a\n", 21)), 'bbcode', 'comment') !== null, 'the lines of a comment');
check(rt_problem('https://a.com [url=https://b.com]b[/url] [c](https://c.com)', 'markdown', 'comment') === null, 'three links');
check(rt_problem('https://a.com [url=https://b.com]b[/url] https://d.com https://e.com', 'bbcode', 'comment') !== null, 'four links');
check(rt_problem(str_repeat('a', 4000), 'bbcode', 'pm') === null && rt_problem(str_repeat('a', 4001), 'bbcode', 'pm') !== null, 'the length of a message');
check(rt_problem(rtrim(str_repeat("a\n", 60)), 'bbcode', 'pm') === null, 'a message has no limit of lines');

// ---- time: a long ordinary text, and hostile ones of 100 KB
$long = '';
for ($i = 0; strlen($long) < 20000; $i++) {
    $long .= "**Run $i** on [i]map_$i" . "[/i]: see https://example.com/run/$i and `!s` @#m5 :fire:\n- one\n- two\n\n";
}
$long = mb_substr($long, 0, 20000);
$best = INF;
for ($i = 0; $i < 3; $i++) {
    $t = microtime(true);
    rt_html($long, 'markdown', false, $names);
    rt_html($long, 'bbcode', false, $names);
    $best = min($best, (microtime(true) - $t) / 2);
}
check($best < 0.1, sprintf('20 000 characters in %.3f s', $best));
foreach (['[b]', '[quote=', '**a', '```', '[url=https://a.com/', 'https://a.com/ ', '> ', "- x\n", '||', '[list][*]', '[table][tr][td]', '*_~=|'] as $piece) {
    $evil = str_repeat($piece, intdiv(100000, strlen($piece)));
    foreach (['bbcode', 'markdown'] as $f) {
        $t = microtime(true);
        rt_html($evil, $f, false, $names);
        check(microtime(true) - $t < 2.0, sprintf('100 KB of %s (%s) in %.2f s', json_encode($piece), $f, microtime(true) - $t));
    }
}

// ---- 7.24.0: what a player types reads as it was meant
foreach ([
    ['```gg```', '<pre class="rt-code"><code>gg</code></pre>'],
    ["```js\nlet a;\n```", '<pre class="rt-code"><code>let a;</code></pre>'],
    ['\\`foo\\`', '<p>`foo`</p>'],
    ["2. two\n3. three", '<ol class="rt-list rt-list-num" start="2"><li>two</li><li>three</li></ol>'],
] as [$typed, $want]) same($want, $html($typed, 'markdown'), 'markdown: ' . json_encode($typed));
same('<p><span class="rt-c-red">one</span></p><p><span class="rt-c-red">two</span></p>', $html("[color=red]one\n\ntwo[/color]", 'bbcode'), 'a colour goes on after a blank line');
foreach (['markdown', 'bbcode'] as $f) {
    check(str_contains($html('see https://en.wikipedia.org/wiki/Soldat_(game) there', $f), 'href="https://en.wikipedia.org/wiki/Soldat_(game)"'), $f . ': the brackets of an address belong to it');
    check(str_contains($html('(https://a.com/x)', $f), 'href="https://a.com/x"'), $f . ': the bracket around an address does not');
}
echo "Rich text OK\n";
