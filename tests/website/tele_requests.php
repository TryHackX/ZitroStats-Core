<?php
// php tests/website/tele_requests.php: a member's requests for teleports (lib/tele.php, pages/my-requests.php, lib/requests.php). A
// request taken back closes its proposal, so the limit of open ones lets the next in while the daily one still counts it; the
// clean-up closes a proposal whose request is gone; a rejection keeps the member's words beside its reason; who may save a
// draft and what the limit of drafts names; they follow an account that joins another; the versions of a map also without the
// tables of the community. SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
foreach (['tele', 'game_settings', 'map_reset', 'profile_links'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';
require_once ZS_ROOT . '/pages/my-requests.php';

$bare = ($argv[2] ?? '') === 'bare';
moderation_site($argv[1] ?? 'member', ['tele_day' => 2, 'tele_open' => 1, 'tele_drafts' => 3]);
sqlite_tables(db(), 'tele.sql');
if ($bare) {
    // the objects of the maps work before the community was installed
    db()->exec('DROP TABLE zs_web_requests');
    q("INSERT INTO zs_web_tele_sets (server_id, map_name, state, data, game_text, admin, created, published, note) VALUES (1, 'ctf_Rise', 'published', '{}', '', 'root', 1, 5, 'words')");
    echo json_encode(array_map(static fn(array $v): array => [$v['state'], $v['note'], $v['reason']], tele_versions(1, 'ctf_Rise'))) . "\n";
    exit;
}

$err = [];
$set = (array) tele_clean(['v' => 2, 'pads' => [['id' => 'P1', 'angle' => 90, 'power' => 6, 'shape' => ['type' => 'circle', 'x' => 0, 'y' => 0, 'r' => 20]]]], $err) + ['geo' => ''];
same([], $err, 'the set of the test');
$owner = static fn(int $id): string => community_owner('steam:' . $id);
$me = $owner(PEOPLE['member'][0]);
$other = $owner(PEOPLE['other'][0]);
$state = static fn(int $id): string => (string) val('SELECT state FROM zs_web_tele_sets WHERE id = ?', [$id]);
$open = static fn(): int => (int) val("SELECT COUNT(*) FROM zs_web_tele_sets WHERE owner = UNHEX(?) AND state = 'proposed'", [$me]);
// a member's proposal of a map, with a request of its own or for the one given
$propose = static function (string $map, string $words, string $by, int $request = 0): array {
    if ($request === 0) {
        q("INSERT INTO zs_web_requests (server_id, kind, target, name, state, created, open_key) VALUES (1, 'tele', ?, ?, 'open', 1, ?)", [strtolower($map), $map, 'tele:' . strtolower($map)]);
        $request = (int) db()->lastInsertId();
    }
    q('INSERT INTO zs_web_request_votes (request_id, owner, created) VALUES (?, UNHEX(?), 1)', [$request, $by]);
    q("INSERT INTO zs_web_tele_sets (server_id, map_name, state, data, game_text, owner, request_id, created, note) VALUES (1, ?, 'proposed', '{}', '', UNHEX(?), ?, 1, ?)", [$map, $by, $request, $words]);
    return [$request, (int) db()->lastInsertId()];
};

// taken back by the one who asked: the request goes, its proposal waits no longer
same(t('tl_proposed', 'ctf_Rise'), tele_propose(1, 'ctf_Rise', 'tele', $set, 'by the wall'), 'a proposal is sent');
$first = row('SELECT id, request_id FROM zs_web_tele_sets');
same(1, $open(), 'it waits');
same('429 ' . t('tl_open_limit', 1), refusal(static fn() => tele_propose(1, 'ctf_Slope', 'tele', $set, '')), 'the limit of open ones');
same(t('req_withdrawn', 'ctf_Rise'), request_withdraw_mine($me, (string) $first['request_id']), 'taken back');
same([null, 'superseded', 0], [val('SELECT id FROM zs_web_requests WHERE id = ?', [$first['request_id']]), $state((int) $first['id']), $open()], 'the request is gone and nothing of it waits');
same(t('tl_proposed', 'ctf_Slope'), tele_propose(1, 'ctf_Slope', 'tele', $set, ''), 'so the next one goes');
same('409 ' . t('req_gone'), refusal(static fn() => request_withdraw_mine($me, '999')), 'a request that is not there');
$second = row("SELECT id, request_id FROM zs_web_tele_sets WHERE state = 'proposed'");
request_withdraw_mine($me, (string) $second['request_id']);
same('429 ' . t('tl_day_limit', 2), refusal(static fn() => tele_propose(1, 'ctf_Peak', 'tele', $set, '')), 'the daily limit counts what was taken back');

// one of two members takes their support back
[$shared, $mine] = $propose('ctf_Both', 'mine', $me);
[, $theirs] = $propose('ctf_Both', 'theirs', $other, $shared);
request_withdraw_mine($me, (string) $shared);
same(['superseded', 'proposed', 'open'], [$state($mine), $state($theirs), val('SELECT state FROM zs_web_requests WHERE id = ?', [$shared])], "the other one's proposal waits on");

// the page "My requests": the day of the own support, not of the one who asked first; an admin decides, not the votes
[$late] = $propose('ctf_Late', '', $other);
q('INSERT INTO zs_web_request_votes (request_id, owner, created) VALUES (?, UNHEX(?), ?)', [$late, $me, 40 * 86400]);
ob_start();
my_requests_list($me, 'open', 1);
$page = (string) ob_get_clean();
check(preg_match('~<tr id="req-' . $late . '">(.*?)</tr>~s', $page, $row) === 1, 'the request is on the page of the one who supports it');
check(str_contains($row[1], '>' . community_date(40 * 86400) . '<') && !str_contains($row[1], community_date(1)), 'with the day of the support');
check(str_contains($row[1], h(t('req_wait_hint_admin'))), 'and what it waits for');

// the clean-up: a proposal of a request that is gone or decided, not the one that waits
[$gone, $lost] = $propose('ctf_Gone', '', $me);
[$done, $late] = $propose('ctf_Done', '', $me);
q('DELETE FROM zs_web_requests WHERE id = ?', [$gone]);
q("UPDATE zs_web_requests SET state = 'approved' WHERE id = ?", [$done]);
requests_gc();
same(['superseded', 'superseded', 'proposed'], [$state($lost), $state($late), $state($theirs)], 'the clean-up closes the proposals nobody waits for');

// a rejection: its reason stands beside the member's words, for the member and the admins
[$bad, $refused] = $propose('ctf_No', 'a shortcut', $me);
$GLOBALS['role'] = 'admin';
request_decide($bad, false, 'too easy', request_actor());
$seen = static function (string $map): array { return array_map(static fn(array $v): array => [$v['state'], $v['note'], $v['reason']], tele_versions(1, $map)); };
same([['rejected', 'a shortcut', 'too easy']], $seen('ctf_No'), 'an admin reads both');
$GLOBALS['role'] = 'member';
same([['rejected', 'a shortcut', 'too easy']], $seen('ctf_No'), 'the member reads both');
$GLOBALS['role'] = 'other';
same([], $seen('ctf_No'), 'nobody else sees it');
$GLOBALS['role'] = 'member';
q("UPDATE zs_web_tele_sets SET note = 'too easy' WHERE id = ?", [$refused]);
same([['rejected', '', 'too easy']], $seen('ctf_No'), 'a reason an older version wrote over the words is not shown twice');
q("UPDATE zs_web_tele_sets SET state = 'superseded', note = 'mine' WHERE id = ?", [$refused]);
same([['superseded', 'mine', '']], array_slice($seen('ctf_No'), 0, 1), 'the reason belongs to a rejected one only');

// the drafts: who may save one, and the maps of the limit
foreach (['ctf_A', 'ctf_B', 'ctf_B'] as $map) tele_save_draft(1, $map, $set, 0);
same('429 ' . t('tl_drafts_limit', 3, 'ctf_A, ctf_B'), refusal(static fn() => tele_save_draft(1, 'ctf_C', $set, 0)), 'the limit names the maps of the drafts');
q("INSERT INTO zs_web_tele_sets (server_id, map_name, state, data, game_text, admin, created) VALUES (1, 'ctf_A', 'draft', '{}', '', 'root', 1)");
$edit = static fn(): array => array_column(tele_versions(1, 'ctf_A'), 'canEdit', 'by');
same([t('tl_by_me') => true], $edit(), 'a member saves their own draft');
$GLOBALS['role'] = 'admin';
same(['root' => true, 'Player' => false], $edit(), "an admin saves the admins' drafts, not a member's");

$kept = static fn(string $owner): int => (int) val('SELECT COUNT(*) FROM zs_web_tele_sets WHERE owner = UNHEX(?)', [$owner]);
$had = $kept($me);
member_rekey($me, str_repeat('ab', 32));
same([$had, 0], [$kept(str_repeat('ab', 32)), $kept($me)], 'an account that joins another takes its drafts and proposals along');

same('[["published","words",""]]', moderation_as(__FILE__, 'admin', 'bare'), 'the versions without the tables of the community');
echo "Requests for teleports OK\n";
