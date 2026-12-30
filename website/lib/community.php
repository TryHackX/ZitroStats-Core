<?php
declare(strict_types=1);
require_once __DIR__ . '/staff.php';

// The members of the community: the settings, who somebody is here, what a member shows of the profile, the limits of the
// actions, the blocks and the log of the moderation. The favourites, the ratings and the lists of both: lib/favorites.php,
// lib/ratings_members.php, lib/community_lists.php.
// A list belongs to HMAC(rating key, "member-v1\0" + identity): stable for one account and never shown.

const COMMUNITY_TABLES = ['zs_web_members', 'zs_web_favorites', 'zs_web_member_ratings', 'zs_web_member_events', 'zs_web_moderation_log'];
const COMMUNITY_FOREVER = 4294967295;
const COMMUNITY_VISIBILITY = ['members', 'private', 'public'];
// the parts of a public profile (pages/player.php) its member may hide from the others; all shown by default
const PROFILE_PARTS = ['activity', 'stats', 'weapons', 'maps', 'climb', 'names', 'achievements', 'uploads', 'lists'];
const COMMUNITY_EVENT_DAYS = 2;
const COMMUNITY_LOG_DAYS = 365;

// A refused action: its HTTP status, the message for the visitor and the seconds to wait (429).
final class CommunityRefusal extends RuntimeException
{
    public int $status;
    public int $retry;

    public function __construct(int $status, string $message, int $retry = 0)
    {
        parent::__construct($message);
        $this->status = $status;
        $this->retry = $retry;
    }
}

// ---------------- settings ----------------

function community_defaults(): array
{
    return [
        'fav_enabled'=>true, 'fav_limit'=>1000, 'fav_lists'=>true, 'fav_guest_login'=>true, 'fav_counter'=>'members',
        'rate_maps'=>true, 'rate_runs'=>true, 'require_played'=>false, 'min_minutes'=>0,
        'fav_default'=>'members', 'rated_default'=>'members', 'allow_public'=>false,
        'rate_min'=>10, 'rate_hour'=>100, 'rate_day'=>300, 'fav_min'=>30, 'fav_hour'=>300,
        'net_rate_hour'=>200, 'net_fav_hour'=>600,
        'detect'=>true, 'detect_short_min'=>15, 'detect_short_count'=>20, 'detect_long_hours'=>24, 'detect_long_count'=>60,
        'detect_share'=>85, 'detect_action'=>'hold', 'hold_hours'=>24,
        // what the moderators may do (lib/rights.php): the packages of the players' maps, the rotation, the chat, the lists and
        // the commands of the game
        'mod_block'=>true, 'mod_max_days'=>7, 'mod_packs'=>false, 'mod_packs_yes'=>false, 'mod_packs_swap'=>false, 'mod_packs_no'=>false, 'mod_packs_off'=>false, 'mod_packs_del'=>false,
        'mod_unrotate'=>false, 'mod_chat'=>true, 'mod_lists'=>true,
        // the players' requests (lib/requests.php), who decides them and the notifications (lib/notify.php)
        'req_rotation'=>true, 'req_unrotate'=>true, 'req_coop'=>true, 'req_day'=>10, 'req_open'=>20, 'mod_rotation'=>true, 'mod_coop'=>false, 'notify'=>true,
        // the members' lists of maps (lib/lists.php); the game reads the public ones with [MapVote] ListCommands
        'lists_enabled'=>true, 'lists_max'=>30, 'list_items_max'=>300, 'lists_day'=>20, 'list_pins_max'=>200, 'list_zip'=>true,
        // the number of the list with the easy maps of the page "Start here" (0 = none)
        'start_list'=>0,
        // lib/social.php and lib/tiers.php: following players, the ratings of lists and of players (on the chosen servers, after
        // minutes of play there), the difficulty voted by the players and what the moderators decide
        'follow'=>true, 'list_rate'=>true, 'player_rate_servers'=>[], 'player_rate_minutes'=>60,
        'tier_votes'=>true, 'tier_min_votes'=>5, 'mod_tier'=>false, 'mod_runs'=>false,
        // the editor (lib/richtext.php), comments (lib/comments.php), private messages (lib/messages.php), friends
        // (lib/people.php), reports of comments and messages (lib/content_reports.php) and the pulse of the signed-in pages
        'rt_formats'=>'both', 'rt_default'=>'bbcode', 'rt_preview_min'=>30,
        'cmt_maps'=>true, 'cmt_runs'=>true, 'cmt_guests_read'=>true, 'cmt_max'=>1000, 'cmt_lines'=>20, 'cmt_links'=>3, 'cmt_depth'=>3,
        'cmt_per_page'=>20, 'cmt_edit_min'=>15, 'cmt_delete_min'=>60, 'cmt_hour'=>30, 'cmt_votes'=>true, 'cmt_sort'=>'best',
        'cmt_premod'=>false, 'cmt_new_days'=>3, 'cmt_mod'=>true,
        // a comment with a link to another site waits for a look of the moderation (it shows at once)
        'cmt_link_check'=>true,
        'pm_enabled'=>true, 'pm_who'=>'friends', 'pm_day'=>50, 'pm_max'=>4000, 'pm_links'=>10, 'pm_new_hour'=>8, 'pm_new_day'=>20,
        'pm_net_hour'=>240, 'pm_live'=>'10', 'pm_typing'=>true, 'pm_archive_returns'=>true, 'pm_trash_days'=>30, 'live_seconds'=>'60',
        'fr_enabled'=>true, 'fr_max'=>500, 'fr_day'=>50,
        'crep_comments'=>true, 'crep_messages'=>true, 'crep_hour'=>20, 'crep_mod_messages'=>false,
        // the members' proposals of teleports and launch pads (lib/tele.php): one daily and one open limit for
        // the kinds tele and telefix together, and the drafts a member keeps
        'tele_on'=>true, 'tele_day'=>5, 'tele_open'=>20, 'tele_drafts'=>10,
        // the commands of the admins the moderators and the admins by SteamID have, a switch for each group
    ] + staff_defaults();
}

