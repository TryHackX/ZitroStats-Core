<?php
// Small helpers: escaping, links, times, pages, names.
declare(strict_types=1);

const CRF_WR = 1;
const CRF_TELEPORT = 2;
const CRF_TOO_FAST = 4;
const CRF_NO_REPLAY = 8;
const CRF_PAUSED = 16;
const CRF_REVIEW = 32;
const CRF_EXPLOITED = 64;
const CRF_EXTENDED = 128;
const CRF_CLASSIFIED = 256;
const CRF_PB = 512;
const CRF_PENDING_WARNINGS = CRF_TOO_FAST | CRF_REVIEW;
const MODES = ['pure', 'save', 'coop'];

function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function base_path(): string
{
    $d = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    return rtrim($d, '/') . '/';
}

// the server shown: ?s=<ServerID> of config.php, else the first one
function server_id(): int
{
    $servers = cfg('servers', [1 => 'Server']);
    $s = isset($_GET['s']) ? (int) $_GET['s'] : 0;
    if (!isset($servers[$s])) {
        $s = (int) array_key_first($servers);
    }
    return $s;
}

function server_name(): string
{
    $servers = cfg('servers', []);
    return (string) ($servers[server_id()] ?? ('#' . server_id()));
}

// a link to index.php; the server goes along when there is more than one
function url(array $params = []): string
{
    if ((all_servers_view() || count(cfg('servers', [])) > 1) && !isset($params['s'])) {
        $params = ['s' => server_scope_param()] + $params;
    }
    $params = array_filter($params, function ($v) {
        return $v !== null && $v !== '';
    });
    return base_path() . 'index.php' . ($params ? '?' . http_build_query($params) : '');
}

function asset(string $file): string
{
    $path = ZS_ROOT . '/assets/' . $file;
    $v = is_file($path) ? (string) filemtime($path) : ZS_WEB_VERSION;
    return base_path() . 'assets/' . $file . '?v=' . $v;
}

function redirect(string $to): void
{
    header('Location: ' . $to, true, 303);
    exit;
}

function get_str(string $k, int $max = 64): string
{
    $v = $_GET[$k] ?? '';
    return is_string($v) && mb_check_encoding($v, 'UTF-8') ? mb_substr(trim($v), 0, $max) : '';
}

// The bytes of a file of $size to send for the request's Range (lib/music.php, lib/sounds.php): [from, to]. One byte
// range answers 206 with its Content-Range, one past the end 416 (and ends the request); several ranges or another
// unit get the whole file, as HTTP allows. Sends Content-Length; a HEAD request ends here.
function http_byte_range(int $size): array
{
    $from = 0;
    $to = $size - 1;
    if ($size > 0 && preg_match('/^bytes=(\d*)-(\d*)$/', trim((string) ($_SERVER['HTTP_RANGE'] ?? '')), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') {
            $from = max(0, $size - (int) $m[2]);
        } else {
            $from = (int) $m[1];
            if ($m[2] !== '') $to = min($to, (int) $m[2]);
        }
        if ($from > $to || $from >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $from . '-' . $to . '/' . $size);
    }
    header('Content-Length: ' . ($to - $from + 1));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
    return [$from, $to];
}

function get_int(string $k, int $default = 0): int
{
    $v = $_GET[$k] ?? null;
    return is_string($v) && preg_match('/^-?\d{1,9}$/', $v) ? (int) $v : $default;
}

function post_str(string $k, int $max = 255): string
{
    $v = $_POST[$k] ?? '';
    return is_string($v) && mb_check_encoding($v, 'UTF-8') ? mb_substr(trim($v), 0, $max) : '';
}

// LIKE %text% with its wildcards taken as they are
function like(string $s): string
{
    return '%' . addcslashes($s, '%_\\') . '%';
}

// ---------------- times ----------------

