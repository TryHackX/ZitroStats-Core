<?php
// the packages of maps a signed-in member sent (zs_web_uploads, tools/community.sql) and what became of
// their maps. The table keeps the package's number, its server and the member; the review of the package
// (tools/map_rotation.py) says the rest: not checked yet, waiting for a moderator, and after the decision each
// map's choice (in the rotation, its files installed, left out). A package sent before 7.5.0, or by a guest,
// belongs to nobody.
declare(strict_types=1);

const UPLOAD_STATES = ['waiting', 'pending', 'rotation', 'files', 'rejected', 'failed', 'removed'];

function uploads_ready(): bool
{
    static $ready = null;
    return $ready ??= community_ready() && has_table('zs_web_uploads');
}

// the package $id of $sid, sent by the signed-in member (nothing for a guest)
function uploads_record(int $sid, string $id): void
{
    if (!uploads_ready() || !preg_match('/^[a-f0-9]{32}$/D', $id)) return;
    $viewer = community_viewer();
    if ($viewer === null) return;
    try {
        q('INSERT IGNORE INTO zs_web_uploads (id, server_id, owner, created) VALUES (?, ?, UNHEX(?), ?)', [$id, $sid, $viewer['owner'], time()]);
    } catch (Throwable $e) {
        // the package is sent all the same: only its line on the member's page is missing
        error_log('ZitroStats website: uploads: ' . $e->getMessage());
    }
}

// The maps of one package as its review has them: [[name, state]] (UPLOAD_STATES); a package the game host has
// not checked yet, or could not, is one line without a name.
function upload_maps(string $dir, string $id): array
{
    $review = read_json_file($dir . '/reviews/' . $id . '.json', [], 16);
    if (!$review) {
        $job = read_json_file($dir . '/jobs/' . $id . '.json', [], 8);
        // a package the check refused leaves the list too (invalid_removed)
        if (in_array($job['outcome'] ?? '', ['duplicate_removed', 'invalid_removed'], true)) return [['', 'rejected']];
        return [['', ($job['status'] ?? '') === 'error' ? 'failed' : 'waiting']];
    }
    return upload_review_maps($review);
}

// the maps of one review of the game host with their states (UPLOAD_STATES)
function upload_review_maps(array $review): array
{
    $status = (string) ($review['status'] ?? '');
    $decisions = is_array($review['decisions'] ?? null) ? $review['decisions'] : [];
    $out = [];
    foreach ((array) ($review['maps'] ?? []) as $map) {
        $name = (string) ($map['name'] ?? '');
        if ($name === '') continue;
        $state = match ($status) {
            'pending' => 'pending',
            // (a map an admin removed later: gone, back to its earlier version, or left as it is no longer the package's)
            'approved', 'removed' => match ($decisions[$name] ?? 'skip') { 'rotation' => 'rotation', 'files' => 'files', 'removed', 'back', 'kept' => 'removed', default => 'rejected' },
            'failed', 'error' => 'failed',
            default => 'rejected',
        };
        $out[] = [$name, $state];
    }
    return $out ?: [['', $status === 'pending' ? 'pending' : 'rejected']];
}

// a map of a package that did not get in (a moderator left it out, or the check refused the package) or went again
const UPLOAD_REFUSED = ['rejected', 'failed', 'removed'];

// how many of the maps did not get in
function upload_refused_maps(array $maps): int
{
    return count(array_filter($maps, static fn(array $m): bool => in_array($m[1], UPLOAD_REFUSED, true)));
}