function community_ranges(): array
{
    return [
        'fav_limit'=>[10, 10000], 'min_minutes'=>[0, 6000],
        'rate_min'=>[1, 1000], 'rate_hour'=>[1, 10000], 'rate_day'=>[1, 100000], 'fav_min'=>[1, 1000], 'fav_hour'=>[1, 10000],
        'net_rate_hour'=>[1, 100000], 'net_fav_hour'=>[1, 100000],
        'detect_short_min'=>[1, 240], 'detect_short_count'=>[3, 1000], 'detect_long_hours'=>[1, 168], 'detect_long_count'=>[3, 10000],
        'detect_share'=>[50, 100], 'hold_hours'=>[1, 720], 'mod_max_days'=>[1, 365],
        'req_day'=>[1, 1000], 'req_open'=>[1, 1000],
        'lists_max'=>[1, 500], 'list_items_max'=>[10, 5000], 'lists_day'=>[1, 1000], 'list_pins_max'=>[10, 5000], 'start_list'=>[0, 999999999],
        'player_rate_minutes'=>[0, 6000], 'tier_min_votes'=>[2, 100],
        'rt_preview_min'=>[5, 300], 'cmt_max'=>[50, 10000], 'cmt_lines'=>[3, 200], 'cmt_links'=>[0, 20], 'cmt_depth'=>[0, 8],
        'cmt_per_page'=>[5, 100], 'cmt_edit_min'=>[0, 1440], 'cmt_delete_min'=>[0, 1440], 'cmt_hour'=>[1, 1000], 'cmt_new_days'=>[0, 90],
        'pm_day'=>[1, 1000], 'pm_max'=>[200, 20000], 'pm_links'=>[0, 50], 'pm_new_hour'=>[0, 1000], 'pm_new_day'=>[0, 10000],
        'pm_net_hour'=>[1, 100000], 'pm_trash_days'=>[0, 365], 'fr_max'=>[10, 1000], 'fr_day'=>[1, 1000], 'crep_hour'=>[1, 1000],
        'tele_day'=>[1, 1000], 'tele_open'=>[1, 1000], 'tele_drafts'=>[1, 100],
    ];
}

function community_choices(): array
{
    return ['fav_counter'=>['off', 'members', 'all'], 'fav_default'=>COMMUNITY_VISIBILITY, 'rated_default'=>COMMUNITY_VISIBILITY,
        'detect_action'=>['hold', 'flag'],
        // the seconds of the live refresh are a choice: 0 (off) or a sensible interval, never 1 or 2
        'rt_formats'=>['both', 'bbcode', 'markdown'], 'rt_default'=>['bbcode', 'markdown'], 'cmt_sort'=>['best', 'new', 'old'],
        'pm_who'=>['friends', 'all', 'nobody'], 'pm_live'=>['0', '5', '10', '15', '30', '60'], 'live_seconds'=>['0', '15', '30', '60', '120', '300']];
}

