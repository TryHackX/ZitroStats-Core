<?php
// php tests/website/moderation_queues.php: what waits for a decision is the same number in the header, in the menu and in the
// pulse of an open page, from every server; the tab of the comments has what the number counts first, and its server
// filter narrows it.
// An account is found by the name its card shows.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
require ZS_ROOT . '/pages/moderate.php';
require ZS_ROOT . '/pages/talk.php';
require ZS_ROOT . '/lib/menu.php';
function sound_client_config(): ?array { return null; }
function member_profiles_note(array $viewer): void {}
function registered_map_names(int $sid, array $names): array { return array_combine(array_map('mb_strtolower', $names), $names) ?: []; }
moderation_site('moderator', ['cmt_premod' => true]);
// the card of a member shows the profile it chose, its row keeps the name of its last action
q("UPDATE zs_players SET name='Card name' WHERE server_id=1 AND profile_id=30");
q("UPDATE zs_web_members SET display='Last name' WHERE id=3");

$comment = static function (int $sid, string $words, string $state, int $link, int $author = 3): int {
    q('INSERT INTO zs_web_comments (server_id, kind, target, author_id, body, format, state, link_check, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$sid, 'map', 'some_map', $author, $words, 'bbcode', $state, $link, time()]);
    return (int) db()->lastInsertId();
};
$comment(1, 'plain one', 'visible', 0);
$comment(2, 'link two', 'visible', 1);
$comment(2, 'waits two', 'pending', 0);
$comment(3, 'link three', 'visible', 1);
$comment(9, 'link of a server that is gone', 'visible', 1);
$comment(1, 'plain newest', 'visible', 0);
q("INSERT INTO zs_web_member_ratings (owner, server_id, kind, target, voter, score, state, name, map, updated, created) SELECT owner, 1, 'map', 'm', owner, 8, 'held', 'm', 'm', 1, 1 FROM zs_web_members WHERE id=3");
foreach ([1, 2, 3] as $sid) q("INSERT INTO zs_climb_runs (server_id, run_id, map_name, account_id, player_name, status, ms) VALUES (?, 7, 'm', 30, 'x', 'pending', 9)", [$sid]);
q("INSERT INTO zs_web_content_reports (kind, target_id, author_id, reporter_id, category, snapshot, status, created) VALUES ('comment', 1, 3, 4, 'spam', 'plain one', 'open', 1)");

// the header shows the number at the first look, the pulse keeps it: both ask the same function
same(['held' => 1, 'requests' => 0, 'creports' => 1, 'runs' => 1, 'comments' => 3], moderation_queues(),
    'every server counts: not the comment of a server that is gone, nor the runs of one that decides in the game');
same(6, talk_pulse()['mod'], 'an open page keeps the same number');
same(6, person_links()['moderate'][2], 'the header shows the same number');

$tab = static function (array $query): string {
    $_GET = $query + ['s' => '1'];
    ob_start();
    reports_comments_tab(community_actor());
    return (string) ob_get_clean();
};
$words = static fn(string $html): array => array_values(array_filter(['plain one', 'link two', 'waits two', 'link three', 'gone'], static fn(string $w): bool => str_contains($html, $w)));
$html = $tab([]);
same(['plain one', 'link two', 'waits two', 'link three'], $words($html), 'the list has the comments of every server');
check(strpos($html, 'link two') < strpos($html, 'plain newest'), 'and first the three that wait');
same(['link two', 'link three'], $words($tab(['cf' => 'links'])), 'those with links');
same(['link two', 'waits two'], $words($tab(['fs' => '2'])), 'one server');
$html = $tab(['cf' => 'links', 'fs' => '3']);
same(['link three'], $words($html), 'one server and one state');
check(substr_count($html, '<span class="soc-srv">Quiet</span>') === 1, 'each comment names its server');
check(preg_match('~href="[^"]*cf=pending&amp;fs=3"~', $html) === 1 && preg_match('~href="[^"]*cf=links&amp;fs=2">Fights</a>~', $html) === 1, 'the filters keep each other');

// both names find the account
foreach (['card na', 'LAST NAME'] as $find) {
    $_GET = ['s' => '1', 'q' => $find, 'cw' => $find];
    ob_start();
    moderate_recent(community_actor());
    check(str_contains((string) ob_get_clean(), '>Card name</a>'), "the ratings of $find");
    ob_start();
    reports_moderate_tab(community_actor());
    check(str_contains((string) ob_get_clean(), 'Card name'), "the reports of $find");
}
$_GET = ['s' => '1', 'q' => 'nobody', 'cw' => 'nobody'];
ob_start();
moderate_recent(community_actor());
reports_moderate_tab(community_actor());
check(!str_contains((string) ob_get_clean(), 'Card name'), 'nobody of that name');
echo "Queues OK\n";
