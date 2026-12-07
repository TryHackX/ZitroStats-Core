<?php
declare(strict_types=1);

// POST only: the favourites and the privacy of the signed-in player's lists (lib/community.php), a request of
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
    try {
        if (!community_ready()) throw new CommunityRefusal(503, t('community_off'));
        if (!csrf_ok()) throw new CommunityRefusal(403, t('form_expired'));
        $op = post_str('op', 16);
        $viewer = community_viewer();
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
        } elseif ($op === 'fav' || $op === 'unfav') {
            $r = community_fav(server_id(), post_str('map', 120), $op === 'fav');
            $out = ['on'=>$r['on'], 'count'=>$r['count'], 'count_text'=>community_count_text($r['count']),
                'message'=>t($r['on'] ? 'fav_added' : 'fav_removed'), 'notice'=>$r['notice']];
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
            community_atomic(static function () use ($viewer, $sets, $values) {
                $m = community_lock_member($viewer);
                q('UPDATE zs_web_members SET ' . implode(', ', array_merge($sets, ['noticed=1'])) . ' WHERE id=?', array_merge($values, [(int) $m['id']]));
            });
            $out = ['message'=>t('privacy_saved')];
        } elseif ($op === 'delete_favs' || $op === 'delete_ratings') {
            // asked by a box to tick, not only by a dialog of the page: without JavaScript one click is not enough
            if (post_str('confirm', 1) !== '1') throw new CommunityRefusal(422, t('confirm_needed'));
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
                $out = ['message'=>t('rated_deleted_all', $n) . ($kept ? ' ' . t('rated_kept_held', $kept) : '')];
            }
            // the counters older than COMMUNITY_EVENT_DAYS go now, as the page promises
            community_gc(true);
        } else {
            throw new CommunityRefusal(400, t('failed'));
        }
    } catch (CommunityRefusal $e) {
        $status = $e->status;
        $out = ['error'=>$e->getMessage()];
        if ($e->retry > 0) header('Retry-After: ' . $e->retry);
    }
    if ($json) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (isset($out['error'])) flash('bad', $out['error']);
    else flash('ok', $out['message']);
    if (!empty($out['notice'])) flash('ok', $out['notice']);
    // back to the heart that was pressed (community_heart), not to the top of a long list
    $anchor = post_str('anchor', 32);
    redirect($back . (preg_match('/^fav-[0-9a-f]{12}(?:-[a-z]{1,8})?(?:-[0-9]{1,4})?$/D', $anchor) ? '#' . $anchor : ''));
}