// Known keys only, each one checked: a flag is a boolean, a number stays in its range, a choice in its list, a list
// of servers holds registered ones.
function community_clean(array $in): array
{
    $out = community_defaults();
    $ranges = community_ranges();
    $choices = community_choices();
    foreach ($out as $k => $default) {
        if (!array_key_exists($k, $in)) continue;
        $v = $in[$k];
        if (is_bool($default)) {
            $b = is_bool($v) ? $v : filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($b !== null) $out[$k] = $b;
        } elseif (is_int($default)) {
            if ((is_int($v) || (is_string($v) && preg_match('/^-?\d{1,9}$/D', $v)))) $out[$k] = max($ranges[$k][0], min($ranges[$k][1], (int) $v));
        } elseif (is_array($default)) {
            if (!is_array($v)) continue;
            $ids = [];
            foreach ($v as $x) {
                if ((is_int($x) || (is_string($x) && preg_match('/^[1-9][0-9]{0,8}$/D', $x))) && isset(registered_servers()[(int) $x])) $ids[(int) $x] = (int) $x;
            }
            ksort($ids);
            $out[$k] = array_values($ids);
        } elseif (is_string($v) && in_array($v, $choices[$k] ?? [], true)) {
            $out[$k] = $v;
        }
    }
    return $out;
}

function community_settings(): array
{
    static $s;
    if ($s === null) {
        $over = cfg('community', []);
        $s = community_clean(array_merge(is_array($over) ? $over : [], read_json_file(site_state_path('community.json'))));
    }
    return $s;
}

function community_set(string $key)
{
    return community_settings()[$key];
}

