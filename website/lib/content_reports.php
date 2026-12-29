<?php
declare(strict_types=1);

// reports of comments and of private messages, the queue of the moderation
// (Moderation -> Reports of content), its tab of comments and the state of an account (Account -> Account standing).
// A member reports a visible comment of somebody else, or a message of the other one in its own conversation: a
// category and a few words. One open report of one thing from one member (open_slot); "already reported" costs no
// limit. The report keeps the words as they were (and, for a message, the one before it): the moderation judges what
// was reported, even when it was edited or deleted since. The moderation closes the reports (the reporters get its
// answer), removes the words (a comment: the tombstone of the moderation, restorable; a message: "removed by the
// moderation" for both), warns the author or mutes its comments or messages; the author hears of it only with a
// reason, nobody learns who reported. A moderator sees the reports of messages only while the admin lets it
// (crep_mod_messages). Texts of the moderation are plain words with lines (no formatting, no links).

const CREP_CATEGORIES = ['spam', 'abuse', 'offensive', 'other'];
const CREP_KEEP_DAYS = 365;
const CREP_PER_PAGE = 20;
const CREP_MUTE_DAYS = [1, 3, 7, 30];

function reports_on(string $kind): bool
{
    if (!talk_ready()) return false;
    if ($kind === 'comment') return (bool) community_set('crep_comments');
    return $kind === 'message' && (bool) community_set('crep_messages') && messages_on();
}

// The reports of messages are seen by the admins, by the moderators only while the admin lets them
function reports_see_messages(): bool
{
    return is_admin() || (community_role() === 'moderator' && (bool) community_set('crep_mod_messages'));
}

// The kinds of reports the signed-in moderation handles
function reports_kinds_seen(): array
{
    if (!talk_ready() || !community_can_moderate()) return [];
    $kinds = [];
    if (comments_moderator()) $kinds[] = 'comment';
    if (reports_see_messages() && people_messages_on()) $kinds[] = 'message';
    return $kinds;
}

// The things with an open report (the badge of the moderation)
function reports_open_count(): int
{
    static $n = null;
    if ($n !== null) return $n;
    $kinds = reports_kinds_seen();
    if (!$kinds) return $n = 0;
    [$mods, $margs] = reports_mods_sql();
    return $n = (int) val("SELECT COUNT(DISTINCT kind, target_id) FROM zs_web_content_reports WHERE status='open' AND kind IN ("
        . implode(',', array_fill(0, count($kinds), '?')) . ')' . $mods, array_merge($kinds, $margs));
}

// The plain words of a report or of the moderation: no control character but the line end, trimmed, cut
function reports_plain(string $s, int $max): string
{
    $s = str_replace(["\r\n", "\r"], "\n", mb_scrub($s, 'UTF-8'));
    $s = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\x8B\x8E\x8F\xAA-\xAE]|\xE2\x81[\xA0\xA6-\xA9]|\xEF\xBB\xBF/', '', $s) ?? '';
    $s = preg_replace("/\n{3,}/", "\n\n", trim($s)) ?? '';
    return mb_substr($s, 0, $max);
}

function reports_lines(string $s): string
{
    return nl2br(h($s), false);
}

// ---------------- reporting ----------------

// The things of $kind the signed-in member reported and the moderation has not closed yet (once a page)
function reports_mine(string $kind): array
{
    static $memo = [];
    if (isset($memo[$kind])) return $memo[$kind];
    $me = people_me_id();
    if ($me <= 0) return $memo[$kind] = [];
    return $memo[$kind] = array_fill_keys(array_map('intval', array_column(rows("SELECT target_id FROM zs_web_content_reports WHERE reporter_id=? AND kind=? AND status='open'",
        [$me, $kind]), 'target_id')), true);
}

// "Report" under a comment (its bar of actions) or beside a message (its time); "Reported" while the report is open.
function reports_button(string $kind, int $id): string
{
    if (!reports_on($kind) || community_viewer() === null) return '';
    $class = $kind === 'comment' ? 'cmt-act' : 'pm-report';
    if (isset(reports_mine($kind)[$id])) {
        return '<span class="' . $class . ' crep-done" title="' . h(t('crep_done_title')) . '">' . site_icon('report') . '<span>' . h(t('crep_done')) . '</span></span>';
    }
    return '<a class="' . $class . ' crep-btn" rel="nofollow" href="' . h(url(['p'=>'talk', 'f'=>'report', 'kind'=>$kind, 'id'=>$id, 'back'=>community_here()])) . '" data-crep="'
        . $kind . '" data-crep-id="' . $id . '">' . site_icon('report') . '<span>' . h(t('crep_report')) . '</span></a>';
}

// What a report is about, as member $me may report it: ['kind', 'id', 'author', 'body', 'format', 'created',
// 'server_id', 'place' (a comment) or 'thread' and 'prev' (a message: the one before it)]
function reports_target(string $kind, int $id, int $me): array
{
    if ($kind === 'comment') {
        $c = row('SELECT * FROM zs_web_comments WHERE id=?', [$id]);
        $place = $c !== null ? comments_place_of($c) : null;
        if ($c === null || $c['state'] !== 'visible' || $place === null) throw new CommunityRefusal(404, t('cmt_gone'));
        if ((int) $c['author_id'] === $me) throw new CommunityRefusal(422, t('crep_own'));
        return ['kind'=>'comment', 'id'=>$id, 'author'=>(int) $c['author_id'], 'body'=>(string) $c['body'], 'format'=>(string) $c['format'],
            'created'=>(int) $c['created'], 'server_id'=>(int) $c['server_id'], 'place'=>$place];
    }
    if ($kind === 'message') {
        $m = row('SELECT * FROM zs_web_pm_messages WHERE id=?', [$id]);
        $t = $m !== null ? pm_thread((int) $m['thread_id']) : null;
        if ($m === null || $t === null || !pm_in($t, $me) || (string) $m['removed'] !== '' || $id <= pm_cleared($t, $me)) throw new CommunityRefusal(404, t('pm_gone'));
        if ((int) $m['sender_id'] === $me) throw new CommunityRefusal(422, t('crep_own'));
        // the message before it, for the context: never one the reporting member already deleted for good
        $prev = row('SELECT * FROM zs_web_pm_messages WHERE thread_id=? AND id<? AND id>? ORDER BY id DESC LIMIT 1', [(int) $t['id'], $id, pm_cleared($t, $me)]);
        return ['kind'=>'message', 'id'=>$id, 'author'=>(int) $m['sender_id'], 'body'=>(string) $m['body'], 'format'=>(string) $m['format'],
            'created'=>(int) $m['created'], 'server_id'=>0, 'thread'=>$t, 'prev'=>$prev];
    }
    throw new CommunityRefusal(404, t('not_found'));
}

