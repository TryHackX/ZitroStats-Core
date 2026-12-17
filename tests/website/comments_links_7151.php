<?php
declare(strict_types=1);
// 7.15.1: the comments with links to other sites wait for a look of the moderation - which addresses count (what the
// renderer draws as a link off the site, each once) and the state a new text or an edit gets.
// Run: php tests/website/comments_links_7151.php
$_SERVER['HTTP_HOST'] = 'stats.example.org';
require __DIR__ . '/../../website/lib/util.php';
require __DIR__ . '/../../website/lib/lang.php';
require __DIR__ . '/../../website/lib/richtext.php';
require __DIR__ . '/../../website/lib/comments.php';

function cfg(string $key, $fallback = null) { return $fallback; }
function community_set(string $key) { return ['rt_formats'=>'both', 'rt_default'=>'bbcode', 'cmt_link_check'=>true][$key] ?? null; }
function has_column(string $table, string $column): bool { return true; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
    echo "[ OK ] $what\n";
}

check(rt_external_urls('[url=https://evil.example/x?a=1&b=2]here[/url]', 'bbcode') === ['https://evil.example/x?a=1&b=2'], 'a BBCode link, its address decoded');
check(rt_external_urls('see https://youtu.be/abc and again https://youtu.be/abc', 'bbcode') === ['https://youtu.be/abc'], 'a bare address, once');
check(rt_external_urls('[run](https://other.example/run)', 'markdown') === ['https://other.example/run'], 'a Markdown link');
check(rt_external_urls('[url]https://stats.example.org/index.php?p=map&map=x[/url] https://stats.example.org/', 'bbcode') === [], 'the site\'s own links do not count');
check(rt_external_urls('no link here, www.example.com stays text', 'bbcode') === [], 'no address the renderer draws as a link');
check(rt_external_urls('[url=javascript:alert(1)]x[/url]', 'bbcode') === [], 'an address the renderer refuses');
check(rt_external_urls('[code]https://in.code.example/[/code]', 'bbcode') === [], 'an address inside code');

check(comments_link_state('plain words', 'bbcode', false) === 0, 'state: no link');
check(comments_link_state('https://a.example/', 'bbcode', false) === 1, 'state: a player\'s link waits');
check(comments_link_state('https://a.example/', 'bbcode', true) === 2, 'state: the moderation\'s own link is seen');
check(comments_link_state('typo fixed https://a.example/', 'bbcode', false, 'tpyo https://a.example/', 'bbcode', 2) === 2, 'state: an edit keeping the seen address');
check(comments_link_state('https://a.example/ https://b.example/', 'bbcode', false, 'https://a.example/', 'bbcode', 2) === 1, 'state: an edit adding an address waits again');
check(comments_link_state('https://a.example/', 'bbcode', false, 'https://a.example/', 'bbcode', 1) === 1, 'state: still waiting after an edit');
check(comments_link_state('plain now', 'bbcode', false, 'https://a.example/', 'bbcode', 1) === 0, 'state: the link removed');
echo "comments_links_7151: all passed\n";