// The packages of the member $ownerHex (on $sid, or on every server with 0), newest first: [[server, package,
// time, [[map, state]]]], the number of maps in each state, and whether older packages were left out. Without what the
// member took off the list (uploads_hide); $public: the list on the profile everybody sees, without the refused maps.
function uploads_of(string $ownerHex, int $sid = 0, int $limit = 60, bool $public = false): array
{
    $counts = array_fill_keys(UPLOAD_STATES, 0);
    if (!uploads_ready() || !preg_match('/^[a-f0-9]{64}$/Di', $ownerHex)) return [[], $counts, false];
    $limit = max(1, min(200, $limit));
    // the state of a package stands in its review, not in the table: the public list reads some more to fill its lines
    $marks = uploads_hidden_ready();
    $read = $public ? min(200, $limit * 3) : $limit;
    $rows = rows('SELECT id, server_id, created' . ($marks ? ', hidden' : '') . ' FROM zs_web_uploads WHERE owner=UNHEX(?)' . ($sid ? ' AND server_id=?' : '')
        . ($marks ? ' AND hidden<>1' : '') . ' ORDER BY created DESC LIMIT ' . ($read + 1),
        $sid ? [$ownerHex, $sid] : [$ownerHex]);
    $more = count($rows) > $read;
    $out = [];
    foreach (array_slice($rows, 0, $read) as $r) {
        $server = (int) $r['server_id'];
        $dir = rotation_dir($server);
        if (!$dir) continue;
        $maps = upload_maps($dir, (string) $r['id']);
        if ($public || (int) ($r['hidden'] ?? 0) === 2) $maps = array_values(array_filter($maps, static fn(array $m): bool => !in_array($m[1], UPLOAD_REFUSED, true)));
        if (!$maps) continue;
        if (count($out) >= $limit) {
            $more = true;
            break;
        }
        foreach ($maps as [, $state]) ++$counts[$state];
        $out[] = [$server, (string) $r['id'], (int) $r['created'], $maps];
    }
    return [$out, $counts, $more];
}

function uploads_hidden_ready(): bool
{
    static $ready = null;
    return $ready ??= uploads_ready() && has_column('zs_web_uploads', 'hidden');
}

// the packages on the member's own list (the number beside the tab)
function uploads_count(string $ownerHex): int
{
    return (int) val('SELECT COUNT(*) FROM zs_web_uploads WHERE owner=UNHEX(?)' . (uploads_hidden_ready() ? ' AND hidden<>1' : ''), [$ownerHex]);
}

// Takes the refused maps off the member's own list: $id names one package, 'all' every one. A package nothing of which
// got in or waits goes whole (hidden 1), of another one only the refused maps go (hidden 2). The moderators keep seeing
// who sent it (uploads_senders). Returns how many maps went.
function uploads_hide(string $ownerHex, string $id): int
{
    if (!uploads_hidden_ready() || ($id !== 'all' && !preg_match('/^[a-f0-9]{32}$/D', $id))) return 0;
    $n = 0;
    foreach (uploads_of($ownerHex, 0, 200)[0] as [, $package, , $maps]) {
        $refused = upload_refused_maps($maps);
        if ($refused === 0 || ($id !== 'all' && $id !== $package)) continue;
        $n += $refused * q('UPDATE zs_web_uploads SET hidden=? WHERE id=? AND owner=UNHEX(?) AND hidden=0',
            [$refused === count($maps) ? 1 : 2, $package, $ownerHex])->rowCount();
    }
    return $n;
}

// The senders of packages for the panel (Admin -> Map submissions): [id => [name, link, created]]; a package sent
// by a guest or before 7.5.0 has none. The link goes to the member's profile when the site knows it.
function uploads_senders(array $ids): array
{
    $ids = array_values(array_filter($ids, static fn($id): bool => is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id) === 1));
    if (!$ids || !uploads_ready()) return [];
    $out = [];
    try {
        foreach (rows('SELECT u.id, u.created, m.display, m.home_sid, m.home_pid FROM zs_web_uploads u LEFT JOIN zs_web_members m ON m.owner=u.owner'
            . ' WHERE u.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $r) {
            [$name, $link] = list_author($r);
            $out[(string) $r['id']] = ['name' => $name, 'link' => $link, 'created' => (int) $r['created']];
        }
    } catch (Throwable $e) {
        error_log('ZitroStats website: uploads: ' . $e->getMessage());
    }
    return $out;
}