function reports_add(array $viewer, string $kind, int $id, string $category, string $text): array
{
    if (!reports_on($kind)) throw new CommunityRefusal(403, t('crep_off'));
    if (!in_array($category, CREP_CATEGORIES, true)) throw new CommunityRefusal(422, t('crep_pick'));
    $text = reports_plain($text, 300);
    if ($category === 'other' && $text === '') throw new CommunityRefusal(422, t('crep_say_why'));
    return community_atomic(static function () use ($viewer, $kind, $id, $category, $text): array {
        $me = social_lock_me($viewer);
        $mid = (int) $me['id'];
        $tg = reports_target($kind, $id, $mid);
        // the same thing again while the first report is open: said, never counted against the limit
        if (val("SELECT 1 FROM zs_web_content_reports WHERE kind=? AND target_id=? AND reporter_id=? AND status='open' LIMIT 1", [$kind, $id, $mid])) {
            return ['already'=>true, 'message'=>t('crep_already')];
        }
        social_window($me, 'report', 3600, (int) community_set('crep_hour'));
        $prev = $tg['prev'] ?? null;
        $n = q('INSERT IGNORE INTO zs_web_content_reports (kind, target_id, server_id, author_id, reporter_id, category, text, snapshot, snapshot_format, snapshot_at,
            context, context_format, context_sender, context_at, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$kind, $id, $tg['server_id'], $tg['author'], $mid, $category, $text, $tg['body'], $tg['format'], $tg['created'],
                $prev !== null ? (string) $prev['body'] : null, $prev !== null ? (string) $prev['format'] : null, $prev !== null ? (int) $prev['sender_id'] : null,
                $prev !== null ? (int) $prev['created'] : 0, time()])->rowCount();
        if ($n === 0) return ['already'=>true, 'message'=>t('crep_already')];
        social_event($me, 'report');
        return ['already'=>false, 'message'=>t('crep_sent')];
    });
}

// p=talk&f=report: the form of a report without JavaScript (the script opens the same as a dialog)
function reports_page(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $kind = get_str('kind', 8) === 'message' ? 'message' : 'comment';
    $id = get_int('id');
    $back = get_str('back', 600);
    if (!preg_match('/^[A-Za-z0-9_.~%+=&;\-]*$/D', $back)) $back = '';
    $viewer = community_viewer();
    if ($viewer !== null) csrf_token();
    page_head(t('crep_title'), '');
    echo '<section class="card crep-page"><h1>' . site_icon('report') . h(t('crep_title')) . '</h1>';
    try {
        if (!reports_on($kind)) throw new CommunityRefusal(403, t('crep_off'));
        if ($viewer === null) throw new CommunityRefusal(401, t('soc_signin'));
        $tg = reports_target($kind, $id, people_me_id());
        $author = people_card($tg['author']);
        echo '<p class="dim">' . h(t('crep_about_' . $kind, $author['name'])) . '</p><blockquote class="crep-quote rt-body-box">'
            . h(rt_excerpt($tg['body'], $tg['format'], 400)) . '</blockquote>';
        if (isset(reports_mine($kind)[$id])) {
            echo '<p class="note">' . h(t('crep_already')) . '</p>';
        } else {
            echo reports_form($kind, $id, $back);
        }
    } catch (CommunityRefusal $e) {
        echo '<p class="note bad">' . h($e->getMessage()) . '</p>';
    }
    echo '<p><a href="' . h(community_back($back)) . '">' . site_icon('back') . ' ' . h(t('crep_back')) . '</a></p></section>';
    page_foot();
}

function reports_form(string $kind, int $id, string $back): string
{
    $out = '<form method="post" class="form crep-form" action="' . h(url(['p'=>'talk'])) . '">' . csrf_field()
        . '<input type="hidden" name="op" value="crep_add"><input type="hidden" name="kind" value="' . $kind . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<input type="hidden" name="back" value="' . h($back) . '"><fieldset class="crep-cats"><legend>' . h(t('crep_why')) . '</legend>';
    foreach (CREP_CATEGORIES as $i => $c) {
        $out .= '<label class="check"><input type="radio" name="category" value="' . $c . '"' . ($i === 0 ? ' required' : '') . '> <span><strong>' . h(t('crep_cat_' . $c))
            . '</strong><small>' . h(t('crep_cat_' . $c . '_help')) . '</small></span></label>';
    }
    return $out . '</fieldset><label>' . h(t('crep_text')) . '<textarea name="text" rows="3" maxlength="300" placeholder="' . h(t('crep_text_ph')) . '"></textarea></label>'
        . '<p class="dim small">' . h(t('crep_seen_' . $kind)) . '</p><button type="submit" class="primary">' . site_icon('report') . h(t('crep_send')) . '</button></form>';
}

// ---------------- the operations ----------------

// A member reports (POST p=talk, op crep_add)
function reports_post(array $viewer, string $op, string $back): array
{
    if ($op !== 'crep_add') throw new CommunityRefusal(400, t('failed'));
    $kind = post_str('kind', 8) === 'message' ? 'message' : 'comment';
    $r = reports_add($viewer, $kind, (int) post_str('id', 20), post_str('category', 12), (string) ($_POST['text'] ?? ''));
    return [$r + ['html'=>reports_button($kind, (int) post_str('id', 20))], $back];
}

// The moderation decides (POST p=moderate, op crep_*): an admin of the panel needs no game account for it
function reports_moderate_post(string $op): string
{
    if ($op === 'crep_reopen') return reports_reopen((int) post_str('rid', 20));
    if (!in_array($op, ['crep_close', 'crep_remove', 'crep_warn', 'crep_mute'], true)) throw new CommunityRefusal(400, t('failed'));
    return reports_act($op, post_str('kind', 8) === 'message' ? 'message' : 'comment', (int) post_str('id', 20));
}

// A moderator handles the reports of the others' contents: never its own (it would learn who reported it) nor
// another moderator's (an admin does that, as with ratings)
function reports_mods_sql(): array
{
    return is_admin() ? ['', []] : [" AND author_id NOT IN (SELECT id FROM zs_web_members WHERE role='moderator') AND author_id<>?", [people_me_id()]];
}

