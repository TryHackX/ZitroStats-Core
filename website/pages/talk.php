<?php
declare(strict_types=1);

// p=talk (7.6.0): the operations of comments, friends, blocks, the social settings and the reports of contents
// (POST), the preview of the editor, and what the scripts ask for (GET, JSON): the pulse of the badges, more comments,
// the source of a comment to edit, names for a mention, players to invite or to write to. Without JavaScript every
// form comes back to its place with a message (the report of a content has its own page: f=report).

function page_talk(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        talk_post();
        return;
    }
    $f = get_str('f', 12);
    if ($f === 'report' && function_exists('reports_page')) {
        reports_page();
        return;
    }
    talk_get($f);
}

function talk_json(int $status, array $out): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    while (ob_get_level() > 0) ob_end_clean();
    echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    exit;
}

// Where a form comes back to: a query of this site and an anchor of a known kind
function talk_back(): string
{
    [$q, $anchor] = array_pad(explode('#', (string) ($_POST['back'] ?? ''), 2), 2, '');
    $url = community_back(strlen($q) <= 600 ? $q : '');
    return $url . (preg_match('/^(?:c[0-9]{1,20}|comments|fr-[a-z]{1,12}|soc-[a-z\-]{1,20}|pm-[0-9]{1,20}|crep-[0-9]{1,20})$/D', $anchor) ? '#' . $anchor : '');
}