// m:ss.mmm (h:mm:ss.mmm from an hour)
function fmt_ms($ms): string
{
    $ms = (int) $ms;
    if ($ms <= 0) {
        return '-';
    }
    $s = intdiv($ms, 1000);
    $r = $ms % 1000;
    if ($s >= 3600) {
        return sprintf('%d:%02d:%02d.%03d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60, $r);
    }
    return sprintf('%d:%02d.%03d', intdiv($s, 60), $s % 60, $r);
}

function ticks_ms($ticks): int
{
    return intdiv((int) $ticks * 1000 + 30, 60);
}

function fmt_ticks($ticks): string
{
    return fmt_ms(ticks_ms($ticks));
}

// a word with its first letter in capitals (a chip of a filter: "Approved" beside "All")
function first_upper(string $s): string
{
    return mb_strtoupper(mb_substr($s, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($s, 1, null, 'UTF-8');
}

function climb_finish_share($finishes, $started): string
{
    return (int)$started > 0 && $finishes !== null && $finishes >= 0 && $finishes <= $started
        ? fmt_num(100 * $finishes / $started,1).'%' : '–';
}

// +1.234 (a gap to the record)
function fmt_gap(int $ms): string
{
    if ($ms <= 0) {
        return '';
    }
    $s = intdiv($ms, 1000);
    if ($s >= 60) {
        return sprintf('+%d:%02d.%03d', intdiv($s, 60), $s % 60, $ms % 1000);
    }
    return sprintf('+%d.%03d', $s, $ms % 1000);
}

function fmt_date($dt, bool $time = true): string
{
    if ($dt === null || $dt === '' || strpos((string) $dt, '0000') === 0) {
        return '-';
    }
    $t = strtotime((string) $dt);
    if ($t === false) {
        return '-';
    }
    return date($time ? 'Y-m-d H:i:s' : 'Y-m-d', $t);
}

function fmt_hours($seconds): string
{
    $s = (int) $seconds;
    if ($s < 3600) {
        return sprintf('%dm', intdiv($s, 60));
    }
    return sprintf('%dh %02dm', intdiv($s, 3600), intdiv($s % 3600, 60));
}

function fmt_num($n, int $dec = 0): string
{
    // a space that never breaks a number in two (narrow columns)
    return number_format((float) $n, $dec, '.', "\u{00A0}");
}

// a count in a narrow place (the number of the ratings beside the stars): the number up to 9 999, then
// shortened, rounded down so it never says more than there is (12,3 tys. / 12.3k, 123 tys. / 123k, 1,2 mln / 1.2M)
function fmt_count(int $n): string
{
    if ($n < 10000) return fmt_num($n);
    $pl = lang() === 'pl';
    [$value, $unit] = $n < 1000000 ? [$n / 1000, $pl ? "\u{00A0}tys." : 'k'] : [$n / 1000000, $pl ? "\u{00A0}mln" : 'M'];
    $tenths = (int) floor($value * 10 + 1e-9);
    $text = $value >= 100 || $tenths % 10 === 0 ? (string) intdiv($tenths, 10) : intdiv($tenths, 10) . ($pl ? ',' : '.') . ($tenths % 10);
    return $text . $unit;
}

// ---------------- climb words ----------------

function tier_name(int $t): string
{
    $names = [1 => 'Easy', 2 => 'Medium', 3 => 'Hard', 4 => 'Insane', 5 => 'Extreme', 6 => 'Godlike'];
    return $names[$t] ?? t('not_rated');
}

function mode_name(string $m): string
{
    return strtoupper($m);
}

function mode_of(string $m): string
{
    $m = strtolower($m);
    return in_array($m, MODES, true) ? $m : 'pure';
}

// The modes the pages of the server $sid (null: of all of them) offer: those somebody has a time in, and $keep, the ones a
// page needs anyway. A mode nobody has finished a map in comes back by itself with its first time.
function modes_used(?int $sid, string ...$keep): array
{
    $used = cached_for('modes.' . (int) $sid, 300, static fn(): array => array_column(rows('SELECT DISTINCT climb_mode FROM zs_climb_times WHERE best_ticks > 0'
        . ($sid === null ? '' : ' AND server_id = ?'), $sid === null ? [] : [$sid]), 'climb_mode'));
    return array_values(array_intersect(MODES, [...$used, ...$keep]));
}

// the marks of a run as small labels
function visible_run_flags(int $bits, string $status): int
{
    return $status === 'pending' ? $bits : $bits & ~CRF_PENDING_WARNINGS;
}

// The marks of a run. The record mark (CRF_WR) says the run set the record of its map when it was saved; with
// $current known (run_record_now), a run beaten since shows "Former record" and the record of now "Record".
function flag_badges(int $bits, string $status, ?bool $current = null): string
{
    $bits = visible_run_flags($bits, $status);
    $out = [];
    $list = [CRF_WR => ['record', 'wr'], CRF_TELEPORT => ['flag_teleport', 'bad'], CRF_TOO_FAST => ['flag_toofast', 'bad'],
        CRF_NO_REPLAY => ['flag_noreplay', 'warn'], CRF_PAUSED => ['flag_paused', 'warn'], CRF_REVIEW => ['flag_review', 'info'],
        CRF_EXPLOITED => ['flag_exploited','warn'], CRF_EXTENDED => ['flag_extended','warn']];
    foreach ($list as $bit => [$key, $cls]) {
        if (!($bits & $bit)) continue;
        $title = '';
        if ($bit === CRF_WR && $current !== null) {
            [$key, $cls] = $current ? ['record', 'wr'] : ['record_former', 'dim'];
            $title = ' title="' . h(t($current ? 'record_now_hint' : 'record_former_hint')) . '"';
        }
        $out[] = '<span class="badge ' . $cls . '"' . $title . '>' . h(t($key)) . '</span>';
    }
    return implode(' ', $out);
}

// the run of the record of a map in a mode (approved, the fastest, the earliest of equal times, as record_run finds it)
const RECORD_RUN_SQL = "SELECT run_id FROM zs_climb_runs WHERE server_id = ? AND map_name = ? AND climb_mode = ? "
    . "AND ticks > 0 AND status = 'approved' ORDER BY ticks, run_date, run_id LIMIT 1";

function record_run_key(int $sid, string $map, string $mode): string
{
    return $sid . "\n" . mb_strtolower($map) . "\n" . $mode;
}

// The run that is the record of a map in a mode now, 0 = none; kept for the page.
function record_run_id(int $sid, string $map, string $mode): int
{
    return $GLOBALS['ZS_RECORD_RUNS'][record_run_key($sid, $map, $mode)] ??= (int) (val(RECORD_RUN_SQL, [$sid, $map, $mode]) ?? 0);
}

// The same for all the runs of a list that run_record_now will ask about, in one query ($sid null: the server of each row).
function record_runs_load(array $list, ?int $sid): void
{
    $ask = $args = [];
    foreach ($list as $r) {
        if (!run_record_marked($r)) continue;
        $of = [$sid ?? (int) $r['server_id'], (string) $r['map_name'], (string) $r['climb_mode']];
        $key = record_run_key(...$of);
        if (isset($GLOBALS['ZS_RECORD_RUNS'][$key]) || isset($ask[$key])) continue;
        $n = count($ask);
        $ask[$key] = "SELECT $n AS n, r$n.run_id FROM (" . RECORD_RUN_SQL . ") r$n";
        array_push($args, ...$of);
    }
    if (!$ask) return;
    $keys = array_keys($ask);
    foreach ($keys as $key) $GLOBALS['ZS_RECORD_RUNS'][$key] = 0;
    foreach (rows(implode(' UNION ALL ', $ask), $args) as $r) $GLOBALS['ZS_RECORD_RUNS'][$keys[(int) $r['n']]] = (int) $r['run_id'];
}

// a run with the record mark that does not wait for a decision (it would be the record once approved)
function run_record_marked(array $r): bool
{
    return ((int) ($r['flag_bits'] ?? 0) & CRF_WR) !== 0 && ($r['status'] ?? '') !== 'pending';
}

// whether a run with the record mark holds the record still, for flag_badges; null for the runs that are not asked about
function run_record_now(int $sid, array $r): ?bool
{
    if (!run_record_marked($r)) return null;
    return (int) $r['run_id'] === record_run_id($sid, (string) $r['map_name'], (string) $r['climb_mode']);
}

// Whether zs_climb_run_members holds every coop run of the server: its library wrote it with its last save
function run_members_current(int $sid): bool
{
    static $current = [];
    return $current[$sid] ??= has_table('zs_climb_run_members') && has_column('zs_server', 'run_members_at')
        && (int) val('SELECT run_members_at = updated_at FROM zs_server WHERE server_id = ?', [$sid]) === 1;
}

function status_badge(string $st, ?bool $manual = null): string
{
    $cls = ['approved' => 'ok', 'pending' => 'warn', 'rejected' => 'bad', 'superseded' => 'dim'][$st] ?? 'dim';
    $label = $st === 'approved' && $manual !== null ? ($manual ? 'approved_manual' : 'approved_auto') : 'st_' . $st;
    return '<span class="badge ' . $cls . '">' . h(t($label)) . '</span>';
}

// ---------------- names ----------------

// account number => the name of its account (zs_players), else the name of its last run
function names_for(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $out = [];
    if (!$ids) {
        return $out;
    }
    $sid = server_id();
    foreach (array_chunk($ids, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        if (has_table('zs_players')) {
            foreach (rows("SELECT profile_id, name FROM zs_players WHERE server_id = ? AND profile_id IN ($in)",
                array_merge([$sid], $chunk)) as $r) {
                $out[(int) $r['profile_id']] = $r['name'];
            }
        }
        $missing = array_values(array_diff($chunk, array_keys($out)));
        if ($missing && has_table('zs_climb_runs')) {
            // the name of each account's newest run only (not every run of every player, sorted)
            $in2 = implode(',', array_fill(0, count($missing), '?'));
            foreach (rows("SELECT r.account_id, r.player_name FROM zs_climb_runs r JOIN (SELECT account_id, MAX(run_id) AS run_id "
                . "FROM zs_climb_runs WHERE server_id = ? AND account_id IN ($in2) GROUP BY account_id) last "
                . "ON last.account_id = r.account_id AND last.run_id = r.run_id WHERE r.server_id = ?",
                array_merge([$sid], $missing, [$sid])) as $r) {
                $out[(int) $r['account_id']] = $r['player_name'];
            }
        }
    }
    return $out;
}

function player_link(int $id, ?string $name): string
{
    $n = ($name === null || $name === '') ? ('#' . $id) : $name;
    return '<a href="' . h(url(['p' => 'player', 'id' => $id])) . '">' . h($n) . '</a>';
}

function map_link(string $map, ?int $sid = null): string
{
    return '<a href="' . h(url(['s'=>$sid, 'p'=>'map', 'map'=>$map])) . '">' . h($map) . '</a>';
}

function run_link(int $run, string $text = ''): string
{
    return '<a href="' . h(url(['p' => 'run', 'run' => $run])) . '">' . h($text === '' ? '#' . $run : $text) . '</a>';
}

// ---------------- pages ----------------

// Only keys from a table's own column map can reach its ORDER BY.
function table_order(array $columns, string $param = 'order'): array
{
    $order = [];
    foreach (explode(',', get_str($param, 320)) as $term) {
        $desc = str_starts_with($term, '-');
        $key = $desc ? substr($term, 1) : $term;
        if (isset($columns[$key]) && !isset($order[$key])) $order[$key] = $desc ? 'desc' : 'asc';
    }
    return $order;
}

function order_param(array $order): string
{
    $terms = [];
    foreach ($order as $key => $dir) $terms[] = ($dir === 'desc' ? '-' : '') . $key;
    return implode(',', $terms);
}

function table_order_sql(array $order, array $columns, string $fallback): string
{
    $terms = [];
    foreach ($order as $key => $dir) {
        $expr = $columns[$key];
        $terms[] = $expr . ($dir === 'desc' ? ' DESC' : ' ASC');
    }
    $terms[] = $fallback;
    return implode(', ', $terms);
}

// ---- a random order ----
// The number of a draw stands in the address (draw=): its pages, and the way back from a map, show the same order. An
// address that asks for a random order without a number gets a new one, so a search and "Shuffle again" draw again.

// the draw of the address; without one the visitor goes to the same page with a new draw ($set: what else changes there)
function draw_or_new(array $set = []): int
{
    $draw = get_int('draw');
    if ($draw > 0) return $draw;
    $params = array_filter($_GET, static fn($v): bool => is_string($v) && mb_check_encoding($v, 'UTF-8'));
    unset($params['page']);
    redirect(url(['draw' => (string) random_int(1, 999999)] + $set + $params));
}

// the place of $name in a draw: its own, so what is added meanwhile moves nothing else
function draw_place(int $draw, string $name): string
{
    return hash('xxh32', $draw . ':' . $name);
}

// $records in the order of the draw; $name: what tells one from another
function draw_order(array $records, int $draw, callable $name): array
{
    $places = array_map(static fn($r): string => draw_place($draw, $name($r)), $records);
    asort($places, SORT_STRING);
    return array_map(static fn($k) => $records[$k], array_keys($places));
}

// The orders of a table as a field beside its search, for whoever does not look for them in the headers (a phone shows
// none): $options: [what the address says => the words], '' the table's own order. An order put together with the headers
// stands there as well. A random order brings the button that draws again.
function order_field(array $params, array $options, string $anchor = ''): string
{
    $now = (string) ($params['order'] ?? '');
    $out = '<form class="order-field" method="get" action="' . h(base_path() . 'index.php' . ($anchor === '' ? '' : '#' . rawurlencode($anchor))) . '">';
    if (all_servers_view() || count(cfg('servers', [])) > 1) $out .= '<input type="hidden" name="s" value="' . h((string) server_scope_param()) . '">';
    foreach ($params as $k => $v) {
        if (!in_array($k, ['s', 'order', 'draw', 'page'], true) && (string) $v !== '') $out .= '<input type="hidden" name="' . h((string) $k) . '" value="' . h((string) $v) . '">';
    }
    if (!isset($options[$now])) $options[$now] = t('order_own');
    $out .= '<label><span>' . h(t('allmaps_sort')) . '</span><select name="order" data-autosubmit data-apply="' . h(t('ml_apply')) . '">';
    foreach ($options as $value => $words) {
        $out .= '<option value="' . h((string) $value) . '"' . ((string) $value === $now ? ' selected' : '') . '>' . h($words) . '</option>';
    }
    return $out . '</select></label><noscript><button type="submit">' . h(t('ml_apply')) . '</button></noscript>'
        . ($now === 'random' ? draw_button(true) : '') . '</form>';
}

// the button of a form that draws a random order; $again: one is shown already
function draw_button(bool $again): string
{
    return '<button class="btn" name="draw" value="new" title="' . h(t('allmaps_shuffle_hint')) . '">' . site_icon('shuffle') . ' '
        . h(t($again ? 'allmaps_shuffle_again' : 'allmaps_shuffle')) . '</button>';
}

// Snapshots and the demo directory already reside in memory. PHP's stable sort keeps the
// published order for ties, including when all selected columns are removed.
function ordered_records(array $records, array $order, array $columns): array
{
    if (!$order) return $records;
    uasort($records, static function ($a,$b) use ($order,$columns) {
        foreach ($order as $key=>$dir) {
            $field=$columns[$key];
            $left=$a[$field] ?? null;
            $right=$b[$field] ?? null;
            if ($left===null || $right===null) {
                if ($left!==$right) return $left===null ? 1 : -1;
                continue;
            }
            $cmp=is_string($left) && is_string($right) ? strnatcasecmp($left,$right) : ($left <=> $right);
            if ($cmp) return $dir==='asc' ? $cmp : -$cmp;
        }
        return 0;
    });
    return $records;
}

function order_header(string $key, string $label, array $order, array $params, string $class = '', string $anchor = '', string $param = 'order'): string
{
    $next = $order;
    $dir = $order[$key] ?? '';
    if ($dir === 'desc') unset($next[$key]);
    else $next[$key] = $dir === 'asc' ? 'desc' : 'asc';
    $priority = array_search($key, array_keys($order), true);
    $aria = $priority === 0 ? ' aria-sort="' . ($dir === 'asc' ? 'ascending' : 'descending') . '"' : '';
    $href = url([$param=>order_param($next)] + $params) . ($anchor === '' ? '' : '#' . rawurlencode($anchor));
    $mark = $dir === '' ? '' : '<span class="sort-mark"' . (count($order) > 1 ? '' : ' aria-hidden="true"') . '>' . ($dir === 'asc' ? '↑' : '↓')
        . (count($order) > 1 ? '<sup>' . ($priority + 1) . '</sup>' : '') . '</span>';
    return '<th scope="col" class="' . h($class) . '"' . $aria . '><a class="order-link" rel="nofollow" data-column="' . h($key)
        . '" href="' . h($href) . '" title="'.h(t('order_help')).'">' . h($label) . $mark . '</a></th>';
}

// Whether the lines of a table have places: only a whole list, ordered by a number with the best first. The first line of a
// search, of a list by names or by dates, or of the worst first would get a golden 1 it does not have. $plain: the columns
// that are no numbers; $less: those where fewer is better.
function list_has_places(string $find, string $by, string $dir, array $plain = ['player'], array $less = ['deaths']): bool
{
    return $find === '' && !in_array($by, $plain, true) && ($dir === 'asc') === in_array($by, $less, true);
}

// the cell of a place, a dash for none (0)
function place_cell(int $place, string $tip = ''): string
{
    return $place > 0 ? '<td class="pos p' . $place . '">' . $place . '</td>' : '<td class="pos"' . ($tip !== '' ? ' title="' . h($tip) . '"' : '') . '>–</td>';
}

// [offset, pages, page] of a list of $total rows
function paging(int $total, int $page, int $per = 0): array
{
    $per = $per > 0 ? $per : max(5, (int) cfg('per_page', 30));
    $pages = max(1, (int) ceil($total / $per));
    $page = min(max(1, $page), $pages);
    return [($page - 1) * $per, $pages, $page, $per];
}

function pager(int $page, int $pages, array $params, string $anchor = '', string $pageKey = 'page'): string
{
    if ($pages <= 1) {
        return '';
    }
    $link = static function(int $n, string $label, string $body, string $rel='', string $class='') use ($params,$pageKey,$anchor): string {
        $address = url(array_merge($params,[$pageKey=>$n])).($anchor === '' ? '' : '#'.rawurlencode($anchor));
        return '<a href="'.h($address).'" aria-label="'.h($label).'"'.($rel ? ' rel="'.$rel.'"' : '').($class ? ' class="'.$class.'"' : '').'>'.$body.'</a>';
    };
    $out = '<nav class="pager" aria-label="'.h(t('pages_label')).'">';
    if ($page>1) $out .= $link($page-1,t('prev_page'),site_icon('prev'),'prev');
    $show = [1, $pages];
    for ($i = $page - 2; $i <= $page + 2; $i++) {
        $show[] = $i;
    }
    $show = array_unique(array_filter($show, function ($i) use ($pages) {
        return $i >= 1 && $i <= $pages;
    }));
    sort($show);
    $last = 0;
    foreach ($show as $i) {
        if ($i - $last > 1) {
            $out .= '<span class="gap">&hellip;</span>';
        }
        if ($i === $page) {
            $out .= '<span class="cur" aria-current="page" aria-label="'.h(t('page_num',$i)).'">' . $i . '</span>';
        } else {
            // a phone shows one neighbour a side (the second one would push the arrow to the next line)
            $far = abs($i - $page) === 2 && $i > 2 && $i < $pages - 1;
            $out .= $link($i,t('page_num',$i),(string)$i,'',$far ? 'pg-far' : '');
        }
        $last = $i;
    }
    if ($page<$pages) $out .= $link($page+1,t('next_page'),site_icon('next'),'next');
    // many pages: a field to go to one of them (the same address with another page)
    if ($pages > 7) {
        $address = url(array_merge($params,[$pageKey=>1]));
        $hidden = '';
        foreach (explode('&', (string) parse_url($address, PHP_URL_QUERY)) as $pair) {
            if ($pair === '') continue;
            [$k, $v] = array_map('urldecode', explode('=', $pair, 2) + [1 => '']);
            if ($k !== $pageKey) $hidden .= '<input type="hidden" name="'.h($k).'" value="'.h($v).'">';
        }
        $out .= '<form class="pager-jump" method="get" action="'.h(base_path().'index.php'.($anchor === '' ? '' : '#'.rawurlencode($anchor))).'">'.$hidden
            .'<label><span class="sr-only">'.h(t('page_jump')).'</span><input type="number" name="'.h($pageKey).'" min="1" max="'.$pages.'" value="'.$page.'" inputmode="numeric" required'
            .' aria-label="'.h(t('page_jump')).' (1-'.$pages.')"></label><button type="submit" class="small">'.h(t('page_go')).'</button></form>';
    }
    return $out . '</nav>';
}

// the network of the visitor: an IPv4 address, or the /64 of an IPv6 one (a home has the whole /64 and could
// take a new address for every request)
function client_network(): string
{
    $bin = @inet_pton((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($bin === false) return '';
    if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") $bin = substr($bin, 12);
    return strlen($bin) === 16 ? inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) : inet_ntop($bin);
}

// at most $limit uses of $what by one network ($who: by this name, from any network) in a window of $seconds (counted in
// APCu, shared by the PHP workers); always true without APCu
function client_rate_ok(string $what, int $limit, int $seconds, string $who = ''): bool
{
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return true;
    $key = 'zitrostats.rate.' . $what . '.' . hash('sha256', ZS_ROOT . '|' . ($who !== '' ? $who : client_network())) . '.' . intdiv(time(), $seconds);
    apcu_add($key, 0, $seconds + 5);
    $n = apcu_inc($key);
    return $n === false || $n <= $limit;
}

// The robot of a request by its User-Agent: [its family, how many requests a minute the whole family gets], null for a
// browser. A family comes from many addresses, so it is counted as one; all the unknown robots are one family, so that a
// made-up name gets no share of its own.
function robot_family(string $agent): ?array
{
    // the telephones of CUBOT are no robots
    if (!preg_match('~meta-external|facebookexternalhit|spider|crawl|slurp|(?<!cu)bot\b~i', $agent)) return null;
    // search engines and the previews of links
    if (preg_match('~google|bing|facebookexternalhit|discordbot|twitterbot|telegrambot|slackbot~i', $agent, $m)) return [strtolower($m[0]), 30];
    if (preg_match('~meta-external|baidu|gptbot|claudebot|ccbot|bytespider|amazonbot|reflectionbot|semrush|ahrefs|petalbot~i', $agent, $m)) return [strtolower($m[0]), 6];
    return ['other', 10];
}

// the answer to a network that asked too often: 429 with Retry-After, a page or JSON
function client_rate_refuse(int $seconds, bool $json = false): void
{
    header('Retry-After: ' . $seconds);
    header('Cache-Control: no-store');
    if ($json) {
        http_response_code(429);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"error":"too many requests"}';
        exit;
    }
    page_error(429, t('rate_limited'));
    exit;
}

// the part of a file of $size bytes the browser asks for (Range: bytes=a-b, one range: a download that goes on):
// [first, last]; the whole file without a usable Range; null for a range outside the file (416)
function download_range(int $size, string $etag): ?array
{
    $range = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
    $ifRange = trim((string) ($_SERVER['HTTP_IF_RANGE'] ?? ''));
    if ($range === '' || ($ifRange !== '' && $ifRange !== $etag) || !preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $m)
        || ($m[1] === '' && $m[2] === '')) return [0, $size - 1];
    if ($m[1] === '') {
        $first = max(0, $size - (int) $m[2]);
        $last = $size - 1;
    } else {
        $first = (int) $m[1];
        $last = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
    }
    return $first <= $last && $first < $size ? [$first, $last] : null;
}

// $length bytes of the open file $f from $first, for at most $seconds: a client that reads too slowly gives its
// download slot back (the time limit of PHP does not count the waiting for the network), as does one that takes less
// than $minRate bytes a second over a minute
function send_file_part($f, int $first, int $length, int $seconds, int $minRate = 0): void
{
    $until = time() + $seconds;
    $mark = [time(), $length];
    if (fseek($f, $first) !== 0) return;
    while ($length > 0 && !feof($f) && !connection_aborted() && ($now = time()) < $until) {
        if ($minRate > 0 && $now - $mark[0] >= 60) {
            if ($mark[1] - $length < $minRate * ($now - $mark[0])) return;
            $mark = [$now, $length];
        }
        $chunk = fread($f, min(65536, $length));
        if ($chunk === false || $chunk === '') break;
        echo $chunk;
        flush();
        $length -= strlen($chunk);
    }
}

// the sha256 of a file, kept in APCu by its path, size and time: a list of 30 maps reads no file twice
function file_sha256(string $path): ?string
{
    $stat = @stat($path);
    if ($stat === false) return null;
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    $key = 'zitrostats.sha.' . md5($path) . '.' . $stat['size'] . '.' . $stat['mtime'];
    if ($apcu) {
        $hit = apcu_fetch($key);
        if (is_string($hit)) return $hit;
    }
    $hash = hash_file('sha256', $path);
    if ($hash === false) return null;
    if ($apcu) apcu_store($key, $hash, 86400);
    return $hash;
}

// What a visitor reads where something is missing. An admin reads beside it which setting of the game server brings it.
function public_note(string $key, string $adminKey): string
{
    return h(t($key)) . (is_admin() ? ' <span class="dim small">' . h(t($adminKey)) . '</span>' : '');
}

// The rest of an explanation, folded under a word of its own.
function more_text(string $text, string $label = ''): string
{
    return '<details class="more-text dim small"><summary>' . h($label !== '' ? $label : t('read_more')) . '</summary><p>' . h($text) . '</p></details>';
}

// ---------------- messages for the next page ----------------

// A message for the next page. One that repeats the last says nothing new (each of many files sent at once leaves its own).
function flash(string $kind, string $text): void
{
    session_need();
    $said = $_SESSION['flash'] ?? [];
    if (end($said) !== [$kind, $text]) $_SESSION['flash'][] = [$kind, $text];
}

function take_flash(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

// a number with its word in the language of the page: Polish has three forms (1 mapa, 3 mapy, 5 map),
// English two (1 map, 3 maps)
function count_label(int $n, string $enOne, string $enMany, string $plOne, string $plFew, string $plMany): string
{
    return fmt_num($n) . ' ' . count_word($n, $enOne, $enMany, $plOne, $plFew, $plMany);
}

// the word alone (beside a number the page updates by itself)
function count_word(int $n, string $enOne, string $enMany, string $plOne, string $plFew, string $plMany): string
{
    if (lang() !== 'pl') return $n === 1 ? $enOne : $enMany;
    $tens = $n % 100;
    $ones = $n % 10;
    return $n === 1 ? $plOne : ($ones >= 2 && $ones <= 4 && ($tens < 12 || $tens > 14) ? $plFew : $plMany);
}
