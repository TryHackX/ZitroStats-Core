<?php
// 7.5.0: the members' lists of maps (tools/community.sql: zs_web_lists, zs_web_list_items, zs_web_list_pins).
// A list belongs to one server and to its owner (community_owner). A public one is seen by everybody, on the
// website and in the game (the library reads them for !lists and !list <id>), a private one only by its owner;
// a moderator hides a public list (pages/moderate.php). The counters are counted again with every change (the
// pins without the owner's own one). The locks go in one order: the member, then the list, then its rows.
declare(strict_types=1);

const LIST_TITLE_MAX = 60;
const LIST_NOTE_MAX = 300;
// the maps of a list in one ZIP: at most this many bytes (more: the TXT, or the archive of all maps)
const LIST_ZIP_MAX = 134217728;
const LISTS_PER_PAGE = 24;
const LIST_MAPS_PER_PAGE = 50;
// the maps ticked on "All maps" going into a list at once: at most this many in one request
const LIST_MANY_MAX = 500;
// the maps of a card's picture: four tiles, the next ones shown in turn by app.js
const LIST_COVER_MAPS = 12;

function lists_ready(): bool
{
    static $ready = null;
    return $ready ??= community_ready() && has_table('zs_web_lists') && has_table('zs_web_list_items') && has_table('zs_web_list_pins');
}

// the lists are on for the website (the game has its own switch, [MapVote] ListCommands)
function lists_on(): bool
{
    return lists_ready() && community_set('lists_enabled');
}

// A title or a note as a player typed it: no control, direction or zero-width characters; a title on one line,
// a note with at most three line breaks.
function list_clean(string $s, int $max, bool $lines): string
{
    if (!mb_check_encoding($s, 'UTF-8')) return '';
    $s = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $s);
    $s = (string) preg_replace('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{00AD}\x{061C}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $s);
    if (!$lines) return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $s)), 0, $max);
    $rows = array_map(static fn($r) => trim((string) preg_replace('/[^\S\n]+/u', ' ', $r)), explode("\n", $s));
    $rows = array_values(array_filter($rows, static fn($r) => $r !== ''));
    $s = implode("\n", array_slice($rows, 0, 4)) . (count($rows) > 4 ? ' ' . implode(' ', array_slice($rows, 4)) : '');
    return mb_substr(trim($s), 0, $max);
}