function community_save(array $values): void
{
    write_site_file('community.json', json_encode(community_clean($values), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
}

// The five tables exist and the website may use them (SHOW TABLES lists only granted tables).
function community_ready(): bool
{
    static $ready;
    if ($ready === null) {
        $ready = true;
        try {
            foreach (array_merge(COMMUNITY_TABLES, ['zs_web_ratings']) as $t) {
                if (!has_table($t)) { $ready = false; break; }
            }
        } catch (Throwable $e) {
            $ready = false;
        }
        if ($ready) community_gc();
    }
    return $ready;
}

// The counters of the limits live COMMUNITY_EVENT_DAYS, the moderation log COMMUNITY_LOG_DAYS: the first
// request of an hour (APCu, else a stamp file in data_dir) removes what is older, also on a quiet site.
// Never inside a transaction, where it would hold the locks longer.
function community_gc(): void
{
    try {
        if (db()->inTransaction()) return;
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            if (!apcu_add('zitrostats.community.gc.' . hash('sha256', ZS_ROOT), 1, 3600)) return;
        } else {
            $stamp = site_state_path('community-gc.stamp');
            $at = @filemtime($stamp);
            if (($at !== false && $at > time() - 3600) || !@touch($stamp)) return;
        }
        foreach ([['zs_web_member_events', COMMUNITY_EVENT_DAYS], ['zs_web_moderation_log', COMMUNITY_LOG_DAYS]] as [$table, $days]) {
            for ($i = 0; $i < 10 && q("DELETE FROM $table WHERE at_time<? LIMIT 5000", [time() - $days * 86400])->rowCount() === 5000; $i++);
        }
        requests_gc();
        // the messages are off: what is left of the game's map of their recipients goes
        member_profiles_settle();
        // the lines of the website's chat older than the moderation keeps them, also on a quiet chat
        webchat_gc();
        // the merges the game finished are followed up also when nobody opens the account
        // or the panel (lib/profile_links.php)
        profile_merge_followups();
        // the scores kept on the lists, counted again from their ratings; the counters of the lists remember
        // a visitor for a day, their rows go after 2
        lists_rescore();
        if (social_ready('lists')) q('DELETE FROM zs_web_list_hits WHERE day<? LIMIT 20000', [intdiv(time(), 86400) - 2]);
        // comments, messages and reports of contents (lib/comments.php, messages.php, content_reports.php)
        if (talk_ready()) {
            comments_gc();
            messages_gc();
            reports_gc();
        }
        reports_answered_gc();
        // who sent the maps of the approved packages (lib/uploads.php). It reads every review and map file: after the page
        // went to the visitor
        if (social_ready('credits')) {
            register_shutdown_function(static function (): void {
                if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
                ignore_user_abort(true);
                @set_time_limit(300);
                try {
                    uploads_credit_sync();
                } catch (Throwable $e) {
                    error_log('ZitroStats website: map credits: ' . $e->getMessage());
                }
            });
        }
    } catch (Throwable $e) {
        error_log('ZitroStats website: community clean-up: ' . $e->getMessage());
    }
}

// ---------------- who ----------------

function community_owner(string $identity): string
{
    return hash_hmac('sha256', "member-v1\0" . $identity, rating_key());
}

// The signed-in player: identity, owner (hex), profiles and the stored row (null before the first action).
function community_viewer(): ?array
{
    static $memo = [];
    if (!community_ready()) return null;
    $user = player_current();
    if ($user === null) return null;
    $key = $user['key'];
    if (!array_key_exists($key, $memo)) {
        $owner = community_owner($key);
        $memo[$key] = ['identity'=>$key, 'owner'=>$owner, 'profiles'=>$user['profiles'],
            'member'=>row('SELECT *, HEX(owner) AS owner_hex FROM zs_web_members WHERE owner=UNHEX(?)', [$owner])];
    }
    return $memo[$key];
}

// guest, member, moderator or admin (the panel's admins moderate everything)
function community_role(): string
{
    if (is_admin()) return 'admin';
    $viewer = community_viewer();
    if ($viewer === null) return 'guest';
    return ($viewer['member']['role'] ?? '') === 'moderator' ? 'moderator' : 'member';
}

function community_can_moderate(): bool
{
    return community_ready() && in_array(community_role(), ['admin', 'moderator'], true);
}

// What waits for a decision of the signed-in moderation (only for community_can_moderate()), by the tabs of its page in the
// order of its menu: the ratings the detection held, the requests, the reports, the runs while the moderators decide them,
// the comments with links to other sites (not those of the pre-moderation: their count stays in the menu)
function moderation_queues(): array
{
    return ['held'=>(int) val("SELECT COUNT(*) FROM zs_web_member_ratings WHERE state='held'"), 'requests'=>requests_open_count(),
        // an admin has the packages in the panel (panel_queues)
        'packages'=>!is_admin() && mod_may('mod_packs') ? array_sum(packages_waiting()) : 0,
        'creports'=>reports_open_count(), 'runs'=>run_mod_on() ? run_mod_count() : 0, 'comments'=>reports_comments_count()];
}

// The one acting in the moderation: [type, owner hex or null, name].
function community_actor(): array
{
    if (is_admin()) return ['admin', null, admin_name()];
    $viewer = community_viewer();
    if ($viewer !== null && ($viewer['member']['role'] ?? '') === 'moderator') {
        return ['mod', $viewer['owner'], (string) ($viewer['member']['display'] ?? '')];
    }
    throw new CommunityRefusal(403, t('mod_denied'));
}

// A whole IPv4 address or the /56 of an IPv6 one, keyed: the raw address never reaches a table.
function community_network(): string
{
    $bin = @inet_pton((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($bin === false) $bin = '';
    if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") $bin = substr($bin, 12);
    if (strlen($bin) === 16) $bin = substr($bin, 0, 7);
    return substr(hash_hmac('sha256', "network-v1\0" . $bin, rating_key()), 0, 32);
}

// S + unsigned 32-bit account ID, or a personal SteamID64, as the SteamID64 (decimal addition: 32-bit PHP too).
function community_steam_id64(string $key): ?string
{
    if (preg_match('/^[0-9]{17}$/D', $key)) return player_game_steam_key($key) !== null ? $key : null;
    if (!preg_match('/^S([1-9][0-9]{0,9})$/D', $key, $m)) return null;
    if (strlen($m[1]) === 10 && strcmp($m[1], '4294967295') > 0) return null;
    $a = str_pad($m[1], 17, '0', STR_PAD_LEFT);
    $out = '';
    $carry = 0;
    for ($i = 16; $i >= 0; --$i) {
        $n = (int) $a[$i] + (int) PLAYER_STEAM_BASE[$i] + $carry;
        $carry = intdiv($n, 10);
        $out = ($n % 10) . $out;
    }
    return $carry ? null : $out;
}

// The identity the website gives the owner of a game profile, the same one player_current() gives after a
// sign-in; null when the profile has no website account or the answer would be ambiguous.
function profile_identity(int $sid, int $pid): ?string
{
    if (!has_table('zs_players')) return null;
    $p = row('SELECT site_steam FROM zs_players WHERE server_id=? AND profile_id=?', [$sid, $pid]);
    if ($p === null) return null;
    $steam = trim((string) ($p['site_steam'] ?? ''));
    if (!in_array($steam, ['', '0', 'S0'], true)) {
        $id = community_steam_id64($steam);
        return $id === null ? null : 'steam:' . $id;
    }
    if (has_table('zs_web_login_directory')) {
        $d = row('SELECT account_id, vote_key, account_stamp FROM zs_web_login_directory WHERE server_id=? AND profile_id=?', [$sid, $pid]);
        if ($d === null) return null;
        if ((int) $d['account_id'] > 0) return (string) $d['vote_key'] !== '' ? (string) $d['vote_key'] : null;
        return 'game:' . $sid . ':' . $pid . ':' . $d['account_stamp'];
    }
    if (!has_table('zs_player_credentials')) return null;
    $stamp = val('SELECT account_stamp FROM zs_player_credentials WHERE server_id=? AND profile_id=?', [$sid, $pid]);
    return is_string($stamp) && $stamp !== '' ? 'game:' . $sid . ':' . $pid . ':' . $stamp : null;
}

// The owner (hex) of the account a game profile belongs to, null for a profile nobody can sign in with. A page asks for
// the same profile many times and keeps the answer; a worker runs for days and has to see an account unlinked since.
function community_profile_owner(int $sid, int $pid): ?string
{
    if (!community_ready()) return null;
    $keep = PHP_SAPI !== 'cli';
    if ($keep && array_key_exists($pid, $GLOBALS['ZS_PROFILE_OWNERS'][$sid] ?? [])) return $GLOBALS['ZS_PROFILE_OWNERS'][$sid][$pid];
    $identity = profile_identity($sid, $pid);
    $owner = $identity === null ? null : community_owner($identity);
    // an account of the game linked to an account of the website is that account's (lib/profile_links.php)
    if ($owner !== null) $owner = profile_link_target($owner) ?? $owner;
    if ($keep) $GLOBALS['ZS_PROFILE_OWNERS'][$sid][$pid] = $owner;
    return $owner;
}

// the parts a member hides of the public profiles of his game profiles: [part => true]
function community_hidden_parts(string $ownerHex): array
{
    static $memo = [];
    $ownerHex = strtolower($ownerHex);
    if (isset($memo[$ownerHex])) return $memo[$ownerHex];
    $out = [];
    if (community_ready() && has_table('zs_web_member_privacy')) {
        $hidden = (string) val('SELECT hidden FROM zs_web_member_privacy WHERE owner=UNHEX(?)', [$ownerHex]);
        foreach (explode(',', $hidden) as $part) if (in_array($part, PROFILE_PARTS, true)) $out[$part] = true;
    }
    return $memo[$ownerHex] = $out;
}

// The parts of the public profile of ($sid, $pid): [the ones this visitor does not see, the ones its member hides].
// The member himself and the site's admins see every part (with a note of what the others do not see).
function community_profile_hidden(int $sid, int $pid): array
{
    $owner = community_profile_owner($sid, $pid);
    if ($owner === null) return [[], []];
    $hidden = community_hidden_parts($owner);
    if (!$hidden) return [[], []];
    $viewer = community_viewer();
    $own = $viewer !== null && hash_equals($owner, $viewer['owner']);
    return [$own || is_admin() ? [] : $hidden, $hidden];
}

function community_member_by_owner(string $owner): ?array
{
    return row('SELECT *, HEX(owner) AS owner_hex FROM zs_web_members WHERE owner=UNHEX(?)', [$owner]);
}

function community_member_by_id(int $id): ?array
{
    return row('SELECT *, HEX(owner) AS owner_hex FROM zs_web_members WHERE id=?', [$id]);
}

// The profile that names the account: the one on this server, else the first.
function community_home(array $viewer): array
{
    $home = $viewer['profiles'][0] ?? null;
    foreach ($viewer['profiles'] as $p) {
        if ((int) $p['server_id'] === server_id()) { $home = $p; break; }
    }
    return $home === null ? [0, 0, ''] : [(int) $home['server_id'], (int) $home['profile_id'], mb_substr((string) $home['name'], 0, 64)];
}

// Inside a transaction: the account's row, created when missing, locked before any other read so that two
// sessions of one account take their turns (the limits count what the other one wrote).
function community_lock_member(array $viewer): array
{
    [$sid, $pid, $name] = community_home($viewer);
    $now = time();
    // joined, the member's own first action (a row made for a player someone wrote to has 0 until then)
    $joined = has_column('zs_web_members', 'joined');
    q('INSERT INTO zs_web_members (owner, display, home_sid, home_pid, created, last_seen' . ($joined ? ', joined' : '') . ') VALUES (UNHEX(?), ?, ?, ?, ?, ?'
        . ($joined ? ', ?' : '') . ') ON DUPLICATE KEY UPDATE display=VALUES(display), home_sid=VALUES(home_sid), home_pid=VALUES(home_pid),
        last_seen=IF(last_seen < VALUES(last_seen) - 3600, VALUES(last_seen), last_seen)' . ($joined ? ', joined=IF(joined=0, VALUES(joined), joined)' : ''),
        array_merge([$viewer['owner'], $name, $sid, $pid, $now, $now], $joined ? [$now] : []));
    $m = row('SELECT *, HEX(owner) AS owner_hex FROM zs_web_members WHERE owner=UNHEX(?) FOR UPDATE', [$viewer['owner']]);
    if ($m === null) throw new RuntimeException('member row missing');
    return $m;
}

// Runs $work in a transaction; a refusal or an error rolls everything back. A deadlock or a lock wait that
// timed out (two moderators on the same accounts) is tried once more, then refused with "try again".
function community_atomic(callable $work)
{
    $pdo = db();
    for ($try = 0; ; $try++) {
        $pdo->beginTransaction();
        try {
            $result = $work();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $code = $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
            if ($code !== 1213 && $code !== 1205) throw $e;
            if ($try >= 1) throw new CommunityRefusal(503, t('community_busy'), 2);
            usleep(random_int(20000, 150000));
        }
    }
}

// ---------------- visibility ----------------

function community_visibility(?array $member, string $list): string
{
    $s = community_settings();
    $v = $member[$list . '_visibility'] ?? null;
    if (!in_array($v, COMMUNITY_VISIBILITY, true)) $v = $s[$list === 'fav' ? 'fav_default' : 'rated_default'];
    if ($v === 'public' && !$s['allow_public']) $v = 'members';
    return $v;
}

function community_visibility_label(string $v): string
{
    return t('vis_' . $v);
}

// $list is fav or rated. The owner, the moderators and the admins always see it.
function community_may_view(?array $member, string $list): bool
{
    $viewer = community_viewer();
    if ($viewer !== null && $member !== null && hash_equals(strtolower((string) $member['owner_hex']), $viewer['owner'])) return true;
    $role = community_role();
    if ($role === 'admin' || $role === 'moderator') return true;
    $v = community_visibility($member, $list);
    return $v === 'public' || ($v === 'members' && $viewer !== null);
}

// The first rating or favourite says once who sees the lists.
function community_take_notice(array $m): ?string
{
    if ((int) $m['noticed']) return null;
    q('UPDATE zs_web_members SET noticed=1 WHERE id=?', [(int) $m['id']]);
    $fav = community_visibility($m, 'fav');
    $rated = community_visibility($m, 'rated');
    return $fav === $rated ? t('community_notice', community_visibility_label($fav))
        : t('community_notice_two', community_visibility_label($fav), community_visibility_label($rated));
}

// ---------------- limits ----------------

function community_blocked(array $m, string $what): void
{
    $until = (int) $m[$what . '_until'];
    if ($until <= time()) return;
    $reason = trim((string) $m[$what . '_reason']);
    $text = $until >= COMMUNITY_FOREVER ? t('blocked_forever_' . $what) : t('blocked_until_' . $what, community_date($until));
    throw new CommunityRefusal(403, $text . ($reason !== '' ? ' ' . t('blocked_reason', $reason) : ''));
}

// Sliding windows of the account and of its network ($action: rate or fav).
function community_limits(string $owner, string $network, string $action): void
{
    $s = community_settings();
    $now = time();
    $windows = $action === 'rate'
        ? [[60, $s['rate_min']], [3600, $s['rate_hour']], [86400, $s['rate_day']]]
        : [[60, $s['fav_min']], [3600, $s['fav_hour']]];
    foreach ($windows as [$span, $max]) {
        $r = row('SELECT COUNT(*) AS n, MIN(at_time) AS first FROM zs_web_member_events WHERE owner=UNHEX(?) AND action=? AND at_time>?',
            [$owner, $action, $now - $span]);
        if ((int) $r['n'] >= $max) {
            $wait = max(1, (int) $r['first'] + $span - $now + 1);
            throw new CommunityRefusal(429, t('community_slow', community_wait($wait)), $wait);
        }
    }
    $max = $action === 'rate' ? $s['net_rate_hour'] : $s['net_fav_hour'];
    $r = row('SELECT COUNT(*) AS n, MIN(at_time) AS first FROM zs_web_member_events WHERE network=UNHEX(?) AND action=? AND at_time>?',
        [$network, $action, $now - 3600]);
    if ((int) $r['n'] >= $max) {
        $wait = max(1, (int) $r['first'] + 3600 - $now + 1);
        throw new CommunityRefusal(429, t('community_slow_network', community_wait($wait)), $wait);
    }
}

// one counted action for the limits (the old ones go in community_gc)
function community_event(string $owner, string $network, string $action): void
{
    q('INSERT INTO zs_web_member_events (at_time, owner, network, action) VALUES (?, UNHEX(?), UNHEX(?), ?)', [time(), $owner, $network, $action]);
}

function community_wait(int $seconds): string
{
    if ($seconds < 90) return t('n_seconds', $seconds);
    if ($seconds < 5400) return t('n_minutes', (int) ceil($seconds / 60));
    return $seconds < 172800 ? t('n_hours', (int) ceil($seconds / 3600)) : t('wait_days', (int) ceil($seconds / 86400));
}

function community_date(int $t, bool $time = true): string
{
    return $t <= 0 ? '–' : date($time ? 'Y-m-d H:i' : 'Y-m-d', $t);
}

// The account's profiles on one server.
function community_profile_ids(array $profiles, int $sid): array
{
    $ids = [];
    foreach ($profiles as $p) {
        if ((int) $p['server_id'] === $sid) $ids[] = (int) $p['profile_id'];
    }
    return $ids;
}

function community_played(array $profiles, int $sid, string $map): bool
{
    $ids = community_profile_ids($profiles, $sid);
    if (!$ids || $map === '') return false;
    $in = implode(',', $ids);
    foreach (['zs_player_map_stats', 'zs_climb_times'] as $table) {
        if (has_table($table) && val("SELECT 1 FROM $table WHERE server_id=? AND account_id IN ($in) AND map_name=? LIMIT 1", [$sid, $map])) return true;
    }
    return false;
}

function community_minutes(array $profiles, int $sid): int
{
    $ids = community_profile_ids($profiles, $sid);
    if (!$ids || !has_table('zs_players')) return 0;
    // a number on MySQL too (JSON_VALUE gives text there, and GREATEST would compare text)
    $climb = has_column('zs_players', 'data') ? "COALESCE(CAST(JSON_VALUE(data,'$.climb_sec') AS UNSIGNED),0)" : '0';
    $time = has_column('zs_players', 'playtime_sec') ? 'playtime_sec' : '0';
    return intdiv((int) val("SELECT SUM(GREATEST($time, $climb)) FROM zs_players WHERE server_id=? AND profile_id IN (" . implode(',', $ids) . ')', [$sid]), 60);
}

function community_requirements(array $viewer, int $sid, string $map): void
{
    $s = community_settings();
    if ($s['min_minutes'] > 0 && community_minutes($viewer['profiles'], $sid) < $s['min_minutes']) {
        throw new CommunityRefusal(403, t('rate_need_time', $s['min_minutes']));
    }
    if ($s['require_played'] && (has_table('zs_player_map_stats') || has_table('zs_climb_times'))
        && !community_played($viewer['profiles'], $sid, $map)) {
        throw new CommunityRefusal(403, t('rate_need_played'));
    }
}

// ---------------- moderation log ----------------

function community_log(array $actor, string $action, ?array $subject, int $sid = 0, string $kind = '', string $target = '', string $detail = ''): void
{
    [$type, $owner, $name] = $actor;
    q('INSERT INTO zs_web_moderation_log (at_time, actor_type, actor_owner, actor_name, action, subject_id, subject_name, server_id, kind, target, detail)
        VALUES (?, ?, ' . ($owner === null ? 'NULL' : 'UNHEX(?)') . ', ?, ?, ?, ?, ?, ?, ?, ?)',
        array_merge([time(), $type], $owner === null ? [] : [$owner],
            [mb_substr($name, 0, 64), $action, (int) ($subject['id'] ?? 0), mb_substr((string) ($subject['display'] ?? ''), 0, 64), $sid, $kind,
                $target, mb_substr($detail, 0, 400)]));
}

// ---------------- a map's name, the way back ----------------

// The canonical name of a map this server knows: statistics, Climb, the rotation's catalog (its folder may be
// another one than the server's map folders), a file of the map folders for those who see the tab All maps (as
// the map's page has it: map_file_source).
function community_map_name(int $sid, string $map): ?string
{
    if ($map === '' || mb_strlen($map) > 120) return null;
    $known = registered_map_names($sid, [$map])[mb_strtolower($map, 'UTF-8')] ?? null;
    if ($known !== null) return (string) $known;
    try {
        $listed = rotation_map_name($sid, $map);
        if ($listed !== null) return $listed;
        $file = asset_name_ok($map . '.pms') && allmaps_visible($sid) ? asset_find('pms', $map . '.pms', $sid) : null;
        if ($file !== null) return pathinfo($file, PATHINFO_FILENAME);
    } catch (Throwable $e) {
        error_log('ZitroStats website: favourite map name: ' . $e->getMessage());
    }
    return null;
}

// The query string of this page, for the way back after a form without JavaScript.
function community_here(): string
{
    $q = (string) ($_SERVER['QUERY_STRING'] ?? '');
    return strlen($q) <= 600 && preg_match('/^[A-Za-z0-9_.~%+=&;\-]*$/D', $q) ? $q : '';
}

function community_back(string $q): string
{
    return base_path() . 'index.php' . ($q !== '' && strlen($q) <= 600 && preg_match('/^[A-Za-z0-9_.~%+=&;\-]*$/D', $q) ? '?' . $q : '');
}

// ---------------- moderation ----------------

// Blocks one capability (rate or fav) for $days (0 = for ever, admins only) or lifts it ($days < 0).
function community_block(array $actor, array $subject, string $what, int $days, string $reason): void
{
    $s = community_settings();
    $until = (int) $subject[$what . '_until'];
    $by = (string) ($subject[$what . '_by'] ?? '');
    $active = $until > time();
    if ($actor[0] === 'mod') {
        if (!$s['mod_block']) throw new CommunityRefusal(403, t('mod_no_blocks'));
        if ($active && $by === 'admin') throw new CommunityRefusal(403, t('mod_admin_block'));
        if ($days === 0 || $days > $s['mod_max_days']) throw new CommunityRefusal(403, t('mod_block_days', $s['mod_max_days']));
    }
    if ($days < 0) {
        q("UPDATE zs_web_members SET {$what}_until=0, {$what}_by=NULL, {$what}_reason='' WHERE id=?", [(int) $subject['id']]);
        community_log($actor, 'unblock_' . $what, $subject);
        // a block that had ended already is no news for the player
        if ($active) notify([(string) $subject['owner_hex']], 'unblock_' . $what, 0, '');
        return;
    }
    $new = $days === 0 ? COMMUNITY_FOREVER : time() + $days * 86400;
    $by = $actor[0] === 'admin' ? 'admin' : 'mod';
    $reason = mb_substr($reason, 0, 200);
    q("UPDATE zs_web_members SET {$what}_until=?, {$what}_by=?, {$what}_reason=? WHERE id=?", [$new, $by, $reason, (int) $subject['id']]);
    community_log($actor, 'block_' . $what, $subject, 0, '', '', ($days === 0 ? t('block_forever') : t('n_days', $days)) . ($reason !== '' ? ' · ' . $reason : ''));
    notify([(string) $subject['owner_hex']], 'block_' . $what, 0, '', $new . '|' . $reason);
}
