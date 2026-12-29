<?php
declare(strict_types=1);

// what people write in comments and messages, BBCode or Markdown, made into HTML (no pictures, attachments
// or players of videos). The whole security of it is one rule: the text is escaped first and only fixed tags are made of it. Every
// tag a rule makes is held aside as a token at once, so no later rule can see inside it (an address in a link cannot
// get an <em> from its underscores), and the tokens are made of control characters the cleaning removed from the
// text, so nobody can write one. Links only http and https; colours, sizes and fonts only classes (the CSP of the
// site allows no style attribute).

const RT_HOLD = "\x05";
const RT_MENTION = "\x04";
const RT_PARA = "\x02";
const RT_MENTIONS_MAX = 5;
const RT_SPOILERS_MAX = 100;
const RT_NEST = 6;
const RT_BYTES = ['comment' => 60000, 'pm' => 80000];
// a Markdown table has at most RT_TABLE_COLS columns, and all the tables of one text at most
// RT_TABLE_CELLS cells (every row is made as wide as the table): a table past them stays as its text. Without them a
// short text of one wide row of dashes and many empty rows made millions of cells.
const RT_TABLE_COLS = 50;
const RT_TABLE_CELLS = 5000;
const RT_COLORS = ['red', 'orange', 'yellow', 'green', 'teal', 'blue', 'purple', 'pink', 'brown', 'gray'];

final class RtDoc
{
    /** @var string[] */
    public array $held = [];
    /** @var array<int,true> the held tags that are blocks: the line breaks next to them go */
    public array $block = [];
    /** @var array<int,true> */
    public array $mentions = [];
    public int $spoilers = 0;
    /** the cells of the tables made so far (RT_TABLE_CELLS) */
    public int $cells = 0;

    public function __construct(public bool $plainLinks = false)
    {
    }

    public function hold(string $html, bool $block = false): string
    {
        $n = count($this->held);
        $this->held[] = $html;
        if ($block) $this->block[$n] = true;
        return RT_HOLD . $n . RT_HOLD;
    }
}

// ---------------- formats ----------------

// The formats the admin allows for new texts; a stored text keeps its own format
function rt_formats(): array
{
    $f = (string) community_set('rt_formats');
    return $f === 'bbcode' ? ['bbcode'] : ($f === 'markdown' ? ['markdown'] : ['bbcode', 'markdown']);
}

function rt_default_format(): string
{
    $allowed = rt_formats();
    $d = (string) community_set('rt_default');
    return in_array($d, $allowed, true) ? $d : $allowed[0];
}

// The format a form sends: one of the allowed ones, else the default
function rt_format_in(string $v): string
{
    return in_array($v, rt_formats(), true) ? $v : rt_default_format();
}

// A format read from the database: anything unknown is BBCode
function rt_format(?string $f): string
{
    return $f === 'markdown' ? 'markdown' : 'bbcode';
}

// ---------------- cleaning ----------------

// What is kept of a text: valid UTF-8, LF line ends, no control characters but the tab and the line end, none of the
// invisible characters that turn the direction of the text or hide in a word (U+200B, U+200E/F, U+202A-202E,
// U+2060, U+2066-2069, U+FEFF). The joiners U+200C/U+200D stay: emoji sequences and some scripts need them.
function rt_clean(string $text): string
{
    $text = mb_scrub($text, 'UTF-8');
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\x8B\x8E\x8F\xAA-\xAE]|\xE2\x81[\xA0\xA6-\xA9]|\xEF\xBB\xBF/', '', $text) ?? '';
    $text = preg_replace('/^(?:[ \t]*\n)+/', '', $text) ?? $text;
    return rtrim($text);
}

// The body of a form, read as it came (post_str trims and cuts): too many bytes is a refusal, not a shorter text
function rt_read_body(string $place): string
{
    $raw = $_POST['body'] ?? '';
    if (!is_string($raw)) return '';
    if (strlen($raw) > RT_BYTES[$place] + 4096) throw new CommunityRefusal(413, t('rt_too_big'));
    return rt_clean($raw);
}

// ---------------- render ----------------

// The HTML of a text in its container; '' for an empty one. $plainLinks: the links are drawn as their words (a new
// account's text).
function rt_render(string $text, string $format, bool $plainLinks = false): string
{
    $html = rt_html($text, $format, $plainLinks);
    return $html === '' ? '' : '<div class="rt-body" dir="auto">' . $html . '</div>';
}

// $names: who the mentions are (the tests give their own)
function rt_html(string $text, string $format, bool $plainLinks = false, ?callable $names = null): string
{
    $text = rt_clean($text);
    if (trim($text) === '') return '';
    $format = rt_format($format);
    $d = new RtDoc($plainLinks);
    // everything escaped before a single rule runs: this line is the security of the whole renderer
    $s = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    // 1. code: what is inside is the author's own, never markup
    $s = rt_code_out($d, $s, $format);
    // 2. Markdown's backslash: the next character is only itself
    if ($format === 'markdown') {
        $s = preg_replace_callback('/\\\\(&(?:gt|lt|amp|quot|#039);|[\\\\`*_{}\[\]()#+\-.!~^|=:@])/', static fn(array $m): string => $d->hold($m[1]), $s) ?? $s;
    }
    // 3. mentions (@#m<id>; the names come at the end, the current ones)
    $s = preg_replace_callback('/(?<![\w@#])@#m([1-9][0-9]{0,9})(?![0-9])/', static function (array $m) use ($d): string {
        $id = (int) $m[1];
        if (!isset($d->mentions[$id]) && count($d->mentions) >= RT_MENTIONS_MAX) return $m[0];
        $d->mentions[$id] = true;
        return RT_MENTION . $id . RT_MENTION;
    }, $s) ?? $s;
    // 4. links, before any rule that could change an address; then the bare addresses
    $s = rt_links_out($d, $s, $format);
    // 5. emoji shortcodes, from a fixed map
    $s = preg_replace_callback('/:([a-z0-9_+-]{1,24}):/', static fn(array $m): string => rt_emoji()[$m[1]] ?? $m[0], $s) ?? $s;
    // 6. the rules of the format
    $s = $format === 'markdown' ? rt_markdown($d, $s) : rt_bbcode($d, $s);
    // 7. a block takes the line breaks next to it; then paragraphs and lines
    $s = preg_replace_callback('/\n+(?=' . RT_HOLD . '(\d+)' . RT_HOLD . ')/', static fn(array $m): string => isset($d->block[(int) $m[1]]) ? '' : $m[0], $s) ?? $s;
    $s = preg_replace_callback('/(' . RT_HOLD . '(\d+)' . RT_HOLD . ')\n+/', static fn(array $m): string => isset($d->block[(int) $m[2]]) ? $m[1] : $m[0], $s) ?? $s;
    $s = preg_replace('/\n{2,}/', RT_PARA, $s) ?? $s;
    $s = str_replace("\n", '<br>', $s);
    // 8. the held tags back
    for ($i = 0; $i < 3 && str_contains($s, RT_HOLD); $i++) {
        $s = preg_replace_callback('/' . RT_HOLD . '(\d+)' . RT_HOLD . '/', static fn(array $m): string => $d->held[(int) $m[1]] ?? '', $s) ?? $s;
    }
    $s = rt_mentions_out($d, $s, $names);
    // 9. paragraphs, at the top level only; 10. one well-formed tree (tags of different rules may cross)
    return rt_balance(rt_paragraphs($s));
}

function rt_up_to_last(string $s, string $close, callable $fn): string
{
    $at = strripos($s, $close);
    if ($at === false) return $s;
    $cut = $at + strlen($close);
    return $fn(substr($s, 0, $cut)) . substr($s, $cut);
}

function rt_code_out(RtDoc $d, string $s, string $format): string
{
    if ($format === 'bbcode') {
        if (stripos($s, '[/code]') === false) return $s;
        // one line is code in the sentence, more lines are a block
        return rt_up_to_last($s, '[/code]', static fn(string $h): string => preg_replace_callback('/\[code(?:=[a-z0-9+#.\-]{1,20})?\](.*?)\[\/code\]/is',
            static function (array $m) use ($d): string {
                $in = trim($m[1], "\n");
                if (trim($in) === '') return '';
                return str_contains($in, "\n") ? $d->hold('<pre class="rt-code"><code>' . $in . '</code></pre>', true) : $d->hold('<code class="rt-inline">' . $in . '</code>');
            }, $h) ?? $h);
    }
    // the word after ``` is a language only with a line of its own (```gg``` is code, not an empty block of "gg"); a
    // backslash before a backtick makes it a plain one
    if (str_contains($s, '```')) {
        $s = rt_up_to_last($s, '```', static fn(string $h): string => preg_replace_callback('/(?<!\\\\)```(?:[a-z0-9+#.\-]{0,20}[ \t]*\n)?(.*?)```/is',
            static fn(array $m): string => trim($m[1]) === '' ? $m[0] : $d->hold('<pre class="rt-code"><code>' . trim($m[1], "\n") . '</code></pre>', true), $h) ?? $h);
    }
    if (!str_contains($s, '`')) return $s;
    return preg_replace_callback('/(?<!\\\\)`([^`\n]{1,1000})`/', static fn(array $m): string => $d->hold('<code class="rt-inline">' . $m[1] . '</code>'), $s) ?? $s;
}

