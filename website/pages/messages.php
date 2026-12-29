<?php
declare(strict_types=1);

// p=messages: the private messages of the signed-in member, in the frame of its account: the conversations
// (Inbox, Archive, Trash, a search) at the left, the open conversation or a new one at the right (lib/messages.php).
// Without JavaScript every operation is a form that comes back here; assets/social.js sends them with fetch, asks for
// the new messages every pm_live seconds while a conversation is open and shown, says "is writing", refreshes the
// list when the pulse sees a change and offers an Undo after a move. GET writes nothing, with one exception the
// browser vouches for: a conversation opened from this site (Sec-Fetch-Site, never a prefetch) marks its messages read.

// the frame of the account's pages (its card and menu at the left)
require_once __DIR__ . '/account.php';

function page_messages(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        messages_post();
        return;
    }
    $f = get_str('f', 8);
    if ($f !== '') {
        messages_json($f);
        return;
    }
    $user = player_current();
    $viewer = community_viewer();
    if ($user === null || $viewer === null || !player_private_transport() || !messages_on()) {
        page_head(t('pm_title'), 'messages');
        echo '<h1>' . site_icon('messages') . h(t('pm_title')) . '</h1>';
        if (!messages_on()) echo '<p class="note">' . h(t('pm_off')) . '</p>';
        elseif (!player_private_transport()) echo '<p class="note">' . h(t('soc_https')) . '</p>';
        else echo '<p class="note">' . site_icon('signin') . ' <a href="' . h(player_signin_url()) . '">' . h(t('pm_signin')) . '</a></p>';
        page_foot();
        return;
    }
    // the forms of this page need the token kept in the session (lib/layout.php closes it early)
    csrf_token();
    // the profiles of the game of the member, for the game's notices of new messages (lib/member_profiles.php)
    member_profiles_note($viewer);
    $st = messages_state();
    // a player who has not acted yet has no member row: no conversation, no block, no friend (its first message makes it)
    $me = people_me() ?? ['id'=>0, 'pm_until'=>0, 'pm_reason'=>''];
    $mid = (int) $me['id'];
    $target = $st['new'] ? null : messages_target($mid, $st);
    $thread = $target['thread'] ?? null;
    // a conversation opened from a page of this site (not a link from elsewhere, never a prefetch) is read; else the
    // script marks it once it is shown
    $st['marked'] = false;
    if ($thread !== null && $st['before'] <= 0 && messages_get_may_mark()) {
        [$rows] = pm_messages($thread, $mid, $st['part']);
        if ($rows) pm_mark_read($thread, $mid, $st['part'], (int) end($rows)['id']);
        $st['marked'] = true;
    }
    page_head(t('pm_title'), 'messages');
    account_shell_open($user, 'messages', h(player_signin_url()), csrf_field());
    echo '<h1>' . site_icon('messages') . h(t('pm_title')) . '</h1>';
    messages_undo_note($st);
    $open = $st['new'] || $target !== null;
    echo '<div class="pm' . ($open ? ' pm-open' : '') . '" data-pm data-pm-live="' . (int) community_set('pm_live') . '"'
        . ' data-pm-stamp="' . ($mid > 0 ? pm_stamp($mid) : 0) . '" data-pm-url="' . h(messages_url()) . '">';
    echo messages_side($mid, $st, $thread);
    if ($st['new']) echo messages_new_pane($mid, $st);
    elseif ($target !== null) echo messages_conversation($me, $target, $st);
    else echo '<section class="pm-main card pm-none" aria-label="' . h(t('pm_conversation')) . '"><p>' . site_icon('messages') . '<span>' . h(t('pm_pick')) . '</span></p></section>';
    echo '</div>';
    account_shell_close();
    page_foot();
}

function messages_url(array $p = []): string
{
    return url(['p'=>'messages'] + $p);
}

function messages_state(): array
{
    $view = get_str('view', 8);
    return ['view'=>in_array($view, PM_VIEWS, true) ? $view : 'inbox', 'with'=>get_int('with'), 'profile'=>get_str('profile', 24),
        'part'=>get_str('part', 6) === 'trash' ? 'trash' : 'live', 'pmq'=>trim(get_str('pmq', 64)), 'deep'=>get_str('deep', 1) === '1',
        'lp'=>max(1, min(PM_LIST_PAGES, get_int('lp'))), 'before'=>get_int('before'), 'new'=>get_str('new', 1) === '1', 'who'=>trim(get_str('who', 40))];
}

// The query of this page with some parameters changed (null drops one)
function messages_query(array $st, array $change = []): array
{
    $q = ['view'=>$st['view'] !== 'inbox' ? $st['view'] : null, 'pmq'=>$st['pmq'] !== '' ? $st['pmq'] : null, 'deep'=>$st['deep'] && $st['pmq'] !== '' ? '1' : null,
        'lp'=>$st['lp'] > 1 ? $st['lp'] : null, 'with'=>$st['with'] > 0 ? $st['with'] : null, 'profile'=>$st['profile'] !== '' ? $st['profile'] : null,
        'part'=>$st['part'] === 'trash' ? 'trash' : null];
    foreach ($change as $k => $v) $q[$k] = $v;
    return array_filter($q, static fn($v): bool => $v !== null && $v !== '');
}

