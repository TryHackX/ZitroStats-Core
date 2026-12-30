<?php
// Admin: Community - the settings of favourites, ratings, limits and moderation, and the moderators (lib/community.php).
declare(strict_types=1);

// The settings form: [group => [key => kind]]; kind: bool, int, servers, list (a public list of maps) or the name of a list
// of choices. What the moderators may do has a card of its own (lib/rights.php).
function community_form_fields(): array
{
    return [
        'cm_group_fav'=>['fav_enabled'=>'bool', 'fav_lists'=>'bool', 'fav_guest_login'=>'bool', 'fav_counter'=>'fav_counter', 'fav_limit'=>'int'],
        'cm_group_rate'=>['rate_maps'=>'bool', 'rate_runs'=>'bool', 'require_played'=>'bool', 'min_minutes'=>'int'],
        'cm_group_vis'=>['fav_default'=>'fav_default', 'rated_default'=>'rated_default', 'allow_public'=>'bool'],
        'cm_group_limits'=>['rate_min'=>'int', 'rate_hour'=>'int', 'rate_day'=>'int', 'fav_min'=>'int', 'fav_hour'=>'int', 'net_rate_hour'=>'int', 'net_fav_hour'=>'int'],
        'cm_group_detect'=>['detect'=>'bool', 'detect_action'=>'detect_action', 'detect_short_min'=>'int', 'detect_short_count'=>'int',
            'detect_long_hours'=>'int', 'detect_long_count'=>'int', 'detect_share'=>'int', 'hold_hours'=>'int'],

        'cm_group_requests'=>['req_rotation'=>'bool', 'req_unrotate'=>'bool', 'req_coop'=>'bool', 'req_day'=>'int', 'req_open'=>'int', 'notify'=>'bool'],
        'cm_group_lists'=>['lists_enabled'=>'bool', 'lists_max'=>'int', 'list_items_max'=>'int', 'lists_day'=>'int', 'list_pins_max'=>'int', 'list_zip'=>'bool', 'start_list'=>'list'],
        // following players and the ratings of lists and players (lib/social.php); the difficulty (lib/tiers.php)
        'cm_group_social'=>['follow'=>'bool', 'list_rate'=>'bool', 'player_rate_servers'=>'servers', 'player_rate_minutes'=>'int'],
        'cm_group_tiers'=>['tier_votes'=>'bool', 'tier_min_votes'=>'int'],
        // lib/richtext.php, comments.php, messages.php, people.php, content_reports.php: always in the form, so a save
        // never turns the switches of a missing group off
        'cm_group_editor'=>['rt_formats'=>'rt_formats', 'rt_default'=>'rt_default', 'rt_preview_min'=>'int'],
        'cm_group_comments'=>['cmt_maps'=>'bool', 'cmt_runs'=>'bool', 'cmt_guests_read'=>'bool', 'cmt_votes'=>'bool', 'cmt_premod'=>'bool', 'cmt_link_check'=>'bool',
            'cmt_sort'=>'cmt_sort', 'cmt_max'=>'int', 'cmt_lines'=>'int', 'cmt_links'=>'int', 'cmt_depth'=>'int', 'cmt_per_page'=>'int', 'cmt_edit_min'=>'int',
            'cmt_delete_min'=>'int', 'cmt_hour'=>'int', 'cmt_new_days'=>'int'],
        'cm_group_messages'=>['pm_enabled'=>'bool', 'pm_typing'=>'bool', 'pm_archive_returns'=>'bool', 'pm_who'=>'pm_who', 'pm_live'=>'pm_live',
            'live_seconds'=>'live_seconds', 'pm_max'=>'int', 'pm_links'=>'int', 'pm_day'=>'int', 'pm_new_hour'=>'int', 'pm_new_day'=>'int', 'pm_net_hour'=>'int',
            'pm_trash_days'=>'int'],
        'cm_group_friends'=>['fr_enabled'=>'bool', 'fr_max'=>'int', 'fr_day'=>'int'],
        'cm_group_reports'=>['crep_comments'=>'bool', 'crep_messages'=>'bool', 'crep_hour'=>'int'],
        // the members' proposals of teleports (lib/tele.php)
        'cm_group_tele'=>['tele_on'=>'bool', 'tele_day'=>'int', 'tele_open'=>'int', 'tele_drafts'=>'int'],
    ];
}