// ---------------- links ----------------

// An address a link may have: http or https with a host (letters of any script, digits, dots, hyphens, underscores, or
// an IPv6 address in brackets), no spaces, control or invisible characters, no user and password
// (https://bank.example@other.example), at most 500 bytes. Null when not.
function rt_safe_url(string $url): ?string
{
    if ($url === '' || strlen($url) > 500) return null;
    if (preg_match('/[\x00-\x20\x7F]|\xC2[\x80-\xA0]|\xE2\x80[\x80-\x8F\xA8-\xAF]|\xE2\x81[\x9F-\xAF]|\xE3\x80\x80|\xEF\xBB\xBF/', $url)) return null;
    if (!preg_match('#^https?://#i', $url)) return null;
    $p = parse_url($url);
    if (!is_array($p) || !isset($p['host']) || $p['host'] === '' || isset($p['user']) || isset($p['pass'])) return null;
    if (!preg_match('/^(?:\[[0-9a-f:.]+\]|[\p{L}\p{M}\p{N}._-]+)$/iu', (string) $p['host'])) return null;
    return $url;
}

// The site's own hosts: their links open without the "you are leaving" window
function rt_trusted(string $url): bool
{
    static $hosts = null;
    if ($hosts === null) {
        $hosts = [];
        foreach ([(string) cfg('public_base_url', ''), 'http://' . (string) ($_SERVER['HTTP_HOST'] ?? '')] as $u) {
            $h = strtolower((string) (parse_url($u, PHP_URL_HOST) ?? ''));
            if ($h !== '') $hosts[$h] = true;
        }
    }
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
    return $host !== '' && isset($hosts[$host]);
}