function upload_state_badge(string $state): string
{
    $class = ['rotation' => 'ok', 'files' => 'info', 'rejected' => 'bad', 'failed' => 'bad', 'pending' => 'warn', 'waiting' => 'warn'][$state] ?? '';
    return '<span class="badge' . ($class !== '' ? ' ' . $class : '') . '">' . h(t('up_state_' . $state)) . '</span>';
}

// The member's maps as a table: the map (a link to its page once it is on the server), the server, its state and
// the day; $servers: show the server's column; $action: the address of the member's own page, whose table has a button
// that takes the refused maps of a package off the list (in the line of the first of them).
function uploads_table(array $packages, bool $servers, string $action = ''): string
{
    $names = registered_servers();
    $buttons = $action !== '' && array_filter($packages, static fn(array $p): bool => upload_refused_maps($p[3]) > 0) !== [];
    $html = '<div class="scroll"><table class="list stack-sm uploads-table"><thead><tr><th>' . h(t('map')) . '</th>'
        . ($servers ? '<th>' . h(t('nav_server')) . '</th>' : '') . '<th>' . h(t('up_state')) . '</th><th class="r">' . h(t('up_sent')) . '</th>'
        . ($buttons ? '<th class="row-actions"><span class="sr-only">' . h(t('up_hide')) . '</span></th>' : '') . '</tr></thead><tbody>';
    foreach ($packages as [$sid, $id, $created, $maps]) {
        $refused = $buttons ? upload_refused_maps($maps) : 0;
        $button = $refused > 0 ? upload_hide_form($action, $id, t('up_hide'), $refused, $refused < count($maps)) : '';
        foreach ($maps as [$name, $state]) {
            $cell = $name === ''
                ? '<span class="dim">' . h(t('up_package', substr($id, 0, 8))) . '</span>'
                : (in_array($state, ['rotation', 'files'], true) ? '<a href="' . h(url(['s' => $sid, 'p' => 'map', 'map' => $name])) . '">' . h($name) . '</a>' : h($name));
            $html .= '<tr><td class="cell-main">' . $cell . '</td>' . ($servers ? '<td>' . h($names[$sid]['name'] ?? '#' . $sid) . '</td>' : '')
                . '<td>' . upload_state_badge($state) . '</td><td class="r dim nowrap">' . h(date('Y-m-d', $created)) . '</td>'
                . ($buttons ? '<td class="row-actions">' . (in_array($state, UPLOAD_REFUSED, true) ? $button : '') . '</td>' : '') . '</tr>';
            if (in_array($state, UPLOAD_REFUSED, true)) $button = '';
        }
    }
    return $html . '</tbody></table></div>';
}

// the button that takes the $n refused maps of a package ($id), or of all of them ('all'), off the member's own list;
// $part: other maps of the package stay
function upload_hide_form(string $action, string $id, string $label, int $n, bool $part = false): string
{
    $all = $id === 'all';
    return '<form method="post" class="inline" action="' . h($action) . '"' . ($all ? ' data-safe data-confirm="' . h(t('up_hide_all_q', $n)) . '"' : '') . '>'
        . csrf_field() . '<input type="hidden" name="action" value="uploadhide"><button name="package" value="' . h($id) . '"'
        . ($all ? '' : ' title="' . h(t($part ? 'up_hide_tip_part' : 'up_hide_tip', $n)) . '"') . '>' . site_icon('delete') . h($label) . '</button></form>';
}

// the numbers of the member's maps as small tiles (only the states that have any)
function uploads_summary(array $counts): string
{
    $tiles = [];
    foreach (['rotation', 'files', 'pending', 'rejected', 'removed'] as $state) {
        $n = $counts[$state] + ($state === 'pending' ? $counts['waiting'] : 0) + ($state === 'rejected' ? $counts['failed'] : 0);
        if ($n > 0) $tiles[t('up_count_' . $state)] = fmt_num($n);
    }
    return $tiles ? stat_tiles($tiles) : '';
}