// What a form sends back to: this page's query (validated again when it comes back)
function messages_back(array $st, array $change = []): string
{
    return http_build_query(array_filter(['s'=>server_scope_param(), 'p'=>'messages'] + messages_query($st, $change), static fn($v): bool => $v !== null && $v !== ''));
}

function messages_get_may_mark(): bool
{
    $purpose = strtolower((string) ($_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? ''));
    if (str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender')) return false;
    return in_array(strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')), ['same-origin', 'none'], true);
}

// Who the open conversation is with: a member (with=) or a profile that has no member row yet (profile=sid:pid).
// ['member' (row, or the defaults of a profile: id 0), 'card', 'thread', 'profile' ([sid, pid] or null)]; null: nobody
function messages_target(int $me, array $st): ?array
{
    $member = null;
    if ($st['with'] > 0) {
        $member = community_member_by_id($st['with']);
        if ($member === null) return null;
    } elseif (preg_match('/^([1-9][0-9]{0,4}):([1-9][0-9]{0,9})$/D', $st['profile'], $m) && isset(registered_servers()[(int) $m[1]])) {
        $profile = [(int) $m[1], (int) $m[2]];
        $owner = community_profile_owner($profile[0], $profile[1]);
        if ($owner === null) return null;
        $member = community_member_by_owner($owner);
        if ($member === null) {
            $name = (string) (val('SELECT name FROM zs_players WHERE server_id=? AND profile_id=?', [$profile[0], $profile[1]]) ?? '');
            if ($name === '') return null;
            // one of the viewer's own profiles (its member row not made yet) is not someone to write to
            $self = strcasecmp($owner, (string) (community_viewer()['owner'] ?? '')) === 0;
            return ['member'=>['id'=>0, 'pm_who'=>null, 'fr_who'=>null], 'card'=>['id'=>0, 'name'=>$name, 'sid'=>$profile[0], 'pid'=>$profile[1], 'owner_hex'=>strtolower($owner),
                'role'=>'member', 'joined'=>0], 'thread'=>null, 'profile'=>$profile, 'self'=>$self];
        }
    } else {
        return null;
    }
    return ['member'=>$member, 'card'=>people_card((int) $member['id']), 'thread'=>pm_thread_with($me, (int) $member['id']), 'profile'=>null,
        'self'=>(int) $member['id'] === $me];
}

// ---------------- the list ----------------

function messages_side(int $mid, array $st, ?array $thread): string
{
    $counts = $mid > 0 ? pm_box_counts($mid) : ['inbox'=>0, 'archive'=>0, 'trash'=>0, 'unread_inbox'=>0, 'unread_archive'=>0];
    $out = '<section class="pm-side card" aria-label="' . h(t('pm_conversations')) . '"><div class="pm-side-top">'
        . '<a class="btn primary pm-new" href="' . h(messages_url(['new'=>'1'])) . '">' . site_icon('write') . h(t('pm_new')) . '</a>'
        // the sounds of the account (pages/sounds.php), lit while the member hears them
        . (sounds_on() ? '<a class="btn pm-sound' . (sound_client_config() !== null ? ' on' : '') . '" href="' . h(url(['p'=>'account', 'tab'=>'sounds']))
            . '" aria-label="' . h(t('snd_settings')) . '" data-tip="' . h(t('snd_settings')) . '">' . site_icon(sound_client_config() !== null ? 'volume' : 'sound_off')
            . '</a>' : '') . '</div>';
    $out .= '<form class="pm-search" method="get" action="' . h(base_path() . 'index.php') . '" role="search">'
        . (server_scope_param() !== '' ? '<input type="hidden" name="s" value="' . h(server_scope_param()) . '">' : '') . '<input type="hidden" name="p" value="messages">'
        . ($st['view'] !== 'inbox' ? '<input type="hidden" name="view" value="' . h($st['view']) . '">' : '')
        . '<label class="pm-search-q">' . site_icon('search') . '<input type="search" name="pmq" value="' . h($st['pmq']) . '" maxlength="64" placeholder="'
        . h(t('pm_search')) . '" aria-label="' . h(t('pm_search')) . '" data-pm-search></label>'
        . '<label class="check small pm-deep"><input type="checkbox" name="deep" value="1"' . ($st['deep'] ? ' checked' : '') . ' data-pm-deep> ' . h(t('pm_search_deep')) . '</label>'
        . '<noscript><button type="submit" class="small">' . h(t('search')) . '</button></noscript></form>';
    $out .= '<nav class="tabs pm-tabs" role="tablist" aria-label="' . h(t('pm_places')) . '">';
    $trashShown = pm_trash_days() > 0 || $counts['trash'] > 0;
    foreach (PM_VIEWS as $v) {
        if ($v === 'trash' && !$trashShown) continue;
        $on = $v === $st['view'];
        $n = $v === 'inbox' ? $counts['unread_inbox'] : ($v === 'archive' ? $counts['unread_archive'] : $counts['trash']);
        $out .= '<a class="tab' . ($on ? ' on' : '') . '" role="tab" aria-selected="' . ($on ? 'true' : 'false') . '" data-pm-tab="' . $v . '"'
            . ($on ? ' aria-current="page"' : '') . ' href="' . h(messages_url(messages_query($st, ['view'=>$v !== 'inbox' ? $v : null, 'lp'=>null, 'with'=>null, 'profile'=>null, 'part'=>null]))) . '">'
            . site_icon(['inbox'=>'inbox', 'archive'=>'archive', 'trash'=>'trash'][$v]) . '<span>' . h(t('pm_view_' . $v)) . '</span>'
            . '<span class="tab-count' . ($v !== 'trash' && $n > 0 ? ' warn' : '') . '" data-pm-count="' . $v . '"' . ($n > 0 ? '' : ' hidden') . '>' . fmt_num($n) . '</span></a>';
    }
    $out .= '</nav>';
    $out .= '<div class="pm-list-box" data-pm-list>' . messages_list_html($mid, $st, (int) ($thread['id'] ?? 0)) . '</div>';
    if ($st['view'] === 'trash' && $counts['trash'] > 0) {
        $out .= '<form method="post" class="pm-empty-trash" action="' . h(messages_url()) . '" data-soc-confirm="' . h(t('pm_empty_q')) . '">' . csrf_field()
            . '<input type="hidden" name="op" value="empty_trash"><input type="hidden" name="back" value="' . h(messages_back($st, ['with'=>null, 'profile'=>null, 'part'=>null])) . '">'
            . '<button type="submit" class="small">' . site_icon('delete') . h(t('pm_empty')) . '</button></form>';
    }
    return $out . '</section>';
}

// The conversations of the place (a page and the "Show more" link): the part the script draws again
function messages_list_html(int $mid, array $st, int $current = 0): string
{
    if ($mid <= 0) return '<p class="pm-list-none">' . h(t('pm_list_none_' . $st['view'])) . '</p>';
    $ids = $st['pmq'] !== '' ? pm_search_ids($mid, $st['view'], $st['pmq'], $st['deep']) : null;
    $per = PM_LIST * $st['lp'];
    [$rows, $more] = pm_list($mid, $st['view'], $per, $ids);
    if (!$rows) return '<p class="pm-list-none">' . h(t($st['pmq'] !== '' ? 'pm_found_none' : 'pm_list_none_' . $st['view'])) . '</p>';
    $cards = people_cards(array_column($rows, 'other'));
    $out = '<ul class="pm-list">';
    foreach ($rows as $r) $out .= messages_item($r, $mid, $st, $cards[(int) $r['other']] ?? people_card((int) $r['other']), (int) $r['id'] === $current);
    $out .= '</ul>';
    if ($more && $st['lp'] >= PM_LIST_PAGES) {
        $out .= '<p class="dim small pm-list-end">' . h(t('pm_list_older', fmt_num(count($rows)))) . '</p>';
    } elseif ($more) {
        $out .= '<a class="btn small pm-list-more" data-pm-more href="' . h(messages_url(messages_query($st, ['lp'=>$st['lp'] + 1]))) . '">' . site_icon('more')
            . h(t('pm_list_more')) . '</a>';
    }
    return $out;
}

function messages_item(array $r, int $mid, array $st, array $card, bool $on): string
{
    $tid = (int) $r['id'];
    $trash = $st['view'] === 'trash';
    $unread = $trash ? 0 : (int) $r['unread'];
    $href = messages_url(messages_query($st, ['with'=>(int) $r['other'], 'profile'=>null, 'part'=>$trash ? 'trash' : null, 'before'=>null]));
    $last = (string) $r['last_removed'] !== '' ? t('pm_removed') : rt_excerpt((string) $r['last_body'], (string) $r['last_format'], 90);
    $mine = (int) $r['last_sender'] === $mid;
    $out = '<li class="pm-item' . ($on ? ' on' : '') . ($unread > 0 ? ' unread' : '') . '" data-t="' . $tid . '">'
        . '<a class="pm-item-link" href="' . h($href) . '"' . ($on ? ' aria-current="true"' : '') . '>' . people_avatar($card)
        . '<span class="pm-item-text"><span class="pm-item-top"><span class="pm-item-name">' . h($card['name']) . '</span>' . people_server_label($card)
        . soc_time((int) $r['last_created'], 'pm-item-when') . '</span><span class="pm-item-last">' . ($mine ? '<span class="pm-you">' . h(t('pm_you')) . '</span> ' : '') . h($last) . '</span>';
    if ($trash) {
        $left = (int) $r['trashed'] + pm_trash_days() * 86400 - time();
        $out .= '<span class="pm-item-gone">' . h($left > 86400 ? t('pm_gone_in', (int) ceil($left / 86400)) : t('pm_gone_today')) . ' · ' . h(t('pm_in_trash_n', (int) $r['n'])) . '</span>';
    }
    $out .= '</span>' . ($unread > 0 ? '<span class="pm-unread" title="' . h(t('pm_unread', $unread)) . '">' . ($unread > 99 ? '99+' : $unread) . '</span>' : '') . '</a>';
    $back = messages_back($st);
    $ops = $trash ? [['restore', 'restore', 'pm_restore'], ['purge', 'delete', 'pm_purge']]
        : ($st['view'] === 'archive' ? [['unarchive', 'inbox', 'pm_unarchive'], ['trash', 'trash', 'pm_trash']] : [['archive', 'archive', 'pm_archive'], ['trash', 'trash', 'pm_trash']]);
    $out .= '<div class="pm-item-ops">';
    foreach ($ops as [$op, $icon, $words]) $out .= messages_op_form($op, $tid, $back, $icon, t($words), $op === 'trash' ? (int) $r['last_id'] : 0, true);
    return $out . '</div></li>';
}

// A button of an operation of a conversation (in its row of the list, or over the open one)
function messages_op_form(string $op, int $tid, string $back, string $icon, string $words, int $upto = 0, bool $iconOnly = false): string
{
    $confirm = $op === 'purge' ? t('pm_purge_q') : '';
    return '<form method="post" class="pm-op" action="' . h(messages_url()) . '"' . ($confirm !== '' ? ' data-soc-confirm="' . h($confirm) . '"' : '') . '>'
        . csrf_field() . '<input type="hidden" name="op" value="' . $op . '"><input type="hidden" name="t" value="' . $tid . '"><input type="hidden" name="back" value="' . h($back) . '">'
        . ($upto > 0 ? '<input type="hidden" name="upto" value="' . $upto . '">' : '')
        . '<button type="submit" class="' . ($iconOnly ? 'pm-op-btn' : 'btn small') . ($op === 'purge' ? ' bad-text' : '') . '"' . ($iconOnly ? ' aria-label="' . h($words) . '" data-tip="' . h($words) . '"' : '') . '>'
        . site_icon($icon) . ($iconOnly ? '' : '<span>' . h($words) . '</span>') . '</button></form>';
}

// ---------------- a conversation ----------------

function messages_conversation(?array $me, array $target, array $st): string
{
    $mid = (int) ($me['id'] ?? 0);
    $card = $target['card'];
    $other = $target['member'];
    $oid = (int) ($other['id'] ?? 0);
    $t = $target['thread'];
    $part = $st['part'];
    $state = $t !== null ? pm_state($t, $mid) : ['place'=>'none', 'archived'=>false, 'live'=>false, 'trash'=>0, 'until'=>0];
    if ($part === 'trash' && $state['trash'] === 0) $part = 'live';
    $back = messages_back($st);
    $listHref = messages_url(messages_query($st, ['with'=>null, 'profile'=>null, 'part'=>null, 'before'=>null]));
    $out = '<section class="pm-main card" aria-label="' . h(t('pm_with', $card['name'])) . '" data-pm-main data-pm-with="' . $oid . '"'
        . ' data-pm-thread="' . (int) ($t['id'] ?? 0) . '" data-pm-part="' . $part . '"' . (!empty($st['marked']) ? ' data-pm-marked' : '')
        . ((bool) community_set('pm_typing') ? ' data-pm-typing-on' : '') . '>';
    $out .= '<header class="pm-head"><a class="pm-back" href="' . h($listHref) . '" aria-label="' . h(t('pm_back')) . '">' . site_icon('back') . '<span>' . h(t('pm_title')) . '</span></a>'
        . people_avatar($card, 'pm-head-av') . '<div class="pm-head-who">' . people_name_html($card, false) . '</div><div class="pm-head-ops">';
    if ($t !== null) {
        $tid = (int) $t['id'];
        if ($part === 'trash') {
            $out .= messages_op_form('restore', $tid, $back, 'restore', t('pm_restore')) . messages_op_form('purge', $tid, $back, 'delete', t('pm_purge'));
        } elseif ($state['live']) {
            $out .= messages_op_form($state['archived'] ? 'unarchive' : 'archive', $tid, $back, $state['archived'] ? 'inbox' : 'archive', t($state['archived'] ? 'pm_unarchive' : 'pm_archive'))
                . messages_op_form('trash', $tid, $back, 'trash', t('pm_trash'), (int) $t['last_id']);
        }
    }
    if ($oid > 0 && $mid > 0 && $oid !== $mid) {
        [$iBlock] = people_blocks_between($mid, $oid);
        $out .= '<form method="post" class="pm-op" action="' . h(url(['p'=>'talk'])) . '"' . ($iBlock ? '' : ' data-soc-confirm="' . h(t('blk_q', $card['name'])) . '"') . '>'
            . csrf_field() . '<input type="hidden" name="op" value="' . ($iBlock ? 'blk_unblock' : 'blk_block') . '"><input type="hidden" name="member" value="' . $oid . '">'
            . '<input type="hidden" name="back" value="' . h($back) . '"><button type="submit" class="btn small">' . site_icon('block') . '<span>' . h(t($iBlock ? 'pm_unblock' : 'pm_block'))
            . '</span></button></form>';
    }
    $out .= '</div></header>';
    // where the conversation is
    if ($part === 'trash') {
        $out .= '<p class="pm-place">' . site_icon('trash') . '<span>' . h($state['until'] > 0 ? t('pm_trash_until', community_date($state['until'], false)) : t('pm_in_trash')) . '</span>'
            . ($state['live'] ? ' <a href="' . h(messages_url(messages_query($st, ['part'=>null, 'view'=>$state['archived'] ? 'archive' : null]))) . '">' . h(t('pm_see_live')) . '</a>' : '') . '</p>';
    } elseif ($t !== null && $state['archived'] && $state['live']) {
        $out .= '<p class="pm-place">' . site_icon('archive') . '<span>' . h(t('pm_in_archive')) . '</span></p>';
    }
    if ($part === 'live' && $t !== null && $state['trash'] > 0 && $state['live']) {
        $out .= '<div class="pm-place">' . site_icon('trash') . '<span>' . h(t('pm_older_in_trash', $state['trash'])) . '</span>'
            . messages_op_form('restore', (int) $t['id'], $back, 'restore', t('pm_restore_them')) . '</div>';
    }
    // the messages
    $rows = [];
    $older = false;
    if ($t !== null) [$rows, $older] = pm_messages($t, $mid, $part, $st['before']);
    $readUpto = $t !== null ? pm_read_upto($t, $mid) : 0;
    $out .= '<div class="pm-msgs" data-pm-msgs tabindex="0" role="log" aria-live="polite" aria-label="' . h(t('pm_with', $card['name'])) . '"'
        . ' data-pm-first="' . (int) ($rows[0]['id'] ?? 0) . '" data-pm-last="' . (int) ($rows ? end($rows)['id'] : 0) . '" data-pm-read="' . $readUpto . '">';
    if ($older) {
        $out .= '<a class="pm-older btn small" data-pm-older href="' . h(messages_url(messages_query($st, ['before'=>(int) $rows[0]['id']]))) . '">' . site_icon('more')
            . h(t('pm_older')) . '</a>';
    }
    if ($st['before'] > 0) {
        $out .= '<a class="pm-newer btn small" href="' . h(messages_url(messages_query($st, ['before'=>null]))) . '">' . h(t('pm_newest')) . '</a>';
    }
    if (!$rows) $out .= '<p class="pm-empty">' . h(t($t === null ? 'pm_start' : 'pm_nothing')) . '</p>';
    $out .= messages_bubbles($rows, $mid, $readUpto);
    $out .= '</div><p class="pm-typing" data-pm-typing hidden><span class="pm-dots" aria-hidden="true"><i></i><i></i><i></i></span><span>' . h(t('pm_typing', $card['name'])) . '</span></p>';
    // the editor, or why there is none
    if ($part === 'live' && $st['before'] <= 0) {
        $why = !empty($target['self']) ? t('pm_self') : pm_can_write($me, $other);
        if ($why === null) {
            $out .= '<form method="post" class="pm-form" action="' . h(messages_url()) . '" data-pm-form>' . csrf_field() . '<input type="hidden" name="op" value="send">'
                . ($target['profile'] !== null ? '<input type="hidden" name="profile" value="' . $target['profile'][0] . ':' . $target['profile'][1] . '">'
                    : '<input type="hidden" name="with" value="' . $oid . '">')
                . '<input type="hidden" name="back" value="' . h(messages_back($st, ['before'=>null])) . '">'
                . rt_editor(['id'=>'pm-body', 'place'=>'pm', 'rows'=>3, 'label'=>t('rt_label_pm')])
                . '<div class="pm-form-bar"><button type="submit" class="primary">' . site_icon('send') . h(t('pm_send')) . '</button>'
                . '<span class="pm-keys">' . h(t('pm_keys')) . '</span></div></form>';
        } else {
            $out .= '<p class="note pm-cant">' . site_icon('lock') . ' ' . h($why) . '</p>';
        }
    }
    return $out . '</section>';
}

// The messages as bubbles: a line of the day where the day changes, the messages of one side within five minutes in a
// group; "Read" under the newest message of the reader the other one read. $prev: the message before them (the poll)
function messages_bubbles(array $rows, int $mid, int $readUpto, ?array $prev = null): string
{
    $out = '';
    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', time() - 86400);
    foreach ($rows as $i => $m) {
        $at = (int) $m['created'];
        $day = date('Y-m-d', $at);
        if ($prev === null || date('Y-m-d', (int) $prev['created']) !== $day) {
            $label = $day === $today ? t('pm_today') : ($day === $yesterday ? t('pm_yesterday') : community_date($at, false));
            $out .= '<div class="pm-day" role="separator"><span>' . h($label) . '</span></div>';
        }
        $mine = (int) $m['sender_id'] === $mid;
        $next = $rows[$i + 1] ?? null;
        $cont = $prev !== null && (int) $prev['sender_id'] === (int) $m['sender_id'] && $at - (int) $prev['created'] < 300 && date('Y-m-d', (int) $prev['created']) === $day;
        $end = $next === null || (int) $next['sender_id'] !== (int) $m['sender_id'] || (int) $next['created'] - $at >= 300 || date('Y-m-d', (int) $next['created']) !== $day;
        $removed = (string) $m['removed'] !== '';
        $out .= '<div class="pm-msg ' . ($mine ? 'mine' : 'theirs') . ($cont ? ' cont' : '') . ($end ? ' end' : '') . ($removed ? ' removed' : '') . '" id="m' . (int) $m['id'] . '"'
            . ' data-m="' . (int) $m['id'] . '" data-at="' . $at . '" data-from="' . (int) $m['sender_id'] . '">'
            . '<div class="pm-bubble" title="' . h(community_date($at)) . '">'
            . ($removed ? '<p class="pm-removed">' . site_icon('block') . h(t('pm_removed')) . '</p>' : rt_render((string) $m['body'], (string) $m['format'])) . '</div>';
        $meta = '<time datetime="' . gmdate('Y-m-d\TH:i:s\Z', $at) . '">' . h(date('H:i', $at)) . '</time>';
        if ($mine && (int) $m['id'] === $readUpto) $meta .= '<span class="pm-seen">' . site_icon('read') . h(t('pm_seen')) . '</span>';
        if (!$mine && !$removed && reports_on('message')) $meta .= reports_button('message', (int) $m['id']);
        $out .= '<div class="pm-meta">' . $meta . '</div></div>';
        $prev = $m;
    }
    return $out;
}

// ---------------- a new message: whom to write to ----------------

function messages_new_pane(int $mid, array $st): string
{
    $listHref = messages_url(messages_query($st, ['new'=>null, 'who'=>null]));
    $out = '<section class="pm-main card pm-new-pane" aria-labelledby="pm-new-title"><header class="pm-head"><a class="pm-back" href="' . h($listHref) . '" aria-label="'
        . h(t('pm_back')) . '">' . site_icon('back') . '<span>' . h(t('pm_title')) . '</span></a><h2 id="pm-new-title">' . site_icon('write') . h(t('pm_new')) . '</h2></header>';
    $out .= '<form method="get" class="pm-who-form" action="' . h(base_path() . 'index.php') . '" role="search">'
        . (server_scope_param() !== '' ? '<input type="hidden" name="s" value="' . h(server_scope_param()) . '">' : '')
        . '<input type="hidden" name="p" value="messages"><input type="hidden" name="new" value="1"><label><span>' . h(t('pm_to')) . '</span>'
        . '<input type="search" name="who" value="' . h($st['who']) . '" maxlength="40" minlength="2" autocomplete="off" placeholder="' . h(t('pm_to_ph')) . '" data-pm-who autofocus></label>'
        . '<button type="submit">' . site_icon('search') . h(t('search')) . '</button></form>';
    $out .= '<div class="pm-who-list" data-pm-who-list>' . messages_who_html($mid, $st['who']) . '</div>';
    return $out . '</section>';
}

// The players to write to: found by the name, or (without a name) the friends
function messages_who_html(int $mid, string $q): string
{
    $people = [];
    if (mb_strlen($q) >= 2) {
        foreach (people_search_cards(people_search($q, 12, $mid)) as $r) $people[] = $r;
        $title = '';
    } else {
        $friends = $mid > 0 && people_friends_on() ? array_slice(people_list($mid, 'friends', 24), 0, 24) : [];
        $cards = people_cards(array_column($friends, 'other'));
        foreach ($friends as $f) if (isset($cards[$f['other']])) $people[] = ['member'=>$f['other'], 'profile'=>'', 'card'=>$cards[$f['other']]];
        $title = $people ? '<h3>' . h(t('pm_friends')) . '</h3>' : '';
    }
    if (!$people) return '<p class="pm-list-none">' . h(t(mb_strlen($q) >= 2 ? 'pm_who_none' : 'pm_who_hint')) . '</p>';
    $out = $title . '<ul class="pm-who-people">';
    foreach ($people as $r) {
        $c = $r['card'];
        $href = $r['member'] > 0 ? messages_url(['with'=>$r['member']]) : messages_url(['profile'=>$c['sid'] . ':' . $c['pid']]);
        $out .= '<li><a href="' . h($href) . '">' . people_avatar($c) . '<span class="soc-name">' . h($c['name']) . '</span>' . people_server_label($c)
            . ($r['member'] > 0 && $mid > 0 && people_are_friends($mid, (int) $r['member']) ? '<span class="badge ok">' . h(t('pm_friend')) . '</span>' : '') . '</a></li>';
    }
    return $out . '</ul>';
}

// ---------------- after an operation without JavaScript: what happened and its Undo ----------------

function messages_undo_note(array $st): void
{
    $done = get_str('done', 10);
    $tid = get_int('t');
    if ($tid <= 0 || !in_array($done, ['archive', 'unarchive', 'trash'], true)) return;
    $text = t('pm_done_' . $done);
    $undo = ['archive'=>['unarchive', []], 'unarchive'=>['archive', []], 'trash'=>['restore', ['to'=>get_int('was'), 'from'=>get_int('upto')]]][$done];
    if ($done === 'trash' && get_int('upto') <= 0) {
        echo '<div class="note ok pm-undo-note">' . h(t('pm_done_deleted')) . '</div>';
        return;
    }
    echo '<div class="note ok pm-undo-note"><span>' . h($text) . '</span><form method="post" action="' . h(messages_url()) . '">' . csrf_field()
        . '<input type="hidden" name="op" value="' . $undo[0] . '"><input type="hidden" name="t" value="' . $tid . '"><input type="hidden" name="back" value="' . h(messages_back($st)) . '">';
    foreach ($undo[1] as $k => $v) echo '<input type="hidden" name="' . $k . '" value="' . (int) $v . '">';
    echo '<button type="submit" class="small">' . site_icon('restore') . h(t('pm_undo')) . '</button></form></div>';
}

// ---------------- the operations (POST) ----------------

function messages_post(): void
{
    $json = strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    [$q, $anchor] = array_pad(explode('#', (string) ($_POST['back'] ?? ''), 2), 2, '');
    $back = community_back(strlen($q) <= 600 ? $q : '');
    $status = 200;
    $out = [];
    $extra = [];
    $op = post_str('op', 16);
    try {
        if (!messages_on()) throw new CommunityRefusal(503, t('pm_off'));
        if (!csrf_ok()) {
            if ($json) {
                [$code, $answer] = social_token_refusal();
                http_response_code($code);
                header('Content-Type: application/json; charset=utf-8');
                while (ob_get_level() > 0) ob_end_clean();
                echo json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
                exit;
            }
            throw new CommunityRefusal(403, t('form_expired'));
        }
        $viewer = community_viewer();
        if ($viewer === null) throw new CommunityRefusal(401, t('soc_signin'));
        $tid = (int) post_str('t', 12);
        $mid = people_me_id();
        if ($op === 'send') {
            $to = preg_match('/^([1-9][0-9]{0,4}):([1-9][0-9]{0,9})$/D', post_str('profile', 24), $m) ? ['sid'=>(int) $m[1], 'pid'=>(int) $m[2]] : ['member'=>(int) post_str('with', 12)];
            $r = pm_send($viewer, $to, rt_read_body('pm'), post_str('format', 8));
            $t = pm_thread($r['thread']);
            $after = (int) post_str('after', 20);
            [$rows] = pm_messages($t, (int) $r['member']['id'], 'live', 0, $after > 0 ? $after : $r['id'] - 1);
            $prev = $after > 0 ? row('SELECT * FROM zs_web_pm_messages WHERE id=? AND thread_id=?', [$after, (int) $t['id']]) : null;
            $out = ['id'=>$r['id'], 'with'=>$r['other'], 'thread'=>$r['thread'], 'last'=>$rows ? (int) end($rows)['id'] : $r['id'],
                'html'=>messages_bubbles($rows, (int) $r['member']['id'], pm_read_upto($t, (int) $r['member']['id']), $prev)];
            $back = messages_url(['with'=>$r['other']]);
            $anchor = 'm' . $r['id'];
        } elseif ($op === 'read' || $op === 'typing') {
            $t = pm_thread($tid);
            if ($t === null || !pm_in($t, $mid)) throw new CommunityRefusal(404, t('pm_gone'));
            if ($op === 'typing') {
                if (!social_quick_ok('typing', 120, 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
                // only who may write here now shows as writing (never across a block, a mute or "friends only")
                if (pm_can_write(people_me(), community_member_by_id(pm_other_id($t, $mid))) === null) pm_typing_touch($t, $mid);
            } else {
                pm_mark_read($t, $mid, post_str('part', 6) === 'trash' ? 'trash' : 'live', (int) post_str('upto', 20));
                $out = ['unread'=>messages_unread_count()];
            }
        } elseif (in_array($op, ['archive', 'unarchive'], true)) {
            $changed = pm_set_archived($tid, $mid, $op === 'archive');
            $out = ['message'=>t('pm_done_' . $op), 'changed'=>$changed, 'undo'=>['op'=>$op === 'archive' ? 'unarchive' : 'archive', 't'=>$tid]];
            $extra = ['done'=>$op, 't'=>$tid];
        } elseif ($op === 'trash') {
            $r = pm_trash($tid, $mid, (int) post_str('upto', 20));
            $out = ['message'=>t($r['final'] ? 'pm_done_deleted' : 'pm_done_trash'), 'changed'=>$r['changed']]
                + ($r['final'] || !$r['changed'] ? [] : ['undo'=>['op'=>'restore', 't'=>$tid, 'to'=>$r['was'], 'from'=>$r['upto']]]);
            $extra = ['done'=>'trash', 't'=>$tid, 'was'=>$r['was'], 'upto'=>$r['final'] ? 0 : $r['upto']];
        } elseif ($op === 'restore') {
            $to = isset($_POST['to']) ? (int) post_str('to', 20) : null;
            $from = isset($_POST['from']) ? (int) post_str('from', 20) : null;
            $r = pm_restore($tid, $mid, $to, $from);
            $out = ['message'=>t($r['stale'] ? 'pm_undo_late' : ($r['changed'] ? 'pm_done_restore' : 'pm_nothing_done')), 'changed'=>$r['changed']];
        } elseif ($op === 'purge') {
            $out = ['message'=>t(pm_purge($tid, $mid) ? 'pm_done_purge' : 'pm_nothing_done')];
        } elseif ($op === 'empty_trash') {
            $out = ['message'=>t('pm_done_empty', pm_empty_trash($mid))];
        } else {
            throw new CommunityRefusal(400, t('failed'));
        }
        if ($mid > 0 && in_array($op, ['archive', 'unarchive', 'trash', 'restore', 'purge', 'empty_trash'], true)) $out['counts'] = pm_box_counts($mid);
    } catch (CommunityRefusal $e) {
        $status = $e->status;
        $out = ['error'=>$e->getMessage()];
        if ($e->retry > 0) {
            header('Retry-After: ' . $e->retry);
            $out['retry'] = $e->retry;
        }
    }
    if ($extra && !isset($out['error'])) $back .= (str_contains($back, '?') ? '&' : '?') . http_build_query($extra);
    $go = $back . (preg_match('/^(?:m[0-9]{1,20}|pm-[a-z]{1,12})$/D', $anchor) ? '#' . $anchor : '');
    if ($json) {
        // where the page goes after an operation on the open conversation (the script draws it again there)
        if (!isset($out['error']) && !in_array($op, ['send', 'read', 'typing'], true)) $out['go'] = $go;
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        while (ob_get_level() > 0) ob_end_clean();
        echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        exit;
    }
    if (isset($out['error'])) flash('bad', $out['error']);
    elseif ($extra === [] && ($out['message'] ?? '') !== '') flash('ok', $out['message']);
    redirect($go);
}

// ---------------- what the script asks (GET, JSON) ----------------

function messages_json(string $f): void
{
    // the background asks often: the session is closed at once (nothing here writes it)
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $status = 200;
    // the messages switched off say so ('off'): the script stops asking. Any other 503 (the
    // database away a moment, too busy) passes, and the script asks again later.
    $off = false;
    try {
        if (!messages_on()) {
            $off = true;
            throw new CommunityRefusal(503, t('pm_off'));
        }
        $mid = people_me_id();
        if ($mid <= 0 && community_viewer() === null) throw new CommunityRefusal(401, t('soc_signin'));
        $st = messages_state();
        if ($f === 'poll') {
            if (!social_quick_ok('poll', 600, 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
            $t = pm_thread_with($mid, $st['with']);
            $out = ['unread'=>messages_unread_count(), 'stamp'=>$mid > 0 ? pm_stamp($mid) : 0];
            if ($t !== null) {
                $after = get_int('after');
                [$rows] = pm_messages($t, $mid, $st['part'], 0, $after);
                $prev = $after > 0 ? row('SELECT * FROM zs_web_pm_messages WHERE id=? AND thread_id=?', [$after, (int) $t['id']]) : null;
                $read = pm_read_upto($t, $mid);
                $theirs = count(array_filter($rows, static fn(array $m): bool => (int) $m['sender_id'] !== $mid));
                $out += ['thread'=>(int) $t['id'], 'html'=>$rows ? messages_bubbles($rows, $mid, $read, $prev) : '', 'last'=>$rows ? (int) end($rows)['id'] : $after,
                    'theirs'=>$theirs, 'read'=>$read, 'typing'=>pm_typing_other($t, $mid)];
                // which sound a new message of the open conversation plays, and the id of the newest one (the
                // browser plays it once: lib/sounds.php sound_pulse_counts)
                if ($theirs > 0) {
                    $out['friend'] = people_are_friends($mid, (int) $st['with']);
                    $out['theirs_top'] = max(array_map(static fn(array $m): int => (int) $m['sender_id'] !== $mid ? (int) $m['id'] : 0, $rows));
                }
            }
        } elseif ($f === 'list') {
            if (!social_quick_ok('pmlist', 120, 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
            $t = $st['with'] > 0 ? pm_thread_with($mid, $st['with']) : null;
            $out = ['html'=>messages_list_html($mid, $st, (int) ($t['id'] ?? 0)), 'counts'=>$mid > 0 ? pm_box_counts($mid) : [], 'stamp'=>$mid > 0 ? pm_stamp($mid) : 0];
        } elseif ($f === 'older') {
            $t = pm_thread_with($mid, $st['with']);
            if ($t === null) throw new CommunityRefusal(404, t('pm_gone'));
            [$rows, $older] = pm_messages($t, $mid, $st['part'], max(1, $st['before']));
            $out = ['html'=>messages_bubbles($rows, $mid, pm_read_upto($t, $mid)), 'older'=>$older, 'first'=>(int) ($rows[0]['id'] ?? 0)];
        } elseif ($f === 'who') {
            if (!social_quick_ok('people', 60, 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
            $out = ['html'=>messages_who_html($mid, $st['who'])];
        } else {
            throw new CommunityRefusal(404, t('not_found'));
        }
    } catch (CommunityRefusal $e) {
        $status = $e->status;
        $out = ['error'=>$e->getMessage(), 'retry'=>$e->retry];
        if ($off) $out['off'] = true;
        if ($e->retry > 0) header('Retry-After: ' . $e->retry);
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    while (ob_get_level() > 0) ob_end_clean();
    echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    exit;
}
