<?php
declare(strict_types=1);

// POST only: the favourites and the privacy of the signed-in player's lists (lib/favorites.php, lib/community.php), a request of
// a map for the rotation or for coop and a moderator's adding of a map to the rotation (lib/requests.php).
// JSON for fetch (Accept: application/json), else a message and the way back to the page.
function page_community(): void
{
    header('Cache-Control: private, no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        page_error(405, t('failed'));
        return;
    }
    $json = strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    $back = community_back(post_str('back', 600));
    $status = 200;
    $out = [];
    $op = post_str('op', 16);
    try {
        if (!community_ready()) throw new CommunityRefusal(503, t('community_off'));
        if (!csrf_ok()) throw new CommunityRefusal(403, t('form_expired'));
        $viewer = community_viewer();
        if (in_array($op, ['listadd', 'listdel', 'listmany', 'listnames', 'listedit'], true)) $viewer = list_changer($viewer, (int) post_str('list', 10));
        // an admin without a game account looks pasted names up for a list of the server
        elseif ($op === 'listcheck' && is_admin()) $viewer ??= [];
        if ($viewer === null) throw new CommunityRefusal(401, t(in_array($op, ['request', 'rotation_add'], true) ? 'req_signin' : 'fav_signin'));
        if ($op === 'request') {
            $r = request_make(server_id(), post_str('kind', 8), post_str('map', 120));
            $out = ['ok'=>true, 'message'=>$r['message'], 'badge'=>$r['badge'], 'votes'=>$r['votes']];
        } elseif ($op === 'rotation_add') {
            // a moderator (when the admin lets him) adds a map at once; admins use the panel's form (pages/maplist.php)
            if (!rotation_can_add()) throw new CommunityRefusal(403, t('mod_denied'));
            // a map file of the server's folders the rotation does not have, as a player's request needs it
            $name = request_map(server_id(), 'rotation', post_str('name', 120));
            try {
                $job = rotation_add_map(server_id(), $name, request_actor());
            } catch (DomainException $e) {
                throw new CommunityRefusal(409, $e->getMessage());
            } catch (CommunityRefusal $e) {
                throw $e;
            } catch (RuntimeException $e) {
                // the rotation's folder could not take the job, or the database failed
                error_log('ZitroStats website: rotation add: ' . $e->getMessage());
                throw new CommunityRefusal(503, t('failed'));
            }
            $out = ['job'=>$job, 'message'=>t('rot_added', $name)];
        } elseif ($op === 'rotation_state') {
            // what the game host made of it: the page of the moderator who added the map asks with the number it got
            if (!rotation_can_add()) throw new CommunityRefusal(403, t('mod_denied'));
            $dir = rotation_dir(server_id());
            $state = $dir ? rotation_job_state($dir, post_str('job', 32)) : ['status'=>'gone'];
            $out = ['status'=>$state['status'], 'message'=>map_check_error_text((string) ($state['message'] ?? ''))];
        } elseif ($op === 'fav' || $op === 'unfav') {
            $r = community_fav(server_id(), post_str('map', 120), $op === 'fav');
            // the number only where the pages show it
            $out = ['on'=>$r['on'], 'message'=>t($r['on'] ? 'fav_added' : 'fav_removed'), 'notice'=>$r['notice']]
                + ($r['count'] === null ? [] : ['count'=>$r['count'], 'count_text'=>community_count_text($r['count'])]);
        } elseif ($op === 'privacy') {
            // only the lists the form showed: the choice for favourites stays while favourites are off
            $sets = [];
            $values = [];
            foreach (['fav_visibility', 'rated_visibility'] as $k) {
                if (!array_key_exists($k, $_POST)) continue;
                $v = post_str($k, 10);
                if ($v === 'public' && !community_set('allow_public')) $v = 'members';
                $sets[] = $k . '=?';
                $values[] = in_array($v, COMMUNITY_VISIBILITY, true) ? $v : null;
            }
            // the consent to the ratings of the own play, when the form showed it (lib/social.php)
            if (post_str('social_form', 1) === '1' && social_ready('members')) {
                $sets[] = 'rate_me=?';
                $values[] = isset($_POST['rate_me']) ? 1 : 0;
            }
            // the consent to being followed, when the form showed it (lib/follows.php)
            if (post_str('follow_form', 1) === '1' && social_ready('members')) {
                $sets[] = 'follow_me=?';
                $values[] = isset($_POST['follow_me']) ? 1 : 0;
            }
            // how "My week" shows in the own AntiFake data, when the form showed it
            if (post_str('afweek_form', 1) === '1' && has_column('zs_web_members', 'af_week')) {
                $sets[] = 'af_week=?';
                $values[] = min(2, max(0, (int) post_str('af_week', 1)));
            }
            // the parts of the public profile the form showed (a box ticked: shown); the others stay hidden
            $hidden = null;
            if (post_str('parts_form', 1) === '1' && has_table('zs_web_member_privacy')) {
                $shown = array_filter(is_array($_POST['show'] ?? null) ? $_POST['show'] : [], 'is_string');
                $hidden = implode(',', array_values(array_diff(PROFILE_PARTS, $shown)));
            }
            community_atomic(static function () use ($viewer, $sets, $values, $hidden) {
                $m = community_lock_member($viewer);
                q('UPDATE zs_web_members SET ' . implode(', ', array_merge($sets, ['noticed=1'])) . ' WHERE id=?', array_merge($values, [(int) $m['id']]));
                if ($hidden !== null) {
                    q('INSERT INTO zs_web_member_privacy (owner, hidden, updated) VALUES (UNHEX(?), ?, ?)
                        ON DUPLICATE KEY UPDATE hidden=VALUES(hidden), updated=VALUES(updated)', [$viewer['owner'], $hidden, time()]);
                }
            });
            // the shared lists made before (fight log, last visitors) are not served again
            if ($hidden !== null) {
                require_once __DIR__ . '/../lib/profile_hide.php';
                profile_hide_bump();
            }
            $out = ['message'=>t('privacy_saved')];
        } elseif ($op === 'rate_me') {
            // the switch of the own profile: the others may rate the member's play (off hides the ratings, keeps them)
            if (!social_ready('members')) throw new CommunityRefusal(503, t('community_off'));
            $on = post_str('on', 1) === '1';
            community_atomic(static function () use ($viewer, $on) {
                $m = community_lock_member($viewer);
                q('UPDATE zs_web_members SET rate_me=? WHERE id=?', [$on ? 1 : 0, (int) $m['id']]);
            });
            $out = ['message'=>t($on ? 'rate_me_on' : 'rate_me_off')];
        } elseif ($op === 'tier') {
            // the vote on the difficulty of a climb map; the answer has the tile drawn again (lib/tiers.php)
            $tier = post_str('tier', 1);
            if (!preg_match('/^[1-6]$/D', $tier)) throw new CommunityRefusal(422, t('failed'));
            $message = tier_vote($viewer, server_id(), post_str('map', 120), (int) $tier);
            $m = row('SELECT map_name, tier, tier_used, tier_suggested FROM zs_climb_maps WHERE server_id=? AND map_name=?', [server_id(), post_str('map', 120)]);
            $out = ['message'=>$message, 'html'=>$m !== null ? tier_tile(server_id(), $m, post_str('back', 600)) : ''];
        } elseif ($op === 'delete_favs' || $op === 'delete_ratings') {
            // asked by a box to tick, not only by a dialog of the page: without JavaScript one click is not enough
            if (post_str('confirm', 1) !== '1') throw new CommunityRefusal(422, t('confirm_needed'));
            if (!social_quick_ok('delall', 5, 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
            if ($op === 'delete_favs') {
                $n = community_atomic(static function () use ($viewer) {
                    community_lock_member($viewer);
                    return q('DELETE FROM zs_web_favorites WHERE owner=UNHEX(?)', [$viewer['owner']])->rowCount();
                });
                $out = ['message'=>t('fav_deleted_all', $n)];
            } else {
                // hidden ratings (the moderation's decision) and held ones (waiting for it) stay; the counted ones
                // leave the averages too
                [$n, $kept] = community_atomic(static function () use ($viewer) {
                    community_lock_member($viewer);
                    q("DELETE r FROM zs_web_ratings r JOIN zs_web_member_ratings m ON m.server_id=r.server_id AND m.kind=r.kind AND m.target=r.target
                        AND m.voter=r.voter WHERE m.owner=UNHEX(?) AND m.state='counted'", [$viewer['owner']]);
                    $n = q("DELETE FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND state='counted'", [$viewer['owner']])->rowCount();
                    return [$n, (int) val("SELECT COUNT(*) FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND state='held'", [$viewer['owner']])];
                });
                // the lists the member rated lose these ratings from their scores
                lists_rescore();
                $out = ['message'=>t('rated_deleted_all', $n) . ($kept ? ' ' . t('rated_kept_held', $kept) : '')];
            }
            // the counters older than COMMUNITY_EVENT_DAYS go now, as the page promises
            q('DELETE FROM zs_web_member_events WHERE at_time<? LIMIT 5000', [time() - COMMUNITY_EVENT_DAYS * 86400]);
        } elseif ($op === 'follow' || $op === 'unfollow') {
            // following a player (lib/follows.php); the dialog of the button gets its inside drawn again
            $pid = (int) post_str('profile', 10);
            $what = array_values(array_filter(is_array($_POST['what'] ?? null) ? $_POST['what'] : [], 'is_string'));
            $out = $op === 'follow' ? follow_save($viewer, server_id(), $pid, $what) : follow_remove($viewer, server_id(), $pid);
            if (post_str('pick', 1) === '1') $out['html'] = follow_dialog_html($viewer, server_id(), $pid, '');
        } elseif ($op === 'beaten') {
            // the member hears (or not) of the own times other players beat
            if (!social_ready('follows')) throw new CommunityRefusal(503, t('community_off'));
            $on = post_str('on', 1) === '1';
            community_atomic(static fn() => follow_beaten_set(community_lock_member($viewer), $on));
            $out = ['message'=>t($on ? 'fw_beaten_on' : 'fw_beaten_off')];
        } elseif (in_array($op, ['listnew', 'listadd', 'listdel', 'listmany', 'listcheck', 'listnames', 'listpin', 'listunpin', 'listedit', 'listdelete', 'listdelall'], true)) {
            $out = community_list_op($viewer, $op);
        } else {
            throw new CommunityRefusal(400, t('failed'));
        }
    } catch (CommunityRefusal $e) {
        $status = $e->status;
        $out = ['error'=>$e->getMessage()];
        if ($e->retry > 0) header('Retry-After: ' . $e->retry);
    }
    if ($json) {
        // the browser goes to the page of the list, which says what became of the names
        if ($op === 'listnames' && isset($out['url'])) flash('ok', $out['message']);
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (isset($out['error'])) flash('bad', $out['error']);
    else flash('ok', $out['message']);
    if ($op === 'listnames' && isset($out['url'])) redirect($out['url']);
    if (!empty($out['notice'])) flash('ok', $out['notice']);
    // back to the heart or the "+" that was pressed (community_heart, list_add_button), not to the top of a long list
    $anchor = post_str('anchor', 32);
    $ok = preg_match('/^(?:fav-[0-9a-f]{12}(?:-[a-z]{1,8})?|ml-[0-9a-f]{12})(?:-[0-9]{1,4})?$|^list-(?:[1-9][0-9]{0,9}|maps)$|^tier-vote$|^fw-[0-9]{1,5}-[0-9]{1,10}$/D', $anchor);
    redirect($back . ($ok ? '#' . $anchor : ''));
}

// the lists of maps (lib/lists.php). A form of the dialog of the "+" (pick=1) gets the dialog's inside drawn
// again in its answer ('html').
function community_list_op(array $viewer, string $op): array
{
    $raw = post_str('list', 10);
    $id = preg_match('/^[1-9][0-9]{0,9}$/D', $raw) ? (int) $raw : 0;
    $map = post_str('map', 120);
    // the form of a new list in the view of several servers names its server
    if (isset(registered_servers()[(int) post_str('server', 10)])) $_GET['s'] = (string) (int) post_str('server', 10);
    if ($op === 'listnew') {
        $r = list_create($viewer, post_str('title', 240), post_str('public', 1) === '1', $map);
        $out = ['id'=>$r['id'], 'message'=>$r['message'], 'url'=>list_url(['server_id'=>server_id(), 'id'=>$r['id']])];
    } elseif ($op === 'listadd' || $op === 'listdel') {
        $out = list_toggle($viewer, $id, $map, $op === 'listadd');
    } elseif ($op === 'listmany') {
        // the maps ticked on "All maps" into the chosen list, or into a new one (list=new): their names in one field of JSON, as
        // PHP takes only so many fields (max_input_vars)
        $maps = $_POST['maps'] ?? [];
        if (is_string($maps)) $maps = json_decode($maps, true);
        if ($raw !== 'new' && $id === 0) throw new CommunityRefusal(422, t('ml_many_pick'));
        $out = list_add_many($viewer, $raw === 'new' ? 0 : $id, is_array($maps) ? $maps : [], post_str('title', 240), post_str('public', 1) === '1');
    } elseif ($op === 'listcheck') {
        // what pasted names would add: nothing is saved
        if (!social_quick_ok('listcheck', 40, 60)) throw new CommunityRefusal(429, t('soc_slow', community_wait(60)), 60);
        lists_need_on();
        $out = ['message'=>'', 'html'=>list_names_check(server_id(), list_names_posted())];
    } elseif ($op === 'listnames') {
        if ($raw !== 'new' && $id === 0) throw new CommunityRefusal(404, t('ml_gone'));
        $out = list_add_names($viewer, $id, list_names_posted(), post_str('title', 240), post_str('public', 1) === '1');
    } elseif ($op === 'listpin' || $op === 'listunpin') {
        $out = list_pin($viewer, $id, $op === 'listpin');
    } elseif ($op === 'listedit') {
        // no choice sent: who sees the list stays as it is
        $public = post_str('public', 1);
        $out = list_edit($viewer, $id, post_str('title', 240), post_str('note', 1200), $public === '' ? null : $public === '1');
    } elseif ($op === 'listdelete') {
        $out = list_delete($viewer, $id);
    } else {
        // every list: asked by a box to tick, as the other deletions of the privacy
        if (post_str('confirm', 1) !== '1') throw new CommunityRefusal(422, t('confirm_needed'));
        $out = ['message'=>t('ml_deleted_all', lists_delete_all($viewer))];
    }
    if (post_str('pick', 1) === '1' && $map !== '' && in_array($op, ['listnew', 'listadd', 'listdel', 'listpin', 'listunpin'], true)) {
        $name = community_map_name(server_id(), $map);
        // the dialog of whoever has it open, also after a change of a list of the server (list_changer)
        $viewer = community_viewer();
        if ($name !== null && $viewer !== null) $out['html'] = lists_pick_html($viewer, server_id(), $name, post_str('back', 600), post_str('anchor', 32));
    }
    return $out;
}