// ---------------- who sent a map ----------------

// The SHA-256 of an installed map file, kept (APCu, a day) for its version - its path, size and time - so a refresh of
// the credits reads only the files that changed
function uploads_file_hash(string $file): string
{
    $st = @stat($file);
    if ($st === false) return '';
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    $key = 'zitrostats.pmshash.' . hash('sha256', $file . "\0" . $st['size'] . "\0" . $st['mtime']);
    if ($apcu) {
        $hit = apcu_fetch($key);
        if (is_string($hit) && $hit !== '') return $hit;
    }
    $sha = (string) @hash_file('sha256', $file);
    if ($apcu && $sha !== '') apcu_store($key, $sha, 86400);
    return $sha;
}

// Who sent each map of the approved packages (zs_web_upload_maps), from the reviews of the rotation folders of every
// server: a package copied to another server has its review there too, so each server a map went to credits
// it. The latest approved package of a map wins; a map left out ("skip") gets nothing, nor does a package of a guest
// or one sent before 7.5.0, nor a map whose installed file is no longer the package's (another upload, a change by
// hand). Rows of a server whose folder was read and that no package names any more go. The rows kept.
function uploads_credit_sync(): int
{
    if (!uploads_ready() || !social_ready('credits')) return 0;
    $found = [];
    $scanned = [];
    // the packages an admin decided, told once to their senders (uploads_tell), and the ones nobody will decide about
    $tell = has_column('zs_web_uploads', 'told');
    $decided = [];
    $refused = [];
    foreach (array_keys(registered_servers()) as $sid) {
        $sid = (int) $sid;
        $dir = rotation_dir($sid);
        if (!$dir || !is_dir($dir . '/reviews')) continue;
        $files = glob($dir . '/reviews/*.json');
        if ($files === false) continue;
        $unread = 0;
        foreach ($files as $file) {
            $id = basename($file, '.json');
            if (!preg_match('/^[a-f0-9]{32}$/D', $id) || (int) @filesize($file) > 4194304) continue;
            $review = read_json_file($file, [], 16);
            // a review that cannot be read now (written at this moment, a disk error): the server is not taken as read
            // whole, so the credits it had stay until a later pass reads every review
            if (!$review) {
                $unread++;
                continue;
            }
            if ($tell && in_array($review['status'] ?? '', ['approved', 'rejected'], true)) $decided[$sid . "\0" . $id] = upload_review_maps($review);
            // refused by the check of the game host or found to be a duplicate in the last two days: its sender hears why
            if ($tell && ($why = upload_refusal($review)) !== null && (int) @filemtime($file) > time() - 2 * 86400) $refused[] = [$sid, $id, ...$why];
            $decisions = $review['decisions'] ?? null;
            if (($review['status'] ?? '') !== 'approved' || !is_array($decisions)) continue;
            $at = (int) @filemtime($file);
            foreach ((array) ($review['maps'] ?? []) as $m) {
                $name = is_array($m) && is_string($m['name'] ?? null) ? $m['name'] : '';
                if ($name === '' || mb_strlen($name) > 120 || !in_array($decisions[$name] ?? 'skip', ['rotation', 'files'], true)) continue;
                $item = $review['files']['maps/' . $name . '.pms'] ?? null;
                $sha = is_array($item) ? (string) ($item['clean_sha256'] ?? $item['sha256'] ?? '') : '';
                $found[] = ['sid'=>$sid, 'name'=>$name, 'id'=>$id, 'kind'=>!empty($m['update']) ? 'updated' : 'added',
                    'sha'=>preg_match('/^[a-f0-9]{64}$/D', $sha) ? $sha : '', 'at'=>$at];
            }
        }
        if ($unread === 0) $scanned[] = $sid;
        else error_log('ZitroStats website: uploads: ' . $unread . ' review file(s) of server ' . $sid . ' could not be read; its credits are kept until they can');
    }
    if (!$scanned && !$found) return 0;
    $owners = [];
    foreach (array_chunk(array_values(array_unique(array_column($found, 'id'))), 500) as $chunk) {
        foreach (rows('SELECT id, HEX(owner) AS o FROM zs_web_uploads WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
            $owners[(string) $r['id']] = (string) $r['o'];
        }
    }
    // a package whose map file is not the installed one any more (another upload, a change by hand) is left out
    // before the newest is chosen; the package credited keeps its date of then (a review file copied again or
    // restored from a backup has a new time)
    $stored = [];
    foreach (rows('SELECT server_id, target, upload_id, approved FROM zs_web_upload_maps') as $r) {
        $stored[(int) $r['server_id'] . "\0" . (string) $r['target']] = [(string) $r['upload_id'], (int) $r['approved']];
    }
    $installed = [];
    $best = [];
    foreach ($found as $f) {
        if (!isset($owners[$f['id']])) continue;
        $key = $f['sid'] . "\0" . mb_strtolower($f['name'], 'UTF-8');
        if ($f['sha'] !== '') {
            if (!array_key_exists($key, $installed)) {
                $file = asset_name_ok($f['name'] . '.pms') ? asset_find('pms', $f['name'] . '.pms', $f['sid']) : null;
                $installed[$key] = $file === null ? null : uploads_file_hash($file);
            }
            if ($installed[$key] !== null && !hash_equals($f['sha'], $installed[$key])) continue;
        }
        if (($stored[$key][0] ?? '') === $f['id']) $f['at'] = $stored[$key][1];
        $old = $best[$key] ?? null;
        if ($old === null || $f['at'] > $old['at'] || ($f['at'] === $old['at'] && strcmp($f['id'], $old['id']) > 0)) $best[$key] = $f;
    }
    $credited = community_atomic(static function () use ($best, $owners, $scanned): int {
        $keep = [];
        foreach ($best as $f) {
            $target = mb_strtolower($f['name'], 'UTF-8');
            q('INSERT INTO zs_web_upload_maps (server_id, target, name, upload_id, owner, kind, sha256, approved) VALUES (?, ?, ?, ?, UNHEX(?), ?, ?, ?)
                ON DUPLICATE KEY UPDATE name=VALUES(name), upload_id=VALUES(upload_id), owner=VALUES(owner), kind=VALUES(kind), sha256=VALUES(sha256),
                approved=VALUES(approved)', [$f['sid'], $target, mb_substr($f['name'], 0, 120), $f['id'], $owners[$f['id']], $f['kind'], $f['sha'], $f['at']]);
            $keep[$f['sid']][] = $target;
        }
        foreach ($scanned as $sid) {
            $targets = $keep[$sid] ?? [];
            q('DELETE FROM zs_web_upload_maps WHERE server_id=?' . ($targets ? ' AND target NOT IN (' . implode(',', array_fill(0, count($targets), '?')) . ')' : ''),
                array_merge([$sid], $targets));
        }
        return count($best);
    });
    if ($decided) uploads_tell($decided);
    foreach ($refused as $r) upload_removed_tell(...$r);
    return $credited;
}

// why a package never comes to a decision, as upload_removed_tell takes it: [the kind, the reason of the check]; null
// for any other package
function upload_refusal(array $review): ?array
{
    if (($review['status'] ?? '') === 'invalid') return ['invalid', is_string($review['error'] ?? null) ? $review['error'] : ''];
    return match (rotation_duplicate($review)) { 'installed' => ['duplicate', ''], 'pending' => ['duplicate_pending', ''], default => null };
}

// the sender of a package an admin decided hears of it once: $decided [server "\0" package => [[map, state]]],
// the review of the package's own server only (not a copy sent to another server). A package of a guest or one sent
// before 7.5.0 has no sender; the packages of before the column "told" count as told (tools/community.sql).
function uploads_tell(array $decided): void
{
    $ids = array_values(array_unique(array_map(static fn(string $k): string => substr($k, strpos($k, "\0") + 1), array_keys($decided))));
    $tell = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        foreach (rows('SELECT id, server_id, HEX(owner) AS o FROM zs_web_uploads WHERE told=0 AND id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
            $key = (int) $r['server_id'] . "\0" . $r['id'];
            if (isset($decided[$key])) $tell[] = [(string) $r['id'], (int) $r['server_id'], (string) $r['o'], $decided[$key]];
        }
    }
    foreach ($tell as [$id, $sid, $owner, $maps]) {
        $n = ['rotation' => 0, 'files' => 0, 'rejected' => 0];
        foreach ($maps as [, $state]) ++$n[isset($n[$state]) ? $state : 'rejected'];
        community_atomic(static function () use ($id, $sid, $owner, $n): void {
            // the mark first: two runs at once tell the member once
            if (q('UPDATE zs_web_uploads SET told=1 WHERE id=? AND told=0', [$id])->rowCount() !== 1) return;
            if (notifications_ready()) notify([$owner], 'up_done', $sid, $id, $n['rotation'] . '|' . $n['files'] . '|' . $n['rejected']);
        });
    }
}

// the decision about a package in words for its sender: "in the rotation 3 · rejected 1"
function upload_done_text(string $detail): string
{
    $n = array_map('intval', array_pad(explode('|', $detail, 3), 3, '0'));
    $parts = [];
    foreach (['up_count_rotation', 'up_count_files', 'up_count_rejected'] as $i => $key) {
        if ($n[$i] > 0) $parts[] = mb_strtolower(t($key), 'UTF-8') . ' ' . fmt_num($n[$i]);
    }
    return $parts ? implode(' · ', $parts) : mb_strtolower(t('up_count_rejected'), 'UTF-8');
}

// Who sent the maps $names of $sid: [lower name => [kind, name of the sender, approved]]. A sender who hides the part
// "uploads" of the public profile is "a player"; a member gone too.
function upload_credits(int $sid, array $names): array
{
    if (!$names || !uploads_ready() || !social_ready('credits')) return [];
    $targets = array_values(array_unique(array_map(static fn($n): string => mb_strtolower((string) $n, 'UTF-8'), $names)));
    $out = [];
    try {
        foreach (array_chunk($targets, 500) as $chunk) {
            foreach (rows('SELECT u.target, u.kind, u.approved, HEX(u.owner) AS owner_hex, m.display FROM zs_web_upload_maps u
                LEFT JOIN zs_web_members m ON m.owner=u.owner WHERE u.server_id=? AND u.target IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
                array_merge([$sid], $chunk)) as $r) {
                $name = trim((string) ($r['display'] ?? ''));
                if ($name === '' || !empty(community_hidden_parts((string) $r['owner_hex'])['uploads'])) $name = t('ml_someone');
                $out[(string) $r['target']] = ['kind'=>(string) $r['kind'], 'name'=>$name, 'at'=>(int) $r['approved']];
            }
        }
    } catch (Throwable $e) {
        error_log('ZitroStats website: upload credits: ' . $e->getMessage());
    }
    return $out;
}

// the tile of a map page: "Added by" (or "Updated by") with the sender and the day of the approval; [] for none
function upload_credit_tile(int $sid, string $map): array
{
    $c = upload_credits($sid, [$map])[mb_strtolower($map, 'UTF-8')] ?? null;
    if ($c === null) return [];
    return [t($c['kind'] === 'updated' ? 'up_updated_by' : 'up_added_by') => ['value'=>$c['name'], 'detail'=>community_date($c['at'], false),
        'title'=>t('up_credit_hint')]];
}