function admin_community(): void
{
    $target = ['p'=>'admin', 'a'=>'community'];
    $ready = community_ready();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = post_str('action', 16);
        $anchor = '';
        if (!csrf_ok()) {
            flash('bad', t('form_expired'));
        } elseif (!$ready) {
            flash('bad', t('community_off'));
        } else {
            try {
                if ($action === 'save') {
                    $values = [];
                    foreach (community_form_fields() as $fields) {
                        foreach ($fields as $key => $kind) {
                            $values[$key] = $kind === 'bool' ? isset($_POST[$key]) : ($kind === 'servers' ? (is_array($_POST[$key] ?? null) ? $_POST[$key] : []) : post_str($key, 12));
                        }
                    }
                    // the game tells new messages only while the website shows them (lib/member_profiles.php); while they
                    // stay off every save empties what is left of the map, and a failure is said
                    $pmWas = (bool) community_set('pm_enabled');
                    community_save($values + community_settings());
                    // the game reads the server's own lists from the database: the chosen one is marked there too
                    if ((int) ($values['start_list'] ?? 0) > 0 && lists_ready() && has_column('zs_web_lists', 'official')) {
                        q('UPDATE zs_web_lists SET official=1 WHERE id=? AND visibility=\'public\'', [(int) $values['start_list']]);
                    }
                    $pmNow = (bool) $values['pm_enabled'];
                    $mapped = $pmNow !== $pmWas ? member_profiles_switch($pmNow) : member_profiles_settle();
                    if ($mapped) flash('ok', t('cm_saved'));
                    else flash('warn', t($pmNow ? 'cm_saved_pm_seed' : 'cm_saved_pm_map'));
                    $anchor = '#settings';
                } elseif ($action === 'rights') {
                    community_save(mod_rights_posted(isset($_POST['default'])) + community_settings());
                    flash('ok', t('cm_rights_saved'));
                    $anchor = '#rights';
                } elseif ($action === 'grant') {
                    flash('ok', community_grant((int) post_str('sid', 9), post_str('profile', 64)));
                    $anchor = '#moderators';
                } elseif ($action === 'revoke') {
                    $id = post_str('m', 10);
                    $m = ctype_digit($id) ? community_member_by_id((int) $id) : null;
                    if ($m === null || $m['role'] !== 'moderator') throw new CommunityRefusal(404, t('mod_no_member'));
                    q("UPDATE zs_web_members SET role='member' WHERE id=?", [(int) $m['id']]);
                    community_log(['admin', null, admin_name()], 'revoke', $m);
                    flash('ok', t('cm_revoked', (string) $m['display']));
                    $anchor = '#moderators';
                } else {
                    flash('bad', t('adm_bad_action'));
                }
            } catch (CommunityRefusal $e) {
                flash('bad', $e->getMessage());
            } catch (Throwable $e) {
                error_log('ZitroStats website: community settings: ' . $e->getMessage());
                flash('bad', t('failed'));
            }
        }
        redirect(url($target) . $anchor);
    }
    page_head(t('community_title'), 'admin');
    admin_tabs('community');
    if (!$ready) {
        echo '<h1>' . site_icon('community') . h(t('community_title')) . '</h1>';
        echo '<section class="card"><p class="note">' . h(t('cm_not_ready')) . '</p><p class="dim small"><code>python3 install.py grants …</code></p></section>';
        page_foot();
        return;
    }
    $now = time();
    $n = row("SELECT (SELECT COUNT(*) FROM zs_web_members) AS members, (SELECT COUNT(*) FROM zs_web_favorites) AS favs,
        (SELECT COUNT(*) FROM zs_web_member_ratings WHERE state='counted') AS counted, (SELECT COUNT(*) FROM zs_web_member_ratings WHERE state='held') AS held,
        (SELECT COUNT(*) FROM zs_web_member_ratings WHERE state='hidden') AS hidden, (SELECT COUNT(*) FROM zs_web_members WHERE flagged_at>0) AS flagged,
        (SELECT COUNT(*) FROM zs_web_members WHERE rate_until>? OR fav_until>?" . (talk_ready() ? ' OR comment_until>? OR pm_until>?' : '') . ') AS blocked',
        talk_ready() ? [$now, $now, $now, $now] : [$now, $now]);
    $held = (int) $n['held'];
    $moderate = ['s'=>server_id(), 'p'=>'moderate'];
    echo '<header class="cm-heading"><h1>' . site_icon('community') . h(t('community_title')) . '</h1>' . head_tools('<a class="btn' . ($held ? ' primary' : '') . '" href="' . h(url($moderate)) . '">'
        . site_icon('moderate') . h(t('mod_title')) . ($held ? '<span class="tab-count">' . $held . '</span>' : '') . '</a>') . '</header>';
    // the overview: every number leads to its list in the moderation
    $stats = [['players', 'cm_members', (int) $n['members'], null], ['heart', 'fav_title', (int) $n['favs'], null],
        ['check', 'state_counted', (int) $n['counted'], ['t'=>'recent', 'st'=>'counted']], ['warning', 'mod_tab_held', $held, ['t'=>'held']],
        ['hidden', 'state_hidden', (int) $n['hidden'], ['t'=>'recent', 'st'=>'hidden']], ['flagged', 'mod_tab_flagged', (int) $n['flagged'], ['t'=>'flagged']],
        ['ban', 'mod_tab_blocks', (int) $n['blocked'], ['t'=>'blocks']]];
    if (requests_ready()) $stats[] = ['flag', 'mod_tab_requests', (int) val("SELECT COUNT(*) FROM zs_web_requests WHERE state='open'"), ['t'=>'requests']];
    echo '<section class="card cm-overview" aria-labelledby="cm-overview"><h2 id="cm-overview" class="sr-only">' . h(t('cm_overview')) . '</h2><div class="link-tiles">';
    foreach ($stats as [$icon, $label, $value, $link]) {
        $tag = $link === null ? 'div' : 'a';
        $warn = $value > 0 && in_array($label, ['mod_tab_held', 'mod_tab_requests'], true);
        echo '<' . $tag . ($link === null ? '' : ' href="' . h(url($moderate + $link)) . '"') . ' class="link-tile' . ($warn ? ' warn' : '') . '">' . site_icon($icon)
            . '<strong>' . h(fmt_num($value)) . '</strong><span>' . h(t($label)) . '</span></' . $tag . '>';
    }
    echo '</div>';
    // the requests and the notifications have their own tables (tools/community.sql)
    if (!requests_ready() || !has_table('zs_web_notifications')) echo '<p class="note">' . h(t('cm_requests_missing')) . ' <code>python3 install.py grants …</code></p>';
    echo '</section>';
    // moderators: the list, then one row to make another
    $mods = rows("SELECT id, display, home_sid, home_pid FROM zs_web_members WHERE role='moderator' ORDER BY display");
    $servers = registered_servers();
    echo '<section class="card" id="moderators"><h2>' . site_icon('moderate') . h(t('cm_moderators')) . ($mods ? '<span class="tab-count">' . count($mods) . '</span>' : '')
        . '</h2><p class="dim small cm-lead">' . h(t('cm_moderators_help')) . '</p>';
    if ($mods) {
        echo '<ul class="cm-mods">';
        foreach ($mods as $m) {
            $sid = (int) $m['home_sid'] ?: server_id();
            echo '<li><span class="cm-mod">' . site_icon('account') . '<a href="' . h(url(['s'=>$sid, 'p'=>'player', 'id'=>(int) $m['home_pid']])) . '">' . h((string) $m['display']) . '</a>'
                . '<small class="dim">' . h($servers[$sid]['name'] ?? '#' . $sid) . '</small></span>'
                . '<form method="post" action="' . h(url($target)) . '" data-confirm="' . h(t('cm_revoke_confirm', (string) $m['display'])) . '">' . csrf_field()
                . '<input type="hidden" name="action" value="revoke"><input type="hidden" name="m" value="' . (int) $m['id'] . '">'
                . '<button type="submit" class="small bad">' . site_icon('reject') . h(t('cm_revoke')) . '</button></form></li>';
        }
        echo '</ul>';
    } else {
        echo '<p class="cm-empty">' . site_icon('moderate') . h(t('cm_no_mods')) . '</p>';
    }
    echo '<form method="post" class="form cm-grant" action="' . h(url($target)) . '">' . csrf_field() . '<input type="hidden" name="action" value="grant">'
        . '<label>' . h(t('list_server')) . '<select name="sid">';
    foreach ($servers as $id => $srv) echo '<option value="' . (int) $id . '"' . ($id === server_id() ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
    echo '</select></label><label>' . h(t('cm_profile')) . '<input name="profile" required maxlength="64" placeholder="' . h(t('cm_profile_ph')) . '"></label>'
        . '<button type="submit" class="primary">' . site_icon('add') . h(t('cm_grant')) . '</button></form></section>' . mod_rights_card(url($target));
    // settings: one row per group, what it does at the left and its switches and fields at the right
    $s = community_settings();
    $ranges = community_ranges();
    $choices = community_choices();
    $icons = ['cm_group_fav'=>'heart', 'cm_group_rate'=>'star', 'cm_group_vis'=>'review', 'cm_group_limits'=>'timer', 'cm_group_detect'=>'warning',
        'cm_group_requests'=>'notifications', 'cm_group_lists'=>'lists', 'cm_group_social'=>'follow', 'cm_group_tiers'=>'difficulty',
        'cm_group_editor'=>'edit', 'cm_group_comments'=>'comments', 'cm_group_messages'=>'messages', 'cm_group_friends'=>'friends', 'cm_group_reports'=>'report',
        'cm_group_tele'=>'tele'];
    // the messages are off, but the game still has whom to tell of them (an emptying failed)
    try { $pmLeft = member_profiles_left(); } catch (Throwable $e) { $pmLeft = false; }
    echo '<section class="card settings-card cm-settings" id="settings"><h2>' . site_icon('settings') . h(t('cm_settings')) . '</h2>'
        . ($pmLeft ? '<p class="note warn">' . h(t('cm_pm_map_left')) . '</p>' : '')
        . '<form method="post" class="form cm-settings-form" action="' . h(url($target)) . '">' . csrf_field() . '<input type="hidden" name="action" value="save">';
    foreach (community_form_fields() as $group => $fields) {
        $switches = '';
        $inputs = '';
        foreach ($fields as $key => $kind) {
            $label = h(t('set_' . $key));
            if ($kind === 'bool') {
                $switches .= '<label class="check"><input type="checkbox" name="' . $key . '" value="1"' . ($s[$key] ? ' checked' : '') . '><span>' . $label . '</span></label>';
            } elseif ($kind === 'servers') {
                // a box for each server (the ratings of players only where the admin wants them)
                // the boxes in a row of their own under the words, as the other fields (no frame of a fieldset)
                $inputs .= '<fieldset class="cm-servers"><legend>' . $label . '</legend><div class="cm-server-boxes">';
                foreach (registered_servers() as $sid => $srv) {
                    $inputs .= '<label class="check"><input type="checkbox" name="' . $key . '[]" value="' . (int) $sid . '"'
                        . (in_array((int) $sid, $s[$key], true) ? ' checked' : '') . '><span>' . h($srv['name']) . '</span></label>';
                }
                $inputs .= '</div></fieldset>';
            } elseif ($kind === 'list') {
                // a chosen list that is not public any more stays in the field: the page shows its text without maps
                $lists = [0 => t('start_list_none')] + start_lists();
                $lists[$s[$key]] ??= t('start_list_gone', $s[$key]);
                $inputs .= '<label class="cm-wide"><span>' . $label . '</span><select name="' . $key . '">';
                foreach ($lists as $id => $title) $inputs .= '<option value="' . $id . '"' . ($s[$key] === $id ? ' selected' : '') . '>' . h($title) . '</option>';
                $inputs .= '</select></label>';
            } elseif ($kind === 'int') {
                [$lo, $hi] = $ranges[$key];
                $inputs .= '<label><span>' . $label . '</span><input type="number" name="' . $key . '" min="' . $lo . '" max="' . $hi . '" value="' . (int) $s[$key] . '" required></label>';
            } else {
                $inputs .= '<label><span>' . $label . '</span><select name="' . $key . '">';
                foreach ($choices[$kind] as $v) $inputs .= '<option value="' . h($v) . '"' . ($s[$key] === $v ? ' selected' : '') . '>' . h(t('opt_' . $kind . '_' . $v)) . '</option>';
                $inputs .= '</select></label>';
            }
        }
        $id = 'cm-' . substr($group, 9);
        echo '<div class="cm-group" role="group" aria-labelledby="' . $id . '"><div class="cm-group-about"><h3 id="' . $id . '">' . site_icon($icons[$group] ?? 'settings') . h(t($group)) . '</h3>'
            . '<p>' . h(t('help_' . $group)) . '</p></div><div class="cm-group-controls">'
            . ($switches !== '' ? '<div class="cm-switches">' . $switches . '</div>' : '') . ($inputs !== '' ? '<div class="cm-fields">' . $inputs . '</div>' : '') . '</div></div>';
    }
    echo '<div class="cm-save"><button class="primary">' . site_icon('save') . h(t('settings_save')) . '</button></div></form></section>';
    page_foot();
}

// Makes the owner of a game profile (#id or an exact name on one server) a moderator.
function community_grant(int $sid, string $profile): string
{
    if (!isset(registered_servers()[$sid])) throw new CommunityRefusal(422, t('failed'));
    if (preg_match('/^#([1-9][0-9]{0,9})$/D', $profile, $m)) {
        $found = rows('SELECT profile_id, name FROM zs_players WHERE server_id=? AND profile_id=?', [$sid, (int) $m[1]]);
    } else {
        $found = rows('SELECT profile_id, name FROM zs_players WHERE server_id=? AND name=? LIMIT 2', [$sid, $profile]);
    }
    if (!$found) throw new CommunityRefusal(404, t('cm_no_profile'));
    if (count($found) > 1) throw new CommunityRefusal(409, t('cm_many_profiles'));
    $pid = (int) $found[0]['profile_id'];
    // the owner of a profile linked to an account is that account (community_profile_owner)
    $owner = community_profile_owner($sid, $pid);
    if ($owner === null) throw new CommunityRefusal(422, t('cm_no_account'));
    $now = time();
    q("INSERT INTO zs_web_members (owner, display, home_sid, home_pid, role, created, last_seen) VALUES (UNHEX(?), ?, ?, ?, 'moderator', ?, ?)
        ON DUPLICATE KEY UPDATE role='moderator'", [$owner, mb_substr((string) $found[0]['name'], 0, 64), $sid, $pid, $now, $now]);
    $member = community_member_by_owner($owner);
    if ($member !== null) member_profiles_add($sid, $pid, (int) $member['id']);
    community_log(['admin', null, admin_name()], 'grant', $member, $sid);
    return t('cm_granted', (string) $found[0]['name']);
}