function list_row(int $id, bool $lock = false): ?array
{
    if ($id <= 0) return null;
    return row('SELECT l.*, HEX(l.owner) AS owner_hex FROM zs_web_lists l WHERE l.id=?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
}

function list_own(array $l): bool
{
    $v = community_viewer();
    return $v !== null && hash_equals(strtolower((string) $l['owner_hex']), $v['owner']);
}

// The visitor sees the list: its owner always, everybody a public one; the moderators and the admins also a hidden
// public one (a private list is nobody's business but its owner's).
function list_visible(array $l): bool
{
    if (list_own($l)) return true;
    if ($l['visibility'] !== 'public') return false;
    if ($l['state'] === 'ok') return true;
    return in_array(community_role(), ['admin', 'moderator'], true);
}

// 7.5.0: the visitor may hide or restore the list: an admin any other one, a moderator not a moderator's (as
// community_may_moderate decides)
function list_moderatable(array $l): bool
{
    if (!community_can_moderate() || list_own($l)) return false;
    if (is_admin()) return true;
    return (string) val('SELECT role FROM zs_web_members WHERE owner=UNHEX(?)', [(string) $l['owner_hex']]) !== 'moderator';
}

// a list the others see now (the game reads exactly these)
function list_public(array $l): bool
{
    return $l['visibility'] === 'public' && $l['state'] === 'ok';
}

// The author of a list for the pages: [name, link to the profile or ''].
function list_author(array $r): array
{
    $name = trim((string) ($r['display'] ?? ''));
    $sid = (int) ($r['home_sid'] ?? 0);
    $pid = (int) ($r['home_pid'] ?? 0);
    $link = $sid > 0 && $pid > 0 && isset(registered_servers()[$sid]) ? url(['s'=>$sid, 'p'=>'player', 'id'=>$pid]) : '';
    return [$name !== '' ? $name : t('ml_someone'), $link];
}

// the public list of a climb server the page "Start here" takes its maps from (Admin -> Community), null without one
function start_list(): ?array
{
    $l = lists_on() ? list_row((int) community_set('start_list')) : null;
    $mode = registered_servers()[(int) ($l['server_id'] ?? 0)]['mode'] ?? '';
    return $l !== null && list_public($l) && in_array($mode, SERVER_MODE_GROUPS['climb'], true) ? $l : null;
}

// the lists the admin may choose for it: [id => title and number of maps]
function start_lists(): array
{
    $sids = array_keys(array_filter(registered_servers(), static fn(array $s): bool => in_array($s['mode'], SERVER_MODE_GROUPS['climb'], true)));
    if (!lists_ready() || !$sids) return [];
    $out = [];
    foreach (rows("SELECT id, title, items FROM zs_web_lists WHERE visibility='public' AND state='ok' AND server_id IN (" . implode(',', $sids) . ') ORDER BY title, id LIMIT 500') as $l) {
        $out[(int) $l['id']] = $l['title'] . ' (' . lists_count_text('maps', (int) $l['items']) . ')';
    }
    return $out;
}

function list_url(array $l, array $more = []): string
{
    return url(['s'=>(int) $l['server_id'], 'p'=>'list', 'id'=>(int) $l['id']] + $more);
}

// The members and their lists change in one order: the member's row (community_lock_member), then the list.
function list_lock_own(array $viewer, int $id): array
{
    $l = row('SELECT l.*, HEX(l.owner) AS owner_hex FROM zs_web_lists l WHERE l.id=? AND l.owner=UNHEX(?) FOR UPDATE', [$id, $viewer['owner']]);
    // a list of another server than the form's: as if it did not exist (the map would belong to another server)
    if ($l === null || (int) $l['server_id'] !== server_id()) throw new CommunityRefusal(404, t('ml_gone'));
    return $l;
}

// The counters of a list counted again (a pin of the owner does not count); $touch: its content changed.
function list_recount(int $id, bool $touch): void
{
    q('UPDATE zs_web_lists SET items=(SELECT COUNT(*) FROM zs_web_list_items i WHERE i.list_id=?),
        pins=(SELECT COUNT(*) FROM zs_web_list_pins p WHERE p.list_id=? AND p.owner<>zs_web_lists.owner)' . ($touch ? ', updated=?' : '') . ' WHERE id=?',
        $touch ? [$id, $id, time(), $id] : [$id, $id, $id]);
}

// the same title twice on one server of one owner: the lists would be hard to tell apart
function list_title_taken(string $owner, int $sid, string $title, int $except = 0): bool
{
    $low = mb_strtolower($title, 'UTF-8');
    foreach (rows('SELECT id, title FROM zs_web_lists WHERE owner=UNHEX(?) AND server_id=?', [$owner, $sid]) as $r) {
        if ((int) $r['id'] !== $except && mb_strtolower((string) $r['title'], 'UTF-8') === $low) return true;
    }
    return false;
}

function lists_need_on(): void
{
    if (!lists_ready()) throw new CommunityRefusal(503, t('community_off'));
    if (!community_set('lists_enabled')) throw new CommunityRefusal(403, t('ml_off'));
}

// ---------------- changes (pages/community.php) ----------------

// A new list of this server, with the map when one is given: ['id', 'message'].
function list_create(array $viewer, string $title, bool $public, string $map = ''): array
{
    lists_need_on();
    $s = community_settings();
    $sid = server_id();
    $title = list_clean($title, LIST_TITLE_MAX, false);
    if ($title === '') throw new CommunityRefusal(422, t('ml_title_empty'));
    $name = null;
    if ($map !== '') {
        $name = community_map_name($sid, $map);
        if ($name === null) throw new CommunityRefusal(404, t('fav_no_map'));
    }
    $network = community_network();
    $id = community_atomic(static function () use ($viewer, $s, $sid, $title, $public, $name, $network) {
        $m = community_lock_member($viewer);
        community_blocked($m, 'fav');
        community_limits($viewer['owner'], $network, 'fav');
        $id = list_insert($viewer, $s, $sid, $title, $public);
        if ($name !== null) {
            q('INSERT IGNORE INTO zs_web_list_items (list_id, target, name, created) VALUES (?, ?, ?, ?)',
                [$id, mb_strtolower($name, 'UTF-8'), mb_substr($name, 0, 120), time()]);
            list_recount($id, true);
            // 7.8.0: a map put on a public list: its sender hears of it (lib/notify_events.php)
            if ($public && function_exists('list_maps_tell')) list_maps_tell($viewer['owner'], $sid, $id, $title, [$name]);
        }
        community_event($viewer['owner'], $network, 'fav');
        return $id;
    });
    lists_made($viewer['owner'], true);
    return ['id'=>$id, 'message'=>$name !== null ? t('ml_created_added', $title, $name) : t('ml_created', $title)];
}

// A new list of the member, inside the transaction of a change with the member's row locked: the number of the
// lists on the server, the lists of a day and the title checked first. Returns its id.
function list_insert(array $viewer, array $s, int $sid, string $title, bool $public): int
{
    if ((int) val('SELECT COUNT(*) FROM zs_web_lists WHERE owner=UNHEX(?) AND server_id=?', [$viewer['owner'], $sid]) >= $s['lists_max']) {
        throw new CommunityRefusal(422, t('ml_full_lists', fmt_num($s['lists_max'])));
    }
    // the lists of a day counted by their creation (zs_web_member_events knows only ratings and hearts); the ones
    // deleted since count as well while APCu keeps their number (lists_made)
    $day = row('SELECT COUNT(*) AS n, MIN(created) AS first FROM zs_web_lists WHERE owner=UNHEX(?) AND created>?', [$viewer['owner'], time() - 86400]);
    [$made, $since] = lists_made($viewer['owner']);
    if (max((int) $day['n'], $made) >= $s['lists_day']) {
        $first = $made >= (int) $day['n'] && $since > 0 ? $since : (int) $day['first'];
        $wait = max(1, $first + 86400 - time() + 1);
        throw new CommunityRefusal(429, t('community_slow', community_wait($wait)), $wait);
    }
    if (list_title_taken($viewer['owner'], $sid, $title)) throw new CommunityRefusal(409, t('ml_title_taken'));
    $now = time();
    q('INSERT INTO zs_web_lists (owner, server_id, title, visibility, created, updated) VALUES (UNHEX(?), ?, ?, ?, ?, ?)',
        [$viewer['owner'], $sid, $title, $public ? 'public' : 'private', $now, $now]);
    return (int) db()->lastInsertId();
}

// 7.5.0: the lists a member made in a day, deleted ones too: [number, start of the day's window]. Kept in APCu,
// so making and deleting lists again and again does not get round lists_day; without APCu [0, 0] (then only
// the lists still there count). $add: one list more.
function lists_made(string $owner, bool $add = false): array
{
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return [0, 0];
    $key = 'zitrostats.listsmade.' . hash('sha256', ZS_ROOT . '|' . $owner);
    $now = time();
    $v = apcu_fetch($key);
    if (!is_array($v) || count($v) !== 2 || $now - (int) $v[1] >= 86400) $v = [0, $now];
    if ($add) {
        $v[0] = (int) $v[0] + 1;
        apcu_store($key, $v, max(1, 86400 - ($now - (int) $v[1])));
    }
    return [(int) $v[0], (int) $v[1]];
}

// A map into a list of the signed-in member, or out of it: ['on', 'items', 'message']. Taking a map out needs no
// map on the server (a map removed since stays removable) and is allowed to a blocked member, as with hearts.
function list_toggle(array $viewer, int $id, string $map, bool $add): array
{
    lists_need_on();
    $s = community_settings();
    $name = $map;
    if ($add) {
        $name = community_map_name(server_id(), $map);
        if ($name === null) throw new CommunityRefusal(404, t('fav_no_map'));
    }
    $target = mb_strtolower($name, 'UTF-8');
    $network = community_network();
    return community_atomic(static function () use ($viewer, $s, $id, $name, $target, $add, $network) {
        $m = community_lock_member($viewer);
        $l = list_lock_own($viewer, $id);
        $has = (bool) val('SELECT 1 FROM zs_web_list_items WHERE list_id=? AND target=?', [$id, $target]);
        if ($add && !$has) {
            community_blocked($m, 'fav');
            community_limits($viewer['owner'], $network, 'fav');
            if ((int) $l['items'] >= $s['list_items_max']) throw new CommunityRefusal(422, t('ml_full_items', fmt_num($s['list_items_max'])));
            q('INSERT IGNORE INTO zs_web_list_items (list_id, target, name, created) VALUES (?, ?, ?, ?)', [$id, $target, mb_substr($name, 0, 120), time()]);
            list_recount($id, true);
            community_event($viewer['owner'], $network, 'fav');
            // 7.8.0: a map put on a public list: its sender hears of it (lib/notify_events.php)
            if (list_public($l) && function_exists('list_maps_tell')) list_maps_tell($viewer['owner'], (int) $l['server_id'], $id, (string) $l['title'], [$name]);
        } elseif (!$add && $has) {
            q('DELETE FROM zs_web_list_items WHERE list_id=? AND target=?', [$id, $target]);
            list_recount($id, true);
        }
        $items = (int) val('SELECT items FROM zs_web_lists WHERE id=?', [$id]);
        return ['on'=>$add, 'items'=>$items, 'message'=>t($add ? 'ml_added' : 'ml_removed', $name, (string) $l['title'])];
    });
}

// The server's names of many maps, as community_map_name finds one (the statistics, the rotation, the files of
// "All maps"): [lower-case name => name]. A name the server does not know is left out.
function lists_map_names(int $sid, array $maps): array
{
    $want = [];
    foreach ($maps as $m) {
        if (is_string($m) && $m !== '' && mb_check_encoding($m, 'UTF-8') && mb_strlen($m) <= 120) $want[mb_strtolower($m, 'UTF-8')] = $m;
    }
    $out = [];
    foreach (array_chunk(array_map('strval', array_values($want)), 200) as $chunk) {
        foreach (registered_map_names($sid, $chunk) as $low => $name) $out[mb_strtolower((string) $low, 'UTF-8')] = (string) $name;
    }
    $left = array_diff_key($want, $out);
    try {
        if ($left) {
            foreach (rotation_catalog($sid)['rows'] ?? [] as $row) {
                if (!is_array($row) || !is_string($row['name'] ?? null)) continue;
                $low = mb_strtolower($row['name'], 'UTF-8');
                if (!isset($left[$low])) continue;
                $out[$low] = $row['name'];
                unset($left[$low]);
            }
        }
        if ($left && allmaps_visible($sid)) {
            foreach (allmaps_index($sid)['names'] as $name) {
                $low = mb_strtolower((string) $name, 'UTF-8');
                if (!isset($left[$low])) continue;
                $out[$low] = (string) $name;
                unset($left[$low]);
            }
        }
    } catch (Throwable $e) {
        error_log('ZitroStats website: names of the maps of a list: ' . $e->getMessage());
    }
    return $out;
}

// 7.5.0: the maps ticked on "All maps" into one list of the member, or into a new one ($id 0: $title names it):
// ['id', 'url', 'added', 'items', 'message']. One change for the limits and one transaction; the maps the list has
// already stay as they are, the ones over its room are left out, and the message counts both.
function list_add_many(array $viewer, int $id, array $maps, string $title = '', bool $public = false): array
{
    lists_need_on();
    $s = community_settings();
    $sid = server_id();
    $maps = array_values(array_filter($maps, 'is_string'));
    if (count($maps) > LIST_MANY_MAX) throw new CommunityRefusal(422, t('ml_many_max', fmt_num(LIST_MANY_MAX)));
    $asked = count(array_unique(array_map(static fn(string $m): string => mb_strtolower($m, 'UTF-8'), $maps)));
    $names = lists_map_names($sid, $maps);
    if (!$names) throw new CommunityRefusal(404, t('ml_many_none'));
    $new = $id === 0;
    if ($new) {
        $title = list_clean($title, LIST_TITLE_MAX, false);
        if ($title === '') throw new CommunityRefusal(422, t('ml_title_empty'));
    }
    $network = community_network();
    $r = community_atomic(static function () use ($viewer, $s, $sid, $id, $new, $title, $public, $names, $network) {
        $m = community_lock_member($viewer);
        community_blocked($m, 'fav');
        community_limits($viewer['owner'], $network, 'fav');
        if ($new) {
            $id = list_insert($viewer, $s, $sid, $title, $public);
            $open = $public;
        } else {
            $l = list_lock_own($viewer, $id);
            $title = (string) $l['title'];
            $open = list_public($l);
        }
        $have = [];
        foreach (rows('SELECT target FROM zs_web_list_items WHERE list_id=?', [$id]) as $row) $have[(string) $row['target']] = true;
        $fresh = array_diff_key($names, $have);
        $room = max(0, (int) $s['list_items_max'] - count($have));
        $add = array_slice($fresh, 0, $room, true);
        $now = time();
        foreach (array_chunk($add, 100, true) as $chunk) {
            $values = [];
            $args = [];
            foreach ($chunk as $low => $name) {
                $values[] = '(?, ?, ?, ?)';
                array_push($args, $id, (string) $low, mb_substr((string) $name, 0, 120), $now);
            }
            q('INSERT IGNORE INTO zs_web_list_items (list_id, target, name, created) VALUES ' . implode(', ', $values), $args);
        }
        if ($add) list_recount($id, true);
        if ($add || $new) community_event($viewer['owner'], $network, 'fav');
        // 7.8.0: maps put on a public list: their senders hear of it, one notification each (lib/notify_events.php)
        if ($add && $open && function_exists('list_maps_tell')) list_maps_tell($viewer['owner'], $sid, $id, $title, array_values($add));
        return ['id'=>$id, 'title'=>$title, 'added'=>count($add), 'had'=>count($names) - count($fresh), 'over'=>count($fresh) - count($add),
            'items'=>(int) val('SELECT items FROM zs_web_lists WHERE id=?', [$id])];
    });
    if ($new) lists_made($viewer['owner'], true);
    $parts = [];
    if ($r['had'] > 0) $parts[] = t('ml_many_had', fmt_num($r['had']));
    if ($r['over'] > 0) $parts[] = t('ml_many_over', fmt_num($r['over']), fmt_num((int) $s['list_items_max']));
    if ($asked > count($names)) $parts[] = t('ml_many_unknown', fmt_num($asked - count($names)));
    $message = t('ml_many_done', $r['title'], fmt_num($r['added']));
    if ($parts) $message = rtrim($message, '.') . ' (' . implode(', ', $parts) . ').';
    return ['id'=>$r['id'], 'url'=>list_url(['server_id'=>$sid, 'id'=>$r['id']]), 'added'=>$r['added'], 'items'=>$r['items'], 'message'=>$message];
}

// Pins a list (an own one of any kind, or another member's public one) or takes the pin away; a new pin counts
// as a heart does (the limits, the block), taking it away is always allowed.
function list_pin(array $viewer, int $id, bool $on): array
{
    lists_need_on();
    $s = community_settings();
    $network = community_network();
    return community_atomic(static function () use ($viewer, $s, $id, $on, $network) {
        $m = community_lock_member($viewer);
        $l = list_row($id, true);
        if ($l === null) throw new CommunityRefusal(404, t('ml_gone'));
        $own = hash_equals(strtolower((string) $l['owner_hex']), $viewer['owner']);
        if ($on) {
            if (!$own && !list_public($l)) throw new CommunityRefusal(404, t('ml_gone'));
            if (!val('SELECT 1 FROM zs_web_list_pins WHERE owner=UNHEX(?) AND list_id=?', [$viewer['owner'], $id])) {
                community_blocked($m, 'fav');
                community_limits($viewer['owner'], $network, 'fav');
                if ((int) val('SELECT COUNT(*) FROM zs_web_list_pins WHERE owner=UNHEX(?)', [$viewer['owner']]) >= $s['list_pins_max']) {
                    throw new CommunityRefusal(422, t('ml_full_pins', fmt_num($s['list_pins_max'])));
                }
                q('INSERT IGNORE INTO zs_web_list_pins (owner, list_id, created) VALUES (UNHEX(?), ?, ?)', [$viewer['owner'], $id, time()]);
                community_event($viewer['owner'], $network, 'fav');
                // 7.8.0: another member's list among the favourites: its owner hears of it, not who (lib/notify_events.php)
                if (!$own && function_exists('fav_list_tell')) fav_list_tell($viewer['owner'], $l);
            }
        } else {
            q('DELETE FROM zs_web_list_pins WHERE owner=UNHEX(?) AND list_id=?', [$viewer['owner'], $id]);
        }
        list_recount($id, false);
        // 7.5.0: another member's list goes to the favourites (a heart), one's own list is pinned (first in the dialog
        // of the "+"); the list's page shows its hearts again (hearts_text)
        // 7.7.0 (audit WWW-30): the number of hearts only where the pages show it (list_stats: community_counter_visible)
        $out = ['on'=>$on];
        if (community_counter_visible()) {
            $hearts = (int) val('SELECT pins FROM zs_web_lists WHERE id=?', [$id]);
            $out += ['hearts'=>$hearts, 'hearts_text'=>fmt_num($hearts)];
        }
        if (!$own && !list_public($l)) return $out + ['message'=>t('ml_unfaved_unavailable')];
        return $out + ['message'=>t($own ? ($on ? 'ml_pinned' : 'ml_unpinned') : ($on ? 'ml_faved' : 'ml_unfaved'), (string) $l['title'])];
    });
}

// The title, the note and who sees the list ($public null: unchanged). A blocked member may make a list private,
// nothing else. A list the moderation hid stays hidden from the others until a moderator restores it: public, it waits
// in the moderation's list; private, it is its owner's alone.
function list_edit(array $viewer, int $id, string $title, string $note, ?bool $public): array
{
    lists_need_on();
    $title = list_clean($title, LIST_TITLE_MAX, false);
    $note = list_clean($note, LIST_NOTE_MAX, true);
    if ($title === '') throw new CommunityRefusal(422, t('ml_title_empty'));
    $network = community_network();
    return community_atomic(static function () use ($viewer, $id, $title, $note, $public, $network) {
        $m = community_lock_member($viewer);
        $l = list_lock_own($viewer, $id);
        $renamed = $title !== (string) $l['title'] || $note !== (string) $l['note'];
        $visibility = $public === null ? (string) $l['visibility'] : ($public ? 'public' : 'private');
        $published = $visibility === 'public' && $l['visibility'] !== 'public';
        if ($renamed || $published) {
            community_blocked($m, 'fav');
            community_limits($viewer['owner'], $network, 'fav');
        }
        if ($renamed && list_title_taken($viewer['owner'], (int) $l['server_id'], $title, $id)) throw new CommunityRefusal(409, t('ml_title_taken'));
        q('UPDATE zs_web_lists SET title=?, note=?, visibility=?, updated=? WHERE id=?', [$title, $note, $visibility, time(), $id]);
        if ($renamed || $published) community_event($viewer['owner'], $network, 'fav');
        return ['message'=>t($l['state'] === 'hidden' && $visibility === 'public' ? 'ml_saved_hidden' : 'ml_saved', $title)];
    });
}

// A list and its maps and pins (also the other members' pins of it).
function list_delete(array $viewer, int $id): array
{
    lists_need_on();
    return community_atomic(static function () use ($viewer, $id) {
        community_lock_member($viewer);
        $l = list_lock_own($viewer, $id);
        q('DELETE FROM zs_web_list_items WHERE list_id=?', [$id]);
        q('DELETE FROM zs_web_list_pins WHERE list_id=?', [$id]);
        lists_forget([[(int) $l['server_id'], $id]]);
        q('DELETE FROM zs_web_lists WHERE id=?', [$id]);
        return ['message'=>t('ml_deleted', (string) $l['title'])];
    });
}

// Every list of the member on every server, the others' pins of them and the member's own pins.
function lists_delete_all(array $viewer): int
{
    if (!lists_ready()) throw new CommunityRefusal(503, t('community_off'));
    $n = community_atomic(static function () use ($viewer) {
        community_lock_member($viewer);
        $mine = rows('SELECT id, server_id FROM zs_web_lists WHERE owner=UNHEX(?) FOR UPDATE', [$viewer['owner']]);
        $ids = array_map('intval', array_column($mine, 'id'));
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            q("DELETE FROM zs_web_list_items WHERE list_id IN ($in)", $chunk);
            q("DELETE FROM zs_web_list_pins WHERE list_id IN ($in)", $chunk);
        }
        lists_forget(array_map(static fn(array $r): array => [(int) $r['server_id'], (int) $r['id']], $mine));
        q('DELETE FROM zs_web_lists WHERE owner=UNHEX(?)', [$viewer['owner']]);
        $pinned = array_map('intval', array_column(rows('SELECT list_id FROM zs_web_list_pins WHERE owner=UNHEX(?)', [$viewer['owner']]), 'list_id'));
        q('DELETE FROM zs_web_list_pins WHERE owner=UNHEX(?)', [$viewer['owner']]);
        foreach ($pinned as $other) list_recount($other, false);
        return count($ids);
    });
    return $n;
}

