<?php
declare(strict_types=1);

// Favourite maps, ratings tied to the player's account, their limits and the moderation (7.1.0).
// A list belongs to HMAC(rating key, "member-v1\0" + identity): stable for one account and never shown.
// zs_web_ratings keeps exactly the counted ratings (the averages and the game read only that table);
// zs_web_member_ratings keeps every rating made since 7.1.0 with its state: counted, held or hidden.

const COMMUNITY_TABLES = ['zs_web_members', 'zs_web_favorites', 'zs_web_member_ratings', 'zs_web_member_events', 'zs_web_moderation_log'];
const COMMUNITY_FOREVER = 4294967295;
const COMMUNITY_VISIBILITY = ['members', 'private', 'public'];
// 7.5.0: the parts of a public profile (pages/player.php) its member may hide from the others; all shown by default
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
        'mod_block'=>true, 'mod_max_days'=>7,
        // the players' requests (lib/requests.php), who decides them and the notifications
        'req_rotation'=>true, 'req_unrotate'=>true, 'req_coop'=>true, 'req_day'=>10, 'req_open'=>20, 'mod_rotation'=>true, 'mod_coop'=>false, 'notify'=>true,
        // the members' lists of maps (lib/lists.php); the game reads the public ones with [MapVote] ListCommands
        'lists_enabled'=>true, 'lists_max'=>30, 'list_items_max'=>300, 'lists_day'=>20, 'list_pins_max'=>200, 'list_zip'=>true,
        // the number of the list with the easy maps of the page "Start here" (0 = none)
        'start_list'=>0,
        // lib/social.php: following players, the ratings of lists and of players (on the chosen servers, after minutes
        // of play there), the difficulty voted by the players and what the moderators decide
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
    ];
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
        // 7.6.0: the seconds of the live refresh are a choice: 0 (off) or a sensible interval, never 1 or 2
        'rt_formats'=>['both', 'bbcode', 'markdown'], 'rt_default'=>['bbcode', 'markdown'], 'cmt_sort'=>['best', 'new', 'old'],
        'pm_who'=>['friends', 'all', 'nobody'], 'pm_live'=>['0', '5', '10', '15', '30', '60'], 'live_seconds'=>['0', '15', '30', '60', '120', '300']];
}

// Known keys only, each one checked: a flag is a boolean, a number stays in its range, a choice in its list, a list
// of servers (7.5.0) holds registered ones.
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
        // 7.7.0 (audit WWW-06): the messages are off: what is left of the game's map of their recipients goes
        if (function_exists('member_profiles_settle')) member_profiles_settle();
        // 7.7.0 (audit WWW-07): the lines of the website's chat older than the moderation keeps them, also on a quiet chat
        if (function_exists('webchat_gc')) webchat_gc();
        // 7.7.0 (audit WWW-09, WWW-10): the merges the game finished are followed up also when nobody opens the account
        // or the panel (lib/profile_links.php)
        if (function_exists('profile_merge_followups')) profile_merge_followups();
        // 7.5.0: the scores kept on the lists, counted again from their ratings; the counters of the lists remember
        // a visitor for a day, their rows go after 2
        lists_rescore();
        if (social_ready('lists')) q('DELETE FROM zs_web_list_hits WHERE day<? LIMIT 20000', [intdiv(time(), 86400) - 2]);
        // 7.6.0: comments, messages and reports of contents (lib/comments.php, messages.php, content_reports.php)
        if (talk_ready()) {
            comments_gc();
            if (function_exists('messages_gc')) messages_gc();
            if (function_exists('reports_gc')) reports_gc();
        }
        // 7.5.0: who sent the maps of the approved packages (lib/uploads.php). It reads every review and map file:
        // after the page went to the visitor (tools/upload-credits.php: at once)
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

// 7.5.0: the parts a member hides of the public profiles of his game profiles: [part => true]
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
    // 7.6.0: joined, the member's own first action (a row made for a player someone wrote to has 0 until then)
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

// ---------------- favourites ----------------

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

function community_fav_count(int $sid, string $map): int
{
    return (int) val('SELECT COUNT(*) FROM zs_web_favorites WHERE server_id=? AND target=?', [$sid, mb_strtolower($map, 'UTF-8')]);
}

function community_counter_visible(): bool
{
    $c = community_set('fav_counter');
    return $c === 'all' || ($c === 'members' && (community_viewer() !== null || is_admin()));
}