function talk_post(): void
{
    $json = strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    $back = talk_back();
    $status = 200;
    $out = [];
    try {
        if (!talk_ready()) throw new CommunityRefusal(503, t('community_off'));
        if (!csrf_ok()) throw new CommunityRefusal(403, t('form_expired'));
        $op = post_str('op', 16);
        $viewer = community_viewer();
        // an admin of the panel moderates comments without a game account of its own
        $modOp = in_array($op, ['cmt_approve', 'cmt_remove', 'cmt_restore'], true);
        if ($viewer === null && !($modOp && is_admin())) throw new CommunityRefusal(401, t('soc_signin'));
        if ($op === 'preview') {
            if (!social_quick_ok('preview', (int) community_set('rt_preview_min'), 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
            $place = post_str('place', 8) === 'pm' ? 'pm' : 'comment';
            $body = rt_read_body($place);
            $format = rt_format_in(post_str('format', 8));
            $canonical = rt_mentions_canonical($body, $format);
            // 7.7.0 (audit WWW-17): the size first, on the source: a text that could not be saved is not drawn; the
            // links are counted once (the preview and the check of the limits share the count)
            $sized = trim($body) === '' ? null : rt_size_problem($canonical, $place);
            if ($sized !== null) {
                $out = ['html'=>'', 'problem'=>$sized, 'links'=>0];
            } else {
                $me = people_me();
                $html = rt_render($canonical, $format, $place === 'comment' && people_is_new((array) $me) && !comments_moderator());
                $links = rt_link_count(rt_html($canonical, $format, false, static fn(array $ids): array => []));
                $out = ['html'=>$html !== '' ? $html : '<p class="dim">' . h(t('rt_preview_empty')) . '</p>',
                    'problem'=>trim($body) === '' ? null : rt_problem($canonical, $format, $place, $links), 'links'=>$links];
            }
        } elseif (str_starts_with($op, 'cmt_')) {
            [$out, $back] = talk_comment_op($viewer, $op, $back);
        } elseif (in_array($op, ['fr_ask', 'fr_accept', 'fr_decline', 'fr_cancel', 'fr_remove', 'blk_block', 'blk_unblock'], true)) {
            $other = people_member_from_request($_POST);
            if ($other === null) throw new CommunityRefusal(404, t('soc_no_member'));
            $r = people_op($viewer, substr($op, strpos($op, '_') + 1), $other);
            // the buttons drawn again keep the way back of the page they are on (not this address)
            $out = $r + ['html'=>post_str('pick', 8) !== '' ? people_buttons((int) $other['id'], post_str('pick', 8), '', (string) ($_POST['back'] ?? '')) : ''];
        } elseif ($op === 'soc_prefs') {
            $out = ['message'=>talk_prefs($viewer)];
        } elseif ($op === 'nt_prefs') {
            // 7.8.0: Account -> Privacy -> Notifications (lib/notify_prefs.php)
            if (!notify_prefs_ready()) throw new CommunityRefusal(503, t('community_off'));
            if (!social_quick_ok('ntprefs', 30, 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
            notify_prefs_save($viewer);
            $out = ['message'=>t('ntp_saved')];
        } elseif ($op === 'snd_prefs') {
            // 7.6.0: Account -> Sounds (pages/sounds.php)
            require_once __DIR__ . '/sounds.php';
            $out = ['message'=>talk_sound_prefs($viewer)];
        } elseif (str_starts_with($op, 'crep_') && function_exists('reports_post')) {
            [$out, $back] = reports_post($viewer, $op, $back);
        } else {
            throw new CommunityRefusal(400, t('failed'));
        }
    } catch (CommunityRefusal $e) {
        $status = $e->status;
        $out = ['error'=>$e->getMessage()];
        if ($e->retry > 0) {
            header('Retry-After: ' . $e->retry);
            $out['retry'] = $e->retry;
        }
    }
    if ($json) talk_json($status, $out);
    if (isset($out['error'])) flash('bad', $out['error']);
    elseif (($out['message'] ?? '') !== '') flash('ok', $out['message']);
    redirect($back);
}

// The operations of comments: [answer, the way back]
function talk_comment_op(?array $viewer, string $op, string $back): array
{
    $id = (int) post_str('id', 20);
    if ($op === 'cmt_post' || $op === 'cmt_edit') {
        $body = rt_read_body('comment');
        $format = post_str('format', 8);
        if ($op === 'cmt_post') {
            $place = comments_place_from(post_str('kind', 4), post_str('target', 330));
            if ($place === null) throw new CommunityRefusal(404, t('cmt_no_place'));
            $r = comments_post($viewer, $place, (int) post_str('parent', 20), $body, $format);
            $c = row('SELECT * FROM zs_web_comments WHERE id=?', [$r['id']]);
            $html = $c !== null ? comments_article($place, $c, 0, comments_ctx($r['member'])) : '';
            $message = t($r['state'] === 'pending' ? 'cmt_waits' : 'cmt_sent');
            return [['message'=>$message, 'id'=>$r['id'], 'state'=>$r['state'], 'html'=>$html], comments_place_url($place, ['c'=>$r['id']], 'c' . $r['id'])];
        }
        $r = comments_edit($viewer, $id, $body, $format, post_str('reason', 255));
        $c = row('SELECT * FROM zs_web_comments WHERE id=?', [$id]);
        $html = $c !== null && $r['place'] !== null ? comments_article($r['place'], $c, talk_my_vote($id, (int) $r['member']['id']), comments_ctx($r['member'])) : '';
        return [['message'=>t($r['changed'] ? 'cmt_saved' : 'cmt_unchanged'), 'id'=>$id, 'html'=>$html], $back];
    }
    if ($op === 'cmt_delete') {
        $r = comments_delete($viewer, $id);
        $c = $r['gone'] ? null : row('SELECT * FROM zs_web_comments WHERE id=?', [$id]);
        $html = $c !== null && $r['place'] !== null ? comments_article($r['place'], $c, 0, comments_ctx()) : '';
        return [['message'=>t('cmt_deleted'), 'id'=>$id, 'gone'=>$r['gone'], 'html'=>$html], $back];
    }
    if ($op === 'cmt_vote') {
        $r = comments_vote($viewer, $id, (int) post_str('vote', 2));
        return [$r + ['message'=>'', 'id'=>$id, 'words'=>t('cmt_votes_detail', $r['ups'] ?? 0, $r['downs'] ?? 0)], $back];
    }
    if (in_array($op, ['cmt_approve', 'cmt_remove', 'cmt_restore'], true)) {
        $r = comments_moderate($op, $id, post_str('reason', 255));
        $c = row('SELECT * FROM zs_web_comments WHERE id=?', [$id]);
        $html = $c !== null && $r['place'] !== null ? comments_article($r['place'], $c, 0, comments_ctx()) : '';
        return [['message'=>$r['message'], 'id'=>$id, 'html'=>$html], $back];
    }
    if ($op === 'cmt_purge_mine') {
        if (post_str('confirm', 1) !== '1') throw new CommunityRefusal(422, t('confirm_needed'));
        return [['message'=>t('cmt_purged', comments_purge_mine($viewer))], $back];
    }
    throw new CommunityRefusal(400, t('failed'));
}

function talk_my_vote(int $comment, int $member): int
{
    return (int) (val('SELECT vote FROM zs_web_comment_votes WHERE comment_id=? AND member_id=?', [$comment, $member]) ?? 0);
}

// The social settings of Privacy: the profile shown, who may write, who may invite, what comments notify
// The member's choices of Account -> Privacy: who may write, who may invite, the notifications of comments (the boxes
// of the form, cn_form marks it) and the profile shown at its texts. Only what the form has changes: a part of the
// site the admin turned off keeps the member's choice for when it comes back.
function talk_prefs(array $viewer): string
{
    $set = [];
    $args = [];
    if (isset($_POST['pm_who'])) {
        $pm = post_str('pm_who', 8);
        $set[] = 'pm_who=?';
        $args[] = in_array($pm, ['all', 'friends', 'nobody'], true) ? $pm : null;
    }
    if (isset($_POST['fr_who'])) {
        $set[] = 'fr_who=?';
        $args[] = post_str('fr_who', 8) === 'nobody' ? 'nobody' : null;
    }
    if (isset($_POST['cn_form'])) {
        $bits = 0;
        foreach (CMT_BITS as $name => $bit) {
            if (isset($_POST['cn_' . $name])) $bits |= $bit;
        }
        $set[] = 'cmt_notify=?';
        $args[] = $bits === array_sum(CMT_BITS) ? null : $bits;
    }
    // 7.6.0: new messages told in the game (the box of the form; pg_form marks it)
    if (isset($_POST['pg_form']) && has_column('zs_web_members', 'pm_game')) {
        $set[] = 'pm_game=?';
        $args[] = isset($_POST['pm_game']) ? 1 : 0;
    }
    [$sid, $pid] = array_map('intval', array_pad(explode(':', post_str('profile', 24)), 2, '0'));
    foreach ($viewer['profiles'] as $p) {
        if ($pid > 0 && (int) $p['server_id'] === $sid && (int) $p['profile_id'] === $pid) {
            $set[] = 'social_sid=?, social_pid=?';
            array_push($args, $sid, $pid);
            break;
        }
    }
    if (!$set) return t('soc_prefs_saved');
    community_atomic(static function () use ($viewer, $set, $args): void {
        $m = social_lock_me($viewer);
        q('UPDATE zs_web_members SET ' . implode(', ', $set) . ' WHERE id=?', array_merge($args, [(int) $m['id']]));
    });
    return t('soc_prefs_saved');
}

function talk_get(string $f): void
{
    // the background asks often: the session is closed at once (nothing here writes it, and an admin's session is
    // not kept alive by it)
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    // 7.7.0 (audit WWW-13): switched off says so ('off'), so the scripts stop asking; any other 503 passes
    if (!talk_ready()) talk_json(503, ['error'=>t('community_off'), 'off'=>true]);
    try {
        if ($f === 'pulse') talk_json(200, talk_pulse());
        if ($f === 'cmt_more') talk_json(200, talk_more());
        if ($f === 'cmt_source') {
            $c = row('SELECT * FROM zs_web_comments WHERE id=?', [get_int('id')]);
            $ctx = comments_ctx();
            $why = $c === null ? t('cmt_gone') : (!comments_on((string) $c['kind']) ? t('cmt_off') : comments_can_edit($c, $ctx));
            if ($why !== null) throw new CommunityRefusal(403, $why);
            talk_json(200, ['body'=>rt_source_for_edit((string) $c['body'], (string) $c['format']), 'format'=>(string) $c['format'],
                'mod'=>$ctx['me'] !== (int) $c['author_id']]);
        }
        if ($f === 'names' || $f === 'people') {
            if (community_viewer() === null) throw new CommunityRefusal(401, t('soc_signin'));
            if (!social_quick_ok($f, $f === 'names' ? 90 : 60, 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
            talk_json(200, $f === 'names' ? ['people'=>talk_names()] : talk_people());
        }
    } catch (CommunityRefusal $e) {
        if ($e->retry > 0) header('Retry-After: ' . $e->retry);
        talk_json($e->status, ['error'=>$e->getMessage(), 'retry'=>$e->retry]);
    }
    talk_json(404, ['error'=>t('not_found')]);
}

// The badges: unread messages, notifications, invitations, open reports (the moderation)
function talk_pulse(): array
{
    if (!social_quick_ok('pulse', 600, 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
    $viewer = community_viewer();
    if ($viewer === null) return ['signed'=>false];
    // the profiles of the game of the member, for the game's notices of new messages (lib/member_profiles.php)
    member_profiles_note($viewer);
    // mod: what the badge of the moderation counts (lib/layout.php): open requests and open reports of contents
    $mod = community_can_moderate() ? requests_open_count() + (function_exists('reports_open_count') ? reports_open_count() : 0) : null;
    // 7.6.0: snd, for a member who hears sounds (lib/sounds.php): the parts of the totals that have sounds of their own
    return ['signed'=>true, 'pm'=>function_exists('messages_unread_count') && people_messages_on() ? messages_unread_count() : 0,
        'nt'=>notifications_ready() ? notify_unread() : 0, 'fr'=>people_friends_on() ? people_incoming_count() : 0] + ($mod !== null ? ['mod'=>$mod] : [])
        + (sound_client_config() !== null ? ['snd'=>sound_pulse_counts($viewer)] : []);
}

// More comments: the next replies of a comment, or the next roots of a place (without the ones shown)
function talk_more(): array
{
    $ctx = comments_ctx();
    if (!comments_readable()) throw new CommunityRefusal(401, t('cmt_signin_read'));
    $parent = get_int('parent');
    if ($parent > 0) {
        $p = row('SELECT * FROM zs_web_comments WHERE id=?', [$parent]);
        $place = $p !== null ? comments_place_of($p) : null;
        if ($place === null || (int) $p['server_id'] !== server_id() || !comments_on($place['kind'])) throw new CommunityRefusal(404, t('cmt_gone'));
        $root = (int) ($p['root_id'] ?? 0) ?: $parent;
        $tree = comments_outline([$root], $ctx);
        $after = get_int('after');
        $kids = array_values(array_filter($tree[$parent]['kids'] ?? [], static fn(int $k): bool => $k > $after));
        $next = array_slice($kids, 0, 20);
        $picked = [];
        foreach ($next as $k) comments_pick($tree, $k, CMT_CHILDREN, $picked);
        [$rows, $votes] = comments_load(array_keys($picked), $ctx);
        $html = '';
        foreach ($next as $k) {
            if (isset($rows[$k])) $html .= comments_node($place, $tree, $rows, $votes, $k, $ctx, CMT_CHILDREN, $picked);
        }
        $rest = count($kids) - count($next);
        if ($rest > 0) {
            $html .= '<a class="cmt-more" data-cmt-more="' . $parent . '" data-cmt-after="' . (int) end($next) . '" href="'
                . h(comments_place_url($place, ['c'=>$parent], 'c' . $parent)) . '">' . site_icon('expand') . h(t('cmt_more_replies', $rest)) . '</a>';
        }
        return ['html'=>$html];
    }
    $place = comments_place_from(get_str('kind', 4), get_str('target', 330));
    if ($place === null || !comments_on($place['kind'])) throw new CommunityRefusal(404, t('cmt_no_place'));
    $sort = get_str('sort', 4);
    if (!in_array($sort, CMT_SORTS, true)) $sort = (string) community_set('cmt_sort');
    $exclude = array_slice(array_values(array_filter(array_map('intval', explode(',', get_str('exclude', 6000))))), 0, 500);
    // the last thread shown: the next ones go on from it (an older page sends only the list it shows)
    [$roots, $more] = comments_roots($place, $sort, 0, (int) community_set('cmt_per_page'), $exclude, $ctx, max(0, get_int('after', 0)));
    return ['html'=>comments_roots_html($place, $roots, $ctx), 'more'=>$more];
}

// Hints of a mention: the people of the thread, friends, then members by their names (at most 8)
function talk_names(): array
{
    $q = trim(get_str('who', 40));
    if (mb_strlen($q) < 2) return [];
    $me = people_me_id();
    $ids = [];
    // in a conversation its other member first
    $with = get_int('with');
    if ($with > 0 && $me > 0 && pm_thread_with($me, $with) !== null) $ids[] = $with;
    $place = comments_place_from(get_str('kind', 4), get_str('target', 330));
    if ($place !== null) {
        // (GROUP BY, not DISTINCT: MySQL 8 refuses DISTINCT ordered by a column it does not return)
        foreach (rows("SELECT author_id FROM zs_web_comments WHERE server_id=? AND kind=? AND target=? AND state='visible' GROUP BY author_id ORDER BY MAX(id) DESC LIMIT 200",
            [$place['sid'], $place['kind'], $place['target']]) as $r) $ids[] = (int) $r['author_id'];
    }
    if ($me > 0 && people_friends_on()) foreach (people_list($me, 'friends', 300) as $f) $ids[] = $f['other'];
    $cards = people_cards($ids);
    $found = [];
    foreach ($cards as $c) {
        if (count($found) >= 8) break;
        if ($c['id'] !== $me && empty($c['gone']) && mb_stripos($c['name'], $q) !== false) $found[$c['id']] = $c;
    }
    if (count($found) < 8) {
        foreach (people_search($q, 8, $me) as $f) {
            if (!isset($f['member']) || isset($found[(int) $f['member']])) continue;
            $found[(int) $f['member']] = people_card((int) $f['member']);
            if (count($found) >= 8) break;
        }
    }
    $servers = registered_servers();
    return array_values(array_map(static fn(array $c): array => ['id'=>$c['id'], 'name'=>$c['name'], 'server'=>count($servers) > 1 ? (string) ($servers[$c['sid']]['name'] ?? '') : '',
        'letter'=>mb_strtoupper(mb_substr(ltrim($c['name']), 0, 1)) ?: '?', 'av'=>$c['id'] % SOCIAL_AVATARS], $found));
}

// Players to invite (the search of the friends tab as one types): the results with their buttons, as the page draws them
function talk_people(): array
{
    require_once __DIR__ . '/friends.php';
    $q = trim(get_str('who', 40));
    return ['html'=>mb_strlen($q) >= 2 ? friends_found_html(people_me_id(), $q) : ''];
}