// 7.5.0: what deleted lists ([server id, list id] pairs) leave elsewhere: the other members' ratings of them and
// their counters of the last days
function lists_forget(array $lists): void
{
    $by = [];
    foreach ($lists as [$sid, $id]) $by[(int) $sid][] = (string) (int) $id;
    foreach ($by as $sid => $targets) {
        foreach (array_chunk($targets, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            if (social_ready('kinds')) q("DELETE FROM zs_web_member_ratings WHERE server_id=? AND kind='list' AND target IN ($in)", array_merge([$sid], $chunk));
            if (social_ready('lists')) q("DELETE FROM zs_web_list_hits WHERE list_id IN ($in)", array_map('intval', $chunk));
        }
    }
}

// 7.5.0: a view of a list's page or a download of its maps (TXT or ZIP), counted once a day for a visitor. A row of
// zs_web_list_hits keeps a keyed digest of the day, the kind, the list and the account (or a guest's network), which
// leads to nobody, for 2 days. Never the owner, a robot, a prefetch, a HEAD or a resumed download (the caller); the
// counters never touch `updated`, which tells the game that the lists changed.
function list_hit(array $l, string $kind): void
{
    if (!in_array($kind, ['view', 'download'], true) || !social_ready('lists') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || list_own($l)) return;
    $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($agent === '' || preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|headless|curl|wget|python|httpclient|okhttp/i', $agent)) return;
    foreach (['HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_PURPOSE', 'HTTP_X_MOZ'] as $header) {
        if (preg_match('/prefetch|prerender|preview/i', (string) ($_SERVER[$header] ?? ''))) return;
    }
    $day = intdiv(time(), 86400);
    $viewer = community_viewer();
    $who = $viewer !== null ? "member\0" . $viewer['owner'] : "network\0" . community_network();
    $digest = substr(hash_hmac('sha256', "list-hit-v1\0" . $day . "\0" . $kind . "\0" . (int) $l['id'] . "\0" . $who, rating_key()), 0, 24);
    try {
        if (q('INSERT IGNORE INTO zs_web_list_hits (list_id, kind, day, who) VALUES (?, ?, ?, UNHEX(?))', [(int) $l['id'], $kind, $day, $digest])->rowCount() === 1) {
            q('UPDATE zs_web_lists SET ' . ($kind === 'view' ? 'views=views+1' : 'downloads=downloads+1') . ' WHERE id=?', [(int) $l['id']]);
        }
    } catch (Throwable $e) {
        error_log('ZitroStats website: the counter of a list: ' . $e->getMessage());
    }
}

// ---------------- reading ----------------

// The member's lists of a server for the dialog: has the map, pinned first, then the latest changed.
function lists_pick_rows(string $owner, int $sid, string $map): array
{
    return rows('SELECT l.id, l.title, l.visibility, l.state, l.items,
        EXISTS(SELECT 1 FROM zs_web_list_items i WHERE i.list_id=l.id AND i.target=?) AS has_map,
        EXISTS(SELECT 1 FROM zs_web_list_pins p WHERE p.owner=l.owner AND p.list_id=l.id) AS pinned
        FROM zs_web_lists l WHERE l.owner=UNHEX(?) AND l.server_id=? ORDER BY pinned DESC, l.updated DESC, l.id DESC LIMIT 500',
        [mb_strtolower($map, 'UTF-8'), $owner, $sid]);
}

// How many public lists keep the map (the line of the map's page).
function lists_with_map(int $sid, string $map): int
{
    if (!lists_on()) return 0;
    return (int) val("SELECT COUNT(*) FROM zs_web_lists l JOIN zs_web_list_items i ON i.list_id=l.id AND i.target=?
        WHERE l.server_id=? AND l.visibility='public' AND l.state='ok'", [mb_strtolower($map, 'UTF-8'), $sid]);
}

// The lists of the directory, of a profile and of the account: [rows, total]. $o: servers (ids), q (title or author),
// map, by (member id), mine (owner hex: the member's own lists of any kind), pinned (owner hex), sort, page, per.
function lists_find(array $o): array
{
    $where = [];
    $args = [];
    $servers = array_values(array_map('intval', $o['servers'] ?? [server_id()]));
    if (!$servers) return [[], 0];
    $where[] = 'l.server_id IN (' . implode(',', array_fill(0, count($servers), '?')) . ')';
    array_push($args, ...$servers);
    $join = '';
    if (($o['mine'] ?? '') !== '') {
        $where[] = 'l.owner=UNHEX(?)';
        $args[] = $o['mine'];
    } else {
        if (($o['pinned'] ?? '') !== '') {
            // 7.5.0: the favourites, the hearts given to the others' lists (one's own lists are pinned, not favourites)
            $join = ' JOIN zs_web_list_pins pp ON pp.list_id=l.id AND pp.owner=UNHEX(?) AND pp.owner<>l.owner';
            array_unshift($args, $o['pinned']);
        }
        $where[] = "l.visibility='public' AND l.state='ok'";
    }
    $q = trim((string) ($o['q'] ?? ''));
    if ($q !== '') {
        $like = community_like($q);
        $where[] = '(l.title LIKE ? OR m.display LIKE ?)';
        array_push($args, $like, $like);
    }
    if (($o['map'] ?? '') !== '') {
        $where[] = 'EXISTS(SELECT 1 FROM zs_web_list_items mi WHERE mi.list_id=l.id AND mi.target=?)';
        $args[] = mb_strtolower((string) $o['map'], 'UTF-8');
    }
    if ((int) ($o['by'] ?? 0) > 0) {
        $where[] = 'm.id=?';
        $args[] = (int) $o['by'];
    }
    // 7.5.0: the lowest average in steps (6 = 3 stars), from RATING_LEAST ratings
    $scored = social_ready('lists');
    if ($scored && (int) ($o['min'] ?? 0) > 0) {
        $where[] = 'l.score_n>=? AND l.score_sum>=?*l.score_n';
        array_push($args, RATING_LEAST['list'], (int) $o['min']);
    }
    $from = ' FROM zs_web_lists l LEFT JOIN zs_web_members m ON m.owner=l.owner' . $join . ' WHERE ' . implode(' AND ', $where);
    $total = (int) val('SELECT COUNT(*)' . $from, $args);
    $sort = (string) ($o['sort'] ?? 'popular');
    if (!$scored && in_array($sort, ['best', 'downloads', 'views'], true)) $sort = 'popular';
    $order = match ($sort) {
        'new' => 'l.created DESC, l.id DESC',
        'changed' => 'l.updated DESC, l.id DESC',
        'big' => 'l.items DESC, l.pins DESC, l.id DESC',
        'az' => 'l.title, l.id',
        // 7.5.0: the ratings, the downloads and the views of the lists
        'best' => lists_best_order(),
        'downloads' => 'l.downloads DESC, l.pins DESC, l.id DESC',
        'views' => 'l.views DESC, l.pins DESC, l.id DESC',
        default => 'l.pins DESC, l.items DESC, l.updated DESC, l.id DESC',
    };
    $per = max(1, (int) ($o['per'] ?? LISTS_PER_PAGE));
    $off = max(0, ((int) ($o['page'] ?? 1) - 1) * $per);
    $list = rows('SELECT l.id, l.server_id, l.title, l.note, l.visibility, l.state, l.hidden_reason, l.items, l.pins, l.created, l.updated,
        ' . ($scored ? 'l.score_sum, l.score_n, l.views, l.downloads' : '0 AS score_sum, 0 AS score_n, 0 AS views, 0 AS downloads') . ',
        HEX(l.owner) AS owner_hex, m.id AS mid, m.display, m.home_sid, m.home_pid,
        (SELECT i.name FROM zs_web_list_items i WHERE i.list_id=l.id ORDER BY i.created, i.target LIMIT 1) AS first_map'
        . $from . ' ORDER BY ' . $order . ' LIMIT ' . $off . ', ' . $per, $args);
    return [$list, $total];
}

// 7.5.0: "Top rated": the average weighed toward the mean of all the public lists, as if each list had RATING_LEAST
// more ratings of that mean (3 ratings of 5 stars do not pass 40 of 4.8); the lists with fewer ratings after the others
function lists_best_order(): string
{
    $least = RATING_LEAST['list'];
    $all = row("SELECT SUM(score_sum) AS total, SUM(score_n) AS n FROM zs_web_lists WHERE visibility='public' AND state='ok'");
    $mean = (int) ($all['n'] ?? 0) > 0 ? (float) $all['total'] / (int) $all['n'] : 6.0;
    $prior = sprintf('%.4F', $mean * $least);
    return "(l.score_n>=$least) DESC, (l.score_sum+$prior)/(l.score_n+$least) DESC, l.score_n DESC, l.pins DESC, l.id DESC";
}

// The pins of the member on others' lists, the latest first (a list no longer public shows as unavailable).
function lists_pinned_by(string $owner, int $limit = 200): array
{
    $list = rows('SELECT l.id, l.server_id, l.title, l.visibility, l.state, l.items, l.pins, l.updated, HEX(l.owner) AS owner_hex,
        m.id AS mid, m.display, m.home_sid, m.home_pid, p.created AS pinned_at,
        (SELECT i.name FROM zs_web_list_items i WHERE i.list_id=l.id ORDER BY i.created, i.target LIMIT 1) AS first_map
        FROM zs_web_list_pins p JOIN zs_web_lists l ON l.id=p.list_id LEFT JOIN zs_web_members m ON m.owner=l.owner
        WHERE p.owner=UNHEX(?) AND l.owner<>p.owner ORDER BY p.created DESC LIMIT ' . max(1, $limit), [$owner]);
    return $list;
}

// the maps of a list, in the order they came
function list_items(int $id): array
{
    return rows('SELECT target, name, created FROM zs_web_list_items WHERE list_id=? ORDER BY created, target', [$id]);
}

// "1 map", "3 maps": the counter of a list's maps
function lists_count_text(string $what, int $n): string
{
    return $n === 1 ? t('ml_' . $what . '_one') : t('ml_' . $what . '_n', fmt_num($n));
}

// The counters of a list for its card and its page: the maps and the last change, each part whole on its line
// (7.5.0: the hearts went to list_stats)
function list_meta(array $l): string
{
    $parts = [lists_count_text('maps', (int) $l['items'])];
    $parts[] = t('ml_changed', fmt_date(date('Y-m-d H:i:s', (int) $l['updated']), false));
    return implode(' · ', array_map(static fn(string $p): string => '<span class="nowrap">' . h($p) . '</span>', $parts));
}

// 7.5.0: what the players think of a list: the average of its ratings (from RATING_LEAST of them, on a card), its
// hearts (the others' favourites, shown as the counter of the favourite maps is: community_counter_visible), the views
// of its page and the downloads of its maps. A card shows the ones above zero, small; the list's page ($page) all of
// them with their words, the hearts updated by app.js after a click (data-ml-hearts).
function list_stats(array $l, bool $page = false): string
{
    $out = [];
    $n = (int) ($l['score_n'] ?? 0);
    if (!$page && $n >= RATING_LEAST['list'] && rating_kind_open('list', (int) $l['server_id'])) {
        $mean = (int) $l['score_sum'] / $n;
        $out[] = '<span class="ml-stat ml-stat-rating"><span class="sr-only">' . h(t('stars_average', rating_value($mean / 2, 2)) . ', ' . t('stars_votes', $n)) . '</span>'
            . '<span class="ml-stat-vis" aria-hidden="true" title="' . h(t('stars_average', rating_value($mean / 2, 2)) . ' · ' . t('stars_votes', $n)) . '">'
            . rating_stars($mean) . '<span class="ml-stat-n">' . h(rating_value($mean / 2)) . '</span><small>(' . fmt_num($n) . ')</small></span></span>';
    }
    $counters = [
        ['heart', 'hearts', (int) $l['pins'], t('ml_stat_hearts'), t('ml_hearts_word'), community_counter_visible()],
        ['review', 'views', (int) ($l['views'] ?? 0), t('ml_stat_views'), count_word((int) ($l['views'] ?? 0), 'view', 'views', 'wyświetlenie', 'wyświetlenia', 'wyświetleń'), social_ready('lists')],
        ['download', 'downloads', (int) ($l['downloads'] ?? 0), t('ml_stat_downloads'), count_word((int) ($l['downloads'] ?? 0), 'download', 'downloads', 'pobranie', 'pobrania', 'pobrań'), social_ready('lists')],
    ];
    foreach ($counters as [$icon, $kind, $count, $label, $words, $shown]) {
        if (!$shown || (!$page && $count < 1)) continue;
        $out[] = '<span class="ml-stat ml-stat-' . $kind . '"' . ($page ? '' : ' title="' . h($label . ': ' . fmt_num($count)) . '"') . '>' . site_icon($icon)
            . ($page ? '' : '<span class="sr-only">' . h($label) . ': </span>')
            . '<span class="ml-stat-n"' . ($kind === 'hearts' ? ' data-ml-hearts' : '') . '>' . fmt_num($count) . '</span>'
            . ($page ? ' <span class="ml-stat-word">' . h($words) . '</span>' : '') . '</span>';
    }
    return implode('', $out);
}

// 7.5.0: the game of one of these servers reads the lists (its !lists and !list): map_lists of its status, false
// without [MySQL], with ListCommands = 0 or an older library
function lists_in_game(array $sids): bool
{
    static $memo = [];
    $sids = array_values(array_unique(array_map('intval', $sids)));
    if (!$sids || !has_table('zs_server') || !has_column('zs_server', 'data')) return false;
    $key = implode(',', $sids);
    if (!isset($memo[$key])) {
        $memo[$key] = false;
        foreach (rows('SELECT data FROM zs_server WHERE server_id IN (' . implode(',', array_fill(0, count($sids), '?')) . ')', $sids) as $r) {
            $j = json_decode((string) $r['data'], true);
            if (is_array($j) && !empty($j['map_lists'])) {
                $memo[$key] = true;
                break;
            }
        }
    }
    return $memo[$key];
}

// A text with the game's commands as code: %LISTS% and %LIST% of the translation become !lists and !list <number>;
// where no game of $sids reads the lists, the website's words of the text only ($key . '_web').
function lists_game_hint(string $key, array $sids): string
{
    if (!lists_in_game($sids)) return h(t($key . '_web'));
    return str_replace(['%LISTS%', '%LIST%'], ['<code>!lists</code>', '<code>!list &lt;' . h(t('ml_number')) . '&gt;</code>'], h(t($key, '%LISTS%', '%LIST%')));
}

// 7.5.0: the first maps of each list, as they came, for the pictures of the cards: [list id => [names]] (one query)
function lists_cover_maps(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
    if (!$ids) return [];
    $parts = [];
    foreach ($ids as $id) {
        $parts[] = '(SELECT list_id, name, created, target FROM zs_web_list_items WHERE list_id=' . $id . ' ORDER BY created, target LIMIT ' . LIST_COVER_MAPS . ')';
    }
    $out = [];
    foreach (rows(implode(' UNION ALL ', $parts) . ' ORDER BY list_id, created, target') as $r) $out[(int) $r['list_id']][] = (string) $r['name'];
    return $out;
}

// 7.5.0: the picture of a list's card: the pictures of up to four maps (one fills it, two one above the other, three
// one wide above two, four in a square), "+N" for the list's other maps, and the next maps (data-ml-more) that
// app.js shows in turn in the tiles. [the attributes of the link, its inside]
function list_cover(array $names, int $items, int $sid): array
{
    $pics = [];
    foreach ($names as $name) {
        $u = thumb_urls($name, [160, 320], $sid);
        if ($u) $pics[] = [$name, $u];
    }
    if (!$pics) return ['', '<span class="thumb sm none">' . site_icon('lists') . '</span>'];
    $shown = array_slice($pics, 0, 4);
    $n = count($shown);
    $html = '';
    foreach ($shown as $i => [$name, $u]) {
        // a wide tile (one map, either of two, the first of three) takes the larger picture
        $wide = $n <= 2 || ($n === 3 && $i === 0);
        $html .= '<span class="ml-tile"><img src="' . h($u[$wide ? 320 : 160]) . '" alt="" title="' . h($name) . '" loading="lazy" decoding="async"></span>';
    }
    if ($items > $n) $html .= '<span class="ml-cover-more">' . h(t('ml_thumbs_more', fmt_num($items - $n))) . '</span>';
    $more = [];
    foreach (array_slice($pics, 4) as [$name, $u]) $more[] = ['n'=>$name, 'u'=>$u[160]];
    $attrs = ' data-tiles="' . $n . '"' . ($n === 4 && $more ? ' data-ml-more="' . h(json_encode($more, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) . '"' : '');
    return [$attrs, $html];
}

// The lists as cards (the directory, the profile, the account): the pictures of its maps, the title, the author,
// the counters and the last change. $servers: the server's name too; $own: the badge of who sees it.
function lists_cards(array $list, bool $servers, bool $own = false, bool $authors = true): string
{
    $names = registered_servers();
    $covers = lists_cover_maps(array_column($list, 'id'));
    $out = '<ul class="ml-grid">';
    foreach ($list as $r) {
        $sid = (int) $r['server_id'];
        [$author, $link] = list_author($r);
        [$coverAttrs, $cover] = list_cover($covers[(int) $r['id']] ?? [], (int) $r['items'], $sid);
        $badges = '';
        if ($own || list_own($r)) {
            $badges = $r['state'] === 'hidden' ? '<span class="badge bad">' . h(t('ml_hidden')) . '</span>'
                : '<span class="badge' . ($r['visibility'] === 'public' ? ' info' : '') . '">' . h(t($r['visibility'] === 'public' ? 'ml_public' : 'ml_private')) . '</span>';
        }
        $by = [];
        if ($authors) $by[] = $link !== '' ? '<a href="' . h($link) . '">' . h($author) . '</a>' : h($author);
        if ($servers) $by[] = h((string) ($names[$sid]['name'] ?? '#' . $sid));
        $out .= '<li class="card ml-card"><a class="ml-card-pic' . ($coverAttrs !== '' ? ' ml-cover' : '') . '" href="' . h(list_url($r)) . '" tabindex="-1" aria-hidden="true"' . $coverAttrs . '>'
            . $cover . '</a>'
            . '<div class="ml-card-body"><h3 class="ml-card-title"><a href="' . h(list_url($r)) . '">' . h((string) $r['title']) . '</a></h3>'
            . ($by ? '<p class="ml-card-by small">' . implode(' · ', $by) . '</p>' : '')
            . '<p class="ml-card-meta dim small">' . list_meta($r) . '</p>'
            . (($stats = list_stats($r)) !== '' ? '<p class="ml-card-stats small">' . $stats . '</p>' : '')
            . ($badges !== '' ? '<p class="ml-card-badges">' . $badges . '</p>' : '') . '</div></li>';
    }
    return $out . '</ul>';
}

// ---------------- the "+" and the dialog ----------------

// 7.5.0: the inside of the dialog for the maps ticked on "All maps": the member's lists of this server to choose
// from (a full one cannot be chosen) or a new list; app.js puts the ticked names into the form (maps[]) and sends it.
function lists_many_html(array $viewer, int $sid, string $back): string
{
    $s = community_settings();
    $rows = lists_pick_rows($viewer['owner'], $sid, '');
    $html = '<form method="post" action="' . h(url(['s'=>$sid, 'p'=>'community'])) . '" class="ml-many" data-ml-many>' . csrf_field()
        . '<input type="hidden" name="op" value="listmany"><input type="hidden" name="back" value="' . h($back) . '">'
        . '<p class="dim small ml-many-hint">' . h(t('ml_many_pick')) . '</p>';
    if (count($rows) > 6) {
        $html .= '<label class="ml-search"><span class="sr-only">' . h(t('ml_search')) . '</span>' . site_icon('search')
            . '<input type="search" data-ml-filter placeholder="' . h(t('ml_search')) . '" autocomplete="off"></label>';
    }
    $html .= '<ul class="ml-rows ml-many-rows">';
    $first = true;
    foreach ($rows as $r) {
        $full = (int) $r['items'] >= $s['list_items_max'];
        $badge = $r['state'] === 'hidden' ? '<span class="badge bad">' . h(t('ml_hidden')) . '</span>'
            : ($r['visibility'] === 'public' ? '<span class="badge info">' . h(t('ml_public')) . '</span>' : '');
        $html .= '<li class="ml-row" data-ml-title="' . h(mb_strtolower((string) $r['title'], 'UTF-8')) . '"><label class="ml-many-choice' . ($full ? ' full' : '') . '"'
            . ($full ? ' title="' . h(t('ml_full_items', fmt_num($s['list_items_max']))) . '"' : '') . '>'
            . '<input type="radio" name="list" value="' . (int) $r['id'] . '"' . ($full ? ' disabled' : ($first ? ' checked' : '')) . ' required>'
            . '<span class="ml-title">' . h((string) $r['title']) . '</span>' . $badge
            . '<span class="ml-count dim">' . h(lists_count_text('maps', (int) $r['items'])) . '</span></label></li>';
        if (!$full) $first = false;
    }
    if (count($rows) < $s['lists_max']) {
        $html .= '<li class="ml-row ml-many-new"><label class="ml-many-choice"><input type="radio" name="list" value="new"' . ($first ? ' checked' : '') . ' required>'
            . '<span class="ml-title">' . site_icon('plus') . h(t('ml_new')) . '</span></label>'
            . '<div class="ml-many-new-fields"><input name="title" maxlength="' . LIST_TITLE_MAX . '" placeholder="' . h(t('ml_new_ph')) . '" aria-label="' . h(t('ml_many_new_title')) . '">'
            . '<label class="ml-new-public"><input type="checkbox" name="public" value="1"> ' . h(t('ml_make_public')) . '</label></div></li>';
    }
    $html .= '</ul>';
    if (count($rows) >= $s['lists_max']) $html .= '<p class="dim small">' . h(t('ml_full_lists', fmt_num($s['lists_max']))) . '</p>';
    return $html . '<p class="ml-many-foot"><button type="submit" class="primary" data-ml-many-go>' . site_icon('plus') . '<span></span></button></p></form>';
}

// The plus of the button (Font Awesome Free "plus", CC BY 4.0): over the whole button like the heart, so that it
// sits in the middle of the ring at any size.
function list_plus_icon(): string
{
    return '<svg class="list-plus" viewBox="-224 -256 896 1024" aria-hidden="true" focusable="false"><path d="M256 64c0-17.7-14.3-32-32-32s-32 14.3-32 32l0 160-160 0c-17.7 0-32 14.3-32 32s14.3 32 32 32l160 0 0 160c0 17.7 14.3 32 32 32s32-14.3 32-32l0-160 160 0c17.7 0 32-14.3 32-32s-14.3-32-32-32l-160 0 0-160z"/></svg>';
}

// The "+" beside a map: a member opens the dialog of the lists (app.js), without JavaScript the page of the choice;
// a guest gets the way to the sign-in where $guests (the map's page and its tile).
function list_add_button(int $sid, string $map, string $class = '', bool $guests = false): string
{
    if (!lists_on() || all_servers_view() || $map === '') return '';
    $cls = $class !== '' ? ' ' . $class : '';
    if (community_viewer() === null) {
        if (!$guests || !community_set('fav_guest_login')) return '';
        $label = t('ml_signin');
        return '<span class="list-form' . $cls . '"><a class="list-btn" href="' . h(player_signin_url()) . '" title="' . h($label) . '" aria-label="'
            . h($label . ': ' . $map) . '">' . list_plus_icon() . '</a></span>';
    }
    static $ids = [];
    $id = 'ml-' . substr(md5($sid . '|' . mb_strtolower($map, 'UTF-8')), 0, 12);
    $ids[$id] = ($ids[$id] ?? 0) + 1;
    if ($ids[$id] > 1) $id .= '-' . $ids[$id];
    $label = t('ml_add');
    $pick = ['s'=>$sid, 'p'=>'lists', 'op'=>'pick', 'map'=>$map];
    return '<span class="list-form' . $cls . '" id="' . $id . '"><a class="list-btn" href="' . h(url($pick + ['back'=>community_here(), 'anchor'=>$id])) . '" data-lists="'
        . h(url($pick)) . '" aria-haspopup="dialog" title="' . h($label) . '" aria-label="' . h($label . ': ' . $map) . '">' . list_plus_icon() . '</a></span>';
}

// The inside of the dialog and of the page of the choice: the heart, the member's lists of this server with the map
// or without it, their pins, and a new list. Every row is a form of its own (POST p=community): the dialog sends
// them with fetch and draws the answer again, the page sends them as they are and comes back.
function lists_pick_html(array $viewer, int $sid, string $map, string $back, string $anchor): string
{
    $s = community_settings();
    $action = h(url(['s'=>$sid, 'p'=>'community']));
    $hidden = static function (string $op, array $more = []) use ($map, $back, $anchor): string {
        $out = csrf_field() . '<input type="hidden" name="op" value="' . h($op) . '"><input type="hidden" name="map" value="' . h($map) . '">'
            . '<input type="hidden" name="back" value="' . h($back) . '"><input type="hidden" name="anchor" value="' . h($anchor) . '"><input type="hidden" name="pick" value="1">';
        foreach ($more as $k => $v) $out .= '<input type="hidden" name="' . h($k) . '" value="' . h((string) $v) . '">';
        return $out;
    };
    $rows = lists_pick_rows($viewer['owner'], $sid, $map);
    $html = '<div class="ml-pick" data-ml-map="' . h($map) . '">';
    if (count($rows) > 6) {
        $html .= '<label class="ml-search"><span class="sr-only">' . h(t('ml_search')) . '</span>' . site_icon('search')
            . '<input type="search" data-ml-filter placeholder="' . h(t('ml_search')) . '" autocomplete="off"></label>';
    }
    $html .= '<ul class="ml-rows">';
    if (community_set('fav_enabled')) {
        $on = isset(community_fav_marks($sid, [$map])[mb_strtolower($map, 'UTF-8')]);
        $html .= '<li class="ml-row ml-fav"><span class="ml-row-main">' . community_heart($sid, $map, $on, 'ml-heart', 'ml')
            . '<span class="ml-title">' . h(t('fav_title')) . '</span></span></li>';
    }
    foreach ($rows as $r) {
        $id = (int) $r['id'];
        $on = (bool) $r['has_map'];
        $full = !$on && (int) $r['items'] >= $s['list_items_max'];
        $pinned = (bool) $r['pinned'];
        $badge = $r['state'] === 'hidden' ? '<span class="badge bad">' . h(t('ml_hidden')) . '</span>'
            : ($r['visibility'] === 'public' ? '<span class="badge info">' . h(t('ml_public')) . '</span>' : '');
        $html .= '<li class="ml-row" data-ml-title="' . h(mb_strtolower((string) $r['title'], 'UTF-8')) . '" data-ml-list="' . $id . '">'
            . '<form method="post" action="' . $action . '" class="ml-toggle-form" data-ml>' . $hidden($on ? 'listdel' : 'listadd', ['list'=>$id])
            . '<button type="submit" class="ml-toggle" role="checkbox" aria-checked="' . ($on ? 'true' : 'false') . '"' . ($full ? ' disabled title="' . h(t('ml_full_items', fmt_num($s['list_items_max']))) . '"' : '') . '>'
            . '<span class="ml-box" aria-hidden="true">' . site_icon('check') . '</span><span class="ml-title">' . h((string) $r['title']) . '</span>'
            . $badge . '<span class="ml-count dim">' . h(lists_count_text('maps', (int) $r['items'])) . '</span></button></form>'
            . '<form method="post" action="' . $action . '" class="ml-pin-form" data-ml>' . $hidden($pinned ? 'listunpin' : 'listpin', ['list'=>$id])
            . '<button type="submit" class="ml-pin' . ($pinned ? ' on' : '') . '" aria-pressed="' . ($pinned ? 'true' : 'false') . '" title="' . h(t($pinned ? 'ml_unpin' : 'ml_pin')) . '" aria-label="'
            . h(t($pinned ? 'ml_unpin' : 'ml_pin') . ': ' . $r['title']) . '">' . site_icon('pin') . '</button></form></li>';
    }
    $html .= '</ul>';
    if (!$rows) $html .= '<p class="dim small ml-empty">' . h(t('ml_none_yet')) . '</p>';
    if (count($rows) < $s['lists_max']) {
        $html .= '<form method="post" action="' . $action . '" class="ml-new" data-ml>' . $hidden('listnew')
            . '<label class="ml-new-title"><span>' . h(t('ml_new')) . '</span><input name="title" maxlength="' . LIST_TITLE_MAX . '" required placeholder="' . h(t('ml_new_ph')) . '"></label>'
            . '<label class="ml-new-public"><input type="checkbox" name="public" value="1"> ' . h(t('ml_make_public')) . '</label>'
            . '<button type="submit" class="primary">' . site_icon('plus') . h(t('ml_create_add')) . '</button></form>';
    } else {
        $html .= '<p class="dim small">' . h(t('ml_full_lists', fmt_num($s['lists_max']))) . '</p>';
    }
    $html .= '<p class="ml-foot small"><a href="' . h(url(['s'=>$sid, 'p'=>'account', 'tab'=>'lists'])) . '">' . h(t('ml_mine')) . '</a> · <a href="'
        . h(url(['s'=>$sid, 'p'=>'lists'])) . '">' . h(t('ml_directory')) . '</a></p></div>';
    return $html;
}