// Which of the names the signed-in player keeps among the favourites: [lower-case name => true].
function community_fav_marks(int $sid, array $names): array
{
    $viewer = community_viewer();
    if ($viewer === null || !$names || !community_set('fav_enabled')) return [];
    $targets = array_values(array_unique(array_map(static fn($n) => mb_strtolower((string) $n, 'UTF-8'), $names)));
    $marks = [];
    foreach (array_chunk($targets, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (rows("SELECT target FROM zs_web_favorites WHERE owner=UNHEX(?) AND server_id=? AND target IN ($in)",
            array_merge([$viewer['owner'], $sid], $chunk)) as $r) $marks[(string) $r['target']] = true;
    }
    return $marks;
}

// What a heart is for this visitor: 'toggle' (a signed-in player), 'signin' (a guest or an admin of the panel,
// who is no player: a link to the sign-in, when the admin lets guests see it) or '' (no heart). $list: a list
// of maps (the setting fav_lists), else the map's own page; $guests: guests see the link here.
function community_heart_mode(bool $list = true, bool $guests = true): string
{
    if (!community_ready() || all_servers_view() || !community_set('fav_enabled') || ($list && !community_set('fav_lists'))) return '';
    if (community_viewer() !== null) return 'toggle';
    return $guests && community_set('fav_guest_login') ? 'signin' : '';
}

// Every favourite of the signed-in player on $sid: [lower-case name => true], read once a request (at most
// fav_limit rows), so a long table asks the database once and not for every row.
function community_fav_set(int $sid): array
{
    static $memo = [];
    $viewer = community_viewer();
    if ($viewer === null || !community_set('fav_enabled')) return [];
    $key = $viewer['owner'] . '|' . $sid;
    if (!isset($memo[$key])) {
        $memo[$key] = [];
        foreach (rows('SELECT target FROM zs_web_favorites WHERE owner=UNHEX(?) AND server_id=?', [$viewer['owner'], $sid]) as $r) {
            $memo[$key][(string) $r['target']] = true;
        }
    }
    return $memo[$key];
}

// The heart of the favourites' buttons, drawn rather than set in the icon font: a letter of the font stands on
// its rounded ascent and descent, and at the sizes of these round buttons (13.6, 21.6 px) that left it up to
// 1.5 px above and right of the ring's centre. The drawing covers the whole button, so it lands on the same
// pixels as the ring, and the heart is half of it; the path is the solid heart of Font Awesome Free
// (CC BY 4.0), the same shape as the font's (7.5.0)
function community_heart_icon(): string
{
    return '<svg class="fav-heart" viewBox="-256 -256 1024 1024" aria-hidden="true" focusable="false"><path d="M241 87.1l15 20.7 15-20.7C296 52.5 '
        . '336.2 32 378.9 32 452.4 32 512 91.6 512 165.1l0 2.6c0 112.2-139.9 242.5-212.9 298.2-12.4 9.4-27.6 14.1-43.1 14.1s-30.8-4.6-43.1-14.1'
        . 'C139.9 410.2 0 279.9 0 167.7l0-2.6C0 91.6 59.6 32 133.1 32 175.8 32 216 52.5 241 87.1z"/></svg>';
}

// the heart of a guest: the same look, a link to the sign-in
function community_signin_heart(string $map, string $class = ''): string
{
    $label = t('fav_signin');
    return '<span class="fav-form fav-guest' . ($class !== '' ? ' ' . $class : '') . '"><a class="fav-btn" href="' . h(player_signin_url())
        . '" title="' . h($label) . '" aria-label="' . h($label . ': ' . $map) . '">' . community_heart_icon() . '</a></span>';
}

// The heart beside a map's name, as this visitor may use it ('' without one). $marks: the favourites of the
// page ([lower-case name => true], null: read them with community_fav_set()).
function community_list_heart(int $sid, string $map, ?array $marks = null, string $class = '', bool $list = true, bool $guests = true, string $idSuffix = ''): string
{
    $mode = community_heart_mode($list, $guests);
    if ($mode === 'signin') return community_signin_heart($map, $class);
    if ($mode !== 'toggle') return '';
    $marks ??= community_fav_set($sid);
    return community_heart($sid, $map, isset($marks[mb_strtolower($map, 'UTF-8')]), $class, $idSuffix);
}

// The tile "Favourites" of a map's page: a large heart and how many players keep the map (when the admin
// shows the number). '' when favourites are off.
function community_fav_tile(int $sid, string $map): string
{
    $mode = community_heart_mode(false);
    if (!community_ready() || all_servers_view() || !community_set('fav_enabled')) return '';
    $count = community_counter_visible() ? community_fav_count($sid, $map) : null;
    // 7.5.2: no number and no heart (guests are not asked to sign in): the tile would have nothing to say
    if ($count === null && $mode === '') return '';
    $heart = $mode === 'signin' ? community_signin_heart($map, 'fav-tile-heart')
        : ($mode === 'toggle' ? community_list_heart($sid, $map, null, 'fav-tile-heart', false, true, 'tile') : site_icon('heart'));
    // 7.5.2: laid out like the other tiles: the number at the top left, the heart where their icon is (top right, still
    // the button that adds the map and takes it back), the words under them. Without the number its place has the
    // short line (add it, or sign in to add it)
    if ($count === null) {
        // a signed-in player: whether the map is his favourite, Yes or No, as his heart says (styles: it follows the
        // button the moment it is clicked); a guest: how to add it
        $value = $mode === 'toggle'
            ? '<div class="tv fav-state" aria-hidden="true" data-on="' . h(t('fav_tile_yes')) . '" data-off="' . h(t('fav_tile_no')) . '"></div>'
            : '<div class="tv tv-note">' . h(t('fav_signin')) . '</div>';
        return '<div class="tile tile-icon map-fav-tile">' . $value . $heart . '<div class="tl">' . h(t('fav_tile')) . '</div></div>';
    }
    $number = '<strong class="fav-count" data-fav-count data-fav-map="' . h(mb_strtolower($map, 'UTF-8')) . '" title="'
        . h(community_count_text($count)) . '">' . h(fmt_num($count)) . '</strong>';
    return '<div class="tile tile-icon map-fav-tile"><div class="tv">' . $number . '</div>' . $heart . '<div class="tl">' . h(t('fav_tile')) . '</div>'
        . '<small class="fav-tile-note">' . h(t('fav_tile_players')) . '</small></div>';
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

function community_heart(int $sid, string $map, bool $on, string $class = '', string $idSuffix = ''): string
{
    // the way back without JavaScript returns to this heart, not to the top of a long list
    static $ids = [];
    $id = 'fav-' . substr(md5($sid . '|' . mb_strtolower($map, 'UTF-8')), 0, 12) . ($idSuffix !== '' ? '-' . $idSuffix : '');
    $ids[$id] = ($ids[$id] ?? 0) + 1;
    if ($ids[$id] > 1) $id .= '-' . $ids[$id];
    $label = t($on ? 'fav_remove' : 'fav_add');
    return '<form id="' . $id . '" class="fav-form' . ($class !== '' ? ' ' . $class : '') . '" method="post" action="' . h(url(['s'=>$sid, 'p'=>'community'])) . '" data-fav'
        . ' data-on="' . h(t('fav_remove')) . '" data-off="' . h(t('fav_add')) . '">' . csrf_field()
        . '<input type="hidden" name="op" value="' . ($on ? 'unfav' : 'fav') . '"><input type="hidden" name="map" value="' . h($map) . '">'
        . '<input type="hidden" name="back" value="' . h(community_here()) . '"><input type="hidden" name="anchor" value="' . $id . '">'
        . '<button type="submit" class="fav-btn" aria-pressed="' . ($on ? 'true' : 'false') . '" title="' . h($label) . '" aria-label="'
        . h($label . ': ' . $map) . '">' . community_heart_icon() . '</button></form>';
}

function community_count_text(int $n): string
{
    return $n === 1 ? t('fav_count_one') : t('fav_count', fmt_num($n));
}

// Adds or removes a favourite of the signed-in player: ['on', 'count', 'notice']. 7.7.0 (audit WWW-30): 'count' is
// null when the admin hides the counter from this visitor (community_counter_visible), as the pages do.
function community_fav(int $sid, string $map, bool $add): array
{
    $viewer = community_viewer();
    if ($viewer === null) throw new CommunityRefusal(401, t('fav_signin'));
    $s = community_settings();
    if (!$s['fav_enabled']) throw new CommunityRefusal(403, t('fav_disabled'));
    $name = $map;
    if ($add) {
        $name = community_map_name($sid, $map);
        if ($name === null) throw new CommunityRefusal(404, t('fav_no_map'));
    }
    $target = mb_strtolower($name, 'UTF-8');
    $network = community_network();
    $notice = community_atomic(static function () use ($viewer, $s, $sid, $target, $name, $add, $network) {
        $m = community_lock_member($viewer);
        if ($add) {
            if (!val('SELECT 1 FROM zs_web_favorites WHERE owner=UNHEX(?) AND server_id=? AND target=?', [$viewer['owner'], $sid, $target])) {
                community_blocked($m, 'fav');
                community_limits($viewer['owner'], $network, 'fav');
                if ((int) val('SELECT COUNT(*) FROM zs_web_favorites WHERE owner=UNHEX(?)', [$viewer['owner']]) >= $s['fav_limit']) {
                    throw new CommunityRefusal(422, t('fav_full', fmt_num($s['fav_limit'])));
                }
                q('INSERT INTO zs_web_favorites (owner, server_id, target, name, created) VALUES (UNHEX(?), ?, ?, ?, ?)',
                    [$viewer['owner'], $sid, $target, mb_substr($name, 0, 120), time()]);
                community_event($viewer['owner'], $network, 'fav');
                // the map's sender hears of it, not who (lib/notify_events.php)
                if (function_exists('fav_map_tell')) fav_map_tell($viewer['owner'], $sid, $target, $name);
            }
        } else {
            $key = [$viewer['owner'], $sid, $target];
            $made = val('SELECT created FROM zs_web_favorites WHERE owner=UNHEX(?) AND server_id=? AND target=?', $key);
            if ($made !== null) {
                q('DELETE FROM zs_web_favorites WHERE owner=UNHEX(?) AND server_id=? AND target=?', $key);
                if (function_exists('fav_map_untell')) fav_map_untell($viewer['owner'], $sid, $target, (int) $made);
            }
        }
        return $add ? community_take_notice($m) : null;
    });
    return ['on'=>$add, 'count'=>community_counter_visible() ? community_fav_count($sid, $target) : null, 'notice'=>$notice];
}

// ---------------- ratings ----------------

// The signed-in player's own rating of one subject on this server: ['score', 'state'] or null.
function community_own_rating(string $kind, string $target): ?array
{
    $viewer = community_viewer();
    if ($viewer === null) return null;
    return row('SELECT score, state FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=?',
        [$viewer['owner'], server_id(), $kind, $target]);
}

// Own ratings of many subjects (not hidden ones): [sid][target] => score.
function community_own_scores(string $kind, array $targetsByServer): array
{
    $viewer = community_viewer();
    if ($viewer === null || !$targetsByServer) return [];
    $pairs = $args = [];
    foreach ($targetsByServer as $sid => $targets) {
        foreach (array_unique($targets) as $t) {
            $pairs[] = '(?,?)';
            array_push($args, (int) $sid, (string) $t);
        }
    }
    if (!$pairs) return [];
    $out = [];
    foreach (array_chunk($pairs, 400, true) as $i => $chunk) {
        $slice = array_slice($args, $i * 800, count($chunk) * 2);
        foreach (rows("SELECT server_id, target, score FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND kind=? AND state<>'hidden'
            AND (server_id, target) IN (" . implode(',', $chunk) . ')', array_merge([$viewer['owner'], $kind], $slice)) as $r) {
            $out[(int) $r['server_id']][(string) $r['target']] = (int) $r['score'];
        }
    }
    return $out;
}

// Saves ($score 1..10) or removes ($score null) the signed-in player's rating; the state follows the table of
// the plan: a hidden rating stays hidden, a held one stays held (its score may change, but only the
// moderation's decision removes the hold: withdrawn and given again it would count), an account on hold gets
// held ratings. 7.5.0: a list's and a player's ratings (lib/social.php) stay out of zs_web_ratings, which the game
// reads and whose kind is only a map or a run.
function community_rate(string $kind, string $target, ?int $score, string $name, string $map): array
{
    $viewer = community_viewer();
    if ($viewer === null) throw new CommunityRefusal(401, t('stars_signin'));
    if (!in_array($kind, RATING_KINDS, true) || (!rating_shared($kind) && !social_ready('kinds'))) throw new CommunityRefusal(400, t('failed'));
    $s = community_settings();
    $sid = server_id();
    if ($score !== null && !rating_kind_open($kind, $sid)) throw new CommunityRefusal(403, t('rate_disabled'));
    $voter = rating_account_hash($viewer['identity'], $sid, $kind, $target);
    $network = community_network();
    return community_atomic(static function () use ($viewer, $s, $sid, $kind, $target, $score, $name, $map, $voter, $network) {
        $now = time();
        $m = community_lock_member($viewer);
        $key = [$viewer['owner'], $sid, $kind, $target];
        $cur = row('SELECT score, state, created, updated, event_at FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=? FOR UPDATE', $key);
        if ($cur !== null && $cur['state'] === 'hidden') throw new CommunityRefusal(422, t('rate_hidden'));
        if ($score === null) {
            if ($cur !== null && $cur['state'] === 'held') throw new CommunityRefusal(422, t('rate_held_keep'));
            q('DELETE FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=?', $key);
            if (rating_shared($kind)) q('DELETE FROM zs_web_ratings WHERE server_id=? AND kind=? AND target=? AND voter=UNHEX(?)', [$sid, $kind, $target, $voter]);
            if ($kind === 'list') lists_rescore([(int) $target]);
            if ($cur !== null && function_exists('rating_untell')) rating_untell($viewer['owner'], $sid, $kind, $target, (int) $cur['created']);
            return ['state'=>null, 'message'=>t('stars_removed'), 'notice'=>null];
        }
        if ($cur !== null && (int) $cur['score'] === $score) {
            return ['state'=>$cur['state'], 'message'=>t($cur['state'] === 'held' ? 'rate_held' : 'stars_saved'), 'notice'=>null];
        }
        community_blocked($m, 'rate');
        rating_kind_check($viewer, $kind, $sid, $target, $map);
        // one correction within a minute of a counted change is not a new action; the minute runs from that
        // change (event_at), so corrections do not stretch it, and the next one counts again
        $quick = $cur !== null && (int) $cur['updated'] === (int) $cur['event_at'] && $now - (int) $cur['event_at'] < 60;
        if (!$quick) community_limits($viewer['owner'], $network, 'rate');
        $state = ($cur !== null && $cur['state'] === 'held') || (int) $m['hold_until'] > $now ? 'held' : 'counted';
        if ($cur === null) {
            q('INSERT INTO zs_web_member_ratings (owner, server_id, kind, target, voter, score, state, name, map, created, updated, event_at)
                VALUES (UNHEX(?), ?, ?, ?, UNHEX(?), ?, ?, ?, ?, ?, ?, ?)',
                [$viewer['owner'], $sid, $kind, $target, $voter, $score, $state, mb_substr($name, 0, 200), mb_substr($map, 0, 120), $now, $now, $now]);
        } else {
            // a quick correction keeps event_at below updated: the next change within the minute is counted
            $eventAt = $quick ? min((int) $cur['event_at'], $now - 1) : $now;
            q('UPDATE zs_web_member_ratings SET score=?, state=?, name=?, map=?, updated=?, event_at=? WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=?',
                array_merge([$score, $state, mb_substr($name, 0, 200), mb_substr($map, 0, 120), $now, $eventAt], $key));
        }
        if (!rating_shared($kind)) {
            // a list's or a player's: its average is counted from zs_web_member_ratings itself
        } elseif ($state === 'counted') {
            q('INSERT INTO zs_web_ratings (server_id, kind, target, voter, score) VALUES (?, ?, ?, UNHEX(?), ?)
                ON DUPLICATE KEY UPDATE score=VALUES(score)', [$sid, $kind, $target, $voter, $score]);
        } else {
            q('DELETE FROM zs_web_ratings WHERE server_id=? AND kind=? AND target=? AND voter=UNHEX(?)', [$sid, $kind, $target, $voter]);
        }
        if (!$quick) community_event($viewer['owner'], $network, 'rate');
        $burst = $state === 'counted' && $s['detect'] && community_detect($m, $now, $kind);
        if ($burst) $state = 'held';
        // a burst holds the member's other lists' ratings too: then every list is counted again
        if ($kind === 'list') lists_rescore($burst ? null : [(int) $target]);
        // a first rating that counts tells the owners of what it rates, never who rated (lib/notify_events.php)
        if ($cur === null && $state === 'counted' && function_exists('rating_tell')) {
            rating_tell($viewer['owner'], $sid, $kind, $target, $score, $kind === 'run' ? $map : $name);
        }
        return ['state'=>$state, 'message'=>t($state === 'held' ? 'rate_held' : 'stars_saved'), 'notice'=>community_take_notice($m)];
    });
}

// Inside the rating's transaction: do the account's latest ratings look automated? One row per rated subject
// (its latest score), in a short and a long window. Ratings a moderator already looked at (changed before
// reviewed_at) are not counted again. True when the ratings were held. 7.5.0: the ratings of maps and runs are
// looked at together (as before), a list's and a player's each apart: a burst of one kind holds only that kind.
function community_detect(array $m, int $now, string $kind = 'map'): bool
{
    $s = community_settings();
    $owner = (string) $m['owner_hex'];
    $kinds = rating_shared($kind) ? ['map', 'run'] : [$kind];
    $in = implode(',', array_fill(0, count($kinds), '?'));
    $reviewed = (int) ($m['reviewed_at'] ?? 0);
    $hit = null;
    foreach ([[$s['detect_short_min'] * 60, $s['detect_short_count']], [$s['detect_long_hours'] * 3600, $s['detect_long_count']]] as [$span, $least]) {
        $since = max($now - $span, $reviewed);
        $groups = rows("SELECT score, COUNT(*) AS n FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND kind IN ($in) AND updated>? AND state<>'hidden'
            GROUP BY score ORDER BY n DESC, score", array_merge([$owner], $kinds, [$since]));
        $total = array_sum(array_map(static fn($g) => (int) $g['n'], $groups));
        if ($groups && $total >= $least && (int) $groups[0]['n'] * 100 >= $s['detect_share'] * $total) {
            $hit = [$span, $since, $total, (int) $groups[0]['score'], (int) $groups[0]['n']];
            break;
        }
    }
    if ($hit === null) return false;
    [$span, $since, $total, $score, $same] = $hit;
    $hold = $s['detect_action'] === 'hold';
    // flagged in this window already (the flag-only mode): no second entry for the same burst
    if (!$hold && (int) $m['flagged_at'] > $since) return false;
    if ($hold) {
        q('UPDATE zs_web_members SET flagged_at=?, hold_until=GREATEST(hold_until, ?) WHERE id=?', [$now, $now + $s['hold_hours'] * 3600, (int) $m['id']]);
        if (rating_shared($kind)) {
            q("DELETE r FROM zs_web_ratings r JOIN zs_web_member_ratings m ON m.server_id=r.server_id AND m.kind=r.kind AND m.target=r.target
                AND m.voter=r.voter WHERE m.owner=UNHEX(?) AND m.kind IN ('map','run') AND m.state='counted' AND m.updated>?", [$owner, $since]);
        }
        $held = q("UPDATE zs_web_member_ratings SET state='held' WHERE owner=UNHEX(?) AND kind IN ($in) AND state='counted' AND updated>?",
            array_merge([$owner], $kinds, [$since]))->rowCount();
    } else {
        q('UPDATE zs_web_members SET flagged_at=? WHERE id=?', [$now, (int) $m['id']]);
        $held = 0;
    }
    community_log(['system', null, ''], $hold ? 'auto_hold' : 'auto_flag', $m, 0, '', '',
        sprintf('%d/%d %s %s (%s)%s', $same, $total, t('detect_same'), rating_value($score / 2), community_wait($span),
            $hold ? '; ' . t('detect_held', $held, $s['hold_hours']) : ''));
    return $hold;
}

// ---------------- moderation ----------------

// May the actor touch this account? Moderators never act on themselves or on other moderators.
function community_may_moderate(array $actor, array $subject): void
{
    if ($actor[0] !== 'mod') return;
    if (hash_equals(strtolower((string) $actor[1]), strtolower((string) $subject['owner_hex']))) throw new CommunityRefusal(403, t('mod_not_self'));
    if ($subject['role'] === 'moderator') throw new CommunityRefusal(403, t('mod_not_peer'));
}

// One rating from one state to another, keeping zs_web_ratings equal to the counted ones. A hidden rating
// remembers who hid it: what an admin hid, a moderator does not restore.
function community_rating_state(array $subject, int $sid, string $kind, string $target, array $from, string $to, array $actor): bool
{
    $key = [(string) $subject['owner_hex'], $sid, $kind, $target];
    $r = row('SELECT HEX(voter) AS voter, score, state, hidden_by, name, map FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=? FOR UPDATE', $key);
    if ($r === null || !in_array($r['state'], $from, true)) return false;
    if ($r['state'] === 'hidden' && $r['hidden_by'] === 'admin' && $actor[0] !== 'admin') throw new CommunityRefusal(403, t('mod_admin_hidden'));
    $by = $to === 'hidden' ? $actor[0] : null;
    if (q('UPDATE zs_web_member_ratings SET state=?, hidden_by=? WHERE owner=UNHEX(?) AND server_id=? AND kind=? AND target=? AND state=?',
        array_merge([$to, $by], $key, [$r['state']]))->rowCount() !== 1) return false;
    if (!rating_shared($kind)) {
        // 7.5.0: a list's or a player's rating has no row in zs_web_ratings; a list's score is counted again
        if ($kind === 'list') lists_rescore([(int) $target]);
    } elseif ($to === 'counted') {
        q('INSERT INTO zs_web_ratings (server_id, kind, target, voter, score) VALUES (?, ?, ?, UNHEX(?), ?) ON DUPLICATE KEY UPDATE score=VALUES(score)',
            [$sid, $kind, $target, $r['voter'], (int) $r['score']]);
    } else {
        q('DELETE FROM zs_web_ratings WHERE server_id=? AND kind=? AND target=? AND voter=UNHEX(?)', [$sid, $kind, $target, $r['voter']]);
    }
    // 7.8.0: a held rating the moderation approves counts for the first time: its subject's owners hear of it now
    if ($r['state'] === 'held' && $to === 'counted' && function_exists('ratings_tell_approved')) {
        ratings_tell_approved((string) $subject['owner_hex'], [['server_id'=>$sid, 'kind'=>$kind, 'target'=>$target, 'score'=>$r['score'], 'name'=>$r['name'], 'map'=>$r['map']]]);
    }
    return true;
}

// The account's ratings at once: hide (counted and held, optionally only the recent ones) or approve the held ones.
function community_bulk(array $subject, string $op, array $actor, int $since = 0): int
{
    $owner = (string) $subject['owner_hex'];
    $recent = $since > 0 ? ' AND m.updated>?' : '';
    $args = $since > 0 ? [$owner, $since] : [$owner];
    // 7.5.0: only a map's and a run's ratings are in zs_web_ratings; the lists' scores are counted again after
    if ($op === 'hide') {
        q("DELETE r FROM zs_web_ratings r JOIN zs_web_member_ratings m ON m.server_id=r.server_id AND m.kind=r.kind AND m.target=r.target
            AND m.voter=r.voter WHERE m.owner=UNHEX(?) AND m.kind IN ('map','run') AND m.state='counted'$recent", $args);
        $n = q("UPDATE zs_web_member_ratings m SET m.state='hidden', m.hidden_by=? WHERE m.owner=UNHEX(?) AND m.state IN ('counted','held')$recent",
            array_merge([$actor[0]], $args))->rowCount();
        lists_rescore();
        return $n;
    }
    if ($op === 'approve') {
        // 7.8.0: the ratings that count now for the first time, told to their subjects' owners (lib/notify_events.php)
        $held = function_exists('ratings_tell_approved') ? rows("SELECT server_id, kind, target, score, name, map FROM zs_web_member_ratings
            WHERE owner=UNHEX(?) AND state='held' ORDER BY updated DESC LIMIT 200", [$owner]) : [];
        q("INSERT INTO zs_web_ratings (server_id, kind, target, voter, score) SELECT m.server_id, m.kind, m.target, m.voter, m.score
            FROM zs_web_member_ratings m WHERE m.owner=UNHEX(?) AND m.kind IN ('map','run') AND m.state='held' ON DUPLICATE KEY UPDATE score=VALUES(score)", [$owner]);
        $n = q("UPDATE zs_web_member_ratings SET state='counted' WHERE owner=UNHEX(?) AND state='held'", [$owner])->rowCount();
        lists_rescore();
        if ($held) ratings_tell_approved($owner, $held);
        return $n;
    }
    throw new InvalidArgumentException('bulk ' . $op);
}

// A moderator looked at the account: the burst detection starts counting anew (community_detect).
function community_reviewed(array $subject): void
{
    q('UPDATE zs_web_members SET reviewed_at=? WHERE id=?', [time(), (int) $subject['id']]);
}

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

// ---------------- lists ----------------

function community_like(string $q): string
{
    return '%' . addcslashes($q, '%_\\') . '%';
}

// One page of a list: favourites (sort new|old|az|za|avg|avgl) or ratings (kind map|run|list|player; sort
// new|old|best|worst|az|za, and avg|avgl for maps and runs). $o: sid (0 = all servers), q, sort, page, per, kind,
// states (true: also held and hidden).
function community_list_page(string $list, string $owner, array $o): array
{
    $per = $o['per'] ?? 30;
    if ($list === 'fav') {
        $where = 'owner=UNHEX(?)';
        $args = [$owner];
        $orders = ['new'=>'created DESC', 'old'=>'created', 'az'=>'name', 'za'=>'name DESC'];
        $table = 'zs_web_favorites';
        $fields = 'server_id, target, name, created AS at';
        $avg = "(SELECT AVG(r.score) FROM zs_web_ratings r WHERE r.kind='map' AND r.server_id=zs_web_favorites.server_id AND r.target=zs_web_favorites.target)";
        $then = 'created DESC';
    } else {
        $where = 'owner=UNHEX(?) AND kind=?';
        $args = [$owner, $o['kind'] ?? 'map'];
        // 7.5.0: lists by their title of now; one made private or hidden since is not shown to the others
        $lists = ($o['kind'] ?? 'map') === 'list' && has_table('zs_web_lists');
        if (empty($o['states'])) {
            $where .= " AND state='counted'";
            if ($lists) $where .= " AND EXISTS (SELECT 1 FROM zs_web_lists l WHERE l.id=zs_web_member_ratings.target AND l.visibility='public' AND l.state='ok')";
        }
        $orders = ['new'=>'updated DESC', 'old'=>'updated', 'best'=>'score DESC, updated DESC', 'worst'=>'score, updated DESC', 'az'=>'name', 'za'=>'name DESC'];
        $table = 'zs_web_member_ratings';
        $fields = 'server_id, kind, target, ' . ($lists ? 'COALESCE((SELECT l.title FROM zs_web_lists l WHERE l.id=zs_web_member_ratings.target), name) AS name' : 'name')
            . ', map, score, state, updated AS at';
        $avg = rating_shared($o['kind'] ?? 'map') ? '(SELECT AVG(r.score) FROM zs_web_ratings r WHERE r.kind=zs_web_member_ratings.kind'
            . ' AND r.server_id=zs_web_member_ratings.server_id AND r.target=zs_web_member_ratings.target)' : '';
        $then = 'updated DESC';
    }
    // 7.6.1: by everyone's average, the unrated last; only of maps and runs (the average of a list or a player shows
    // from a few ratings on, and an order would tell the hidden ones)
    if ($avg !== '') $orders += ['avg'=>"$avg IS NULL, $avg DESC, $then", 'avgl'=>"$avg IS NULL, $avg, $then"];
    if (!empty($o['sid'])) {
        $where .= ' AND server_id=?';
        $args[] = (int) $o['sid'];
    }
    if (($o['q'] ?? '') !== '') {
        $where .= ' AND name LIKE ?';
        $args[] = community_like($o['q']);
    }
    $total = (int) val("SELECT COUNT(*) FROM $table WHERE $where", $args);
    [$off, $pages, $page, $per] = paging($total, (int) ($o['page'] ?? 1), $per);
    $order = $orders[$o['sort'] ?? 'new'] ?? reset($orders);
    $items = $total ? rows("SELECT $fields FROM $table WHERE $where ORDER BY $order, target LIMIT ?, ?", array_merge($args, [$off, $per])) : [];
    return [$items, $total, $pages, $page];
}

// The averages of the maps or runs on one page: [sid][target] => [count, mean steps] (7.5.0: of lists and
// players from their members' ratings, lib/social.php).
function community_averages(string $kind, array $items): array
{
    if (!rating_shared($kind)) return rating_member_sums($kind, array_map(static fn(array $r): array => [(int) $r['server_id'], (string) $r['target']], $items));
    $pairs = $args = [];
    foreach ($items as $r) {
        $pairs[] = '(?,?)';
        array_push($args, (int) $r['server_id'], (string) $r['target']);
    }
    if (!$pairs) return [];
    $out = [];
    foreach (rows('SELECT server_id, target, COUNT(*) AS n, AVG(score) AS mean FROM zs_web_ratings WHERE kind=? AND (server_id, target) IN ('
        . implode(',', $pairs) . ') GROUP BY server_id, target', array_merge([$kind], $args)) as $r) {
        $out[(int) $r['server_id']][(string) $r['target']] = [(int) $r['n'], (float) $r['mean']];
    }
    return $out;
}

function community_item_url(array $r): string
{
    return rating_item_url($r);
}

// The list with its search, sort, server filter (when $servers), kinds (ratings) and pages.
// $base: the page's own parameters; $own: the viewer owns the list (hearts and states).
function community_list_view(string $list, array $member, array $base, bool $own, bool $servers, int $fixedSid = 0): void
{
    // 7.5.0: the ratings of lists too; the ratings of players only on the member's own page (never to the others)
    $kinds = ['map'=>t('rated_maps'), 'run'=>t('rated_runs')];
    if (social_ready('kinds') && lists_ready()) $kinds['list'] = t('rated_lists');
    if ($own && social_ready('kinds')) $kinds['player'] = t('rated_players');
    $kind = $list === 'rated' && isset($kinds[get_str('kind', 6)]) ? get_str('kind', 6) : 'map';
    $sorts = $list === 'fav'
        ? ['new'=>t('sort_newest'), 'old'=>t('sort_oldest'), 'az'=>t('allmaps_sort_az'), 'za'=>t('allmaps_sort_za')]
        : ['new'=>t('sort_newest'), 'old'=>t('sort_oldest'), 'best'=>t('sort_best'), 'worst'=>t('sort_worst'), 'az'=>t('allmaps_sort_az'), 'za'=>t('allmaps_sort_za')];
    // 7.6.1: by everyone's average too (maps and runs, lib/community.php community_list_page)
    $byAvg = $list === 'fav' || rating_shared($kind);
    if ($byAvg) $sorts += ['avg'=>t('sort_avg_best'), 'avgl'=>t('sort_avg_worst')];
    $sort = isset($sorts[get_str('sort', 8)]) ? get_str('sort', 8) : 'new';
    $q = get_str('q', 64);
    $all = registered_servers();
    $sid = $fixedSid ?: ($servers && isset($all[get_int('fs')]) ? get_int('fs') : 0);
    $params = $base + ['q'=>$q, 'sort'=>$sort === 'new' ? '' : $sort, 'fs'=>$servers && $sid ? $sid : '', 'kind'=>$list === 'rated' && $kind !== 'map' ? $kind : ''];
    [$items, $total, $pages, $page] = community_list_page($list === 'fav' ? 'fav' : 'rated', (string) $member['owner_hex'],
        ['sid'=>$sid, 'q'=>$q, 'sort'=>$sort, 'page'=>get_int('lp', 1), 'kind'=>$kind, 'states'=>$own]);
    if ($list === 'rated') {
        echo '<nav class="filters" aria-label="' . h(t('rated_kinds')) . '">';
        foreach ($kinds as $k => $label) {
            echo '<a class="chip' . ($k === $kind ? ' on' : '') . '" href="' . h(url(array_merge($params, ['kind'=>$k === 'map' ? '' : $k]))) . '">' . h($label) . '</a>';
        }
        echo '</nav>';
    }
    echo '<form class="toolbar community-filters" method="get" action="' . h(base_path() . 'index.php') . '">';
    foreach ($base as $k => $v) echo '<input type="hidden" name="' . h($k) . '" value="' . h((string) $v) . '">';
    if (!isset($base['s']) && count(cfg('servers', [])) > 1) echo '<input type="hidden" name="s" value="' . h((string) server_scope_param()) . '">';
    if ($list === 'rated' && $kind !== 'map') echo '<input type="hidden" name="kind" value="' . h($kind) . '">';
    echo '<input type="search" name="q" value="' . h($q) . '" maxlength="64" placeholder="' . h(t('find_map')) . '" aria-label="' . h(t('find_map')) . '">';
    if ($servers && count($all) > 1) {
        echo '<select name="fs" aria-label="' . h(t('network_servers')) . '"><option value="">' . h(t('list_all_servers')) . '</option>';
        foreach ($all as $id => $srv) echo '<option value="' . (int) $id . '"' . ($id === $sid ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
        echo '</select>';
    }
    echo '<select name="sort" aria-label="' . h(t('allmaps_sort')) . '">';
    foreach ($sorts as $k => $label) echo '<option value="' . h($k) . '"' . ($k === $sort ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select><button type="submit">' . site_icon('search') . h(t('list_search_btn')) . '</button>'
        . '<span class="count">' . h(t('community_count', fmt_num($total))) . '</span></form>';
    if (!$items) {
        echo '<p class="dim">' . h(t($q !== '' ? 'search_none' : ($list === 'fav' ? 'fav_empty' : 'rated_empty'))) . '</p>';
        return;
    }
    $averages = community_averages($list === 'fav' ? 'map' : $kind, $items);
    // 7.6.1: the heads sort the whole list (the parameter of the select above: both stay in step)
    echo '<div class="scroll"><table class="list community-list"><thead><tr>' . ($list === 'fav' || $kind === 'map' ? '<th class="thumbcell"></th>' : '')
        . community_sort_th(t($list === 'fav' ? 'map' : ['map'=>'map', 'run'=>'run', 'list'=>'rated_col_list', 'player'=>'rated_col_player'][$kind]), 'az', 'za', false, $sort, $params)
        . ($servers && count($all) > 1 ? '<th scope="col">' . h(t('list_server')) . '</th>' : '')
        . ($list === 'rated' ? community_sort_th(t('rated_score'), 'worst', 'best', true, $sort, $params) : '')
        . ($byAvg ? community_sort_th(t('stars_map_short'), 'avgl', 'avg', true, $sort, $params) : '<th scope="col">' . h(t('stars_map_short')) . '</th>')
        . community_sort_th(t($list === 'fav' ? 'fav_added_at' : 'rated_at'), 'old', 'new', true, $sort, $params, 'r') . ($own && $list === 'fav' ? '<th></th>' : '') . '</tr></thead><tbody>';
    foreach ($items as $r) {
        $rsid = (int) $r['server_id'];
        $link = community_item_url($r + ['kind'=>$list === 'fav' ? 'map' : $r['kind']]);
        $mapName = $list === 'fav' ? (string) $r['name'] : ((string) $r['map'] !== '' ? (string) $r['map'] : (string) $r['name']);
        [$n, $mean] = $averages[$rsid][(string) $r['target']] ?? [0, null];
        echo '<tr>' . ($list === 'fav' || $kind === 'map' ? '<td class="thumbcell">' . map_thumb_preview($mapName, 'sm', $rsid) . '</td>' : '')
            . '<td class="mapname-cell"><a href="' . h($link) . '">' . h((string) $r['name']) . '</a>';
        if ($list === 'rated' && $own && $r['state'] !== 'counted') {
            echo ' <span class="badge ' . ($r['state'] === 'held' ? 'warn' : 'bad') . '">' . h(t('state_' . $r['state'])) . '</span>';
        }
        echo '</td>' . ($servers && count($all) > 1 ? '<td>' . h($all[$rsid]['name'] ?? ('#' . $rsid)) . '</td>' : '');
        if ($list === 'rated') echo '<td class="map-score"><span class="table-score">' . rating_stars((float) $r['score']) . '<small>' . h(rating_value((int) $r['score'] / 2)) . '</small></span></td>';
        // a list's or a player's average only from RATING_LEAST ratings (fewer would tell the others' scores)
        $few = $list === 'rated' && $n < (RATING_LEAST[$kind] ?? 1);
        echo '<td class="map-score">' . ($few ? '<span class="dim" title="' . h(t('stars_too_few', RATING_LEAST[$kind] ?? 1)) . '">–</span>'
            : rating_table_stars($n, $mean, $link . '#rating')) . '</td><td class="r dim">' . h(community_date((int) $r['at'], false)) . '</td>';
        if ($own && $list === 'fav') echo '<td class="fav-cell">' . community_heart($rsid, (string) $r['name'], true) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>' . pager($page, $pages, $params, '', 'lp');
}

// 7.6.1: the head of a column of a list that sorts by it (the parameter sort, as the select of the list): the first
// click sorts the way of $descFirst, the next one the other way. A link: it works without JavaScript and sorts every
// page, not only the one shown.
function community_sort_th(string $label, string $asc, string $desc, bool $descFirst, string $sort, array $params, string $class = ''): string
{
    $on = $sort === $asc ? 'asc' : ($sort === $desc ? 'desc' : '');
    $next = $on === 'asc' ? $desc : ($on === 'desc' ? $asc : ($descFirst ? $desc : $asc));
    $href = url(array_merge($params, ['sort'=>$next === 'new' ? '' : $next]));
    return '<th scope="col"' . ($class !== '' ? ' class="' . h($class) . '"' : '') . ($on !== '' ? ' aria-sort="' . ($on === 'asc' ? 'ascending' : 'descending') . '"' : '')
        . '><a class="order-link" rel="nofollow" href="' . h($href) . '" title="' . h(t('sort_toggle_help')) . '">' . h($label)
        . ($on !== '' ? '<span class="sort-mark" aria-hidden="true">' . ($on === 'asc' ? '↑' : '↓') . '</span>' : '') . '</a></th>';
}

// The account behind a game profile, when its lists may be shown: [member, owner] or null.
function community_profile_member(int $sid, int $pid): ?array
{
    if (!community_ready()) return null;
    $owner = community_profile_owner($sid, $pid);
    return $owner === null ? null : community_member_by_owner($owner);
}

// The two sections of a profile: the first 12 favourites and ratings of this server, by the visibility.
function community_profile_sections(int $sid, int $pid): void
{
    $member = community_profile_member($sid, $pid);
    if ($member === null) return;
    $own = ($v = community_viewer()) !== null && hash_equals(strtolower((string) $member['owner_hex']), $v['owner']);
    foreach (['fav'=>'favorites', 'rated'=>'ratings'] as $list => $param) {
        if ($list === 'fav' && !community_set('fav_enabled')) continue;
        if (!community_may_view($member, $list)) continue;
        [$items, $total] = community_list_page($list, (string) $member['owner_hex'], ['sid'=>$sid, 'sort'=>'new', 'page'=>1, 'per'=>12, 'kind'=>'map']);
        // the ratings of runs and (7.5.0) lists, by their kind; a player's ratings are never shown to the others
        $kinds = [];
        if ($list === 'rated') {
            // a list made private or hidden since counts only on the member's own profile
            $listOk = $own || !has_table('zs_web_lists') ? ''
                : " AND (kind<>'list' OR EXISTS (SELECT 1 FROM zs_web_lists l WHERE l.id=zs_web_member_ratings.target AND l.visibility='public' AND l.state='ok'))";
            foreach (rows("SELECT kind, COUNT(*) AS n FROM zs_web_member_ratings WHERE owner=UNHEX(?) AND server_id=? AND kind IN ('run','list') AND state='counted'$listOk GROUP BY kind",
                [(string) $member['owner_hex'], $sid]) as $k) {
                $kinds[(string) $k['kind']] = (int) $k['n'];
            }
        }
        $runs = array_sum($kinds);
        if (!$total && !$runs && !$own) continue;
        echo '<section class="card community-section" id="' . h($param) . '"><h2>' . site_icon($list === 'fav' ? 'heart' : 'star')
            . h(t($list === 'fav' ? 'fav_title' : 'rated_title')) . ' <span class="dim">' . h(fmt_num($total + $runs)) . '</span></h2>';
        if ($own) echo '<p class="dim small">' . h(t('list_seen_by', community_visibility_label(community_visibility($member, $list)))) . '</p>';
        if ($kinds) {
            echo '<nav class="filters community-kinds" aria-label="' . h(t('rated_kinds')) . '">';
            foreach (['map'=>['rated_maps', $total], 'run'=>['rated_runs', $kinds['run'] ?? 0], 'list'=>['rated_lists', $kinds['list'] ?? 0]] as $k => [$label, $n]) {
                if ($n > 0) echo '<a class="chip" href="' . h(url(['s'=>$sid, 'p'=>'player', 'id'=>$pid, 'list'=>$param, 'kind'=>$k === 'map' ? '' : $k])) . '">'
                    . h(t($label)) . ' <span class="dim">' . fmt_num($n) . '</span></a>';
            }
            echo '</nav>';
        }
        if (!$items) {
            if (!$kinds) echo '<p class="dim">' . h(t($list === 'fav' ? 'fav_empty' : 'rated_empty')) . '</p>';
        } else {
            echo '<ul class="community-chips">';
            foreach ($items as $r) {
                $name = (string) $r['name'];
                echo '<li><a href="' . h(url(['s'=>$sid, 'p'=>'map', 'map'=>$name])) . '">' . map_thumb($name, 'xs', $sid) . '<span>' . h($name) . '</span>'
                    . ($list === 'rated' ? '<small>' . rating_stars((float) $r['score']) . '</small>' : '') . '</a></li>';
            }
            echo '</ul>';
        }
        if ($total + $runs > count($items)) {
            // without ratings of maps the whole list opens on the first kind that has some
            $first = $total === 0 && $kinds ? (string) array_key_first($kinds) : '';
            echo '<p><a class="btn" href="' . h(url(['s'=>$sid, 'p'=>'player', 'id'=>$pid, 'list'=>$param, 'kind'=>$first])) . '">' . h(t('list_all', fmt_num($total + $runs))) . '</a></p>';
        }
        echo '</section>';
    }
}

// p=player&list=favorites|ratings: the whole list of this server's items.
function community_profile_list(int $sid, int $pid, string $name, string $param): bool
{
    $list = $param === 'favorites' ? 'fav' : ($param === 'ratings' ? 'rated' : '');
    if ($list === '') return false;
    $member = community_profile_member($sid, $pid);
    header('X-Robots-Tag: noindex, nofollow');
    page_head(t($list === 'fav' ? 'fav_title' : 'rated_title') . ' · ' . $name, 'players');
    echo '<p class="crumbs"><a href="' . h(url(['s'=>$sid, 'p'=>'player', 'id'=>$pid])) . '">' . site_icon('prev') . h($name) . '</a></p>'
        . '<h1>' . site_icon($list === 'fav' ? 'heart' : 'star') . h(t($list === 'fav' ? 'fav_title' : 'rated_title')) . ' <span class="dim">' . h($name) . '</span></h1>';
    if ($member === null || ($list === 'fav' && !community_set('fav_enabled')) || !community_may_view($member, $list)) {
        echo '<section class="card"><p class="dim">' . h(t(community_viewer() === null ? 'list_signin' : 'list_hidden')) . '</p>'
            . (community_viewer() === null && !is_admin() ? '<p><a class="btn" href="' . h(player_signin_url()) . '">' . site_icon('signin') . h(t('log_in')) . '</a></p>' : '')
            . '</section>';
        page_foot();
        return true;
    }
    $own = ($v = community_viewer()) !== null && hash_equals(strtolower((string) $member['owner_hex']), $v['owner']);
    echo '<section class="card">';
    community_list_view($list, $member, ['s'=>$sid, 'p'=>'player', 'id'=>$pid, 'list'=>$param], $own, false, $sid);
    echo '</section>';
    page_foot();
    return true;
}