// The reports the signed-in moderation may know of at all, as a condition on zs_web_content_reports (also in a count:
// a number tells too): the kinds it sees, and of a moderator never those of its own or another moderator's contents.
// [sql starting with AND, its arguments]
function reports_seen_sql(): array
{
    $kinds = reports_kinds_seen();
    if (!$kinds) return [' AND 0=1', []];
    [$mods, $args] = reports_mods_sql();
    return [" AND kind IN ('" . implode("','", $kinds) . "')" . $mods, $args];
}

// May the signed-in moderation act on the reports of this thing (and on its author)?
function reports_may(string $kind, int $authorId): void
{
    if (!in_array($kind, reports_kinds_seen(), true)) throw new CommunityRefusal(403, t('mod_denied'));
    if (is_admin()) return;
    $me = people_me_id();
    if ($authorId === $me || (people_cards([$authorId])[$authorId]['role'] ?? '') === 'moderator') throw new CommunityRefusal(403, t('mod_cannot'));
}

// Close the open reports of a thing, or remove its words, warn its author or mute it (and close them): the reporters
// hear of it in their own language, with the answer of the moderation. A reason always reaches the author; words
// removed without one go quietly.
function reports_act(string $op, string $kind, int $id): string
{
    $actor = community_actor();
    $reply = reports_plain((string) ($_POST['reply'] ?? ''), 1000);
    $note = reports_plain((string) ($_POST['note'] ?? ''), 500);
    $reason = reports_plain((string) ($_POST['reason'] ?? ''), 200);
    return community_atomic(static function () use ($op, $kind, $id, $actor, $reply, $note, $reason): string {
        $open = rows("SELECT * FROM zs_web_content_reports WHERE kind=? AND target_id=? AND status='open' ORDER BY id FOR UPDATE", [$kind, $id]);
        // another moderator was quicker: nothing is done twice (one removal, one warning, one entry of the log)
        if (!$open) {
            if (!val('SELECT 1 FROM zs_web_content_reports WHERE kind=? AND target_id=? LIMIT 1', [$kind, $id])) throw new CommunityRefusal(404, t('crep_gone'));
            return t('crep_nothing_open');
        }
        $author = (int) $open[0]['author_id'];
        reports_may($kind, $author);
        $subject = community_member_by_id($author);
        $by = $actor[0] === 'admin' ? 'admin' : 'mod';
        $outcome = 'closed';
        $message = t('crep_closed_now');
        if ($op === 'crep_remove') {
            // the words the card showed are the words removed (an edit in between asks to look again)
            $now = $kind === 'comment' ? row('SELECT * FROM zs_web_comments WHERE id=? FOR UPDATE', [$id]) : row('SELECT * FROM zs_web_pm_messages WHERE id=? FOR UPDATE', [$id]);
            if ($now === null) throw new CommunityRefusal(404, t('crep_gone'));
            if (!hash_equals(sha1((string) $now['body']), post_str('sum', 40))) throw new CommunityRefusal(409, t('crep_changed'));
            if ($kind === 'comment') {
                if ($now['state'] !== 'deleted') {
                    q("UPDATE zs_web_comments SET state='deleted', deleted=?, deleted_by=?, delete_reason=? WHERE id=?", [time(), $by, $reason, $id]);
                    $place = comments_place_of($now);
                    if ($reason !== '' && $place !== null && $subject !== null) {
                        notify([(string) $subject['owner_hex']], 'cmt_removed', $place['sid'], comments_notify_target($place), $id . '|' . $reason);
                    }
                }
            } elseif (pm_remove_by_mod($id) && $reason !== '' && $subject !== null) {
                notify([(string) $subject['owner_hex']], 'pm_removed', 0, '', $reason);
            }
            community_log($actor, 'crep_remove', $subject, (int) ($open[0]['server_id'] ?? 0), $kind, (string) $id, $reason !== '' ? $reason : t('crep_silent'));
            $outcome = 'removed';
            $message = t('crep_removed_now');
        } elseif ($op === 'crep_warn') {
            if ($reason === '') throw new CommunityRefusal(422, t('crep_reason_needed'));
            if ($subject !== null) notify([(string) $subject['owner_hex']], 'warn', 0, '', $reason);
            community_log($actor, 'warn', $subject, (int) ($open[0]['server_id'] ?? 0), $kind, (string) $id, $reason);
            $outcome = 'warned';
            $message = t('crep_warned_now');
        } elseif ($op === 'crep_mute') {
            if ($subject === null) throw new CommunityRefusal(404, t('mod_no_member'));
            $days = (int) post_str('days', 4);
            $forever = post_str('days', 4) === '0';
            if (!$forever && !in_array($days, CREP_MUTE_DAYS, true)) throw new CommunityRefusal(422, t('mod_days_bad'));
            if ($forever && $actor[0] !== 'admin') throw new CommunityRefusal(403, t('mod_block_days', (int) community_set('mod_max_days')));
            $locked = row('SELECT *, HEX(owner) AS owner_hex FROM zs_web_members WHERE id=? FOR UPDATE', [$author]);
            $what = $kind === 'comment' ? 'comment' : 'pm';
            // the days chosen here would shorten a mute that lasts longer (that is done on the page of the account)
            $lasts = (int) $locked[$what . '_until'];
            if ($lasts >= ($forever ? COMMUNITY_FOREVER : time() + $days * 86400)) {
                throw new CommunityRefusal(422, t('crep_mute_longer', $lasts >= COMMUNITY_FOREVER ? t('block_forever') : community_date($lasts)));
            }
            community_block($actor, $locked, $what, $forever ? 0 : $days, $reason);
            $outcome = 'muted';
            $message = t('crep_muted_now');
        } else {
            community_log($actor, 'crep_close', $subject, (int) ($open[0]['server_id'] ?? 0), $kind, (string) $id, $reply !== '' ? mb_substr($reply, 0, 200) : '');
        }
        $ids = array_map('intval', array_column($open, 'id'));
        q("UPDATE zs_web_content_reports SET status='closed', open_slot=NULL, outcome=?, handled_type=?, handled_name=?, handled_at=?, reply=?, note=IF(?<>'', ?, note)
            WHERE id IN (" . implode(',', $ids) . ')', [$outcome, $by, mb_substr((string) $actor[2], 0, 64), time(), $reply, $note, $note]);
        // every reporter hears of it once, in its own language when it reads it (the answer is read from the report)
        $kindOf = ['closed'=>'crep_closed', 'removed'=>'crep_removed'][$outcome] ?? 'crep_handled';
        $reporters = [];
        foreach ($open as $r) $reporters[(int) $r['reporter_id']] = (int) $r['id'];
        foreach (people_cards(array_keys($reporters)) as $rid => $card) {
            if ($card['owner_hex'] !== '' && empty($card['gone'])) notify([$card['owner_hex']], $kindOf, 0, '', (string) $reporters[$rid]);
        }
        return $message;
    });
}

function reports_reopen(int $rid): string
{
    $r = row('SELECT * FROM zs_web_content_reports WHERE id=?', [$rid]);
    if ($r === null) throw new CommunityRefusal(404, t('crep_gone'));
    reports_may((string) $r['kind'], (int) $r['author_id']);
    if ($r['status'] === 'open') return t('crep_open_already');
    // the same member reported the same thing again meanwhile: that report is the open one
    $n = q("UPDATE IGNORE zs_web_content_reports SET status='open', open_slot=1, outcome='' WHERE id=? AND status='closed'", [$rid])->rowCount();
    if ($n === 0) return t('crep_open_already');
    community_log(community_actor(), 'crep_reopen', community_member_by_id((int) $r['author_id']), (int) $r['server_id'], (string) $r['kind'], (string) $r['target_id']);
    return t('crep_reopened');
}

// ---------------- the notifications ----------------

function reports_notify_view(array $n): ?array
{
    $kind = (string) $n['kind'];
    $detail = trim((string) $n['detail']);
    if ($kind === 'warn') return ['warning', t('nt_warn', $detail), url(['p'=>'account', 'tab'=>'standing'])];
    if ($kind === 'pm_removed') return ['ban', t('nt_pm_removed') . ($detail !== '' ? ' ' . t('blocked_reason', $detail) : ''), ''];
    if (!in_array($kind, ['crep_closed', 'crep_removed', 'crep_handled'], true)) return null;
    $r = row('SELECT kind, reply FROM zs_web_content_reports WHERE id=?', [(int) $detail]);
    $what = (string) ($r['kind'] ?? 'comment');
    $text = t('nt_' . $kind . '_' . ($what === 'message' ? 'message' : 'comment'));
    if ($r !== null && trim((string) $r['reply']) !== '') $text .= ' ' . t('nt_crep_reply', (string) $r['reply']);
    return ['report', $text, ''];
}

// ---------------- clean-up (community_gc) ----------------

// Closed reports leave a year after they were decided (their copies of the words with them)
function reports_gc(): void
{
    q("DELETE FROM zs_web_content_reports WHERE status='closed' AND handled_at>0 AND handled_at<? LIMIT 2000", [time() - CREP_KEEP_DAYS * 86400]);
}

// So do the answered reports of runs and of maps (lib/map_reports.php), with the hashes of who sent them. Until the rights of the
// website are given again (install.py, 7.24.1) they stay, and the rest of the clean-up goes on
function reports_answered_gc(): void
{
    foreach (['zs_web_run_reports', 'zs_web_map_reports'] as $table) {
        try {
            if (has_table($table)) q("DELETE FROM $table WHERE status<>'open' AND handled_at<? LIMIT 2000", [gmdate('Y-m-d H:i:s', time() - CREP_KEEP_DAYS * 86400)]);
        } catch (Throwable $e) {
            error_log('ZitroStats website: old reports: ' . $e->getMessage());
        }
    }
}

// ---------------- Moderation -> Reports of content ----------------

// rows of a list of the moderation (pages/moderate.php too)
const MODERATE_PER_PAGE = 50;

// Who decided, as the moderation shows it: an admin's login only to the admins
function moderate_by(string $type, string $who): string
{
    return t('by_' . $type) . ($type === 'admin' && !is_admin() ? '' : ': ' . $who);
}

function moderate_url(array $params = []): string
{
    return url(['s'=>server_id(), 'p'=>'moderate'] + $params);
}

function reports_moderate_tab(array $actor): void
{
    $kinds = reports_kinds_seen();
    if (!$kinds) {
        echo '<section class="card"><p class="dim">' . h(t('mod_denied')) . '</p></section>';
        return;
    }
    $kind = get_str('ck', 8);
    if (!in_array($kind, $kinds, true)) $kind = '';
    $status = get_str('cs', 6);
    if (!in_array($status, ['open', 'closed', 'all'], true)) $status = 'open';
    // words of the reported text, of a report or the name of the author (cw: the site never names a new parameter q);
    // ca: the contents of one author (from its page in the moderation)
    $words = trim(get_str('cw', 60));
    $by = max(0, get_int('ca'));
    $use = $kind !== '' ? [$kind] : $kinds;
    $where = 'kind IN (' . implode(',', array_fill(0, count($use), '?')) . ')' . ($status === 'all' ? '' : ' AND status=?');
    $args = array_merge($use, $status === 'all' ? [] : [$status]);
    [$mods, $margs] = reports_mods_sql();
    $where .= $mods;
    $args = array_merge($args, $margs);
    if ($by > 0) {
        $where .= ' AND author_id=?';
        $args[] = $by;
    }
    if ($words !== '') {
        $like = like($words);
        [$named, $nargs] = people_named_sql('author_id', $words);
        $where .= " AND (snapshot LIKE ? OR text LIKE ? OR $named)";
        array_push($args, $like, $like, ...$nargs);
    }
    $total = (int) val("SELECT COUNT(DISTINCT kind, target_id) FROM zs_web_content_reports WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), CREP_PER_PAGE);
    $groups = $total ? rows("SELECT kind, target_id, MAX(created) AS last, COUNT(*) AS n, SUM(status='open') AS open_n FROM zs_web_content_reports WHERE $where
        GROUP BY kind, target_id ORDER BY MAX(status='open') DESC, MAX(created) DESC LIMIT ?, ?", array_merge($args, [$off, $per])) : [];
    $keep = ['cs'=>$status, 'ck'=>$kind ?: null, 'cw'=>$words ?: null, 'ca'=>$by ?: null];
    echo '<section class="card crep-queue"><h2>' . site_icon('report') . h(t('mod_tab_creports')) . '</h2><p class="dim small">' . h(t('crep_queue_help')) . '</p>'
        . '<div class="crep-tools"><nav class="filters crep-filters" aria-label="' . h(t('crep_filters')) . '">';
    $chip = static fn(bool $on, array $q, string $label): string => '<a class="chip' . ($on ? ' on' : '') . '"' . ($on ? ' aria-current="page"' : '') . ' href="'
        . h(moderate_url(['t'=>'creports'] + $q)) . '">' . h($label) . '</a>';
    foreach (['open', 'closed', 'all'] as $s) echo $chip($s === $status, ['cs'=>$s] + $keep, t('crep_status_' . $s));
    if (count($kinds) > 1) {
        echo '<span class="crep-sep" aria-hidden="true"></span>';
        foreach (array_merge([''], $kinds) as $k) echo $chip($k === $kind, ['ck'=>$k ?: null] + $keep, t('crep_kinds_' . ($k ?: 'all')));
    }
    if ($by > 0) {
        echo '<a class="chip on" href="' . h(moderate_url(['t'=>'creports', 'ca'=>null] + $keep)) . '" title="' . h(t('crep_author_all')) . '">'
            . h(t('crep_author_only', people_card($by)['name'])) . ' ' . site_icon('reject') . '</a>';
    }
    echo '</nav><form method="get" class="crep-search" action="' . h(base_path() . 'index.php') . '" role="search">'
        . '<input type="hidden" name="s" value="' . h((string) server_scope_param()) . '"><input type="hidden" name="p" value="moderate"><input type="hidden" name="t" value="creports">'
        . '<input type="hidden" name="cs" value="' . $status . '">' . ($kind !== '' ? '<input type="hidden" name="ck" value="' . $kind . '">' : '')
        . ($by > 0 ? '<input type="hidden" name="ca" value="' . $by . '">' : '')
        . '<input type="search" name="cw" maxlength="60" value="' . h($words) . '" placeholder="' . h(t('crep_search')) . '" aria-label="' . h(t('crep_search')) . '">'
        . '<button type="submit">' . site_icon('search') . '<span class="sr-only">' . h(t('crep_search')) . '</span></button></form></div>';
    if (!$groups) {
        echo '<p class="dim">' . h(t($words !== '' ? 'crep_none_found' : 'crep_none_' . $status)) . '</p></section>';
        return;
    }
    echo '</section>';
    foreach ($groups as $g) echo reports_card($actor, (string) $g['kind'], (int) $g['target_id']);
    echo pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'creports'] + $keep);
}

// One reported thing: what it is now and what it was, every report of it, the facts of its author, the actions
function reports_card(array $actor, string $kind, int $id): string
{
    $reports = rows('SELECT * FROM zs_web_content_reports WHERE kind=? AND target_id=? ORDER BY id DESC LIMIT 50', [$kind, $id]);
    if (!$reports) return '';
    $first = $reports[count($reports) - 1];
    $authorId = (int) $first['author_id'];
    $cards = people_cards(array_merge([$authorId], array_column($reports, 'reporter_id'), array_filter([(int) ($first['context_sender'] ?? 0)])));
    $author = $cards[$authorId];
    $openN = count(array_filter($reports, static fn(array $r): bool => $r['status'] === 'open'));
    $now = $kind === 'comment' ? row('SELECT * FROM zs_web_comments WHERE id=?', [$id]) : row('SELECT * FROM zs_web_pm_messages WHERE id=?', [$id]);
    $out = '<article class="card crep-card' . ($openN ? ' open' : '') . '" id="crep-' . $id . '"><header class="crep-head">'
        . '<span class="badge ' . ($openN ? 'warn' : 'info') . '">' . h(t('crep_kind_' . $kind)) . '</span>'
        . '<span class="crep-who">' . people_avatar($author) . '<a class="soc-who" href="' . h(moderate_url(['t'=>'member', 'm'=>$authorId])) . '">' . h($author['name']) . '</a></span>';
    if ($kind === 'comment') {
        $place = $now !== null ? comments_place_of($now) : null;
        if ($place !== null) $out .= '<a class="crep-where" href="' . h(comments_place_url($place, ['c'=>$id], 'c' . $id)) . '">' . h(reports_place_words($place)) . '</a>';
    } elseif ($now !== null) {
        $t = pm_thread((int) $now['thread_id']);
        if ($t !== null) $out .= '<span class="crep-where">' . h(t('crep_to', people_card(pm_other_id($t, $authorId))['name'])) . '</span>';
    }
    $out .= '<span class="dim crep-n">' . h(t('crep_count', count($reports), $openN)) . '</span></header>';
    // the words now, and as they were reported when they changed since
    $nowBody = $now !== null ? (string) $now['body'] : '';
    $gone = $now === null || ($kind === 'comment' ? $now['state'] === 'deleted' : (string) $now['removed'] !== '');
    $out .= '<div class="crep-texts">';
    if ($kind === 'message' && $first['context'] !== null) {
        $who = $cards[(int) $first['context_sender']] ?? people_card((int) $first['context_sender']);
        $out .= '<div class="crep-text crep-context"><p class="crep-label">' . h(t('crep_before', $who['name'], community_date((int) $first['context_at']))) . '</p>'
            . rt_render((string) $first['context'], (string) $first['context_format'], true) . '</div>';
    }
    $out .= '<div class="crep-text"><p class="crep-label">' . h(t($gone ? 'crep_now_gone' : 'crep_now')) . '</p>'
        . ($gone ? '' : rt_render($nowBody, (string) $now['format'], true)) . '</div>';
    $then = reports_then($reports, $nowBody, $gone);
    if ($then !== null) {
        $out .= '<div class="crep-text crep-then"><p class="crep-label">' . h(t('crep_then', community_date((int) $then['created']))) . '</p>'
            . rt_render((string) $then['snapshot'], (string) $then['snapshot_format'], true) . '</div>';
    }
    $out .= '</div><ul class="crep-reports">';
    foreach ($reports as $r) {
        $rc = $cards[(int) $r['reporter_id']] ?? people_card((int) $r['reporter_id']);
        $out .= '<li class="crep-report ' . h((string) $r['status']) . '"><span class="badge ' . ($r['category'] === 'other' ? 'info' : 'warn') . '">' . h(t('crep_cat_' . $r['category'])) . '</span> '
            . '<span class="crep-by">' . h($rc['name']) . ' · ' . h(community_date((int) $r['created'])) . '</span>'
            . ((string) $r['text'] !== '' ? '<p class="crep-said">' . reports_lines((string) $r['text']) . '</p>' : '');
        if ($r['status'] === 'closed') {
            $out .= '<p class="dim small">' . h(t('crep_outcome_' . ($r['outcome'] ?: 'closed'))) . ' · ' . h(moderate_by((string) $r['handled_type'], (string) $r['handled_name']))
                . ' · ' . h(community_date((int) $r['handled_at'])) . '</p>' . ((string) $r['reply'] !== '' ? '<p class="crep-reply">' . reports_lines((string) $r['reply']) . '</p>' : '')
                . ((string) $r['note'] !== '' ? '<p class="crep-note">' . site_icon('note') . ' ' . reports_lines((string) $r['note']) . '</p>' : '');
            $out .= '<form method="post" class="crep-inline" action="' . h(moderate_url()) . '">' . csrf_field() . '<input type="hidden" name="op" value="crep_reopen">'
                . '<input type="hidden" name="rid" value="' . (int) $r['id'] . '"><input type="hidden" name="back" value="' . h(community_here() . '#crep-' . $id) . '">'
                . '<button type="submit" class="link small">' . h(t('crep_reopen')) . '</button></form>';
        }
        $out .= '</li>';
    }
    $out .= '</ul>';
    $can = true;
    try {
        reports_may($kind, $authorId);
    } catch (CommunityRefusal $e) {
        $can = false;
    }
    $out .= reports_author_facts($actor, $authorId, $can, '#crep-' . $id);
    if (!$can) $out .= '<p class="note">' . h(t('mod_cannot')) . '</p>';
    elseif ($openN > 0) $out .= reports_actions($actor, $kind, $id, $gone ? '' : sha1($nowBody), $gone);
    return $out . '</article>';
}

// The report (newest first in $reports) whose words, as they were reported, show beside the words now: the newest that
// differs from them. Of a thing removed since (by its author or by the moderation) the newest
// report's words, so the moderation still reads what was reported; null when there is nothing else to show.
function reports_then(array $reports, string $nowBody, bool $gone): ?array
{
    foreach ($reports as $r) {
        if ($gone ? (string) $r['snapshot'] !== '' : (string) $r['snapshot'] !== $nowBody) return $r;
    }
    return null;
}

// Where a comment is: "map X" or "run #N on X"
function reports_place_words(array $place): string
{
    return $place['kind'] === 'run' ? t('crep_where_run', $place['name'], $place['map'] ?? '') : t('crep_where_map', $place['name']);
}

// What the moderation knows of the author: its reported contents, warnings of the last year, mutes now (and the
// buttons that lift them, for whom may)
function reports_author_facts(array $actor, int $authorId, bool $can, string $anchor): string
{
    $m = community_member_by_id($authorId);
    if ($m === null) return '';
    [$seen, $seenArgs] = reports_seen_sql();
    $reports = (int) val("SELECT COUNT(DISTINCT kind, target_id) FROM zs_web_content_reports WHERE author_id=?$seen", array_merge([$authorId], $seenArgs));
    $warns = (int) val("SELECT COUNT(*) FROM zs_web_moderation_log WHERE subject_id=? AND action='warn' AND at_time>?", [$authorId, time() - 365 * 86400]);
    $out = '<div class="crep-facts"><span class="dim small">' . h(t('crep_facts', $reports, $warns)) . '</span>';
    foreach (['comment', 'pm'] as $w) {
        $until = (int) ($m[$w . '_until'] ?? 0);
        if ($until <= time()) continue;
        $out .= '<span class="badge bad">' . h(t('mod_blocked_' . $w, $until >= COMMUNITY_FOREVER ? t('block_forever') : community_date($until))) . '</span>';
        if ($can && ($actor[0] === 'admin' || (string) $m[$w . '_by'] !== 'admin')) {
            $out .= '<form method="post" class="crep-inline" action="' . h(moderate_url()) . '">' . csrf_field() . '<input type="hidden" name="op" value="unblock">'
                . '<input type="hidden" name="what" value="' . $w . '"><input type="hidden" name="m" value="' . $authorId . '">'
                . '<input type="hidden" name="back" value="' . h(community_here() . $anchor) . '"><button type="submit" class="link small">' . site_icon('unlock') . h(t('mod_unblock_' . $w)) . '</button></form>';
        }
    }
    return $out . '</div>';
}

function reports_actions(array $actor, string $kind, int $id, string $sum, bool $gone): string
{
    $back = h(community_here() . '#crep-' . $id);
    $days = '';
    foreach (CREP_MUTE_DAYS as $d) {
        if ($actor[0] !== 'admin' && $d > (int) community_set('mod_max_days')) continue;
        $days .= '<option value="' . $d . '"' . ($d === 3 ? ' selected' : '') . '>' . h(t('n_days', $d)) . '</option>';
    }
    if ($actor[0] === 'admin') $days .= '<option value="0">' . h(t('block_forever')) . '</option>';
    $mute = $actor[0] === 'admin' || (bool) community_set('mod_block');
    return '<form method="post" class="form crep-actions" action="' . h(moderate_url()) . '">' . csrf_field()
        . '<input type="hidden" name="kind" value="' . $kind . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="sum" value="' . $sum . '">'
        . '<input type="hidden" name="back" value="' . $back . '"><div class="crep-grid">'
        . '<label class="wide">' . h(t('crep_reply')) . '<textarea name="reply" rows="2" maxlength="1000" placeholder="' . h(t('crep_reply_ph')) . '"></textarea></label>'
        . '<label class="' . ($mute ? 'crep-reason' : 'wide') . '">' . h(t('crep_reason')) . '<input name="reason" maxlength="200" required placeholder="' . h(t('crep_reason_ph')) . '"></label>'
        . ($mute ? '<label>' . h(t('crep_mute_for')) . '<select name="days">' . $days . '</select></label>' : '')
        . '<label class="wide">' . h(t('crep_note')) . '<input name="note" maxlength="500" placeholder="' . h(t('crep_note_ph')) . '"></label></div>'
        // only a warning needs the reason: the browser asks for it before anything typed is lost
        . '<div class="mod-actions-row">'
        . '<button type="submit" name="op" value="crep_close" formnovalidate data-safe data-confirm="' . h(t('crep_close_q')) . '">' . site_icon('check') . h(t('crep_close')) . '</button>'
        . ($gone ? '' : '<button type="submit" name="op" value="crep_remove" class="bad" formnovalidate data-confirm="' . h(t('crep_remove_q_' . $kind)) . '">' . site_icon('delete') . h(t('crep_remove')) . '</button>')
        . '<button type="submit" name="op" value="crep_warn" data-confirm="' . h(t('crep_warn_q')) . '">' . site_icon('warn') . h(t('crep_warn')) . '</button>'
        . ($mute ? '<button type="submit" name="op" value="crep_mute" class="bad" formnovalidate data-confirm="' . h(t('crep_mute_q_' . $kind)) . '">' . site_icon('mute') . h(t('crep_mute_' . $kind)) . '</button>' : '')
        . '</div></form>';
}

// ---------------- Moderation -> Comments ----------------

function reports_comments_tab(): void
{
    if (!comments_moderator()) {
        echo '<section class="card"><p class="dim">' . h(t('mod_denied')) . '</p></section>';
        return;
    }
    $servers = registered_servers();
    $fs = isset($servers[get_int('fs')]) ? get_int('fs') : 0;
    // "links": the comments with links to other sites
    $links = comments_links_on();
    $filters = array_merge(['all', 'pending', 'removed', 'reported'], $links ? ['links'] : []);
    $f = get_str('cf', 8);
    if (!in_array($f, $filters, true)) $f = 'all';
    // "reported": only the reports this moderation may know of (inside EXISTS kind and author_id are the report's)
    [$seen, $seenArgs] = $f === 'reported' ? reports_seen_sql() : ['', []];
    $where = 'c.' . comments_servers_sql($fs) . ' AND ' . ['all'=>"c.state<>'deleted'", 'pending'=>"c.state='pending'",
        'removed'=>"c.state='deleted' AND c.deleted_by IN ('mod','admin')",
        'reported'=>"EXISTS (SELECT 1 FROM zs_web_content_reports r WHERE r.kind='comment' AND r.target_id=c.id$seen)",
        'links'=>"c.state<>'deleted' AND c.link_check>0"][$f];
    $total = (int) val("SELECT COUNT(*) FROM zs_web_comments c WHERE $where", $seenArgs);
    [$off, $pages, $page, $per] = paging($total, get_int('page', 1), MODERATE_PER_PAGE);
    // what the number in the menu counts stands first
    $items = $total ? rows("SELECT c.* FROM zs_web_comments c WHERE $where ORDER BY (" . reports_comments_where() . ') DESC, c.id DESC LIMIT ?, ?',
        array_merge($seenArgs, [$off, $per])) : [];
    echo '<section class="card cmt-mod"><h2>' . site_icon('comments') . h(t('mod_tab_comments')) . '</h2><nav class="filters crep-filters" aria-label="' . h(t('crep_filters')) . '">';
    $chip = static fn(bool $on, array $q, string $label): string => '<a class="chip' . ($on ? ' on' : '') . '"' . ($on ? ' aria-current="page"' : '') . ' href="'
        . h(moderate_url(['t'=>'comments'] + $q)) . '">' . h($label) . '</a>';
    foreach ($filters as $k) echo $chip($k === $f, ['cf'=>$k, 'fs'=>$fs ?: null], t('cmtm_' . $k));
    if (count($servers) > 1) {
        echo '<span class="crep-sep" aria-hidden="true"></span>' . $chip($fs === 0, ['cf'=>$f], t('list_all_servers'));
        foreach ($servers as $sid => $srv) echo $chip($sid === $fs, ['cf'=>$f, 'fs'=>$sid], (string) $srv['name']);
    }
    echo '</nav>';
    if (!$items) {
        echo '<p class="dim">' . h(t('cmtm_none')) . '</p></section>';
        return;
    }
    $cards = people_cards(array_column($items, 'author_id'));
    $ctx = comments_ctx();
    echo '<ul class="cmtm-list">';
    foreach ($items as $c) {
        $id = (int) $c['id'];
        $a = $cards[(int) $c['author_id']];
        $place = comments_place_of($c);
        $state = $c['state'] === 'pending' ? '<span class="badge warn">' . h(t('cmt_pending')) . '</span>'
            : ($c['state'] === 'deleted' ? '<span class="badge bad">' . h(t('cmt_removed_mod')) . '</span>' : '');
        $linkWait = $links && $c['state'] !== 'deleted' && (int) ($c['link_check'] ?? 0) === 1;
        if ($linkWait) $state .= '<span class="badge warn">' . h(t('cmt_link_wait')) . '</span>';
        echo '<li class="cmtm-item" id="cm-' . $id . '"><div class="cmtm-head">' . people_avatar($a) . '<a class="soc-who" href="' . h(moderate_url(['t'=>'member', 'm'=>(int) $a['id']])) . '">'
            . h($a['name']) . '</a>' . $state . ($place !== null ? '<a class="dim small" href="' . h(comments_place_url($place, ['c'=>$id], 'c' . $id)) . '">'
            . h(reports_place_words($place)) . '</a>' : '') . (count($servers) > 1 ? '<span class="soc-srv">' . h((string) $servers[(int) $c['server_id']]['name']) . '</span>' : '')
            . soc_time((int) $c['created'], 'dim small') . '</div>'
            . '<div class="cmtm-body">' . ($c['state'] === 'deleted' && (string) $c['deleted_by'] === 'author' ? '' : rt_render((string) $c['body'], (string) $c['format'], true)) . '</div>';
        if ($c['state'] === 'deleted' && (string) $c['delete_reason'] !== '') echo '<p class="dim small">' . h(t('blocked_reason', (string) $c['delete_reason'])) . '</p>';
        if (comments_mod_over((int) $c['author_id'], $ctx)) {
            $back = h(community_here() . '#cm-' . $id);
            $form = static fn(string $op, string $inner, string $extra = ''): string => '<form method="post" class="crep-inline" action="' . h(moderate_url()) . '">' . csrf_field()
                . '<input type="hidden" name="op" value="' . $op . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="back" value="' . $back . '">' . $extra . $inner . '</form>';
            echo '<div class="mod-actions-row">';
            if ($c['state'] === 'pending') echo $form('cmt_approve', '<button type="submit" class="small">' . site_icon('check') . h(t('cmt_approve')) . '</button>');
            elseif ($linkWait) echo $form('cmt_linkok', '<button type="submit" class="small">' . site_icon('check') . h(t('cmt_link_ok')) . '</button>');
            if ($c['state'] !== 'deleted') {
                echo $form('cmt_remove', '<input name="reason" maxlength="255" required placeholder="' . h(t('cmt_remove_reason')) . '" aria-label="' . h(t('cmt_remove_reason')) . '">'
                    . '<button type="submit" class="small bad">' . site_icon('delete') . h(t('cmt_remove')) . '</button>');
            } elseif (comments_can_restore($c)) {
                echo $form('cmt_restore', '<button type="submit" class="small">' . site_icon('restore') . h(t('cmt_restore')) . '</button>');
            }
            echo '</div>';
        }
        echo '</li>';
    }
    echo '</ul>' . pager($page, $pages, ['s'=>server_id(), 'p'=>'moderate', 't'=>'comments', 'cf'=>$f, 'fs'=>$fs ?: null]) . '</section>';
}

function reports_comments_count(): int
{
    if (!comments_moderator()) return 0;
    return (int) val('SELECT COUNT(*) FROM zs_web_comments WHERE ' . reports_comments_where());
}

// the comments that wait for their approval, and those whose links to other sites wait for a look
function reports_comments_where(): string
{
    return comments_servers_sql() . " AND (state='pending'" . (comments_links_on() ? " OR (link_check=1 AND state<>'deleted')" : '') . ')';
}

// ---------------- Moderation -> one account ----------------

// Its latest comments, the reports of its contents and its warnings of the last year
function reports_member_section(array $m): string
{
    $id = (int) $m['id'];
    $out = '<section class="card mod-social"><h2>' . site_icon('comments') . h(t('crep_member_title')) . '</h2>';
    if (comments_moderator()) {
        $total = (int) val('SELECT COUNT(*) FROM zs_web_comments WHERE author_id=?', [$id]);
        $items = $total ? rows('SELECT * FROM zs_web_comments WHERE author_id=? ORDER BY id DESC LIMIT 10', [$id]) : [];
        $out .= '<h3>' . h(t('crep_member_comments', fmt_num($total))) . '</h3>';
        if (!$items) $out .= '<p class="dim">' . h(t('cmtm_none')) . '</p>';
        else {
            $out .= '<ul class="cmtm-list compact">';
            foreach ($items as $c) {
                $place = comments_place_of($c);
                $state = $c['state'] === 'pending' ? '<span class="badge warn">' . h(t('cmt_pending')) . '</span>'
                    : ($c['state'] === 'deleted' ? '<span class="badge ' . ((string) $c['deleted_by'] === 'author' ? 'info' : 'bad') . '">'
                        . h(t((string) $c['deleted_by'] === 'author' ? 'crep_deleted_author' : 'cmt_removed_mod')) . '</span>' : '');
                $words = $c['state'] === 'deleted' && (string) $c['deleted_by'] === 'author' ? '' : rt_excerpt((string) $c['body'], (string) $c['format'], 160);
                $out .= '<li class="cmtm-item"><div class="cmtm-head">' . $state . ($place !== null ? '<a href="' . h(comments_place_url($place, ['c'=>(int) $c['id']], 'c' . (int) $c['id']))
                    . '">' . h(reports_place_words($place)) . '</a>' : '') . soc_time((int) $c['created'], 'dim small') . '</div>'
                    . ($words !== '' ? '<p class="cmtm-excerpt">' . h($words) . '</p>' : '') . '</li>';
            }
            $out .= '</ul>';
        }
    }
    if (reports_kinds_seen()) {
        [$seen, $seenArgs] = reports_seen_sql();
        $r = row("SELECT COUNT(DISTINCT kind, target_id) AS n, COUNT(DISTINCT IF(status='open', CONCAT(kind, target_id), NULL)) AS open_n FROM zs_web_content_reports WHERE author_id=?$seen",
            array_merge([$id], $seenArgs));
        $out .= '<h3>' . h(t('crep_member_reports')) . '</h3><p>' . h(t('crep_member_reports_n', (int) $r['n'], (int) $r['open_n']))
            . ((int) $r['n'] > 0 ? ' · <a href="' . h(moderate_url(['t'=>'creports', 'cs'=>'all', 'ca'=>$id])) . '">' . h(t('crep_member_reports_see')) . '</a>' : '') . '</p>';
    }
    $warns = rows("SELECT at_time, actor_type, actor_name, detail FROM zs_web_moderation_log WHERE subject_id=? AND action='warn' AND at_time>? ORDER BY id DESC LIMIT 20",
        [$id, time() - 365 * 86400]);
    $out .= '<h3>' . h(t('acst_warns')) . '</h3>';
    if (!$warns) $out .= '<p class="dim">' . h(t('crep_member_no_warns')) . '</p>';
    else {
        $out .= '<ul class="acst-list">';
        foreach ($warns as $w) {
            $out .= '<li><span class="dim small">' . h(community_date((int) $w['at_time'])) . ' · ' . h(moderate_by((string) $w['actor_type'], (string) $w['actor_name'])) . '</span>'
                . '<p>' . reports_lines((string) $w['detail']) . '</p></li>';
        }
        $out .= '</ul>';
    }
    return $out . '</section>';
}

// ---------------- Account -> Account standing ----------------

// The blocks and mutes of the member now and its warnings of the last year: [what => [until, reason]], [[at, reason]]
function reports_standing(?array $member): array
{
    if ($member === null) return [[], []];
    $now = time();
    $active = [];
    foreach (['rate', 'fav', 'chat', 'comment', 'pm'] as $w) {
        $until = (int) ($member[$w . '_until'] ?? 0);
        if ($until > $now) $active[$w] = [$until, (string) ($member[$w . '_reason'] ?? '')];
    }
    $warns = talk_ready() ? rows("SELECT at_time, detail FROM zs_web_moderation_log WHERE subject_id=? AND action='warn' AND at_time>? ORDER BY id DESC LIMIT 50",
        [(int) $member['id'], $now - 365 * 86400]) : [];
    return [$active, $warns];
}

function reports_standing_tab(?array $member): void
{
    [$active, $warns] = reports_standing($member);
    echo '<h1>' . site_icon('standing') . h(t('acst_title')) . '</h1><section class="card acst">';
    if (!$active && !$warns) {
        echo '<p class="dim">' . h(t('acst_clean')) . '</p></section>';
        return;
    }
    if ($active) {
        echo '<h2>' . h(t('acst_active')) . '</h2><ul class="acst-list">';
        foreach ($active as $w => [$until, $reason]) {
            echo '<li><span class="badge bad">' . h(t('acst_what_' . $w)) . '</span> ' . h($until >= COMMUNITY_FOREVER ? t('block_forever') : t('acst_until', community_date($until)))
                . ($reason !== '' ? '<p class="dim small">' . h(t('blocked_reason', $reason)) . '</p>' : '') . '</li>';
        }
        echo '</ul>';
    }
    if ($warns) {
        echo '<h2>' . h(t('acst_warns')) . '</h2><ul class="acst-list">';
        foreach ($warns as $wr) echo '<li><span class="dim small">' . h(community_date((int) $wr['at_time'])) . '</span><p>' . reports_lines((string) $wr['detail']) . '</p></li>';
        echo '</ul>';
    }
    echo '<p class="dim small">' . h(t('acst_help')) . '</p></section>';
}