// A link around $label (escaped text; null = the address is its own words). Not a valid address: $whole stays
function rt_link(RtDoc $d, string $raw, ?string $label, string $whole): string
{
    $url = rt_safe_url(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($url === null) return $whole;
    // the words of a link are never a link themselves
    $text = $label === null ? $d->hold($raw)
        : (preg_replace_callback('#https?://(?:(?!&(?:lt|gt|quot);)[^\s\x00-\x1f\[\]])+#i', static fn(array $m): string => $d->hold($m[0]), $label) ?? $label);
    if ($d->plainLinks) return $text;
    return $d->hold('<a class="rt-link" href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '" rel="nofollow noopener noreferrer ugc" target="_blank"' . (rt_trusted($url) ? '' : ' data-external="1"') . '>') . $text . $d->hold('</a>');
}

function rt_links_out(RtDoc $d, string $s, string $format): string
{
    if ($format === 'bbcode') {
        if (stripos($s, '[/url]') !== false) {
            // [url=address]words[/url]: an address with a space is no link (the words stay)
            $s = rt_up_to_last($s, '[/url]', static fn(string $h): string => preg_replace_callback('/\[url=([^\]\n]{1,600})\](.*?)\[\/url\]/is',
                static fn(array $m): string => rt_link($d, trim($m[1]), $m[2], $m[2]), $h) ?? $h);
            $s = preg_replace_callback('/\[url\]([^\[\]\n]{1,600})\[\/url\]/i', static fn(array $m): string => rt_link($d, trim($m[1]), null, $m[1]), $s) ?? $s;
        }
        // no pictures on this site: [img] is a link to the picture
        if (stripos($s, '[/img]') !== false) {
            $s = preg_replace_callback('/\[img(?:=[^\]\n]{0,40})?\]([^\[\]\n]{1,600})\[\/img\]/i', static fn(array $m): string => rt_link($d, trim($m[1]), null, $m[1]), $s) ?? $s;
        }
    } elseif (str_contains($s, '](') || str_contains($s, '&lt;http')) {
        $title = '(?:[ \t]+(?:&quot;[^\n]*?&quot;|&#039;[^\n]*?&#039;))?';
        $s = preg_replace_callback('/!\[([^\[\]\n]{0,200})\]\([ \t]*((?:[^\s()]|\([^\s()]*\)){1,600})' . $title . '[ \t]*\)/',
            static fn(array $m): string => rt_link($d, $m[2], $m[1] !== '' ? $m[1] : null, $m[0]), $s) ?? $s;
        $s = preg_replace_callback('/(?<!!)\[((?:[^\[\]\n]|\[[^\[\]\n]*\])+)\]\([ \t]*((?:[^\s()]|\([^\s()]*\)){1,600})' . $title . '[ \t]*\)/',
            static fn(array $m): string => rt_link($d, $m[2], $m[1], $m[0]), $s) ?? $s;
        $s = preg_replace_callback('/&lt;(https?:\/\/(?:(?!&gt;)[^\s])+)&gt;/i', static fn(array $m): string => rt_link($d, $m[1], null, $m[0]), $s) ?? $s;
    }
    if (stripos($s, 'http') === false) return $s;
    // bare addresses; the dot, comma, closing bracket or quote at their end belongs to the sentence
    return preg_replace_callback('#(?<![\w/@.=\-])https?://(?:(?!&(?:lt|gt|quot);)[^\s\x00-\x1f\[\]])+#i', static function (array $m) use ($d): string {
        $url = $m[0];
        $tail = '';
        for ($i = 0; $i < 20; $i++) {
            if (preg_match('/(&#039;|&amp;|[.,;:!?*_~])$/', $url, $t)) {
                $tail = $t[1] . $tail;
                $url = substr($url, 0, -strlen($t[1]));
            } elseif (str_ends_with($url, ')') && substr_count($url, '(') < substr_count($url, ')')) {
                $tail = ')' . $tail;
                $url = substr($url, 0, -1);
            } else {
                break;
            }
        }
        if (rt_safe_url(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')) === null) return $m[0];
        return rt_link($d, $url, null, $url) . $tail;
    }, $s) ?? $s;
}

// ---------------- BBCode ----------------

// One tag with its pair, innermost first, so the same tag inside itself comes out right. $param: the pattern of the
// value after "=" (null: the tag takes none). $make gets the inside and the value ('' without one).
function rt_bb(string $s, string $names, ?string $param, callable $make): string
{
    if (!preg_match('/\[\/(?:' . $names . ')\]/i', $s)) return $s;
    $re = '/\[(' . $names . ')' . ($param !== null ? '(?:=(' . $param . '))?' : '()') . '\]((?:(?!\[(?:' . $names . ')[\]=])[\s\S])*?)\[\/\1\]/i';
    for ($i = 0; $i < RT_NEST; $i++) {
        $next = preg_replace_callback($re, static fn(array $m): string => $make($m[3], (string) ($m[2] ?? '')), $s);
        if ($next === null || $next === $s) break;
        $s = $next;
    }
    return $s;
}

function rt_bbcode(RtDoc $d, string $s): string
{
    if (!str_contains($s, '[')) return $s;
    foreach (['b' => 'strong', 'i' => 'em', 'u' => 'u', 's' => 's', 'sub' => 'sub', 'sup' => 'sup'] as $bb => $tag) {
        $s = rt_bb($s, $bb, null, static fn(string $in): string => $d->hold('<' . $tag . '>') . $in . $d->hold('</' . $tag . '>'));
    }
    // the tags with a value: a value outside their closed sets is no tag (the words stay)
    $s = rt_bb($s, 'color|colour', '[^\]\n]{1,32}', static function (string $in, string $v) use ($d): string {
        $c = rt_color($v);
        return $c === null ? $in : $d->hold('<span class="rt-c-' . $c . '">') . $in . $d->hold('</span>');
    });
    $s = rt_bb($s, 'size', '[^\]\n]{1,12}', static function (string $in, string $v) use ($d): string {
        $n = rt_size($v);
        return $n === null ? $in : $d->hold('<span class="rt-size-' . $n . '">') . $in . $d->hold('</span>');
    });
    $s = rt_bb($s, 'font', '[^\]\n]{1,40}', static function (string $in, string $v) use ($d): string {
        $f = rt_font($v);
        return $f === null ? $in : $d->hold('<span class="rt-font-' . $f . '">') . $in . $d->hold('</span>');
    });
    $s = rt_bb($s, 'highlight|mark', '[^\]\n]{1,32}', static fn(string $in, string $v): string
        => $d->hold('<mark class="rt-mark rt-mark-' . ($v !== '' ? (rt_color($v) ?? 'yellow') : 'yellow') . '">') . $in . $d->hold('</mark>'));
    foreach (['center', 'right', 'left'] as $al) {
        $s = rt_bb($s, $al, null, static fn(string $in): string => $d->hold('<div class="rt-' . $al . '">', true) . $in . $d->hold('</div>', true));
    }
    $s = preg_replace_callback('/\[hr\s*\/?\]/i', static fn(): string => $d->hold('<hr class="rt-hr">', true), $s) ?? $s;
    $s = rt_bb($s, 'quote', '[^\]\n]{1,80}', static function (string $in, string $v) use ($d): string {
        $who = trim((string) preg_replace('/^(?:&quot;|&#039;)|(?:&quot;|&#039;)$/', '', trim($v)));
        return $d->hold('<blockquote class="rt-quote">', true) . ($who !== '' ? $d->hold('<cite class="rt-cite">', true) . $who . $d->hold('</cite>', true) : '')
            . $in . $d->hold('</blockquote>', true);
    });
    $s = rt_bb($s, 'spoiler', '[^\]\n]{1,80}', static function (string $in, string $v) use ($d): string {
        $title = trim((string) preg_replace('/^(?:&quot;|&#039;)|(?:&quot;|&#039;)$/', '', trim($v)));
        return rt_spoiler_block($d, $title, $in);
    });
    $s = rt_bb($s, 'list', '[^\]\n]{1,3}', static function (string $in, string $v) use ($d): string {
        $items = preg_split('/\[\*\]/', $in) ?: [];
        $first = trim((string) array_shift($items));
        if ($first !== '') array_unshift($items, $first);
        $items = array_values(array_filter(array_map(static fn(string $i): string => trim($i, " \t\n"), $items), static fn(string $i): bool => $i !== ''));
        if (!$items) return $in;
        $v = trim($v);
        $kind = $v === '' ? '' : (preg_match('/^[aA]$/D', $v) ? 'alpha' : (preg_match('/^[iI]$/D', $v) ? 'roman' : 'num'));
        $li = '';
        foreach ($items as $item) $li .= $d->hold('<li>', true) . $item . $d->hold('</li>', true);
        return $kind === '' ? $d->hold('<ul class="rt-list">', true) . $li . $d->hold('</ul>', true)
            : $d->hold('<ol class="rt-list rt-list-' . $kind . '">', true) . $li . $d->hold('</ol>', true);
    });
    // a table is walked row by row. Anything but blank space between its rows or between the cells of a row (words, or
    // a tag another rule opened there, whose end would be lost) and it is no table: its text stays as written.
    return rt_bb($s, 'table', '[^\]\n]{0,40}', static function (string $in) use ($d): string {
        $rowRe = '/\[tr\]((?:(?!\[tr\])[\s\S])*?)\[\/tr\]/i';
        $cellRe = '/\[(th|td)\]((?:(?!\[t[hd]\])[\s\S])*?)\[\/\1\]/i';
        $bare = static fn(string $re, string $s): bool => ($rest = preg_replace($re, '', $s)) !== null && trim($rest) === '';
        if (!preg_match_all($rowRe, $in, $rm) || !$bare($rowRe, $in)) return $in;
        $rows = '';
        foreach ($rm[1] as $row) {
            if (trim($row) === '') continue;
            if (!preg_match_all($cellRe, $row, $cm, PREG_SET_ORDER) || !$bare($cellRe, $row)) return $in;
            $cells = '';
            foreach ($cm as $c) {
                $tag = strtolower($c[1]);
                $cells .= $d->hold('<' . $tag . '>', true) . trim($c[2], " \t\n") . $d->hold('</' . $tag . '>', true);
            }
            $rows .= $d->hold('<tr>', true) . $cells . $d->hold('</tr>', true);
        }
        return $rows === '' ? $in : $d->hold('<div class="rt-table-wrap"><table class="rt-table">', true) . $rows . $d->hold('</table></div>', true);
    });
}

function rt_spoiler_block(RtDoc $d, string $title, string $in): string
{
    return $d->hold('<details class="rt-spoiler"><summary>', true) . ($title !== '' ? $title : htmlspecialchars(t('rt_spoiler'), ENT_QUOTES, 'UTF-8'))
        . $d->hold('</summary><div class="rt-spoiler-body">', true) . $in . $d->hold('</div></details>', true);
}

// A colour of the palette (classes rt-c-<name>, a light and a dark shade each): names, Polish names and #hex, the
// last mapped to the nearest one. Null for anything else.
function rt_color(string $v): ?string
{
    $c = strtolower(trim(html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\"'"));
    static $named = [
        'red' => 'red', 'darkred' => 'red', 'maroon' => 'red', 'crimson' => 'red', 'tomato' => 'red', 'firebrick' => 'red', 'indianred' => 'red',
        'salmon' => 'red', 'coral' => 'red', 'czerwony' => 'red',
        'orange' => 'orange', 'darkorange' => 'orange', 'orangered' => 'orange', 'pomaranczowy' => 'orange', 'pomarańczowy' => 'orange',
        'yellow' => 'yellow', 'gold' => 'yellow', 'khaki' => 'yellow', 'zolty' => 'yellow', 'żółty' => 'yellow',
        'green' => 'green', 'lime' => 'green', 'olive' => 'green', 'darkgreen' => 'green', 'lightgreen' => 'green', 'forestgreen' => 'green',
        'seagreen' => 'green', 'limegreen' => 'green', 'zielony' => 'green',
        'teal' => 'teal', 'cyan' => 'teal', 'aqua' => 'teal', 'turquoise' => 'teal', 'darkcyan' => 'teal', 'turkusowy' => 'teal',
        'blue' => 'blue', 'navy' => 'blue', 'darkblue' => 'blue', 'lightblue' => 'blue', 'skyblue' => 'blue', 'royalblue' => 'blue',
        'steelblue' => 'blue', 'dodgerblue' => 'blue', 'niebieski' => 'blue',
        'purple' => 'purple', 'violet' => 'purple', 'indigo' => 'purple', 'magenta' => 'purple', 'fuchsia' => 'purple', 'plum' => 'purple',
        'orchid' => 'purple', 'lavender' => 'purple', 'darkviolet' => 'purple', 'fioletowy' => 'purple',
        'pink' => 'pink', 'hotpink' => 'pink', 'deeppink' => 'pink', 'lightpink' => 'pink', 'rozowy' => 'pink', 'różowy' => 'pink',
        'brown' => 'brown', 'chocolate' => 'brown', 'sienna' => 'brown', 'tan' => 'brown', 'beige' => 'brown', 'saddlebrown' => 'brown',
        'brazowy' => 'brown', 'brązowy' => 'brown',
        'gray' => 'gray', 'grey' => 'gray', 'silver' => 'gray', 'black' => 'gray', 'white' => 'gray', 'darkgray' => 'gray', 'lightgray' => 'gray',
        'dimgray' => 'gray', 'szary' => 'gray', 'czarny' => 'gray', 'bialy' => 'gray', 'biały' => 'gray',
    ];
    if (isset($named[$c])) return $named[$c];
    if (!preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/D', $c, $m)) return null;
    $hex = strlen($m[1]) === 3 ? $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2] : $m[1];
    [$r, $g, $b] = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    $max = max($r, $g, $b);
    $min = min($r, $g, $b);
    $delta = $max - $min;
    if ($delta < 32) return 'gray';
    $light = ($max + $min) / 510;
    if ($max === $r) $h = fmod(($g - $b) / $delta, 6);
    elseif ($max === $g) $h = ($b - $r) / $delta + 2;
    else $h = ($r - $g) / $delta + 4;
    $h = fmod($h * 60 + 360, 360);
    if ($h < 15 || $h >= 345) return $light < 0.25 ? 'brown' : 'red';
    if ($h < 45) return $light < 0.35 ? 'brown' : 'orange';
    if ($h < 70) return $light < 0.3 ? 'brown' : 'yellow';
    if ($h < 160) return 'green';
    if ($h < 195) return 'teal';
    if ($h < 255) return 'blue';
    if ($h < 290) return 'purple';
    return 'pink';
}

// One of five sizes (rt-size-1..5: about 12, 14, 16, 20 and 24 px): 1-7 as the forums write it, a % or pixels
function rt_size(string $v): ?int
{
    $v = strtolower(trim(html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\"'"));
    if (preg_match('/^(\d{1,3})\s*%$/D', $v, $m)) {
        $p = (int) $m[1];
        return $p < 90 ? 1 : ($p < 100 ? 2 : ($p < 120 ? 3 : ($p < 150 ? 4 : 5)));
    }
    if (!preg_match('/^(\d{1,3})(?:px)?$/D', $v, $m) || (int) $m[1] === 0) return null;
    $n = (int) $m[1];
    if ($n <= 7 && !str_ends_with($v, 'px')) return min(5, $n);
    return $n <= 12 ? 1 : ($n <= 14 ? 2 : ($n <= 17 ? 3 : ($n <= 21 ? 4 : 5)));
}

// A font is one of three classes, never the author's words in a style
function rt_font(string $v): ?string
{
    static $map = [
        'courier' => 'mono', 'courier new' => 'mono', 'consolas' => 'mono', 'monaco' => 'mono', 'menlo' => 'mono', 'monospace' => 'mono',
        'lucida console' => 'mono', 'mono' => 'mono',
        'times' => 'serif', 'times new roman' => 'serif', 'georgia' => 'serif', 'garamond' => 'serif', 'serif' => 'serif', 'palatino' => 'serif',
        'book antiqua' => 'serif',
        'arial' => 'sans', 'helvetica' => 'sans', 'verdana' => 'sans', 'tahoma' => 'sans', 'segoe ui' => 'sans', 'sans-serif' => 'sans',
        'trebuchet ms' => 'sans', 'calibri' => 'sans', 'sans' => 'sans',
    ];
    return $map[strtolower(trim(html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\"'"))] ?? null;
}

// ---------------- Markdown ----------------

function rt_markdown(RtDoc $d, string $s): string
{
    $s = rt_md_tables($d, $s);
    $s = rt_md_blocks($d, $s, 0);
    // a few HTML tags in pairs, exactly as written: nothing but the name between the brackets
    if (str_contains($s, '&lt;/')) {
        foreach (['kbd', 'mark', 'ins', 'sub', 'sup', 'small', 'abbr'] as $tag) {
            $open = '<' . $tag . ($tag === 'mark' ? ' class="rt-mark rt-mark-yellow"' : '') . '>';
            $s = preg_replace_callback('/&lt;' . $tag . '&gt;((?:(?!&lt;\/?' . $tag . '&gt;)[^\n])+?)&lt;\/' . $tag . '&gt;/i',
                static fn(array $m): string => $d->hold($open) . $m[1] . $d->hold('</' . $tag . '>'), $s) ?? $s;
        }
    }
    $wrap = static fn(string $open, string $close): Closure => static fn(array $m): string => $d->hold($open) . $m[1] . $d->hold($close);
    $s = preg_replace_callback('/\*\*(?=\S)((?:(?!\n\n)[\s\S])+?)(?<=\S)\*\*/', $wrap('<strong>', '</strong>'), $s) ?? $s;
    $s = preg_replace_callback('/(?<!\w)__(?=\S)((?:(?!\n\n)[\s\S])+?)(?<=\S)__(?!\w)/u', $wrap('<strong>', '</strong>'), $s) ?? $s;
    $s = preg_replace_callback('/(?<![\w*])\*(?=[^\s*])([^*\n]{0,3000}?[^\s*])\*(?![\w*])/u', $wrap('<em>', '</em>'), $s) ?? $s;
    $s = preg_replace_callback('/(?<![\w_])_(?=[^\s_])([^_\n]{0,3000}?[^\s_])_(?![\w_])/u', $wrap('<em>', '</em>'), $s) ?? $s;
    $s = preg_replace_callback('/~~(?=\S)([^\n]{0,3000}?\S)~~/', $wrap('<s>', '</s>'), $s) ?? $s;
    $s = preg_replace_callback('/==(?=\S)([^\n]{0,3000}?\S)==/', $wrap('<mark class="rt-mark rt-mark-yellow">', '</mark>'), $s) ?? $s;
    // one word between the marks: "~5 min and ~10 min" stays as written, H~2~O and x^2^ do not
    $s = preg_replace_callback('/(?<!~)~([^\s~]{1,100})~(?!~)/', $wrap('<sub>', '</sub>'), $s) ?? $s;
    $s = preg_replace_callback('/\^([^\s^]{1,100})\^/', $wrap('<sup>', '</sup>'), $s) ?? $s;
    return preg_replace_callback('/\|\|(?=\S)([^\n]{0,3000}?\S)\|\|/', static function (array $m) use ($d): string {
        if (++$d->spoilers > RT_SPOILERS_MAX) return $m[0];
        return $d->hold('<span class="rt-ispoiler"><span class="rt-ispoiler-in">') . $m[1] . $d->hold('</span></span>');
    }, $s) ?? $s;
}

// Tables with "|": a row of names, a row of dashes (":" sets the alignment), the rows
function rt_md_tables(RtDoc $d, string $s): string
{
    if (!str_contains($s, '|')) return $s;
    return preg_replace_callback('/^(\|[^\n]*\|)[ \t]*\n(\|[ \t:|\-]*-[ \t:|\-]*\|)[ \t]*\n((?:\|[^\n]*\|[ \t]*(?:\n|$))*)/m', static function (array $m) use ($d): string {
        $cells = static fn(string $line): array => array_map('trim', explode('|', substr(trim($line), 1, -1)));
        $align = [];
        foreach ($cells($m[2]) as $spec) {
            $l = str_starts_with($spec, ':');
            $r = str_ends_with($spec, ':');
            $align[] = $l && $r ? 'center' : ($r ? 'right' : ($l ? 'left' : ''));
        }
        $count = count($align);
        $lines = array_filter(explode("\n", trim($m[3])), static fn(string $line): bool => trim($line) !== '');
        // the cells the table would have, counted before one is made: past the limits the table stays as its text
        $need = $count * (count($lines) + 1);
        if ($count > RT_TABLE_COLS || $d->cells + $need > RT_TABLE_CELLS) return $m[0];
        $d->cells += $need;
        $row = static function (array $vals, string $tag) use ($d, $align, $count): string {
            $vals = array_slice(array_pad($vals, $count, ''), 0, $count);
            $out = '';
            foreach ($vals as $i => $v) {
                $out .= $d->hold('<' . $tag . ($align[$i] !== '' ? ' class="rt-t-' . $align[$i] . '"' : '') . '>', true) . $v . $d->hold('</' . $tag . '>', true);
            }
            return $d->hold('<tr>', true) . $out . $d->hold('</tr>', true);
        };
        $html = $row($cells($m[1]), 'th');
        foreach ($lines as $line) $html .= $row($cells($line), 'td');
        return $d->hold('<div class="rt-table-wrap"><table class="rt-table">', true) . $html . $d->hold('</table></div>', true) . "\n";
    }, $s) ?? $s;
}

// The rules of lines: quotes (the lines that start with ">" are one quote, a quote in it is ">>"), notes of
// GitHub (> [!NOTE]), spoilers (>!), headings, lines, lists and lists of tasks
function rt_md_blocks(RtDoc $d, string $s, int $depth): string
{
    $s = preg_replace_callback('/(?:^[ \t]{0,3}&gt;[^\n]*(?:\n|$))+/m', static function (array $m) use ($d, $depth): string {
        $lines = explode("\n", rtrim($m[0], "\n"));
        $spoiler = true;
        foreach ($lines as $l) {
            if (!preg_match('/^[ \t]{0,3}&gt;!/', $l)) {
                $spoiler = false;
                break;
            }
        }
        $strip = $spoiler ? '/^[ \t]{0,3}&gt;![ \t]?/' : '/^[ \t]{0,3}&gt;[ \t]?/';
        $inner = implode("\n", array_map(static fn(string $l): string => (string) preg_replace($strip, '', $l), $lines));
        $more = static fn(string $t): string => $depth < 4 ? rt_md_blocks($d, $t, $depth + 1) : $t;
        if ($spoiler) return rt_spoiler_block($d, '', $more($inner)) . "\n";
        if (preg_match('/^\[!(NOTE|TIP|IMPORTANT|WARNING|CAUTION)\][ \t]*(?:\n|$)/i', $inner, $c)) {
            $kind = strtolower($c[1]);
            return $d->hold('<div class="rt-callout rt-callout-' . $kind . '"><div class="rt-callout-k">', true) . htmlspecialchars(t('rt_' . $kind), ENT_QUOTES, 'UTF-8')
                . $d->hold('</div>', true) . $more(substr($inner, strlen($c[0]))) . $d->hold('</div>', true) . "\n";
        }
        return $d->hold('<blockquote class="rt-quote">', true) . $more($inner) . $d->hold('</blockquote>', true) . "\n";
    }, $s) ?? $s;
    $s = preg_replace_callback('/^[ \t]{0,3}(#{1,6})[ \t]+([^\n]*?)(?:[ \t]+#+)?[ \t]*$/m', static function (array $m) use ($d): string {
        $n = strlen($m[1]);
        $tag = $n <= 2 ? 'h4' : ($n <= 5 ? 'h5' : 'h6');
        return $d->hold('<' . $tag . ' class="rt-h rt-h' . $n . '">', true) . $m[2] . $d->hold('</' . $tag . '>', true);
    }, $s) ?? $s;
    $s = preg_replace_callback('/^[ \t]{0,3}(?:(?:-[ \t]*){3,}|(?:\*[ \t]*){3,}|(?:_[ \t]*){3,})$/m', static fn(): string => $d->hold('<hr class="rt-hr">', true), $s) ?? $s;
    $list = static function (array $m, string $marker, string $tag, string $class) use ($d): string {
        $li = '';
        $task = false;
        foreach (explode("\n", rtrim($m[0], "\n")) as $line) {
            $item = (string) preg_replace($marker, '', $line);
            if ($tag === 'ul' && preg_match('/^\[([ xX])\][ \t]+(.*)$/', $item, $t)) {
                $task = true;
                $li .= $d->hold('<li class="rt-task' . ($t[1] !== ' ' ? ' rt-task-done' : '') . '">', true) . $t[2] . $d->hold('</li>', true);
            } else {
                $li .= $d->hold('<li>', true) . $item . $d->hold('</li>', true);
            }
        }
        // a numbered list goes on from the number it was written with
        $start = $tag === 'ol' && preg_match('/^[ \t]*(\d{1,9})/', $m[0], $n) && (int) $n[1] !== 1 ? ' start="' . (int) $n[1] . '"' : '';
        return $d->hold('<' . $tag . ' class="' . $class . ($task ? ' rt-list-task' : '') . '"' . $start . '>', true) . $li . $d->hold('</' . $tag . '>', true) . "\n";
    };
    $s = preg_replace_callback('/(?:^[ \t]*[-*+][ \t]+[^\n]*(?:\n|$))+/m', static fn(array $m): string => $list($m, '/^[ \t]*[-*+][ \t]+/', 'ul', 'rt-list'), $s) ?? $s;
    return preg_replace_callback('/(?:^[ \t]*\d{1,9}[.)][ \t]+[^\n]*(?:\n|$))+/m', static fn(array $m): string => $list($m, '/^[ \t]*\d{1,9}[.)][ \t]+/', 'ol', 'rt-list rt-list-num'), $s) ?? $s;
}

// ---------------- paragraphs ----------------

// Loose text at the top level becomes paragraphs (split on the blank lines); nothing inside a block is touched. An
// inline tag a block or a blank line interrupts is closed and opened again after it (never a link: its address
// belongs to the interrupted run); a closer that closes nothing is dropped. A blank line inside a block is two
// line breaks.
function rt_paragraphs(string $html): string
{
    $isBlock = array_flip(['ul', 'ol', 'blockquote', 'pre', 'div', 'table', 'details', 'h4', 'h5', 'h6']);
    $isInline = array_flip(['strong', 'em', 'u', 's', 'span', 'mark', 'sub', 'sup', 'a', 'code', 'kbd', 'ins', 'small', 'abbr', 'cite']);
    $out = '';
    $buf = '';
    $depth = 0;
    // what is open: [name, the whole opening tag] - opened again with its class (a colour, a spoiler)
    $open = [];
    $closeList = static function (array $stack): string {
        $t = '';
        foreach (array_reverse($stack) as [$tag]) $t .= '</' . $tag . '>';
        return $t;
    };
    $openList = static function (array $stack): string {
        $t = '';
        foreach ($stack as [$tag, $whole]) {
            if ($tag !== 'a') $t .= $whole;
        }
        return $t;
    };
    $last = static fn(array $stack, string $tag) => array_search($tag, array_reverse(array_column($stack, 0), true), true);
    $flush = static function () use (&$buf, &$out, $isInline, $closeList, $openList, $last): void {
        if ($buf === '') return;
        $carry = [];
        foreach (explode(RT_PARA, $buf) as $chunk) {
            $before = $carry;
            $chunk = preg_replace_callback('#<(/?)([a-z][a-z0-9]*)\b[^>]*>#i', static function (array $m) use (&$carry, $isInline, $last): string {
                $tag = strtolower($m[2]);
                if (!isset($isInline[$tag])) return $m[0];
                if ($m[1] === '/') {
                    $k = $last($carry, $tag);
                    if ($k === false) return '';
                    unset($carry[$k]);
                    $carry = array_values($carry);
                } else {
                    $carry[] = [$tag, $m[0]];
                }
                return $m[0];
            }, $chunk) ?? $chunk;
            $plain = trim(str_replace(['<br>', '&nbsp;'], ' ', strip_tags($chunk)));
            if ($plain !== '') $out .= '<p>' . $openList($before) . trim($chunk, ' ') . $closeList($carry) . '</p>';
            $carry = array_values(array_filter($carry, static fn(array $t): bool => $t[0] !== 'a'));
        }
        $buf = '';
    };
    $parts = preg_split('/(<\/?[a-z][a-z0-9]*\b[^>]*>)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0) {
            if ($depth === 0) $buf .= $part;
            else $out .= $part;
            continue;
        }
        preg_match('#^<(/?)([a-z][a-z0-9]*)#i', $part, $m);
        $closing = $m[1] === '/';
        $name = strtolower($m[2]);
        if ($name === 'hr' && $depth === 0) {
            $keep = $open;
            $flush();
            $out .= $part;
            $open = $keep;
            $buf .= $openList($open);
            continue;
        }
        if (!isset($isBlock[$name])) {
            if ($depth === 0) {
                if (isset($isInline[$name])) {
                    if ($closing) {
                        $k = $last($open, $name);
                        if ($k === false) continue;
                        unset($open[$k]);
                        $open = array_values($open);
                    } else {
                        $open[] = [$name, $part];
                    }
                }
                $buf .= $part;
            } else {
                $out .= $part;
            }
            continue;
        }
        if ($closing) {
            $depth = max(0, $depth - 1);
            $out .= $part;
            if ($depth === 0 && $open) {
                $open = array_values(array_filter($open, static fn(array $t): bool => $t[0] !== 'a'));
                $buf .= $openList($open);
            }
            continue;
        }
        if ($depth === 0) {
            $keep = $open;
            $flush();
            $open = $keep;
        }
        $out .= $part;
        $depth++;
    }
    $open = [];
    $flush();
    $out = preg_replace('#<p>\s*</p>#', '', $out) ?? $out;
    return str_replace(RT_PARA, '<br><br>', $out);
}

// The HTML of a text as one well-formed tree. The rules pair every tag with its own end, but tags of different rules
// may cross ([quote]a[list][*]b[/quote]...), and a browser mends a crossing by closing elements of the page around the
// text (the list item of a comment, its frame) or by carrying a link on into the page. Here: a closing tag first closes
// what is still open inside it (inline tags crossed by an inline tag open again after it); a closing tag with nothing
// of its kind open goes, and an inline one never closes past a block; a list item, a table row or cell and a summary
// stand only in their own parent, a link never in a link (else the tag goes, its words stay); a block closes an open
// paragraph; whatever is still open at the end is closed.
function rt_balance(string $html): string
{
    if (!str_contains($html, '<')) return $html;
    $parts = preg_split('/(<\/?[a-z][a-z0-9]*(?:\s[^>]*)?>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false || count($parts) < 2) return $html;
    static $void = ['br'=>true, 'hr'=>true, 'img'=>true, 'wbr'=>true];
    static $inline = ['a'=>true, 'strong'=>true, 'em'=>true, 'u'=>true, 's'=>true, 'sub'=>true, 'sup'=>true, 'span'=>true, 'mark'=>true,
        'kbd'=>true, 'code'=>true, 'cite'=>true, 'small'=>true, 'abbr'=>true, 'ins'=>true];
    static $parent = ['li'=>['ul'=>true, 'ol'=>true], 'tr'=>['table'=>true], 'td'=>['tr'=>true], 'th'=>['tr'=>true], 'summary'=>['details'=>true]];
    static $closesP = ['p'=>true, 'div'=>true, 'blockquote'=>true, 'ul'=>true, 'ol'=>true, 'table'=>true, 'details'=>true, 'pre'=>true,
        'hr'=>true, 'h1'=>true, 'h2'=>true, 'h3'=>true, 'h4'=>true, 'h5'=>true, 'h6'=>true];
    $out = '';
    $stack = [];   // [name, the open tag, silent: a tag that went, kept so that its end goes too]
    $closeTo = static function (int $k, bool $reopenInline) use (&$stack, &$out, $inline): array {
        $again = [];
        while (count($stack) - 1 > $k) {
            $e = array_pop($stack);
            if ($e[2]) continue;
            $out .= '</' . $e[0] . '>';
            if ($reopenInline && isset($inline[$e[0]])) array_unshift($again, $e);
        }
        return $again;
    };
    foreach ($parts as $i => $p) {
        if ($i % 2 === 0) {
            $out .= $p;
            continue;
        }
        preg_match('/^<(\/?)([a-z][a-z0-9]*)/', $p, $m);
        $name = $m[2];
        if ($m[1] === '') {
            if (isset($closesP[$name])) {
                for ($k = count($stack) - 1; $k >= 0; $k--) {
                    $n = $stack[$k][0];
                    if ($n === 'table' || $n === 'td' || $n === 'th') break;
                    if ($n === 'p' && !$stack[$k][2]) {
                        $closeTo($k, false);
                        array_pop($stack);
                        $out .= '</p>';
                        break;
                    }
                }
            }
            $top = $stack ? $stack[count($stack) - 1] : null;
            $orphan = isset($parent[$name]) && ($top === null || $top[2] || !isset($parent[$name][$top[0]]));
            if (!$orphan && $name === 'a') {
                foreach ($stack as $e) {
                    if ($e[0] === 'a' && !$e[2]) {
                        $orphan = true;
                        break;
                    }
                }
            }
            if ($orphan) {
                $stack[] = [$name, $p, true];
                continue;
            }
            $out .= $p;
            if (!isset($void[$name])) $stack[] = [$name, $p, false];
            continue;
        }
        // a closing tag: the open element of its name; an inline one is looked for only inside the nearest block
        $k = count($stack) - 1;
        for (; $k >= 0; $k--) {
            if ($stack[$k][0] === $name) break;
            if (isset($inline[$name]) && !isset($inline[$stack[$k][0]]) && !$stack[$k][2]) {
                $k = -1;
                break;
            }
        }
        if ($k < 0) continue;
        $again = $closeTo($k, isset($inline[$name]));
        $e = array_pop($stack);
        if (!$e[2]) $out .= $p;
        foreach ($again as $a) {
            $out .= $a[1];
            $stack[] = $a;
        }
    }
    while ($stack) {
        $e = array_pop($stack);
        if (!$e[2]) $out .= '</' . $e[0] . '>';
    }
    return $out;
}

// ---------------- mentions ----------------

// The mentions with their current names: a link to the profile, or words inside another link. $names(ids) gives
// [id => ['name', 'href', 'gone']].
function rt_mentions_out(RtDoc $d, string $html, ?callable $names): string
{
    if (!$d->mentions || !str_contains($html, RT_MENTION)) return $html;
    $cards = ($names ?? 'rt_mention_cards')(array_keys($d->mentions));
    $depth = 0;
    $parts = preg_split('/(<a\b[^>]*>|<\/a>|' . RT_MENTION . '\d+' . RT_MENTION . ')/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
    foreach ($parts as $i => $p) {
        if ($i % 2 === 0) continue;
        if ($p[0] === '<') {
            $depth = max(0, $depth + ($p[1] === '/' ? -1 : 1));
            continue;
        }
        $id = (int) trim($p, RT_MENTION);
        $c = $cards[$id] ?? null;
        if ($c === null || !empty($c['gone'])) {
            $parts[$i] = '<span class="rt-mention rt-mention-gone">@' . htmlspecialchars(t('soc_gone'), ENT_QUOTES, 'UTF-8') . '</span>';
            continue;
        }
        $name = '@' . htmlspecialchars((string) $c['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $href = (string) ($c['href'] ?? '');
        $parts[$i] = $depth > 0 || $href === '' ? '<span class="rt-mention" data-member="' . $id . '">' . $name . '</span>'
            : '<a class="rt-mention" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" data-member="' . $id . '">' . $name . '</a>';
    }
    return implode('', $parts);
}

function rt_mention_cards(array $ids): array
{
    $out = [];
    foreach (people_cards($ids) as $id => $c) {
        $out[$id] = ['name'=>$c['name'], 'href'=>empty($c['gone']) ? people_profile_url($c) : '', 'gone'=>!empty($c['gone'])];
    }
    return $out;
}

// The members a page's texts mention, read in one query before the texts are drawn
function rt_prefetch(array $bodies): void
{
    $ids = [];
    foreach ($bodies as $b) {
        if (preg_match_all('/@#m([1-9][0-9]{0,9})(?![0-9])/', (string) $b, $m)) foreach ($m[1] as $id) $ids[(int) $id] = true;
    }
    if ($ids) people_cards(array_keys($ids));
}

// The parts of a text outside its code, given to $fn one by one
function rt_outside_code(string $s, string $format, callable $fn): string
{
    $re = rt_format($format) === 'markdown' ? '/((?<!\\\\)```.*?```|(?<!\\\\)`[^`\n]{1,1000}`)/s' : '/(\[code(?:=[a-z0-9+#.\-]{1,20})?\].*?\[\/code\])/is';
    $parts = preg_split($re, $s, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return $s;
    foreach ($parts as $i => $p) {
        if ($i % 2 === 0) $parts[$i] = $fn($p);
    }
    return implode('', $parts);
}

// The mentions as they are saved: @"Name"#m<id> (the hint of the editor) and @Name (when exactly one member shows
// that name) become @#m<id>; at most RT_MENTIONS_MAX, the rest stays words. Code is left alone.
function rt_mentions_canonical(string $body, string $format): string
{
    if (!str_contains($body, '@')) return $body;
    $count = 0;
    $seen = [];
    $lookups = 0;
    return rt_outside_code($body, $format, static function (string $part) use (&$count, &$seen, &$lookups): string {
        $part = preg_replace_callback('/(?<![\w@#\\\\])@(?:"([^"\n]{1,64})"#m([1-9][0-9]{0,9})|#m([1-9][0-9]{0,9}))(?![0-9])/', static function (array $m) use (&$count, &$seen): string {
            $id = (int) (($m[2] ?? '') !== '' ? $m[2] : $m[3]);
            $c = people_card($id);
            if (!empty($c['gone'])) return '@' . (($m[1] ?? '') !== '' ? $m[1] : '#m' . $id);
            if (!isset($seen[$id])) {
                if ($count >= RT_MENTIONS_MAX) return '@' . $c['name'];
                $count++;
                $seen[$id] = true;
            }
            return '@#m' . $id;
        }, $part) ?? $part;
        if ($count >= RT_MENTIONS_MAX) return $part;
        return preg_replace_callback('/(?<![\w@#\\\\])@([^\s@#"\[\]<>()]{2,32})/u', static function (array $m) use (&$count, &$seen, &$lookups): string {
            $name = rtrim($m[1], '.,;:!?\'');
            $tail = substr($m[1], strlen($name));
            if ($count >= RT_MENTIONS_MAX || mb_strlen($name) < 2 || ++$lookups > 10) return $m[0];
            $id = rt_member_by_name($name);
            if ($id === null) return $m[0];
            if (!isset($seen[$id])) {
                $count++;
                $seen[$id] = true;
            }
            return '@#m' . $id . $tail;
        }, $part) ?? $part;
    });
}

// The one member whose shown name is $name, or null (none, or more than one). The shown name has no index (a name of
// the game or the account's own): each name is looked for once a request, at most 10 a text.
function rt_member_by_name(string $name): ?int
{
    static $memo = [];
    $key = mb_strtolower($name, 'UTF-8');
    if (array_key_exists($key, $memo)) return $memo[$key];
    if (count($memo) > 200) $memo = [];
    $rows = rows('SELECT m.id FROM zs_web_members m
        LEFT JOIN zs_players p ON p.server_id=IF(m.social_pid>0, m.social_sid, m.home_sid) AND p.profile_id=IF(m.social_pid>0, m.social_pid, m.home_pid)
        WHERE COALESCE(p.name, m.display)=? AND (m.joined>0 OR m.home_pid>0) LIMIT 2', [$name]);
    return $memo[$key] = count($rows) === 1 ? (int) $rows[0]['id'] : null;
}

// The members a saved text mentions (for the notifications; never from the words)
function rt_mention_ids(string $body, string $format): array
{
    $ids = [];
    rt_outside_code($body, $format, static function (string $p) use (&$ids): string {
        if (preg_match_all('/(?<![\w@#\\\\])@#m([1-9][0-9]{0,9})(?![0-9])/', $p, $m)) {
            foreach ($m[1] as $id) {
                if (count($ids) < RT_MENTIONS_MAX) $ids[(int) $id] = true;
            }
        }
        return $p;
    });
    return array_keys($ids);
}

// The source to edit: the mentions as the editor writes them, with the current names
function rt_source_for_edit(string $body, string $format): string
{
    return rt_outside_code($body, $format, static fn(string $p): string => preg_replace_callback('/(?<![\w@#\\\\])@#m([1-9][0-9]{0,9})(?![0-9])/',
        static function (array $m): string {
            $c = people_card((int) $m[1]);
            return !empty($c['gone']) ? $m[0] : '@"' . str_replace('"', "'", $c['name']) . '"#m' . (int) $m[1];
        }, $p) ?? $p);
}

// ---------------- limits, excerpts ----------------

function rt_link_count(string $html): int
{
    return substr_count($html, '<a class="rt-link"');
}

// the addresses a text links to off the site, each once, read from what the renderer draws as a link (so no way
// of writing one is missed); a link to the site's own hosts (rt_trusted) is not one of them
function rt_external_urls(string $body, string $format): array
{
    $html = rt_html($body, $format, false, static fn(array $ids): array => []);
    if (!preg_match_all('/<a class="rt-link" href="([^"]*)"[^>]*\sdata-external="1"/', $html, $m)) return [];
    return array_values(array_unique(array_map(static fn(string $u): string => html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $m[1])));
}

// The limits of a place: [characters, bytes, lines (0 = any), links]
function rt_limits(string $place): array
{
    return $place === 'pm'
        ? [(int) community_set('pm_max'), RT_BYTES['pm'], 0, (int) community_set('pm_links')]
        : [(int) community_set('cmt_max'), RT_BYTES['comment'], (int) community_set('cmt_lines'), (int) community_set('cmt_links')];
}

// What is wrong with a text about to be saved, in the reader's words, or null. Counted on the source, as the editor
// counts; the links on what the renderer makes of it, so no way of writing one goes uncounted.
// $linkCount: the links of the text counted already by the caller (null: counted here).
function rt_problem(string $body, string $format, string $place, ?int $linkCount = null): ?string
{
    if (($problem = rt_size_problem($body, $place)) !== null) return $problem;
    $links = rt_limits($place)[3];
    $c = $linkCount ?? rt_link_count(rt_html($body, $format, false, static fn(array $ids): array => []));
    if ($c > $links) return $links === 0 ? t('rt_no_links') : t('rt_too_many_links', $c, $links);
    return null;
}

// What is wrong with the size of a text (empty, too long, too many lines), or null: checked on the source alone, before
// anything is drawn of it (the preview checks it first)
function rt_size_problem(string $body, string $place): ?string
{
    [$max, $bytes, $lines] = rt_limits($place);
    if (trim($body) === '') return t('rt_empty');
    $n = mb_strlen($body, 'UTF-8');
    if ($n > $max || strlen($body) > $bytes) return t('rt_too_long', fmt_num($n), fmt_num($max));
    if ($lines > 0 && ($l = substr_count($body, "\n") + 1) > $lines) return t('rt_too_many_lines', $l, $lines);
    return null;
}

// A short plain text of a text (notifications, lists, the queue): no tags, no spoilers, at most $len characters
function rt_excerpt(string $text, string $format, int $len = 140): string
{
    $html = rt_html($text, $format, true);
    $out = '';
    $stack = [];
    $skip = 0;
    $blocks = array_flip(['p', 'div', 'li', 'ul', 'ol', 'blockquote', 'pre', 'table', 'tr', 'td', 'th', 'h4', 'h5', 'h6', 'details', 'summary', 'cite']);
    foreach (preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $part) {
        if ($i % 2 === 0) {
            if ($skip === 0) $out .= $part;
            continue;
        }
        if (!preg_match('#^<(/?)([a-z][a-z0-9]*)([^>]*)>#i', $part, $m)) continue;
        $name = strtolower($m[2]);
        if ($name === 'br' || $name === 'hr') {
            if ($skip === 0) $out .= ' ';
            continue;
        }
        if ($m[1] === '/') {
            for ($k = count($stack) - 1; $k >= 0 && $stack[$k][0] !== $name; $k--);
            if ($k < 0) continue;
            while (count($stack) > $k) {
                if (array_pop($stack)[1]) $skip--;
            }
            if ($skip === 0 && isset($blocks[$name])) $out .= ' ';
            continue;
        }
        $spoiler = preg_match('/class="(?:[^"]*\s)?rt-i?spoiler(?:\s[^"]*)?"/', $m[3]) === 1;
        if ($spoiler && $skip === 0) $out .= ' [' . htmlspecialchars(t('rt_spoiler'), ENT_QUOTES, 'UTF-8') . '] ';
        if ($spoiler) $skip++;
        $stack[] = [$name, $spoiler];
        if ($skip === 0 && isset($blocks[$name])) $out .= ' ';
    }
    $plain = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($out, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    return mb_strlen($plain) > $len ? rtrim(mb_substr($plain, 0, $len - 1)) . '…' : $plain;
}

// ---------------- the editor ----------------

// The tools of the editor in their groups: [action, icon, words, only in this format ('' both), shortcut]
function rt_tools(): array
{
    return [
        [['bold', 'bold', 'rt_t_bold', '', 'Ctrl+B'], ['italic', 'italic', 'rt_t_italic', '', 'Ctrl+I'], ['underline', 'underline', 'rt_t_underline', 'bbcode', 'Ctrl+U'],
            ['strike', 'strike', 'rt_t_strike', '', '']],
        [['color', 'color', 'rt_t_color', 'bbcode', ''], ['size', 'size', 'rt_t_size', 'bbcode', ''], ['highlight', 'highlight', 'rt_t_highlight', '', ''],
            ['sub', 'sub', 'rt_t_sub', '', ''], ['sup', 'sup', 'rt_t_sup', '', '']],
        [['link', 'link', 'rt_t_link', '', 'Ctrl+K'], ['list_ul', 'list_ul', 'rt_t_list', '', ''], ['list_ol', 'list_ol', 'rt_t_list_num', '', '']],
        [['quote', 'quote', 'rt_t_quote', '', ''], ['code', 'code', 'rt_t_code', '', ''], ['spoiler', 'spoiler', 'rt_t_spoiler', '', '']],
        [['table', 'table', 'rt_t_table', '', ''], ['hr', 'hr', 'rt_t_hr', '', ''], ['paragraph', 'paragraph', 'rt_t_paragraph', '', ''],
            ['emoji', 'emoji', 'rt_t_emoji', '', '']],
    ];
}

// The menus of three tools: [value, words, only in this format]
function rt_tool_menu(string $tool): array
{
    if ($tool === 'color') return array_map(static fn(string $c): array => [$c, 'rt_c_' . $c, ''], RT_COLORS);
    if ($tool === 'size') return [['1', 'rt_size_1', ''], ['2', 'rt_size_2', ''], ['3', 'rt_size_3', ''], ['4', 'rt_size_4', ''], ['5', 'rt_size_5', '']];
    return [['center', 'rt_p_center', 'bbcode'], ['left', 'rt_p_left', 'bbcode'], ['right', 'rt_p_right', 'bbcode'], ['quote_by', 'rt_p_quote_by', 'bbcode'],
        ['list_alpha', 'rt_p_list_alpha', 'bbcode'], ['list_roman', 'rt_p_list_roman', 'bbcode'],
        ['h1', 'rt_p_h1', 'markdown'], ['h2', 'rt_p_h2', 'markdown'], ['h3', 'rt_p_h3', 'markdown']];
}

// The editor of a form. Without JavaScript: a field, the choice of the format and the help of its syntax (the form
// works); assets/social.js adds the tools, Write / Preview, the counter, emoji and the hints of mentions.
// $o: name, id, value, format, place ('comment' or 'pm'), label, placeholder, rows, autofocus
function rt_editor(array $o): string
{
    $place = ($o['place'] ?? 'comment') === 'pm' ? 'pm' : 'comment';
    [$max, , $lines] = rt_limits($place);
    $id = preg_replace('/[^a-z0-9_-]/i', '', (string) ($o['id'] ?? 'rt-body')) ?: 'rt-body';
    $name = (string) ($o['name'] ?? 'body');
    $formats = rt_formats();
    $format = in_array($o['format'] ?? '', $formats, true) ? (string) $o['format'] : rt_default_format();
    $label = (string) ($o['label'] ?? t('rt_label_' . $place));
    $tools = '';
    foreach (rt_tools() as $group) {
        $tools .= '<span class="rt-group" role="group">';
        foreach ($group as [$act, $icon, $words, $only, $key]) {
            $tip = t($words) . ($key !== '' ? ' (' . $key . ')' : '');
            $menu = in_array($act, ['color', 'size', 'paragraph'], true);
            $tools .= '<button type="button" class="rt-tool" data-rt="' . $act . '"' . ($only !== '' ? ' data-rt-only="' . $only . '"' : '')
                . ' aria-label="' . h($tip) . '" data-tip="' . h($tip) . '"' . ($key !== '' ? ' aria-keyshortcuts="' . h(str_replace('Ctrl', 'Control', $key)) . '"' : '')
                . ($menu ? ' aria-haspopup="menu" aria-expanded="false"' : '') . '>' . site_icon($icon) . '</button>';
            if ($menu) {
                $tools .= '<span class="rt-menu" role="menu" data-rt-menu="' . $act . '" hidden>';
                foreach (rt_tool_menu($act) as [$v, $w, $mOnly]) {
                    $mark = $act === 'color' ? '<span class="rt-swatch rt-c-' . $v . '" aria-hidden="true"></span>'
                        : ($act === 'size' ? '<span class="rt-size-' . $v . '" aria-hidden="true">A</span>' : '');
                    $tools .= '<button type="button" role="menuitem" tabindex="-1" data-rt-v="' . $v . '"' . ($mOnly !== '' ? ' data-rt-only="' . $mOnly . '"' : '') . '>'
                        . $mark . '<span>' . h(t($w)) . '</span></button>';
                }
                $tools .= '</span>';
            }
        }
        $tools .= '</span>';
    }
    $out = '<div class="rt-editor" data-rt-editor data-rt-place="' . $place . '" data-rt-max="' . $max . '" data-rt-lines="' . $lines . '"'
        . ' data-rt-format="' . $format . '">';
    $out .= '<label class="rt-label' . (!empty($o['label_visible']) ? '' : ' sr-only') . '" for="' . h($id) . '">' . h($label) . '</label>';
    $out .= '<div class="rt-bar" role="toolbar" aria-label="' . h(t('rt_tools')) . '" aria-controls="' . h($id) . '" hidden>'
        . '<span class="rt-tabs" role="tablist"><button type="button" role="tab" class="rt-tab on" aria-selected="true" data-rt-tab="write">'
        . site_icon('write') . '<span>' . h(t('rt_write')) . '</span></button><button type="button" role="tab" class="rt-tab" aria-selected="false" data-rt-tab="preview">'
        . site_icon('preview') . '<span>' . h(t('rt_preview')) . '</span></button></span><span class="rt-tools">' . $tools . '</span></div>';
    $out .= '<textarea id="' . h($id) . '" name="' . h($name) . '" class="rt-input" rows="' . max(2, min(20, (int) ($o['rows'] ?? 4))) . '" dir="auto"'
        . ' placeholder="' . h((string) ($o['placeholder'] ?? t('rt_placeholder_' . $place))) . '"' . (!empty($o['autofocus']) ? ' autofocus' : '')
        . ' required>' . h((string) ($o['value'] ?? '')) . '</textarea>';
    $out .= '<div class="rt-preview rt-body-box" hidden aria-live="polite"></div>';
    $out .= '<div class="rt-foot">';
    if (count($formats) > 1) {
        $out .= '<label class="rt-format"><span>' . h(t('rt_format')) . '</span><select name="format" data-rt-format-pick>';
        foreach ($formats as $f) $out .= '<option value="' . $f . '"' . ($f === $format ? ' selected' : '') . '>' . h(t('rt_f_' . $f)) . '</option>';
        $out .= '</select></label>';
    } else {
        $out .= '<input type="hidden" name="format" value="' . $format . '">';
    }
    $out .= '<span class="rt-count" data-rt-count hidden></span>' . rt_syntax_help($formats) . '</div>';
    return $out . '</div>';
}

// The help of the syntax: what to write and what it makes, drawn by the same renderer (once a page)
function rt_syntax_help(array $formats): string
{
    static $memo = [];
    $key = implode(',', $formats);
    if (isset($memo[$key])) return $memo[$key];
    $rows = [
        'bbcode' => [
            ['rt_t_bold', '[b]' . t('rt_text') . '[/b]'], ['rt_t_italic', '[i]' . t('rt_text') . '[/i]'], ['rt_t_underline', '[u]' . t('rt_text') . '[/u]'],
            ['rt_t_strike', '[s]' . t('rt_text') . '[/s]'], ['rt_t_color', '[color=red]' . t('rt_text') . '[/color]'],
            ['rt_t_size', '[size=4]' . t('rt_text') . '[/size]'], ['rt_t_highlight', '[highlight=yellow]' . t('rt_text') . '[/highlight]'],
            ['rt_t_sub_sup', 'H[sub]2[/sub]O x[sup]2[/sup]'], ['rt_t_link', '[url=https://example.com]' . t('rt_text') . '[/url]'],
            ['rt_t_list', "[list]\n[*] " . t('rt_one') . "\n[*] " . t('rt_two') . "\n[/list]"], ['rt_t_list_num', "[list=1]\n[*] " . t('rt_one') . "\n[*] " . t('rt_two') . "\n[/list]"],
            ['rt_t_quote', '[quote=' . t('rt_name') . ']' . t('rt_text') . '[/quote]'], ['rt_t_code', '[code]' . t('rt_text') . '[/code]'],
            ['rt_t_spoiler', '[spoiler=' . t('rt_title') . ']' . t('rt_text') . '[/spoiler]'], ['rt_p_center', '[center]' . t('rt_text') . '[/center]'],
            ['rt_t_table', '[table][tr][th]A[/th][th]B[/th][/tr][tr][td]1[/td][td]2[/td][/tr][/table]'], ['rt_t_hr', '[hr]'],
        ],
        'markdown' => [
            ['rt_t_bold', '**' . t('rt_text') . '**'], ['rt_t_italic', '*' . t('rt_text') . '*'], ['rt_t_strike', '~~' . t('rt_text') . '~~'],
            ['rt_t_highlight', '==' . t('rt_text') . '=='], ['rt_t_sub_sup', 'H~2~O x^2^'], ['rt_t_link', '[' . t('rt_text') . '](https://example.com)'],
            ['rt_t_list', '- ' . t('rt_one') . "\n- " . t('rt_two')], ['rt_t_list_num', '1. ' . t('rt_one') . "\n2. " . t('rt_two')],
            ['rt_t_tasks', '- [x] ' . t('rt_one') . "\n- [ ] " . t('rt_two')], ['rt_t_quote', '> ' . t('rt_text')], ['rt_t_code', '`' . t('rt_text') . '`'],
            ['rt_t_code_block', "```\n" . t('rt_text') . "\n```"], ['rt_t_spoiler', '||' . t('rt_text') . '||'], ['rt_p_h1', '# ' . t('rt_title')],
            ['rt_t_note', "> [!NOTE]\n> " . t('rt_text')], ['rt_t_table', "| A | B |\n|---|---|\n| 1 | 2 |"], ['rt_t_hr', '---'],
            ['rt_t_escape', '\\*' . t('rt_text') . '\\*'],
        ],
    ];
    $both = ['rt_t_emoji' => ':fire: :thumbsup: :tada:', 'rt_t_mention' => '@' . t('rt_name')];
    $out = '<details class="rt-help"><summary>' . site_icon('help') . '<span>' . h(t('rt_help')) . '</span></summary><div class="rt-help-in">';
    foreach ($formats as $f) {
        $out .= '<div class="rt-help-f" data-rt-help="' . $f . '"><h3>' . h(t('rt_f_' . $f)) . '</h3><table class="rt-help-t"><thead><tr><th>' . h(t('rt_help_what'))
            . '</th><th>' . h(t('rt_help_write')) . '</th><th>' . h(t('rt_help_shows')) . '</th></tr></thead><tbody>';
        foreach (array_merge($rows[$f], array_map(null, array_keys($both), array_values($both))) as [$w, $src]) {
            $shown = $w === 'rt_t_mention' ? '<span class="rt-mention">@' . h(t('rt_name')) . '</span>' : rt_html($src, $f, false, static fn(array $ids): array => []);
            $out .= '<tr><td>' . h(t($w)) . '</td><td><code>' . nl2br(h($src), false) . '</code></td><td><div class="rt-body">' . $shown . '</div></td></tr>';
        }
        $out .= '</tbody></table></div>';
    }
    $out .= '<p class="rt-help-note">' . h(t('rt_help_note')) . '</p></div></details>';
    return $memo[$key] = $out;
}

// ---------------- emoji ----------------

// The shortcodes: a fixed map, so ":anything:" can only become one of these
function rt_emoji(): array
{
    return [
        'rocket' => '🚀', 'thumbsup' => '👍', 'thumbsdown' => '👎', 'warning' => '⚠️', 'check' => '✅', 'x' => '❌', 'fire' => '🔥',
        'star' => '⭐', 'bulb' => '💡', 'lock' => '🔒', 'unlock' => '🔓', 'eyes' => '👀', 'tada' => '🎉', 'zap' => '⚡', 'bug' => '🐛',
        'wrench' => '🔧', 'package' => '📦', 'book' => '📖', 'link' => '🔗', 'question' => '❓', 'exclamation' => '❗', 'heart' => '❤️',
        'smile' => '🙂', 'cry' => '😢', 'thinking' => '🤔', 'clap' => '👏', 'ok' => '👌', 'point_right' => '👉',
    ];
}
